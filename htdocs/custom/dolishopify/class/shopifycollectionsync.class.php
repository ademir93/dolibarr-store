<?php
/* Copyright (C) 2026 Demir Agovic
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    htdocs/custom/dolishopify/class/shopifycollectionsync.class.php
 * \ingroup dolishopify
 * \brief   Shopify collections <-> Dolibarr product categories.
 *
 * Pull: every collection (custom and smart) becomes a product category under the parent
 * category "Shopify". Matching goes through llx_dolishopify_link (object_type 'category').
 * Push: category membership is pushed only for custom collections, never for smart ones.
 *
 * All Dolibarr access is in protected methods so tests run with an in-memory subclass.
 */

require_once dirname(__FILE__).'/shopifyclient.class.php';
require_once dirname(__FILE__).'/shopifylink.class.php';
require_once dirname(__FILE__).'/dolishopifysync.class.php';
require_once dirname(__FILE__).'/shopifyproductsync.class.php';

/**
 * Class ShopifyCollectionSync
 */
class ShopifyCollectionSync
{
	const PARENT_LABEL = 'Shopify';
	const CURSOR_CONSTANT = 'DOLISHOPIFY_COLLECTIONS_CURSOR';
	const PARENT_CONSTANT = 'DOLISHOPIFY_PARENT_CATEGORY_ID';
	const PAGE_SIZE = 50;
	/** Max product ids per collectionAddProducts / collectionRemoveProducts call (Shopify limit 250) */
	const PUSH_BATCH = 250;

	/** @var DoliDB|null */
	protected $db;
	/** @var ShopifyClient */
	protected $client;
	/** @var ShopifyLink */
	protected $links;
	/** @var User|null */
	protected $user;

	/** @var string */
	public $error = '';

	/** @var callable|null Returns true when the time budget of the run is used up: push loops stop */
	public $stopCheck = null;

	/**
	 * @param DoliDB|null  $db     Database
	 * @param ShopifyClient $client Shopify client
	 * @param ShopifyLink   $links  Link store
	 * @param User|null     $user   Dolibarr user used for category writes
	 */
	public function __construct($db, ShopifyClient $client, ShopifyLink $links, $user = null)
	{
		$this->db = $db;
		$this->client = $client;
		$this->links = $links;
		$this->user = $user;
	}

	/**
	 * Pull collections. Delta when a cursor is saved and $full is false.
	 *
	 * @param  bool $full Ignore the cursor and pull everything
	 * @return array{ok:bool,created:int,updated:int,errors:int,message:string}
	 */
	public function pull($full = false)
	{
		$stats = array('ok' => true, 'created' => 0, 'updated' => 0, 'errors' => 0, 'message' => '');
		$logId = $this->logStart('pull');

		$cursor = $full ? '' : $this->getSetting(self::CURSOR_CONSTANT);
		$search = $cursor !== '' ? "updated_at:>'".$cursor."'" : '';
		$maxUpdated = $cursor;
		$messages = array();

		$parentId = $this->ensureParentCategory();
		if ($parentId <= 0) {
			$stats['ok'] = false;
			$stats['errors']++;
			$stats['message'] = 'Cannot create parent category: '.$this->error;
			$this->logEnd($logId, $stats);
			return $stats;
		}

		$query = 'query($first:Int!,$after:String,$query:String){ collections(first:$first, after:$after, query:$query, sortKey:UPDATED_AT){'
			.' nodes{ id title handle descriptionHtml updatedAt ruleSet{ appliedDisjunctively } } pageInfo{ hasNextPage endCursor } } }';
		$productLinks = $this->links->listByType(ShopifyLink::TYPE_PRODUCT);
		$after = null;
		do {
			$vars = array('first' => self::PAGE_SIZE, 'after' => $after, 'query' => $search !== '' ? $search : null);
			$res = $this->client->graphql($query, $vars);
			if (!$res['ok'] || !isset($res['data']['collections'])) {
				$stats['ok'] = false;
				$stats['errors']++;
				$messages[] = $res['error'] !== '' ? $res['error'] : 'Unexpected collections response';
				break;
			}
			$page = $res['data']['collections'];
			foreach ((array) $page['nodes'] as $node) {
				$r = $this->applyCollection($node, $parentId);
				if ($r === 'created') {
					$stats['created']++;
				} elseif ($r === 'updated') {
					$stats['updated']++;
				} else {
					$stats['errors']++;
					$messages[] = $node['id'].': '.$this->error;
					continue;
				}
				// Membership changes in Shopify do not always change the product: read them here too
				if ($productLinks && !$this->pullMembers($node['id'], $productLinks)) {
					$stats['errors']++;
					$messages[] = $node['id'].': '.$this->error;
					continue;
				}
				if (!empty($node['updatedAt']) && strcmp($node['updatedAt'], $maxUpdated) > 0) {
					$maxUpdated = $node['updatedAt'];
				}
			}
			$more = !empty($page['pageInfo']['hasNextPage']);
			$after = $more ? $page['pageInfo']['endCursor'] : null;
		} while ($more);

		// Move the cursor only when every collection was written, so a failed one is retried.
		if ($stats['errors'] == 0 && $maxUpdated !== '' && $maxUpdated !== $cursor) {
			$this->setSetting(self::CURSOR_CONSTANT, $maxUpdated);
		}
		if ($stats['errors'] > 0) {
			$stats['ok'] = false;
		}
		$stats['message'] = implode("\n", $messages);
		$this->logEnd($logId, $stats);
		return $stats;
	}

	/**
	 * Make the category of a collection hold the same linked products. Dirty products are left alone.
	 *
	 * @param  string                         $gid          Collection gid
	 * @param  array<int,array<string,mixed>> $productLinks Product links
	 * @return bool                                         False on error ($this->error set)
	 */
	protected function pullMembers($gid, array $productLinks)
	{
		$link = $this->links->fetchByGid(ShopifyLink::TYPE_CATEGORY, $gid);
		if (!$link) {
			return true;
		}
		$members = array();
		$after = null;
		do {
			$res = $this->client->graphql('query($id:ID!,$after:String){ collection(id:$id){ products(first:250, after:$after){ nodes{ id } pageInfo{ hasNextPage endCursor } } } }',
				array('id' => $gid, 'after' => $after));
			$page = $res['data']['collection']['products'] ?? null;
			if (!$res['ok'] || $page === null) {
				$this->error = $res['error'] !== '' ? $res['error'] : 'Unexpected collection products response';
				return false;
			}
			foreach ((array) $page['nodes'] as $n) {
				$members[$n['id']] = true;
			}
			$after = !empty($page['pageInfo']['hasNextPage']) ? $page['pageInfo']['endCursor'] : null;
		} while ($after !== null);

		$catId = (int) $link['fk_object'];
		$inCategory = array_flip($this->getCategoryProductIds($catId));
		DoliShopifySync::run(function () use ($productLinks, $members, $inCategory, $catId) {
			foreach ($productLinks as $p) {
				if (!empty($p['dirty']) || ShopifyLink::isNewGid($p['shopify_gid'])) {
					continue;
				}
				$id = (int) $p['fk_object'];
				if (isset($members[$p['shopify_gid']]) && !isset($inCategory[$id])) {
					$this->addProductCategory($id, $catId);
				} elseif (!isset($members[$p['shopify_gid']]) && isset($inCategory[$id])) {
					$this->removeProductCategory($id, $catId);
				}
			}
		});
		return true;
	}

	/**
	 * @param  int $categoryId Category
	 * @return int[]           Product ids
	 */
	protected function getCategoryProductIds($categoryId)
	{
		$out = array();
		$resql = $this->db->query("SELECT fk_product FROM ".MAIN_DB_PREFIX."categorie_product WHERE fk_categorie = ".((int) $categoryId));
		if ($resql) {
			while ($row = $this->db->fetch_row($resql)) {
				$out[] = (int) $row[0];
			}
			$this->db->free($resql);
		}
		return $out;
	}

	/**
	 * @param  int $productId  Product
	 * @param  int $categoryId Category
	 * @return void
	 */
	protected function addProductCategory($productId, $categoryId)
	{
		$this->db->query("INSERT IGNORE INTO ".MAIN_DB_PREFIX."categorie_product (fk_categorie, fk_product) VALUES (".((int) $categoryId).", ".((int) $productId).")");
	}

	/**
	 * @param  int $productId  Product
	 * @param  int $categoryId Category
	 * @return void
	 */
	protected function removeProductCategory($productId, $categoryId)
	{
		$this->db->query("DELETE FROM ".MAIN_DB_PREFIX."categorie_product WHERE fk_categorie = ".((int) $categoryId)." AND fk_product = ".((int) $productId));
	}

	/**
	 * Create or update the category of one collection.
	 *
	 * @param  array<string,mixed> $node     Collection node
	 * @param  int                 $parentId Parent category id
	 * @return string                        'created', 'updated' or '' on error ($this->error set)
	 */
	protected function applyCollection(array $node, $parentId)
	{
		$gid = (string) $node['id'];
		$label = ShopifyProductSync::dbText((string) $node['title'], false);
		$description = ShopifyProductSync::dbText((string) ($node['descriptionHtml'] ?? ''), true);
		$isSmart = !empty($node['ruleSet']) ? 1 : 0;
		$updatedAt = !empty($node['updatedAt']) ? strtotime($node['updatedAt']) : null;
		$now = time();

		$link = $this->links->fetchByGid(ShopifyLink::TYPE_CATEGORY, $gid);
		if ($link && !$this->categoryExists((int) $link['fk_object'])) {
			// Category was deleted in Dolibarr: drop the stale link and recreate.
			$this->links->delete((int) $link['rowid']);
			$link = null;
		}

		// Shopify allows equal titles, Dolibarr does not allow equal category labels under one parent
		$sameLabel = $this->findCategoryByLabel($label, $parentId);
		if ($sameLabel > 0 && (!$link || $sameLabel !== (int) $link['fk_object'])) {
			$label .= ' ('.($node['handle'] ?? basename($gid)).')';
		}

		return DoliShopifySync::run(function () use ($link, $gid, $label, $description, $isSmart, $updatedAt, $now, $parentId) {
			if ($link) {
				if (!$this->updateCategory((int) $link['fk_object'], $label, $description)) {
					return '';
				}
				$this->links->update((int) $link['rowid'], array('is_smart' => $isSmart, 'shopify_updated_at' => $updatedAt, 'last_pulled_at' => $now, 'last_error' => null));
				return 'updated';
			}
			$id = $this->createCategory($label, $description, $parentId);
			if ($id <= 0) {
				return '';
			}
			$ok = $this->links->create(array('object_type' => ShopifyLink::TYPE_CATEGORY, 'fk_object' => $id, 'shopify_gid' => $gid,
				'is_smart' => $isSmart, 'shopify_updated_at' => $updatedAt, 'last_pulled_at' => $now));
			if ($ok <= 0) {
				$this->error = 'Cannot save link: '.$this->links->error;
				return '';
			}
			return 'created';
		});
	}

	/**
	 * Push category membership of dirty products (dirty bit "category"). Custom collections only.
	 *
	 * For each product the wanted set is the custom collections whose category the product is in.
	 * The current set is read from Shopify. Missing ones are added, extra custom ones removed.
	 * Smart collections are never touched. The dirty bit is cleared only if every call succeeded.
	 *
	 * @param  int $limit Max products per run
	 * @return array{ok:bool,pushed:int,errors:int,message:string}
	 */
	public function pushDirtyMembership($limit = 50)
	{
		$stats = array('ok' => true, 'pushed' => 0, 'errors' => 0, 'message' => '');
		$logId = $this->logStart('push');

		$customByGid = array();   // gid => category id
		$categoryToGid = array(); // category id => gid
		foreach ($this->links->listByType(ShopifyLink::TYPE_CATEGORY) as $l) {
			if (empty($l['is_smart'])) {
				$customByGid[$l['shopify_gid']] = (int) $l['fk_object'];
				$categoryToGid[(int) $l['fk_object']] = $l['shopify_gid'];
			}
		}

		$add = array();    // collection gid => product gids
		$remove = array(); // collection gid => product gids
		$rows = array();   // links to clear: rowid => product gid
		$messages = array();

		foreach ($this->links->listDirty(ShopifyLink::TYPE_PRODUCT, ShopifyLink::DIRTY_CATEGORY, $limit) as $link) {
			if ($this->stopCheck && ($this->stopCheck)()) {
				break; // the rest stays dirty for the next run
			}
			$productGid = $link['shopify_gid'];
			if (ShopifyLink::isNewGid($productGid)) {
				continue; // not in Shopify yet: the product push creates it and adds it to its collections
			}
			$current = $this->fetchProductCollections($productGid);
			if ($current === null) {
				$stats['errors']++;
				$messages[] = $productGid.': '.$this->error;
				$this->links->update((int) $link['rowid'], array('last_error' => $this->error));
				continue;
			}
			$wanted = array();
			foreach ($this->getProductCategoryIds((int) $link['fk_object']) as $catId) {
				if (isset($categoryToGid[$catId])) {
					$wanted[$categoryToGid[$catId]] = true;
				}
			}
			foreach (array_keys($wanted) as $gid) {
				if (!in_array($gid, $current, true)) {
					$add[$gid][] = $productGid;
				}
			}
			foreach ($current as $gid) {
				if (isset($customByGid[$gid]) && !isset($wanted[$gid])) {
					$remove[$gid][] = $productGid;
				}
			}
			$rows[(int) $link['rowid']] = $productGid;
		}

		$failedProducts = array();
		foreach (array('collectionAddProducts' => $add, 'collectionRemoveProducts' => $remove) as $method => $byCollection) {
			foreach ($byCollection as $collectionGid => $productGids) {
				foreach (array_chunk($productGids, self::PUSH_BATCH) as $chunk) {
					$res = $method === 'collectionAddProducts'
						? $this->collectionAddProducts($collectionGid, $chunk)
						: $this->collectionRemoveProducts($collectionGid, $chunk);
					if (!$res['ok']) {
						$stats['errors']++;
						$messages[] = $method.' '.$collectionGid.': '.$res['error'];
						foreach ($chunk as $pg) {
							$failedProducts[$pg] = $res['error'];
						}
					}
				}
			}
		}

		$now = time();
		foreach ($rows as $rowid => $productGid) {
			if (isset($failedProducts[$productGid])) {
				$this->links->update($rowid, array('last_error' => $failedProducts[$productGid]));
			} else {
				$this->links->clearDirty($rowid, ShopifyLink::DIRTY_CATEGORY);
				$this->links->update($rowid, array('last_pushed_at' => $now, 'last_error' => null));
				$stats['pushed']++;
			}
		}

		$stats['ok'] = $stats['errors'] == 0;
		$stats['message'] = implode("\n", $messages);
		$this->logEnd($logId, array('created' => 0, 'updated' => $stats['pushed'], 'errors' => $stats['errors'], 'ok' => $stats['ok'], 'message' => $stats['message']));
		return $stats;
	}

	/**
	 * Add products to a custom collection.
	 *
	 * @param  string   $collectionGid Collection gid
	 * @param  string[] $productGids   Product gids (max 250)
	 * @return array{ok:bool,error:string}
	 */
	public function collectionAddProducts($collectionGid, array $productGids)
	{
		return $this->mutate('mutation($id:ID!,$productIds:[ID!]!){ collectionAddProducts(id:$id, productIds:$productIds){ collection{ id } userErrors{ field message } } }',
			array('id' => $collectionGid, 'productIds' => array_values($productGids)));
	}

	/**
	 * Remove products from a custom collection.
	 *
	 * @param  string   $collectionGid Collection gid
	 * @param  string[] $productGids   Product gids (max 250)
	 * @return array{ok:bool,error:string}
	 */
	public function collectionRemoveProducts($collectionGid, array $productGids)
	{
		return $this->mutate('mutation($id:ID!,$productIds:[ID!]!){ collectionRemoveProducts(id:$id, productIds:$productIds){ job{ id } userErrors{ field message } } }',
			array('id' => $collectionGid, 'productIds' => array_values($productGids)));
	}

	/**
	 * @param  string              $query     Mutation
	 * @param  array<string,mixed> $variables Variables
	 * @return array{ok:bool,error:string}
	 */
	private function mutate($query, array $variables)
	{
		$res = $this->client->graphql($query, $variables);
		return array('ok' => (bool) $res['ok'], 'error' => (string) $res['error']);
	}

	/**
	 * Collections a product is in, as gids. Null on error.
	 *
	 * @param  string $productGid Product gid
	 * @return string[]|null
	 */
	protected function fetchProductCollections($productGid)
	{
		$res = $this->client->graphql('query($id:ID!){ product(id:$id){ collections(first:250){ nodes{ id } } } }', array('id' => $productGid));
		if (!$res['ok'] || !isset($res['data']['product']['collections']['nodes'])) {
			$this->error = $res['error'] !== '' ? $res['error'] : 'Product not found in Shopify';
			return null;
		}
		$gids = array();
		foreach ($res['data']['product']['collections']['nodes'] as $n) {
			$gids[] = $n['id'];
		}
		return $gids;
	}

	/**
	 * Return the id of the parent category "Shopify", creating it when missing.
	 *
	 * @return int Id, <= 0 on error
	 */
	public function ensureParentCategory()
	{
		$id = (int) $this->getSetting(self::PARENT_CONSTANT);
		if ($id > 0 && $this->categoryExists($id)) {
			return $id;
		}
		$id = $this->findCategoryByLabel(self::PARENT_LABEL, 0);
		if ($id <= 0) {
			$id = DoliShopifySync::run(function () {
				return $this->createCategory(self::PARENT_LABEL, '', 0);
			});
		}
		if ($id > 0) {
			$this->setSetting(self::PARENT_CONSTANT, (string) $id);
		}
		return $id;
	}

	// ---- Dolibarr adapters (overridden in tests) ----------------------------------------------

	/**
	 * @param  string $name    Constant
	 * @param  string $default Default
	 * @return string
	 */
	protected function getSetting($name, $default = '')
	{
		return (string) getDolGlobalString($name, $default);
	}

	/**
	 * @param  string $name  Constant
	 * @param  string $value Value
	 * @return bool
	 */
	protected function setSetting($name, $value)
	{
		global $conf;
		return dolibarr_set_const($this->db, $name, $value, 'chaine', 0, '', $conf->entity) > 0;
	}

	/**
	 * @param  int $id Category id
	 * @return bool
	 */
	protected function categoryExists($id)
	{
		$resql = $this->db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."categorie WHERE rowid = ".((int) $id)." AND type = 0");
		$ok = $resql && $this->db->num_rows($resql) > 0;
		if ($resql) {
			$this->db->free($resql);
		}
		return $ok;
	}

	/**
	 * @param  string $label    Label
	 * @param  int    $parentId Parent id
	 * @return int              Id or 0
	 */
	protected function findCategoryByLabel($label, $parentId)
	{
		global $conf;
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."categorie WHERE type = 0 AND entity = ".((int) $conf->entity)
			." AND label = '".$this->db->escape($label)."' AND fk_parent = ".((int) $parentId);
		$resql = $this->db->query($sql);
		$id = 0;
		if ($resql) {
			$obj = $this->db->fetch_object($resql);
			$id = $obj ? (int) $obj->rowid : 0;
			$this->db->free($resql);
		}
		return $id;
	}

	/**
	 * @param  string $label       Label
	 * @param  string $description Description (HTML)
	 * @param  int    $parentId    Parent id
	 * @return int                 New id, <= 0 on error
	 */
	protected function createCategory($label, $description, $parentId)
	{
		require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
		$c = new Categorie($this->db);
		$c->label = $label;
		$c->description = $description;
		$c->type = Categorie::TYPE_PRODUCT;
		$c->fk_parent = (int) $parentId;
		$id = $c->create($this->user);
		if ($id <= 0) {
			$this->error = $c->error ?: implode(', ', $c->errors);
		}
		return (int) $id;
	}

	/**
	 * @param  int    $id          Category id
	 * @param  string $label       Label
	 * @param  string $description Description
	 * @return bool
	 */
	protected function updateCategory($id, $label, $description)
	{
		require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
		$c = new Categorie($this->db);
		if ($c->fetch($id) <= 0) {
			$this->error = 'Category '.$id.' not found';
			return false;
		}
		if ($c->label === $label && (string) $c->description === $description) {
			return true;
		}
		$c->label = $label;
		$c->description = $description;
		if ($c->update($this->user) <= 0) {
			$this->error = $c->error ?: implode(', ', $c->errors);
			return false;
		}
		return true;
	}

	/**
	 * @param  int $productId Product id
	 * @return int[]          Category ids
	 */
	protected function getProductCategoryIds($productId)
	{
		require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
		$c = new Categorie($this->db);
		$ids = $c->containing($productId, Categorie::TYPE_PRODUCT, 'id');
		return is_array($ids) ? array_map('intval', $ids) : array();
	}

	/**
	 * @param  string $direction pull or push
	 * @return int               Log row id (0 if none)
	 */
	protected function logStart($direction)
	{
		global $conf;
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."dolishopify_log (entity, date_start, direction, status, message)"
			." VALUES (".((int) $conf->entity).", '".$this->db->idate(dol_now())."', '".$this->db->escape($direction)."', 'running', 'collections')";
		return $this->db->query($sql) ? (int) $this->db->last_insert_id(MAIN_DB_PREFIX.'dolishopify_log') : 0;
	}

	/**
	 * @param  int                 $logId Log row id
	 * @param  array<string,mixed> $stats created, updated, errors, ok, message
	 * @return void
	 */
	protected function logEnd($logId, array $stats)
	{
		if ($logId <= 0) {
			return;
		}
		$ok = !empty($stats['ok']);
		$msg = 'collections'.(!empty($stats['message']) ? ': '.$stats['message'] : '');
		$sql = "UPDATE ".MAIN_DB_PREFIX."dolishopify_log SET date_end = '".$this->db->idate(dol_now())."',"
			." nb_created = ".((int) ($stats['created'] ?? 0)).", nb_updated = ".((int) ($stats['updated'] ?? 0)).", nb_errors = ".((int) ($stats['errors'] ?? 0)).","
			." status = '".($ok ? 'ok' : 'error')."', message = '".$this->db->escape($msg)."' WHERE rowid = ".((int) $logId);
		$this->db->query($sql);
	}
}
