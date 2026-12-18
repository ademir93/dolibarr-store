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
 * \file    htdocs/custom/dolishopify/class/shopifyproductsync.class.php
 * \ingroup dolishopify
 * \brief   Shopify products -> Dolibarr products (pull direction): options, variants, metafields, initial stock.
 *
 * Rules (see docs/plans/doli-shopify-module.md):
 * - Match order: link table, then SKU = ref, then barcode. A product is created only if nothing matches.
 * - Only options named Size / Color are mapped to the attributes chosen in settings. Another option that
 *   makes variants differ => the product is skipped and an error is logged (decision 7).
 * - Price: used only when a product or variant is created (read as excluding tax). Never updated afterwards
 *   (decision 6). For this reason existing products are written with plain SQL: Product::update() on a
 *   parent would call ProductCombination::updateProperties() and reset the price of every variant.
 * - A dirty link wins over Shopify (decision 1): the update is skipped.
 * - Writes to Dolibarr run inside DoliShopifySync::run() so the dirty trigger ignores them.
 *
 * All Dolibarr access is in protected methods so tests run with an in-memory subclass.
 */

require_once dirname(__FILE__).'/shopifyclient.class.php';
require_once dirname(__FILE__).'/shopifylink.class.php';
require_once dirname(__FILE__).'/dolishopifysync.class.php';
require_once dirname(__FILE__).'/shopifystocksync.class.php';

/**
 * Class ShopifyProductSync
 */
class ShopifyProductSync
{
	const CURSOR_CONSTANT = 'DOLISHOPIFY_PRODUCTS_CURSOR';
	const FULL_REQUESTED_CONSTANT = 'DOLISHOPIFY_FULL_SYNC_REQUESTED';
	const FULL_OPERATION_CONSTANT = 'DOLISHOPIFY_FULL_SYNC_OPERATION';
	const FULL_LOG_CONSTANT = 'DOLISHOPIFY_FULL_SYNC_LOG_ID';
	const PAGE_SIZE = 20;
	const VARIANT_PAGE_SIZE = 100;
	/** Products per progress update of a full sync */
	const BATCH_SIZE = 25;

	const PRODUCT_FIELDS = 'id title handle descriptionHtml status vendor productType tags updatedAt seo{ title description } options{ name values }';
	const METAFIELD_FIELDS = 'id namespace key value type';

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

	/** @var callable|null Called on each progress update of a full sync (keeps the cron lock alive) */
	public $heartbeat = null;

	/** @var array<string,string>|null "namespace.key" => extrafield name */
	protected $metafieldMap = null;
	/** @var array<int,array<string,int>> attribute id => lower value => value id */
	protected $valueCache = array();

	/**
	 * @param DoliDB|null   $db     Database
	 * @param ShopifyClient $client Shopify client
	 * @param ShopifyLink   $links  Link store
	 * @param User|null     $user   Dolibarr user used for writes
	 */
	public function __construct($db, ShopifyClient $client, ShopifyLink $links, $user = null)
	{
		$this->db = $db;
		$this->client = $client;
		$this->links = $links;
		$this->user = $user;
	}

	// ---- Pure helpers ---------------------------------------------------------------------------

	/**
	 * Name of the product extrafield of a metafield: shopify_mf_<namespace>_<key>, lower case, [a-z0-9_], max 60 chars.
	 *
	 * @param  string $namespace Metafield namespace
	 * @param  string $key       Metafield key
	 * @return string
	 */
	public static function metafieldExtrafieldName($namespace, $key)
	{
		$name = 'shopify_mf_'.strtolower($namespace).'_'.strtolower($key);
		$name = (string) preg_replace('/[^a-z0-9_]+/', '_', $name);
		if (strlen($name) > 60) {
			$name = substr($name, 0, 51).'_'.substr(md5($name), 0, 8);
		}
		return $name;
	}

	/**
	 * Extrafield type and size for a Shopify metafield type. text/number/boolean/date/json -> text.
	 *
	 * @param  string $type Shopify type name (number_integer, list.single_line_text_field, ...)
	 * @return array{0:string,1:string} Dolibarr extrafield type and size
	 */
	public static function metafieldExtrafieldType($type)
	{
		switch ($type) {
			case 'number_integer':
				return array('int', '11');
			case 'number_decimal':
			case 'rating':
				return array('double', '24,8');
			case 'boolean':
				return array('boolean', '');
			case 'date':
				return array('date', '');
			case 'date_time':
				return array('datetime', '');
			case 'single_line_text_field':
			case 'url':
			case 'color':
				return array('varchar', '1024');
			default:
				return array('text', '');
		}
	}

	/**
	 * Convert a Shopify metafield string value to the value stored in the extrafield.
	 *
	 * @param  string $type  Shopify type
	 * @param  string $value Raw value
	 * @return mixed
	 */
	public static function convertMetafieldValue($type, $value)
	{
		switch ($type) {
			case 'number_integer':
				return is_numeric($value) ? (int) $value : null;
			case 'number_decimal':
				return is_numeric($value) ? (float) $value : null;
			case 'boolean':
				return $value === 'true' ? 1 : 0;
			case 'date':
			case 'date_time':
				$t = strtotime((string) $value);
				return $t === false ? null : $t;
			default:
				return (string) $value;
		}
	}

	/**
	 * Status of the Dolibarr product from the Shopify status.
	 *
	 * @param  string $status ACTIVE, DRAFT or ARCHIVED
	 * @return int            1 on sale / on purchase, 0 otherwise
	 */
	public static function mapStatus($status)
	{
		return strtoupper((string) $status) === 'ACTIVE' ? 1 : 0;
	}

	/**
	 * Make a Shopify text storable with a Dolibarr "utf8" (3 byte) database connection, which refuses
	 * emoji and other 4 byte characters.
	 *
	 * @param  string $text Text from Shopify
	 * @param  bool   $html True: keep the characters as HTML entities. False: drop them
	 * @return string
	 */
	public static function dbText($text, $html)
	{
		return (string) preg_replace_callback('/[\x{10000}-\x{10FFFF}]/u', function ($m) use ($html) {
			return $html ? mb_encode_numericentity($m[0], array(0x10000, 0x10FFFF, 0, 0x1FFFFF), 'UTF-8') : '';
		}, $text);
	}

	/**
	 * Flatten a product node plus its variant and metafield nodes into the structure used by applyProduct().
	 *
	 * @param  array<string,mixed>            $node     Product node
	 * @param  array<int,array<string,mixed>> $variants Variant nodes
	 * @param  array<int,array<string,mixed>> $metas    Metafield nodes
	 * @return array<string,mixed>
	 */
	public static function normalizeProduct(array $node, array $variants, array $metas)
	{
		$p = array(
			'gid' => (string) $node['id'],
			'title' => trim(self::dbText((string) ($node['title'] ?? ''), false)),
			'description' => self::dbText((string) ($node['descriptionHtml'] ?? ''), true),
			'status' => (string) ($node['status'] ?? 'ACTIVE'),
			'vendor' => (string) ($node['vendor'] ?? ''),
			'type' => (string) ($node['productType'] ?? ''),
			'tags' => implode(', ', (array) ($node['tags'] ?? array())),
			'handle' => (string) ($node['handle'] ?? ''),
			'seoTitle' => (string) ($node['seo']['title'] ?? ''),
			'seoDesc' => (string) ($node['seo']['description'] ?? ''),
			'updatedAt' => (string) ($node['updatedAt'] ?? ''),
			'options' => array(),
			'variants' => array(),
			'metafields' => array(),
			// null: membership was not read, categories are left alone
			'collections' => isset($node['collections']['nodes']) ? array_column($node['collections']['nodes'], 'id') : null,
		);
		foreach ((array) ($node['options'] ?? array()) as $o) {
			$p['options'][] = array('name' => (string) $o['name'], 'values' => (array) ($o['values'] ?? array()));
		}
		foreach ($variants as $v) {
			$level = $v['inventoryItem']['inventoryLevel'] ?? null;
			$qty = null;
			if (is_array($level)) {
				foreach ((array) ($level['quantities'] ?? array()) as $q) {
					if (($q['name'] ?? '') === 'available') {
						$qty = (float) $q['quantity'];
					}
				}
			}
			if (isset($v['inventoryItem']['tracked']) && !$v['inventoryItem']['tracked']) {
				$qty = null;
			}
			$selected = array();
			foreach ((array) ($v['selectedOptions'] ?? array()) as $so) {
				$selected[(string) $so['name']] = (string) $so['value'];
			}
			$p['variants'][] = array(
				'gid' => (string) $v['id'],
				'sku' => trim((string) ($v['sku'] ?? '')),
				'barcode' => trim((string) ($v['barcode'] ?? '')),
				'price' => (float) ($v['price'] ?? 0),
				'inventoryItemGid' => (string) ($v['inventoryItem']['id'] ?? ''),
				'qty' => $qty,
				'selected' => $selected,
			);
		}
		foreach ($metas as $m) {
			$p['metafields'][$m['namespace'].'.'.$m['key']] = array('namespace' => (string) $m['namespace'], 'key' => (string) $m['key'], 'value' => (string) ($m['value'] ?? ''), 'type' => (string) ($m['type'] ?? ''));
		}
		return $p;
	}

	/**
	 * Decide how the options of a product map to Dolibarr attributes.
	 *
	 * @param  array<string,mixed> $p Normalized product
	 * @return array{ok:bool,error:string,mapped:array<string,int>} mapped: Shopify option name => attribute id
	 */
	public function analyseOptions(array $p)
	{
		$sizeId = (int) $this->getSetting('DOLISHOPIFY_SIZE_ATTRIBUTE_ID');
		$colorId = (int) $this->getSetting('DOLISHOPIFY_COLOR_ATTRIBUTE_ID');
		$sizeName = mb_strtolower($this->optionName('DOLISHOPIFY_SIZE_OPTION_NAME', 'Size'));
		$colorName = mb_strtolower($this->optionName('DOLISHOPIFY_COLOR_OPTION_NAME', 'Color'));
		$mapped = array();
		foreach ($p['options'] as $opt) {
			$name = $opt['name'];
			$distinct = array();
			foreach ($p['variants'] as $v) {
				$distinct[$v['selected'][$name] ?? ''] = true;
			}
			$lower = mb_strtolower(trim($name));
			if ($lower === $sizeName && $sizeId > 0) {
				$mapped[$name] = $sizeId;
			} elseif ($lower === $colorName && $colorId > 0) {
				$mapped[$name] = $colorId;
			} elseif (count($distinct) > 1) {
				$why = in_array($lower, array($sizeName, $colorName), true) ? 'no Dolibarr attribute is chosen for it in the settings' : 'only Size and Color are synced';
				return array('ok' => false, 'mapped' => array(), 'error' => 'Option "'.$name.'" makes the variants differ but cannot be mapped ('.$why.')');
			}
		}
		// Variants must be distinguishable by the mapped options.
		if (count($p['variants']) > 1) {
			$seen = array();
			foreach ($p['variants'] as $v) {
				$sig = array();
				foreach (array_keys($mapped) as $name) {
					$sig[] = strtolower($v['selected'][$name] ?? '');
				}
				$key = implode('|', $sig);
				if (isset($seen[$key])) {
					return array('ok' => false, 'mapped' => array(), 'error' => 'Two variants have the same Size/Color values');
				}
				$seen[$key] = true;
			}
		}
		return array('ok' => true, 'mapped' => $mapped, 'error' => '');
	}

	/**
	 * Name of the Size or Color option in the Shopify store (for example "Veličina").
	 *
	 * @param  string $constant Setting
	 * @param  string $default  Name used when the setting is empty
	 * @return string
	 */
	protected function optionName($constant, $default)
	{
		$name = trim($this->getSetting($constant));
		return $name !== '' ? $name : $default;
	}

	// ---- Queries -----------------------------------------------------------------------------

	/**
	 * Variant fields. The inventory level is read at the configured location.
	 *
	 * @return string
	 */
	protected function variantFields()
	{
		$loc = $this->getSetting('DOLISHOPIFY_LOCATION_ID');
		$level = $loc !== '' ? 'inventoryLevel(locationId: '.json_encode($loc, JSON_UNESCAPED_SLASHES).'){ quantities(names: ["available"]){ name quantity } }' : '';
		return 'id sku barcode price selectedOptions{ name value } inventoryItem{ id tracked '.$level.' }';
	}

	/**
	 * Inner query of the bulk operation.
	 *
	 * @return string
	 */
	public function buildBulkQuery()
	{
		return '{ products { edges { node { '.self::PRODUCT_FIELDS
			.' variants { edges { node { '.$this->variantFields().' } } }'
			.' metafields { edges { node { '.self::METAFIELD_FIELDS.' } } }'
			.' collections { edges { node { id } } } } } } }';
	}

	/**
	 * Load the product metafield definitions and create one extrafield per definition.
	 *
	 * @return bool
	 */
	public function ensureMetafieldExtrafields()
	{
		$res = $this->client->graphql('query { metafieldDefinitions(ownerType: PRODUCT, first: 250){ nodes{ namespace key name type{ name } } } }');
		if (!$res['ok'] || !isset($res['data']['metafieldDefinitions']['nodes'])) {
			$this->error = $res['error'] !== '' ? $res['error'] : 'Unexpected metafield definitions response';
			return false;
		}
		$map = array();
		foreach ($res['data']['metafieldDefinitions']['nodes'] as $def) {
			$name = self::metafieldExtrafieldName($def['namespace'], $def['key']);
			$type = (string) ($def['type']['name'] ?? '');
			if (!$this->extrafieldExists($name)) {
				list($efType, $efSize) = self::metafieldExtrafieldType($type);
				$label = trim((string) ($def['name'] ?? '')) !== '' ? 'Shopify: '.$def['name'] : 'Shopify: '.$def['namespace'].'.'.$def['key'];
				if (!$this->createExtrafield($name, $label, $efType, $efSize)) {
					return false;
				}
			}
			$map[$def['namespace'].'.'.$def['key']] = $name;
		}
		$this->metafieldMap = $map;
		return true;
	}

	// ---- Pull: delta -------------------------------------------------------------------------

	/**
	 * Pull products changed since the saved cursor.
	 *
	 * @param  bool $full Ignore the cursor
	 * @return array{ok:bool,created:int,updated:int,skipped:int,errors:int,message:string}
	 */
	public function pullDelta($full = false)
	{
		$stats = array('ok' => true, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'message' => '');
		$logId = $this->logStart('pull');

		if (!$this->ensureMetafieldExtrafields()) {
			// Not fatal: products are still synced, only metafield values are left out.
			$stats['message'] = 'Metafield definitions: '.$this->error;
			$this->metafieldMap = array();
		}

		$cursor = $full ? '' : $this->getSetting(self::CURSOR_CONSTANT);
		$search = $cursor !== '' ? "updated_at:>'".$cursor."'" : '';
		$maxUpdated = $cursor;
		$failed = 0;
		$messages = $stats['message'] !== '' ? array($stats['message']) : array();

		$query = 'query($first:Int!,$after:String,$query:String){ products(first:$first, after:$after, query:$query, sortKey:UPDATED_AT){ nodes{ '
			.self::PRODUCT_FIELDS
			.' variants(first:'.self::VARIANT_PAGE_SIZE.'){ nodes{ '.$this->variantFields().' } pageInfo{ hasNextPage endCursor } }'
			.' metafields(first:250){ nodes{ '.self::METAFIELD_FIELDS.' } }'
			.' collections(first:50){ nodes{ id } } }'
			.' pageInfo{ hasNextPage endCursor } } }';
		$after = null;
		do {
			$res = $this->client->graphql($query, array('first' => self::PAGE_SIZE, 'after' => $after, 'query' => $search !== '' ? $search : null));
			if (!$res['ok'] || !isset($res['data']['products'])) {
				$stats['ok'] = false;
				$stats['errors']++;
				$failed++;
				$messages[] = $res['error'] !== '' ? $res['error'] : 'Unexpected products response';
				break;
			}
			$page = $res['data']['products'];
			foreach ((array) $page['nodes'] as $node) {
				$variants = (array) ($node['variants']['nodes'] ?? array());
				$vpage = $node['variants']['pageInfo'] ?? array();
				while (!empty($vpage['hasNextPage'])) {
					$more = $this->fetchMoreVariants($node['id'], $vpage['endCursor']);
					if ($more === null) {
						break;
					}
					$variants = array_merge($variants, $more['nodes']);
					$vpage = $more['pageInfo'];
				}
				$p = self::normalizeProduct($node, $variants, (array) ($node['metafields']['nodes'] ?? array()));
				$r = $this->applyProduct($p);
				$this->tally($stats, $r, $node['id'], $messages);
				if ($r['status'] === 'error') {
					$failed++;
				} elseif ($p['updatedAt'] !== '' && strcmp($p['updatedAt'], $maxUpdated) > 0) {
					$maxUpdated = $p['updatedAt'];
				}
			}
			$more = !empty($page['pageInfo']['hasNextPage']);
			$after = $more ? $page['pageInfo']['endCursor'] : null;
		} while ($more);

		// Move the cursor only when no product failed, so a failed one is retried.
		if ($failed == 0 && $maxUpdated !== '' && $maxUpdated !== $cursor) {
			$this->setSetting(self::CURSOR_CONSTANT, $maxUpdated);
		}
		$stats['ok'] = $failed == 0;
		$stats['message'] = implode("\n", $messages);
		$this->logEnd($logId, $stats);
		return $stats;
	}

	/**
	 * Next page of variants of one product.
	 *
	 * @param  string $productGid Product gid
	 * @param  string $after      End cursor
	 * @return array{nodes:array<int,array<string,mixed>>,pageInfo:array<string,mixed>}|null
	 */
	protected function fetchMoreVariants($productGid, $after)
	{
		$res = $this->client->graphql('query($id:ID!,$after:String){ product(id:$id){ variants(first:'.self::VARIANT_PAGE_SIZE.', after:$after){ nodes{ '.$this->variantFields().' } pageInfo{ hasNextPage endCursor } } } }',
			array('id' => $productGid, 'after' => $after));
		if (!$res['ok'] || !isset($res['data']['product']['variants'])) {
			$this->error = $res['error'];
			return null;
		}
		return array('nodes' => (array) $res['data']['product']['variants']['nodes'], 'pageInfo' => (array) $res['data']['product']['variants']['pageInfo']);
	}

	/**
	 * Add the result of one product to the run counters.
	 *
	 * @param  array<string,mixed> $stats    Counters
	 * @param  array<string,mixed> $r        Result of applyProduct()
	 * @param  string              $gid      Product gid
	 * @param  string[]            $messages Messages
	 * @return void
	 */
	protected function tally(array &$stats, array $r, $gid, array &$messages)
	{
		if ($r['status'] === 'created') {
			$stats['created']++;
		} elseif ($r['status'] === 'updated') {
			$stats['updated']++;
		} elseif ($r['status'] === 'dirty') {
			$stats['skipped']++;
		} else {
			// optionskip: logged as an error but not retried. error: Dolibarr write failed.
			$stats['errors']++;
			if ($r['status'] === 'error') {
				$stats['failed'] = ($stats['failed'] ?? 0) + 1;
			}
		}
		if ($r['message'] !== '') {
			$messages[] = $gid.': '.$r['message'];
		}
	}

	// ---- Pull: full sync with a bulk operation ---------------------------------------------------

	/**
	 * Start, poll and process the full import. Called by the cron (task 7) and by the settings page.
	 * State is kept in constants, so a call can end while the bulk operation is still running at Shopify
	 * and a later call continues. Does nothing when no full sync is requested.
	 *
	 * @param  int   $waitSeconds  Max seconds to wait for the operation inside this call (0 = check once)
	 * @param  float $pollInterval Seconds between polls
	 * @return array{state:string,message:string,created:int,updated:int,skipped:int,errors:int,failed:int} state: idle, running, done, error
	 */
	public function runFullSync($waitSeconds = 0, $pollInterval = 3.0)
	{
		$out = array('state' => 'idle', 'message' => '', 'created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'failed' => 0);
		$opId = $this->getSetting(self::FULL_OPERATION_CONSTANT);
		$logId = (int) $this->getSetting(self::FULL_LOG_CONSTANT);

		if ($opId === '') {
			if (!(int) $this->getSetting(self::FULL_REQUESTED_CONSTANT)) {
				return $out;
			}
			if (!$this->ensureMetafieldExtrafields()) {
				$this->metafieldMap = array();
			}
			// Orders placed from now on are not in the imported stock
			if ($this->getSetting(ShopifyStockSync::CURSOR_CONSTANT) === '') {
				$now = gmdate('Y-m-d\TH:i:s\Z');
				$this->setSetting(ShopifyStockSync::START_CONSTANT, $now);
				$this->setSetting(ShopifyStockSync::CURSOR_CONSTANT, $now);
			}
			$start = $this->client->startBulkQuery($this->buildBulkQuery());
			$logId = $this->logStart('full');
			if (!$start['ok']) {
				$out['state'] = 'error';
				$out['message'] = $start['result']['error'] !== '' ? $start['result']['error'] : 'Bulk operation not started';
				$this->finishFull($logId, $out);
				return $out;
			}
			$opId = $start['id'];
			$this->setSetting(self::FULL_OPERATION_CONSTANT, $opId);
			$this->setSetting(self::FULL_LOG_CONSTANT, (string) $logId);
			$this->logProgress($logId, 'Bulk operation started');
		}

		$wait = $this->client->waitForBulkOperation($opId, $waitSeconds, $pollInterval);
		if (!$wait['ok']) {
			if ($wait['timedOut']) {
				$out['state'] = 'running';
				$out['message'] = $wait['error'];
				return $out;
			}
			$out['state'] = 'error';
			$out['message'] = $wait['error'];
			$this->finishFull($logId, $out);
			return $out;
		}

		if ($this->metafieldMap === null && !$this->ensureMetafieldExtrafields()) {
			$this->metafieldMap = array();
		}
		$createdAt = (string) ($wait['operation']['createdAt'] ?? '');
		$result = $wait['url'] === '' ? array('ok' => true, 'error' => '') : $this->processBulkFile($wait['url'], $logId, $out);
		if (!$result['ok']) {
			$out['state'] = 'error';
			$out['message'] = trim($result['error']."\n".$out['message']);
		} else {
			$out['state'] = $out['failed'] > 0 ? 'error' : 'done';
			if ($out['failed'] == 0 && $createdAt !== '') {
				$this->setSetting(self::CURSOR_CONSTANT, $createdAt);
			}
		}
		$this->finishFull($logId, $out);
		return $out;
	}

	/**
	 * Stream the bulk result and apply it product by product. A product row comes first, its variants and
	 * metafields follow with __parentId, so a product is applied when the next product row (or the end) arrives.
	 * Progress is written to the log every BATCH_SIZE products.
	 *
	 * @param  string                                $url   Result url
	 * @param  int                                   $logId Log row
	 * @param  array<string,mixed>                   $out   Counters (by reference)
	 * @return array{ok:bool,error:string}
	 */
	protected function processBulkFile($url, $logId, array &$out)
	{
		$st = new stdClass();
		$st->product = null;
		$st->variants = array();
		$st->metas = array();
		$st->collections = array();
		$st->done = 0;
		$messages = array();

		$flush = function () use ($st, &$out, &$messages, $logId) {
			if ($st->product === null) {
				return;
			}
			$st->product['collections'] = array('nodes' => $st->collections);
			$p = self::normalizeProduct($st->product, $st->variants, $st->metas);
			$gid = $st->product['id'];
			$st->product = null;
			$st->variants = array();
			$st->metas = array();
			$st->collections = array();
			$this->tally($out, $this->applyProduct($p), $gid, $messages);
			$st->done++;
			if ($st->done % self::BATCH_SIZE == 0) {
				if ($this->heartbeat) {
					($this->heartbeat)();
				}
				$this->logProgress($logId, $st->done.' products processed ('.$out['created'].' created, '.$out['updated'].' updated, '.$out['skipped'].' skipped, '.$out['errors'].' errors)');
			}
		};

		$stream = $this->client->streamBulkResult($url, function (array $row) use ($st, $flush) {
			if (!isset($row['__parentId'])) {
				$flush();
				$st->product = $row;
				return;
			}
			$id = (string) ($row['id'] ?? '');
			if (strpos($id, '/ProductVariant/') !== false) {
				$st->variants[] = $row;
			} elseif (strpos($id, '/Metafield/') !== false) {
				$st->metas[] = $row;
			} elseif (strpos($id, '/Collection/') !== false) {
				$st->collections[] = $row;
			}
		});
		$flush();
		$out['message'] = implode("\n", $messages);
		return array('ok' => $stream['ok'], 'error' => $stream['error']);
	}

	/**
	 * Close a full sync: clear the request and operation, write the final log.
	 *
	 * @param  int                 $logId Log row
	 * @param  array<string,mixed> $out   Result
	 * @return void
	 */
	protected function finishFull($logId, array $out)
	{
		$this->setSetting(self::FULL_REQUESTED_CONSTANT, '0');
		$this->setSetting(self::FULL_OPERATION_CONSTANT, '');
		$this->setSetting(self::FULL_LOG_CONSTANT, '0');
		$this->logEnd($logId, array('created' => $out['created'], 'updated' => $out['updated'], 'errors' => $out['errors'], 'ok' => $out['state'] === 'done', 'message' => $out['message']));
	}

	// ---- Apply one product -------------------------------------------------------------------------

	/**
	 * Apply one Shopify product to Dolibarr.
	 *
	 * @param  array<string,mixed> $p Normalized product
	 * @return array{status:string,message:string} status: created, updated, dirty (skipped, Dolibarr wins), skipped_option (skipped, logged as error), error
	 */
	public function applyProduct(array $p)
	{
		$this->error = '';
		if (empty($p['variants'])) {
			return array('status' => 'error', 'message' => 'Product has no variant');
		}
		$analysis = $this->analyseOptions($p);
		if (!$analysis['ok']) {
			return array('status' => 'optionskip', 'message' => $analysis['error'].'; product skipped');
		}

		$productLink = $this->links->fetchByGid(ShopifyLink::TYPE_PRODUCT, $p['gid']);
		if ($productLink && !$this->productExists((int) $productLink['fk_object'])) {
			$this->deleteLinksOfProduct($p, $productLink);
			$productLink = null;
		}
		if ($productLink && !empty($productLink['dirty'])) {
			return array('status' => 'dirty', 'message' => 'Changed in Dolibarr, Shopify update skipped');
		}

		$this->begin();
		try {
			$r = DoliShopifySync::run(function () use ($p, $analysis, $productLink) {
				$r = count($p['variants']) == 1 ? $this->applySimple($p, $productLink) : $this->applyWithVariants($p, $analysis['mapped'], $productLink);
				if (($r['status'] === 'created' || $r['status'] === 'updated') && $p['collections'] !== null) {
					$this->applyMembership($p['gid'], $p['collections']);
				}
				return $r;
			});
		} catch (Throwable $e) {
			$r = array('status' => 'error', 'message' => $e->getMessage());
		}
		if ($r['status'] === 'error') {
			$this->rollback();
			$this->valueCache = array(); // values created in this transaction are gone
		} else {
			$this->commit();
		}
		if ($r['message'] === '' && $this->error !== '' && $r['status'] === 'error') {
			$r['message'] = $this->error;
		}
		return $r;
	}

	/**
	 * Put the product in the categories of its Shopify collections, and remove it from the other linked ones.
	 *
	 * @param  string   $productGid     Product gid
	 * @param  string[] $collectionGids Collections of the product in Shopify
	 * @return void
	 */
	protected function applyMembership($productGid, array $collectionGids)
	{
		$link = $this->links->fetchByGid(ShopifyLink::TYPE_PRODUCT, $productGid);
		$categories = $this->links->listByType(ShopifyLink::TYPE_CATEGORY);
		if (!$link || !$categories) {
			return;
		}
		$id = (int) $link['fk_object'];
		$current = $this->getProductCategoryIds($id);
		foreach ($categories as $c) {
			$catId = (int) $c['fk_object'];
			$wanted = in_array($c['shopify_gid'], $collectionGids, true);
			if ($wanted && !in_array($catId, $current, true)) {
				$this->addProductCategory($id, $catId);
			} elseif (!$wanted && in_array($catId, $current, true) && !ShopifyLink::isNewGid($c['shopify_gid'])) {
				$this->removeProductCategory($id, $catId);
			}
		}
	}

	/**
	 * @param  int $productId  Product
	 * @param  int $categoryId Category
	 * @return void
	 */
	protected function addProductCategory($productId, $categoryId)
	{
		$this->db->query("INSERT IGNORE INTO ".MAIN_DB_PREFIX."categorie_product (fk_categorie, fk_product)"
			." SELECT rowid, ".((int) $productId)." FROM ".MAIN_DB_PREFIX."categorie WHERE rowid = ".((int) $categoryId));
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
	 * Remove stale links of a product that was deleted in Dolibarr.
	 *
	 * @param  array<string,mixed> $p    Product
	 * @param  array<string,mixed> $link Product link
	 * @return void
	 */
	protected function deleteLinksOfProduct(array $p, array $link)
	{
		$this->links->delete((int) $link['rowid']);
		foreach ($p['variants'] as $v) {
			$vl = $this->links->fetchByGid(ShopifyLink::TYPE_VARIANT, $v['gid']);
			if ($vl && !$this->productExists((int) $vl['fk_object'])) {
				$this->links->delete((int) $vl['rowid']);
			}
		}
	}

	/**
	 * A pending stock push alone does not block a data update from Shopify.
	 *
	 * @param  array<string,mixed> $link Link row
	 * @return bool
	 */
	protected static function hasDataChange(array $link)
	{
		return !empty($link['dirty']) && (int) ($link['dirty_fields'] ?? 0) !== ShopifyLink::DIRTY_STOCK;
	}

	/**
	 * Fields common to a parent / simple product.
	 *
	 * @param  array<string,mixed> $p Product
	 * @return array<string,mixed>
	 */
	protected function productFields(array $p)
	{
		$extra = array(
			'shopify_vendor' => $p['vendor'],
			'shopify_type' => $p['type'],
			'shopify_tags' => $p['tags'],
			'shopify_handle' => $p['handle'],
			'shopify_seo_title' => $p['seoTitle'],
			'shopify_seo_desc' => $p['seoDesc'],
		);
		if ($this->metafieldMap === null) {
			$this->metafieldMap = array();
		}
		foreach ($p['metafields'] as $k => $m) {
			if (isset($this->metafieldMap[$k])) {
				$extra[$this->metafieldMap[$k]] = self::convertMetafieldValue($m['type'], $m['value']);
			}
		}
		$status = self::mapStatus($p['status']);
		return array('label' => $p['title'], 'description' => $p['description'], 'status' => $status, 'extrafields' => $extra);
	}

	/**
	 * Find the Dolibarr product of a variant: link, then SKU = ref, then barcode.
	 *
	 * @param  array<string,mixed> $v Variant
	 * @return int                    Product id or 0
	 */
	protected function matchVariant(array $v)
	{
		$link = $this->links->fetchByGid(ShopifyLink::TYPE_VARIANT, $v['gid']);
		if ($link) {
			if ($this->productExists((int) $link['fk_object'])) {
				return (int) $link['fk_object'];
			}
			$this->links->delete((int) $link['rowid']);
		}
		if ($v['sku'] !== '') {
			$id = $this->findProductByRef($v['sku']);
			if ($id > 0) {
				return $id;
			}
		}
		if ($v['barcode'] !== '') {
			$id = $this->findProductByBarcode($v['barcode']);
			if ($id > 0) {
				return $id;
			}
		}
		return 0;
	}

	/**
	 * Create or refresh the link row of an object.
	 *
	 * @param  string              $type Link type
	 * @param  int                 $id   Dolibarr id
	 * @param  string              $gid  Shopify gid
	 * @param  array<string,mixed> $more More columns
	 * @return string                    '' or an error message
	 */
	protected function saveLink($type, $id, $gid, array $more = array())
	{
		$more += array('last_pulled_at' => time(), 'last_error' => null);
		$byGid = $this->links->fetchByGid($type, $gid);
		$byObj = $this->links->fetchByObject($type, $id);
		if ($byObj && $byObj['shopify_gid'] !== $gid) {
			return 'Dolibarr product '.$id.' is already linked to '.$byObj['shopify_gid'];
		}
		if ($byGid) {
			$this->links->update((int) $byGid['rowid'], $more + array('fk_object' => $id));
			return '';
		}
		if ($this->links->create($more + array('object_type' => $type, 'fk_object' => $id, 'shopify_gid' => $gid)) <= 0) {
			return 'Cannot save link: '.$this->links->error;
		}
		return '';
	}

	/**
	 * Import the initial stock of a variant. Done once: when last_stock_qty is still empty.
	 *
	 * @param  int                 $productId Dolibarr product id
	 * @param  array<string,mixed> $v         Variant
	 * @return void
	 */
	protected function importInitialStock($productId, array $v)
	{
		$warehouseId = (int) $this->getSetting('DOLISHOPIFY_WAREHOUSE_ID');
		if ($warehouseId <= 0 || $v['qty'] === null) {
			return;
		}
		$link = $this->links->fetchByGid(ShopifyLink::TYPE_VARIANT, $v['gid']);
		if (!$link || ($link['last_stock_qty'] ?? null) !== null) {
			return;
		}
		$diff = $v['qty'] - $this->getWarehouseStock($productId, $warehouseId);
		if (abs($diff) > 0.0000001 && !$this->correctStock($productId, $warehouseId, $diff, 'Shopify initial stock')) {
			throw new RuntimeException('Stock import failed for product '.$productId.': '.$this->error);
		}
		$this->links->update((int) $link['rowid'], array('last_stock_qty' => $v['qty']));
	}

	/**
	 * Product without variants (one Shopify variant).
	 *
	 * @param  array<string,mixed>      $p    Product
	 * @param  array<string,mixed>|null $link Product link (not dirty)
	 * @return array{status:string,message:string}
	 */
	protected function applySimple(array $p, $link)
	{
		$v = $p['variants'][0];
		$fields = $this->productFields($p);
		$id = $link ? (int) $link['fk_object'] : $this->matchVariant($v);
		$vlink = $this->links->fetchByGid(ShopifyLink::TYPE_VARIANT, $v['gid']);
		if ($vlink && self::hasDataChange($vlink)) {
			return array('status' => 'dirty', 'message' => 'Changed in Dolibarr, Shopify update skipped');
		}

		if ($id > 0 && $this->getCombinationParentId($id) > 0) {
			return array('status' => 'error', 'message' => 'SKU/barcode matches product '.$id.' which is a variant of another product');
		}
		$created = false;
		if ($id > 0) {
			$fields['barcode'] = $v['barcode'];
			if (!$this->updateProductFields($id, $fields)) {
				return array('status' => 'error', 'message' => $this->error);
			}
		} else {
			$fields['ref'] = $v['sku'] !== '' ? $v['sku'] : $this->uniqueRef($p['handle'] !== '' ? $p['handle'] : $p['title']);
			$fields['barcode'] = $v['barcode'];
			$fields['price'] = $v['price'];
			$id = $this->createSimpleProduct($fields);
			if ($id <= 0) {
				return array('status' => 'error', 'message' => $this->error);
			}
			$created = true;
		}

		$err = $this->saveLink(ShopifyLink::TYPE_PRODUCT, $id, $p['gid'], array('shopify_updated_at' => $p['updatedAt']));
		if ($err === '') {
			$err = $this->saveLink(ShopifyLink::TYPE_VARIANT, $id, $v['gid'], array('shopify_inventory_item_gid' => $v['inventoryItemGid'], 'shopify_updated_at' => $p['updatedAt']));
		}
		if ($err !== '') {
			return array('status' => 'error', 'message' => $err);
		}
		$this->importInitialStock($id, $v);
		return array('status' => $created ? 'created' : 'updated', 'message' => '');
	}

	/**
	 * Product with variants: parent product plus one combination per Shopify variant.
	 *
	 * @param  array<string,mixed>      $p      Product
	 * @param  array<string,int>        $mapped Shopify option name => attribute id
	 * @param  array<string,mixed>|null $link   Product link (not dirty)
	 * @return array{status:string,message:string}
	 */
	protected function applyWithVariants(array $p, array $mapped, $link)
	{
		$fields = $this->productFields($p);

		// 1. Match every variant
		$matches = array();
		foreach ($p['variants'] as $i => $v) {
			$matches[$i] = $this->matchVariant($v);
		}

		// 2. Parent: link, else the parent of a matched variant, else a new product
		$parentId = $link ? (int) $link['fk_object'] : 0;
		if ($parentId <= 0) {
			foreach ($matches as $m) {
				if ($m > 0 && ($pid = $this->getCombinationParentId($m)) > 0) {
					$parentId = $pid;
					break;
				}
			}
		}
		$minPrice = null;
		foreach ($p['variants'] as $v) {
			$minPrice = $minPrice === null ? $v['price'] : min($minPrice, $v['price']);
		}
		$created = false;
		if ($parentId > 0) {
			if (!$this->updateProductFields($parentId, $fields)) {
				return array('status' => 'error', 'message' => $this->error);
			}
		} else {
			$fields['ref'] = $this->uniqueRef($p['handle'] !== '' ? $p['handle'] : $p['title']);
			$fields['price'] = (float) $minPrice;
			$parentId = $this->createParentProduct($fields);
			if ($parentId <= 0) {
				return array('status' => 'error', 'message' => $this->error);
			}
			$created = true;
		}
		$err = $this->saveLink(ShopifyLink::TYPE_PRODUCT, $parentId, $p['gid'], array('shopify_updated_at' => $p['updatedAt']));
		if ($err !== '') {
			return array('status' => 'error', 'message' => $err);
		}
		$parentPrice = $this->getProductPrice($parentId);

		// 3. Variants
		$errors = array();
		foreach ($p['variants'] as $i => $v) {
			$features = array();
			foreach ($mapped as $optionName => $attrId) {
				$features[$attrId] = $this->findOrCreateAttributeValue($attrId, $v['selected'][$optionName] ?? '');
			}
			$childId = $matches[$i];
			if ($childId <= 0 && !$created) {
				$childId = $this->findCombinationChild($parentId, $features);
			}

			if ($childId > 0) {
				if ($this->getCombinationParentId($childId) !== $parentId) {
					$errors[] = 'Variant '.$v['gid'].' matches product '.$childId.' which is not a variant of product '.$parentId;
					continue;
				}
				$vlink = $this->links->fetchByGid(ShopifyLink::TYPE_VARIANT, $v['gid']);
				if ($vlink && self::hasDataChange($vlink)) {
					continue;
				}
				// Price is never touched. Label is managed by Dolibarr for variants.
				if (!$this->updateProductFields($childId, array('status' => $fields['status'], 'barcode' => $v['barcode']), true)) {
					$errors[] = 'Variant '.$v['gid'].': '.$this->error;
					continue;
				}
			} else {
				$childId = $this->createCombination($parentId, $features, $v['sku'], $v['barcode'], $v['price'] - $parentPrice, $fields['status']);
				if ($childId <= 0) {
					$errors[] = 'Variant '.$v['gid'].': '.$this->error;
					continue;
				}
			}
			$err = $this->saveLink(ShopifyLink::TYPE_VARIANT, $childId, $v['gid'], array('shopify_inventory_item_gid' => $v['inventoryItemGid'], 'shopify_updated_at' => $p['updatedAt']));
			if ($err !== '') {
				$errors[] = $err;
				continue;
			}
			$this->importInitialStock($childId, $v);
		}
		if ($errors) {
			return array('status' => 'error', 'message' => implode('; ', $errors));
		}
		return array('status' => $created ? 'created' : 'updated', 'message' => '');
	}

	/**
	 * Id of the attribute value, created under the attribute when missing.
	 *
	 * @param  int    $attrId Attribute id
	 * @param  string $value  Value (S, Red, ...)
	 * @return int
	 */
	protected function findOrCreateAttributeValue($attrId, $value)
	{
		$key = strtolower(trim($value));
		if (!isset($this->valueCache[$attrId])) {
			$this->valueCache[$attrId] = array();
			foreach ($this->listAttributeValues($attrId) as $id => $row) {
				$this->valueCache[$attrId][strtolower(trim($row['value']))] = (int) $id;
				$this->valueCache[$attrId]['ref:'.strtolower(trim($row['ref']))] = (int) $id;
			}
		}
		if (isset($this->valueCache[$attrId][$key])) {
			return $this->valueCache[$attrId][$key];
		}
		$refBase = strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '', $value));
		if ($refBase === '') {
			$refBase = 'V';
		}
		$ref = $refBase;
		$n = 1;
		while (isset($this->valueCache[$attrId]['ref:'.strtolower($ref)])) {
			$ref = $refBase.(++$n);
		}
		$id = $this->createAttributeValue($attrId, $ref, trim($value));
		if ($id <= 0) {
			throw new RuntimeException('Cannot create attribute value "'.$value.'": '.$this->error);
		}
		$this->valueCache[$attrId][$key] = $id;
		$this->valueCache[$attrId]['ref:'.strtolower($ref)] = $id;
		return $id;
	}

	// ---- Push: Dolibarr -> Shopify -----------------------------------------------------------------

	/** @var array<string,array{type:string,extrafield:string}>|null "namespace.key" => Shopify type and extrafield, cached per run */
	protected $pushDefs = null;

	/**
	 * Format an extrafield value as a Shopify metafield value. Null when there is nothing to send.
	 *
	 * @param  string $type  Shopify metafield type
	 * @param  mixed  $value Extrafield value
	 * @return string|null
	 */
	public static function formatMetafieldValue($type, $value)
	{
		if ($value === null || $value === '') {
			return null;
		}
		switch ($type) {
			case 'boolean':
				return ((int) $value) ? 'true' : 'false';
			case 'date':
				return is_numeric($value) ? gmdate('Y-m-d', (int) $value) : (string) $value;
			case 'date_time':
				return is_numeric($value) ? gmdate('Y-m-d\TH:i:s\Z', (int) $value) : (string) $value;
			default:
				return (string) $value;
		}
	}

	/**
	 * Build the data of a product to push from raw Dolibarr data. Only Size and Color are pushed (decision 7).
	 *
	 * @param  array<string,mixed>            $base     ref, label, description, status, extra
	 * @param  array<int,array<string,mixed>> $children Variant children: id, ref, barcode, price, qty, attrs (attribute id => value)
	 * @param  array<string,mixed>            $single   Same keys, the product itself (used when it has no variant)
	 * @return array<string,mixed>                      Keys: error, base, options (names), variants (id, ref, barcode, price, qty, features)
	 */
	public function assemblePushData(array $base, array $children, array $single)
	{
		$out = array('error' => '', 'base' => $base, 'options' => array(), 'variants' => array());
		if (!$children) {
			$single['features'] = array('Title' => 'Default Title');
			$out['options'] = array('Title');
			$out['variants'][] = $single;
			return $out;
		}
		$sizeName = $this->optionName('DOLISHOPIFY_SIZE_OPTION_NAME', 'Size');
		$colorName = $this->optionName('DOLISHOPIFY_COLOR_OPTION_NAME', 'Color');
		$names = array((int) $this->getSetting('DOLISHOPIFY_SIZE_ATTRIBUTE_ID') => $sizeName, (int) $this->getSetting('DOLISHOPIFY_COLOR_ATTRIBUTE_ID') => $colorName);
		unset($names[0]);
		$used = array();
		foreach ($children as $c) {
			$features = array();
			foreach ($c['attrs'] as $attrId => $value) {
				if (!isset($names[(int) $attrId])) {
					$out['error'] = 'Variant '.$c['ref'].' has an attribute other than Size/Color (attribute id '.$attrId.'); product skipped';
					return $out;
				}
				$features[$names[(int) $attrId]] = trim((string) $value);
				$used[$names[(int) $attrId]] = true;
			}
			$c['features'] = $features;
			$out['variants'][] = $c;
		}
		foreach ($out['variants'] as $v) {
			if (count($v['features']) !== count($used) || in_array('', $v['features'], true)) {
				$out['error'] = 'Variants do not all have a Size/Color value; product skipped';
				return $out;
			}
		}
		foreach (array($sizeName, $colorName) as $n) {
			if (isset($used[$n])) {
				$out['options'][] = $n;
			}
		}
		if (!$out['options']) {
			$out['error'] = 'Variants have no Size/Color attribute; product skipped';
		}
		return $out;
	}

	/**
	 * Push the products flagged "data" (new ones are created in Shopify). Max $limit rows.
	 *
	 * @param  int $limit Max rows
	 * @return array{ok:bool,created:int,updated:int,skipped:int,errors:int,message:string}
	 */
	public function pushDirty($limit = DoliShopifySync::PUSH_LIMIT)
	{
		$stats = array('ok' => true, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'message' => '');
		$logId = $this->logStart('push');
		$messages = array();
		$this->pushDefs = null;

		foreach ($this->links->listDirty(ShopifyLink::TYPE_PRODUCT, ShopifyLink::DIRTY_DATA, $limit) as $row) {
			if ($this->stopCheck && ($this->stopCheck)()) {
				break; // the rest stays dirty for the next run
			}
			$r = $this->pushProduct($row);
			switch ($r['status']) {
				case 'created':
					$stats['created']++;
					break;
				case 'updated':
					$stats['updated']++;
					break;
				case 'dropped':
					$stats['skipped']++;
					break;
				default: // optionskip and error are both logged as errors
					$stats['errors']++;
					$messages[] = 'product '.$row['fk_object'].': '.$r['message'];
			}
			if ($r['status'] === 'created' && $r['message'] !== '') {
				$messages[] = 'product '.$row['fk_object'].': '.$r['message'];
				$stats['errors']++;
			}
		}
		$stats['ok'] = $stats['errors'] == 0;
		$stats['message'] = implode("\n", $messages);
		$this->logEnd($logId, $stats);
		return $stats;
	}

	/**
	 * Push one product link row.
	 *
	 * @param  array<string,mixed> $row Product link row
	 * @return array{status:string,message:string} status: created, updated, dropped, optionskip, error
	 */
	protected function pushProduct(array $row)
	{
		$id = (int) $row['fk_object'];
		$rowid = (int) $row['rowid'];
		$isNew = ShopifyLink::isNewGid($row['shopify_gid']);

		if ($isNew) {
			$parent = $this->getCombinationParentId($id);
			if ($parent > 0) {
				// A variant child got its own "new" row: the parent is pushed with all its variants.
				$this->links->delete($rowid);
				if (!$this->links->setDirty(ShopifyLink::TYPE_PRODUCT, $parent, ShopifyLink::DIRTY_DATA)) {
					$this->links->create(array('object_type' => ShopifyLink::TYPE_PRODUCT, 'fk_object' => $parent,
						'shopify_gid' => ShopifyLink::newGid(ShopifyLink::TYPE_PRODUCT, $parent), 'dirty' => 1, 'dirty_fields' => ShopifyLink::DIRTY_DATA));
				}
				return array('status' => 'dropped', 'message' => '');
			}
			if (!$this->categoryIdsOfCustomCollections($id)) {
				$this->links->delete($rowid); // no longer in a linked category: stays Dolibarr-only
				return array('status' => 'dropped', 'message' => '');
			}
		}

		$data = $this->loadPushData($id);
		if ($data === null) {
			return $this->pushFailed($row, 'Dolibarr product not found');
		}
		if ($data['error'] !== '') {
			// Not pushable: clear the flag so the row does not block the queue, keep the reason.
			$this->links->clearDirty($rowid, ShopifyLink::DIRTY_DATA);
			$this->links->update($rowid, array('last_error' => $data['error']));
			return array('status' => 'optionskip', 'message' => $data['error']);
		}
		$defs = $this->getPushMetafieldDefinitions();
		if ($defs === null) {
			return $this->pushFailed($row, $this->error);
		}

		$location = $this->getSetting('DOLISHOPIFY_LOCATION_ID');
		$input = $this->buildProductInput($data, $isNew ? null : $row['shopify_gid'], $location);
		if (!$isNew) {
			$lossy = $this->wouldRemoveShopifyData($row['shopify_gid'], $input);
			if ($lossy === null) {
				return $this->pushFailed($row, $this->error);
			}
			if ($lossy) {
				return $this->pushWithoutReplacing($row, $data, $input, $defs);
			}
		}
		$res = $this->client->graphql('mutation($input:ProductSetInput!){ productSet(input:$input, synchronous:true){ product{ id variants(first:250){ nodes{ id sku barcode inventoryItem{ id } } } } userErrors{ field message code } } }',
			array('input' => $input));
		$product = $res['data']['productSet']['product'] ?? null;
		if (!$res['ok'] || !$product) {
			return $this->pushFailed($row, $res['error'] !== '' ? $res['error'] : 'productSet returned no product');
		}
		$gid = (string) $product['id'];

		// Store the GIDs at once: a later failure must not create the product twice.
		$now = time();
		$this->links->update($rowid, array('shopify_gid' => $gid, 'last_pushed_at' => $now));
		$bySku = array();
		foreach ((array) ($product['variants']['nodes'] ?? array()) as $n) {
			$bySku[strtolower((string) $n['sku'])] = $n;
		}
		$errors = array();
		foreach ($data['variants'] as $v) {
			$n = $bySku[strtolower($v['ref'])] ?? null;
			if ($n === null) {
				$errors[] = 'Shopify returned no variant for SKU '.$v['ref'];
				continue;
			}
			$fields = array('shopify_gid' => $n['id'], 'shopify_inventory_item_gid' => $n['inventoryItem']['id'] ?? null, 'last_pushed_at' => $now, 'last_error' => null);
			$vl = $this->links->fetchByObject(ShopifyLink::TYPE_VARIANT, (int) $v['id']);
			if ($vl) {
				$this->links->update((int) $vl['rowid'], $fields);
				$this->links->clearDirty((int) $vl['rowid'], ShopifyLink::DIRTY_DATA | ShopifyLink::DIRTY_CATEGORY);
			} else {
				// Variant new to Shopify: the initial inventory was sent with it
				$this->links->create($fields + array('object_type' => ShopifyLink::TYPE_VARIANT, 'fk_object' => (int) $v['id'],
					'last_stock_qty' => $v['qty'] !== null && $location !== '' ? (float) $v['qty'] : null));
			}
		}

		$mf = $this->pushMetafields($gid, $data, $defs);
		if ($mf !== '') {
			$errors[] = $mf;
		}

		$mask = ShopifyLink::DIRTY_DATA;
		if ($isNew) {
			$coll = $this->addNewProductToCollections($id, $gid);
			if ($coll !== '') {
				$errors[] = $coll;
				$this->links->setDirty(ShopifyLink::TYPE_PRODUCT, $id, ShopifyLink::DIRTY_CATEGORY); // the membership push finishes it
			} else {
				$mask |= ShopifyLink::DIRTY_CATEGORY;
			}
		}

		if ($errors && !$isNew) {
			return $this->pushFailed($row, implode('; ', $errors), $gid);
		}
		// A new product exists in Shopify now: retrying would only repeat the failed side steps
		$this->links->clearDirty($rowid, $mask);
		$this->links->update($rowid, array('last_error' => $errors ? implode('; ', $errors) : null));
		return array('status' => $isNew ? 'created' : 'updated', 'message' => implode('; ', $errors));
	}

	/**
	 * productSet replaces the options and variants of a product. Check whether the input misses any that
	 * Shopify has (an option that is not synced, a variant that Dolibarr does not know).
	 * The options of the input are put in the order Shopify has them, so a push does not reorder them.
	 *
	 * @param  string              $gid   Product gid
	 * @param  array<string,mixed> $input ProductSetInput
	 * @return bool|null                  Null on error ($this->error set)
	 */
	protected function wouldRemoveShopifyData($gid, array &$input)
	{
		$res = $this->client->graphql('query($id:ID!){ product(id:$id){ options{ name optionValues{ name } } variants(first:250){ nodes{ id } pageInfo{ hasNextPage } } } }', array('id' => $gid));
		$product = $res['data']['product'] ?? null;
		if (!$res['ok'] || !$product) {
			$this->error = $res['error'] !== '' ? $res['error'] : 'Product not found in Shopify';
			return null;
		}
		$options = (array) $product['options'];
		// The placeholder option of a product without variants holds no data
		if (count($options) == 1 && $options[0]['name'] === 'Title' && array_column($options[0]['optionValues'], 'name') === array('Default Title')) {
			return false;
		}
		$names = array_map('mb_strtolower', array_column($input['productOptions'], 'name'));
		$position = array();
		foreach ($options as $i => $o) {
			$position[mb_strtolower($o['name'])] = $i;
			if (!in_array(mb_strtolower($o['name']), $names, true)) {
				return true;
			}
		}
		usort($input['productOptions'], function ($a, $b) use ($position) {
			return ($position[mb_strtolower($a['name'])] ?? 99) <=> ($position[mb_strtolower($b['name'])] ?? 99);
		});
		$ids = array_column($input['variants'], 'id');
		foreach ((array) $product['variants']['nodes'] as $n) {
			if (!in_array($n['id'], $ids, true)) {
				return true;
			}
		}
		return !empty($product['variants']['pageInfo']['hasNextPage']);
	}

	/**
	 * Update an existing product without touching its options or its list of variants.
	 *
	 * @param  array<string,mixed>                                 $row   Product link row
	 * @param  array<string,mixed>                                 $data  Push data
	 * @param  array<string,mixed>                                 $input ProductSetInput
	 * @param  array<string,array{type:string,extrafield:string}>  $defs  Metafield definitions
	 * @return array{status:string,message:string}
	 */
	protected function pushWithoutReplacing(array $row, array $data, array $input, array $defs)
	{
		$gid = $row['shopify_gid'];
		$fields = $input;
		unset($fields['productOptions'], $fields['variants']);
		$res = $this->client->graphql('mutation($product:ProductUpdateInput!){ productUpdate(product:$product){ product{ id } userErrors{ field message } } }', array('product' => $fields));
		if (!$res['ok']) {
			return $this->pushFailed($row, 'productUpdate: '.$res['error']);
		}
		$variants = array();
		$new = 0;
		foreach ($input['variants'] as $v) {
			if (empty($v['id'])) {
				$new++;
				continue;
			}
			$variants[] = array('id' => $v['id'], 'price' => $v['price'], 'barcode' => $v['barcode'], 'inventoryItem' => array('sku' => $v['sku']));
		}
		if ($variants) {
			$res = $this->client->graphql('mutation($productId:ID!,$variants:[ProductVariantsBulkInput!]!){ productVariantsBulkUpdate(productId:$productId, variants:$variants){ product{ id } userErrors{ field message } } }',
				array('productId' => $gid, 'variants' => $variants));
			if (!$res['ok']) {
				return $this->pushFailed($row, 'productVariantsBulkUpdate: '.$res['error']);
			}
		}
		$mf = $this->pushMetafields($gid, $data, $defs);
		if ($mf !== '') {
			return $this->pushFailed($row, $mf);
		}
		$now = time();
		foreach ($data['variants'] as $v) {
			$vl = $this->links->fetchByObject(ShopifyLink::TYPE_VARIANT, (int) $v['id']);
			if ($vl) {
				$this->links->clearDirty((int) $vl['rowid'], ShopifyLink::DIRTY_DATA | ShopifyLink::DIRTY_CATEGORY);
				$this->links->update((int) $vl['rowid'], array('last_pushed_at' => $now, 'last_error' => null));
			}
		}
		$error = $new ? $new.' new variant(s) not added: Shopify has options or variants that Dolibarr does not sync. Add them in Shopify.' : '';
		$this->links->clearDirty((int) $row['rowid'], ShopifyLink::DIRTY_DATA);
		$this->links->update((int) $row['rowid'], array('last_pushed_at' => $now, 'last_error' => $error !== '' ? $error : null));
		return array('status' => $error !== '' ? 'optionskip' : 'updated', 'message' => $error);
	}

	/**
	 * Keep the row dirty and store the error.
	 *
	 * @param  array<string,mixed> $row   Link row
	 * @param  string              $error Error
	 * @param  string|null         $gid   New gid to store, if any
	 * @return array{status:string,message:string}
	 */
	protected function pushFailed(array $row, $error, $gid = null)
	{
		$fields = array('last_error' => $error);
		if ($gid !== null) {
			$fields['shopify_gid'] = $gid;
		}
		$this->links->update((int) $row['rowid'], $fields);
		return array('status' => 'error', 'message' => $error);
	}

	/**
	 * ProductSetInput of a product. Price is the Dolibarr price excluding tax.
	 *
	 * @param  array<string,mixed> $data     Push data
	 * @param  string|null         $gid      Product gid, null to create
	 * @param  string              $location Shopify location gid, '' when none
	 * @return array<string,mixed>
	 */
	protected function buildProductInput(array $data, $gid, $location)
	{
		$b = $data['base'];
		$tags = array_values(array_filter(array_map('trim', explode(',', (string) $b['extra']['shopify_tags'])), function ($tag) {
			return $tag !== '';
		}));
		$input = array(
			'title' => (string) $b['label'],
			'descriptionHtml' => (string) $b['description'],
			'status' => !empty($b['status']) ? 'ACTIVE' : 'DRAFT',
			'vendor' => (string) $b['extra']['shopify_vendor'],
			'productType' => (string) $b['extra']['shopify_type'],
			'tags' => $tags,
			'seo' => array('title' => (string) $b['extra']['shopify_seo_title'], 'description' => (string) $b['extra']['shopify_seo_desc']),
		);
		if ((string) $b['extra']['shopify_handle'] !== '') {
			$input['handle'] = (string) $b['extra']['shopify_handle'];
		}
		if ($gid !== null) {
			$input['id'] = $gid;
		}
		$options = array();
		foreach ($data['options'] as $name) {
			$values = array();
			foreach ($data['variants'] as $v) {
				$values[$v['features'][$name]] = array('name' => $v['features'][$name]);
			}
			$options[] = array('name' => $name, 'values' => array_values($values));
		}
		$input['productOptions'] = $options;

		$variants = array();
		foreach ($data['variants'] as $v) {
			$optionValues = array();
			foreach ($data['options'] as $name) {
				$optionValues[] = array('optionName' => $name, 'name' => $v['features'][$name]);
			}
			$vi = array(
				'optionValues' => $optionValues,
				'price' => number_format((float) $v['price'], 2, '.', ''), // excluding tax, never price_ttc (decision 6)
				'sku' => (string) $v['ref'],
				'barcode' => (string) $v['barcode'],
			);
			$vl = $this->links->fetchByObject(ShopifyLink::TYPE_VARIANT, (int) $v['id']);
			if ($vl && !ShopifyLink::isNewGid($vl['shopify_gid'])) {
				$vi['id'] = $vl['shopify_gid'];
			} else {
				// Only a new variant: an existing one keeps its tracking setting
				$vi['inventoryItem'] = array('tracked' => true);
				if ($location !== '' && $v['qty'] !== null) {
					$vi['inventoryQuantities'] = array(array('locationId' => $location, 'name' => 'available', 'quantity' => (int) round($v['qty'])));
				}
			}
			$variants[] = $vi;
		}
		$input['variants'] = $variants;
		return $input;
	}

	/**
	 * Send the product metafields.
	 *
	 * @param  string                                              $gid  Product gid
	 * @param  array<string,mixed>                                 $data Push data
	 * @param  array<string,array{type:string,extrafield:string}>  $defs Definitions
	 * @return string                                                    '' or an error
	 */
	protected function pushMetafields($gid, array $data, array $defs)
	{
		$list = array();
		foreach ($defs as $nsKey => $def) {
			$value = self::formatMetafieldValue($def['type'], $data['base']['extra'][$def['extrafield']] ?? null);
			if ($value === null) {
				continue;
			}
			list($ns, $key) = explode('.', $nsKey, 2);
			$list[] = array('ownerId' => $gid, 'namespace' => $ns, 'key' => $key, 'type' => $def['type'], 'value' => $value);
		}
		foreach (array_chunk($list, 25) as $chunk) {
			$res = $this->client->graphql('mutation($m:[MetafieldsSetInput!]!){ metafieldsSet(metafields:$m){ metafields{ id } userErrors{ field message } } }', array('m' => $chunk));
			if (!$res['ok']) {
				return 'metafieldsSet: '.$res['error'];
			}
		}
		return '';
	}

	/**
	 * Add a product just created in Shopify to the collections of its linked custom categories.
	 *
	 * @param  int    $productId Dolibarr product
	 * @param  string $gid       Shopify product gid
	 * @return string            '' or an error
	 */
	protected function addNewProductToCollections($productId, $gid)
	{
		$errors = array();
		foreach ($this->categoryIdsOfCustomCollections($productId) as $collectionGid) {
			$res = $this->client->graphql('mutation($id:ID!,$productIds:[ID!]!){ collectionAddProducts(id:$id, productIds:$productIds){ collection{ id } userErrors{ field message } } }',
				array('id' => $collectionGid, 'productIds' => array($gid)));
			if (!$res['ok']) {
				$errors[] = 'collectionAddProducts '.$collectionGid.': '.$res['error'];
			}
		}
		return implode('; ', $errors);
	}

	/**
	 * Collection gids of the custom (non smart) collections the product is in.
	 *
	 * @param  int $productId Dolibarr product
	 * @return string[]
	 */
	protected function categoryIdsOfCustomCollections($productId)
	{
		$byCat = array();
		foreach ($this->links->listByType(ShopifyLink::TYPE_CATEGORY) as $l) {
			if (empty($l['is_smart']) && !ShopifyLink::isNewGid($l['shopify_gid'])) {
				$byCat[(int) $l['fk_object']] = $l['shopify_gid'];
			}
		}
		$out = array();
		foreach ($this->getProductCategoryIds($productId) as $catId) {
			if (isset($byCat[(int) $catId])) {
				$out[] = $byCat[(int) $catId];
			}
		}
		return $out;
	}

	/**
	 * Product metafield definitions: "namespace.key" => type and extrafield name. Null on error.
	 *
	 * @return array<string,array{type:string,extrafield:string}>|null
	 */
	protected function getPushMetafieldDefinitions()
	{
		if ($this->pushDefs !== null) {
			return $this->pushDefs;
		}
		$res = $this->client->graphql('query { metafieldDefinitions(ownerType: PRODUCT, first: 250){ nodes{ namespace key type{ name } } } }');
		if (!$res['ok'] || !isset($res['data']['metafieldDefinitions']['nodes'])) {
			$this->error = $res['error'] !== '' ? $res['error'] : 'Unexpected metafield definitions response';
			return null;
		}
		$defs = array();
		foreach ($res['data']['metafieldDefinitions']['nodes'] as $d) {
			$defs[$d['namespace'].'.'.$d['key']] = array('type' => (string) ($d['type']['name'] ?? ''), 'extrafield' => self::metafieldExtrafieldName($d['namespace'], $d['key']));
		}
		return $this->pushDefs = $defs;
	}

	/**
	 * Read a Dolibarr product with its variants, ready to push.
	 *
	 * @param  int $id Product id (parent or simple product)
	 * @return array<string,mixed>|null Null if the product does not exist
	 */
	protected function loadPushData($id)
	{
		$base = $this->fetchPushBase($id);
		if ($base === null) {
			return null;
		}
		$warehouseId = (int) $this->getSetting('DOLISHOPIFY_WAREHOUSE_ID');
		$children = $this->fetchPushChildren($id);
		foreach ($children as &$c) {
			$c['qty'] = $warehouseId > 0 ? $this->getWarehouseStock((int) $c['id'], $warehouseId) : null;
		}
		unset($c);
		$single = array('id' => $id, 'ref' => $base['ref'], 'barcode' => $base['barcode'], 'price' => $this->getPushPrice($id),
			'qty' => $warehouseId > 0 ? $this->getWarehouseStock($id, $warehouseId) : null, 'attrs' => array());
		return $this->assemblePushData($base, $children, $single);
	}

	// ---- Push adapters (overridden in tests) -----------------------------------------------------

	/**
	 * @param  int $id Product id
	 * @return array{ref:string,barcode:string,label:string,description:string,status:int,extra:array<string,mixed>}|null
	 */
	protected function fetchPushBase($id)
	{
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
		$p = new Product($this->db);
		if ($p->fetch($id) <= 0) {
			return null;
		}
		$p->fetch_optionals();
		$extra = array('shopify_vendor' => '', 'shopify_type' => '', 'shopify_tags' => '', 'shopify_handle' => '', 'shopify_seo_title' => '', 'shopify_seo_desc' => '');
		foreach ((array) $p->array_options as $k => $v) {
			if (strpos($k, 'options_shopify_') === 0) {
				$extra[substr($k, 8)] = $v;
			}
		}
		return array('ref' => (string) $p->ref, 'barcode' => (string) $p->barcode, 'label' => (string) $p->label, 'description' => (string) $p->description,
			'status' => (int) $p->status, 'extra' => $extra);
	}

	/**
	 * Variant children of a parent product.
	 *
	 * @param  int $parentId Parent product id
	 * @return array<int,array{id:int,ref:string,barcode:string,price:float,attrs:array<int,string>}>
	 */
	protected function fetchPushChildren($parentId)
	{
		$sql = "SELECT c.fk_product_child, p.ref, p.barcode, vp.fk_prod_attr, v.value";
		$sql .= " FROM ".MAIN_DB_PREFIX."product_attribute_combination c";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."product p ON p.rowid = c.fk_product_child";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."product_attribute_combination2val vp ON vp.fk_prod_combination = c.rowid";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."product_attribute_value v ON v.rowid = vp.fk_prod_attr_val";
		$sql .= " WHERE c.fk_product_parent = ".((int) $parentId)." ORDER BY c.rowid, vp.rowid";
		$resql = $this->db->query($sql);
		$out = array();
		if ($resql) {
			while ($o = $this->db->fetch_object($resql)) {
				$cid = (int) $o->fk_product_child;
				if (!isset($out[$cid])) {
					$out[$cid] = array('id' => $cid, 'ref' => (string) $o->ref, 'barcode' => (string) $o->barcode, 'price' => $this->getPushPrice($cid), 'attrs' => array());
				}
				if ($o->fk_prod_attr) {
					$out[$cid]['attrs'][(int) $o->fk_prod_attr] = (string) $o->value;
				}
			}
			$this->db->free($resql);
		}
		return array_values($out);
	}

	/**
	 * Price excluding tax at the configured price level. Never price_ttc.
	 *
	 * @param  int $id Product id
	 * @return float
	 */
	protected function getPushPrice($id)
	{
		if ($this->useMultiprices()) {
			$level = max(1, (int) $this->getSetting('DOLISHOPIFY_PRICE_LEVEL'));
			$v = $this->fetchScalar("SELECT price FROM ".MAIN_DB_PREFIX."product_price WHERE fk_product = ".((int) $id)." AND price_level = ".$level." ORDER BY date_price DESC, rowid DESC");
			if ($v !== '' && $v !== null) {
				return (float) $v;
			}
		}
		return (float) $this->fetchScalar("SELECT price FROM ".MAIN_DB_PREFIX."product WHERE rowid = ".((int) $id));
	}

	/**
	 * @return bool True when the "multiple price levels" option is on
	 */
	protected function useMultiprices()
	{
		return (bool) getDolGlobalString('PRODUIT_MULTIPRICES');
	}

	/**
	 * @param  int $productId Product
	 * @return int[]
	 */
	protected function getProductCategoryIds($productId)
	{
		$out = array();
		$resql = $this->db->query("SELECT fk_categorie FROM ".MAIN_DB_PREFIX."categorie_product WHERE fk_product = ".((int) $productId));
		if ($resql) {
			while ($row = $this->db->fetch_row($resql)) {
				$out[] = (int) $row[0];
			}
			$this->db->free($resql);
		}
		return $out;
	}

	// ---- Dolibarr adapters (overridden in tests) ----------------------------------------------------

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
		require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
		return dolibarr_set_const($this->db, $name, $value, 'chaine', 0, '', $conf->entity) > 0;
	}

	/**
	 * @return void
	 */
	protected function begin()
	{
		$this->db->begin();
	}

	/**
	 * @return void
	 */
	protected function commit()
	{
		$this->db->commit();
	}

	/**
	 * @return void
	 */
	protected function rollback()
	{
		$this->db->rollback();
	}

	/**
	 * @param  string $sql SELECT returning one value in the first column
	 * @return string|null
	 */
	protected function fetchScalar($sql)
	{
		$resql = $this->db->query($sql);
		$value = null;
		if ($resql) {
			$row = $this->db->fetch_row($resql);
			$value = $row ? $row[0] : null;
			$this->db->free($resql);
		}
		return $value;
	}

	/**
	 * @param  int $id Product id
	 * @return bool
	 */
	protected function productExists($id)
	{
		return $id > 0 && $this->fetchScalar("SELECT rowid FROM ".MAIN_DB_PREFIX."product WHERE rowid = ".((int) $id)." AND entity IN (".getEntity('product').")") !== null;
	}

	/**
	 * @param  string $ref Ref
	 * @return int         Product id or 0
	 */
	protected function findProductByRef($ref)
	{
		return (int) $this->fetchScalar("SELECT rowid FROM ".MAIN_DB_PREFIX."product WHERE ref = '".$this->db->escape($ref)."' AND entity IN (".getEntity('product').")");
	}

	/**
	 * @param  string $barcode Barcode
	 * @return int             Product id or 0
	 */
	protected function findProductByBarcode($barcode)
	{
		return (int) $this->fetchScalar("SELECT rowid FROM ".MAIN_DB_PREFIX."product WHERE barcode = '".$this->db->escape($barcode)."' AND entity IN (".getEntity('product').")");
	}

	/**
	 * @param  string $base Wanted ref
	 * @return string       Ref that no product uses
	 */
	protected function uniqueRef($base)
	{
		$base = trim((string) preg_replace('/[^\p{L}\p{N}_-]+/u', '-', $base), '-');
		if ($base === '') {
			$base = 'SHOPIFY';
		}
		$ref = $base;
		$i = 1;
		while ($this->findProductByRef($ref) > 0) {
			$ref = $base.'-'.(++$i);
		}
		return $ref;
	}

	/**
	 * @param  int $childId Product id
	 * @return int          Parent product id when the product is a variant, else 0
	 */
	protected function getCombinationParentId($childId)
	{
		return (int) $this->fetchScalar("SELECT fk_product_parent FROM ".MAIN_DB_PREFIX."product_attribute_combination WHERE fk_product_child = ".((int) $childId));
	}

	/**
	 * @param  int               $parentId Parent id
	 * @param  array<int,int>    $features attribute id => value id
	 * @return int                         Child product id or 0
	 */
	protected function findCombinationChild($parentId, array $features)
	{
		require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductCombination.class.php';
		require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductCombination2ValuePair.class.php';
		if (!$features) {
			return 0;
		}
		$comb = new ProductCombination($this->db);
		$found = $comb->fetchByProductCombination2ValuePairs($parentId, $features);
		return $found ? (int) $found->fk_product_child : 0;
	}

	/**
	 * @param  int $id Product id
	 * @return float   Price excluding tax
	 */
	protected function getProductPrice($id)
	{
		return (float) $this->fetchScalar("SELECT price FROM ".MAIN_DB_PREFIX."product WHERE rowid = ".((int) $id));
	}

	/**
	 * @param  int $attrId Attribute id
	 * @return array<int,array{value:string,ref:string}> value id => row
	 */
	protected function listAttributeValues($attrId)
	{
		require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductAttributeValue.class.php';
		$out = array();
		$v = new ProductAttributeValue($this->db);
		foreach ($v->fetchAllByProductAttribute($attrId) as $row) {
			$out[(int) $row->id] = array('value' => (string) $row->value, 'ref' => (string) $row->ref);
		}
		return $out;
	}

	/**
	 * @param  int    $attrId Attribute id
	 * @param  string $ref    Ref
	 * @param  string $value  Value
	 * @return int            New id, <= 0 on error
	 */
	protected function createAttributeValue($attrId, $ref, $value)
	{
		require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductAttributeValue.class.php';
		$v = new ProductAttributeValue($this->db);
		$v->fk_product_attribute = $attrId;
		$v->ref = $ref;
		$v->value = $value;
		$id = $v->create($this->user);
		if ($id <= 0) {
			$this->error = $v->error ?: implode(', ', $v->errors);
		}
		return (int) $id;
	}

	/**
	 * @param  string $name Extrafield name
	 * @return bool
	 */
	protected function extrafieldExists($name)
	{
		return $this->fetchScalar("SELECT rowid FROM ".MAIN_DB_PREFIX."extrafields WHERE elementtype = 'product' AND name = '".$this->db->escape($name)."'") !== null;
	}

	/**
	 * @param  string $name  Extrafield name
	 * @param  string $label Label
	 * @param  string $type  Extrafield type
	 * @param  string $size  Size
	 * @return bool
	 */
	protected function createExtrafield($name, $label, $type, $size)
	{
		include_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$ef = new ExtraFields($this->db);
		$res = $ef->addExtraField($name, $label, $type, 200, $size, 'product', 0, 0, '', '', 1, '', '1', '', '', '', 'dolishopify@dolishopify', 'isModEnabled("dolishopify")');
		if ($res < 0) {
			$this->error = $ef->error;
			return false;
		}
		return true;
	}

	/**
	 * Default VAT rate for a new product.
	 *
	 * @return float
	 */
	protected function defaultVat()
	{
		global $mysoc;
		return function_exists('get_default_tva') ? (float) get_default_tva($mysoc, $mysoc, 0) : 0.0;
	}

	/**
	 * Create a Product from the fields. Price is set once, excluding tax.
	 *
	 * @param  array<string,mixed> $f Fields: ref, label, description, status, barcode, price, extrafields
	 * @return int                    Id, <= 0 on error
	 */
	protected function createDolibarrProduct(array $f)
	{
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
		$p = new Product($this->db);
		$p->ref = $f['ref'];
		$p->label = $f['label'] !== '' ? $f['label'] : $f['ref'];
		$p->description = $f['description'];
		$p->type = Product::TYPE_PRODUCT;
		$p->status = (int) $f['status'];
		$p->status_buy = (int) $f['status'];
		if (!empty($f['barcode'])) {
			$p->barcode = $f['barcode'];
		}
		$p->price_base_type = 'HT';
		$p->tva_tx = $this->defaultVat();
		$id = $p->create($this->user);
		if ($id <= 0) {
			$this->error = $p->error ?: implode(', ', $p->errors);
			return (int) $id;
		}
		$level = getDolGlobalString('PRODUIT_MULTIPRICES') ? max(1, (int) $this->getSetting('DOLISHOPIFY_PRICE_LEVEL')) : 1;
		if ($p->updatePrice((float) $f['price'], 'HT', $this->user, $p->tva_tx, 0, $level) < 0) {
			$this->error = $p->error ?: implode(', ', $p->errors);
			return -1;
		}
		if (!empty($f['extrafields']) && !$this->writeExtrafields($id, $f['extrafields'])) {
			return -1;
		}
		return (int) $id;
	}

	/**
	 * @param  array<string,mixed> $f Fields
	 * @return int
	 */
	protected function createSimpleProduct(array $f)
	{
		return $this->createDolibarrProduct($f);
	}

	/**
	 * @param  array<string,mixed> $f Fields
	 * @return int
	 */
	protected function createParentProduct(array $f)
	{
		return $this->createDolibarrProduct($f);
	}

	/**
	 * Create a variant. The price of the variant is the parent price plus $priceDelta (variation_price).
	 * This is the only place a variant price is written.
	 *
	 * @param  int                $parentId   Parent id
	 * @param  array<int,int>     $features   attribute id => value id
	 * @param  string             $ref        Child ref (SKU), '' for the automatic ref
	 * @param  string             $barcode    Barcode
	 * @param  float              $priceDelta Variant price minus parent price
	 * @param  int                $status     Status
	 * @return int                            Child id, <= 0 on error
	 */
	protected function createCombination($parentId, array $features, $ref, $barcode, $priceDelta, $status)
	{
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
		require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductCombination.class.php';
		require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductCombination2ValuePair.class.php';
		$parent = new Product($this->db);
		if ($parent->fetch($parentId) <= 0 || $parent->fetchBarCode() < 0) {
			$this->error = $parent->error;
			return -1;
		}
		$pricevar = (float) $priceDelta;
		$percent = false;
		if (getDolGlobalString('PRODUIT_MULTIPRICES')) {
			$limit = getDolGlobalInt('PRODUIT_MULTIPRICES_LIMIT');
			$pricevar = array_fill(1, $limit, (float) $priceDelta);
			$percent = array_fill(1, $limit, false);
		}
		$comb = new ProductCombination($this->db);
		$childId = $comb->createProductCombination($this->user, $parent, $features, array(), $percent, $pricevar, 0.0, $ref !== '' ? $ref : false, '', true);
		if ($childId <= 0) {
			$this->error = $comb->error ?: implode(', ', $comb->errors);
			return -1;
		}
		if (!$this->updateProductFields($childId, array('status' => $status, 'barcode' => $barcode), true)) {
			return -1;
		}
		return (int) $childId;
	}

	/**
	 * Update an existing product with plain SQL. Product::update() is avoided on purpose: on a parent it
	 * recomputes the price of all variants. Barcode is filled only when empty. Price is never written.
	 *
	 * @param  int                 $id      Product id
	 * @param  array<string,mixed> $f       label, description, status, barcode, extrafields
	 * @param  bool                $isChild Variant: the label is kept
	 * @return bool
	 */
	protected function updateProductFields($id, array $f, $isChild = false)
	{
		$sets = array();
		if (!$isChild && isset($f['label']) && $f['label'] !== '') {
			$sets[] = "label = '".$this->db->escape($f['label'])."'";
		}
		if (!$isChild && isset($f['description'])) {
			$sets[] = "description = '".$this->db->escape($f['description'])."'";
		}
		if (isset($f['status'])) {
			$sets[] = "tosell = ".((int) $f['status']);
			$sets[] = "tobuy = ".((int) $f['status']);
		}
		if (!empty($f['barcode'])) {
			$sets[] = "barcode = IF(barcode IS NULL OR barcode = '', '".$this->db->escape($f['barcode'])."', barcode)";
		}
		if ($sets) {
			$sets[] = "tms = '".$this->db->idate(dol_now())."'";
			if (!$this->db->query("UPDATE ".MAIN_DB_PREFIX."product SET ".implode(', ', $sets)." WHERE rowid = ".((int) $id))) {
				$this->error = $this->db->lasterror();
				return false;
			}
		}
		return empty($f['extrafields']) || $this->writeExtrafields($id, $f['extrafields']);
	}

	/**
	 * @param  int                 $id     Product id
	 * @param  array<string,mixed> $values Extrafield name => value
	 * @return bool
	 */
	protected function writeExtrafields($id, array $values)
	{
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
		$p = new Product($this->db);
		if ($p->fetch($id) <= 0) {
			$this->error = 'Product '.$id.' not found';
			return false;
		}
		$p->fetch_optionals();
		foreach ($values as $name => $value) {
			$p->array_options['options_'.$name] = $value;
		}
		if ($p->insertExtraFields() < 0) {
			$this->error = $p->error ?: implode(', ', $p->errors);
			return false;
		}
		return true;
	}

	/**
	 * @param  int $productId   Product id
	 * @param  int $warehouseId Warehouse id
	 * @return float
	 */
	protected function getWarehouseStock($productId, $warehouseId)
	{
		return (float) $this->fetchScalar("SELECT reel FROM ".MAIN_DB_PREFIX."product_stock WHERE fk_product = ".((int) $productId)." AND fk_entrepot = ".((int) $warehouseId));
	}

	/**
	 * @param  int    $productId   Product id
	 * @param  int    $warehouseId Warehouse id
	 * @param  float  $diff        Quantity to add (negative to remove)
	 * @param  string $label       Movement label
	 * @return bool
	 */
	protected function correctStock($productId, $warehouseId, $diff, $label)
	{
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
		$p = new Product($this->db);
		if ($p->fetch($productId) <= 0) {
			$this->error = 'Product '.$productId.' not found';
			return false;
		}
		if ($p->correct_stock($this->user, $warehouseId, abs($diff), $diff > 0 ? 0 : 1, $label, 0, 'DOLISHOPIFY') <= 0) {
			$this->error = $p->error ?: implode(', ', $p->errors);
			return false;
		}
		return true;
	}

	/**
	 * @param  string $direction pull or full
	 * @return int               Log row id (0 if none)
	 */
	protected function logStart($direction)
	{
		global $conf;
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."dolishopify_log (entity, date_start, direction, status, message)"
			." VALUES (".((int) $conf->entity).", '".$this->db->idate(dol_now())."', '".$this->db->escape($direction)."', 'running', 'products')";
		return $this->db->query($sql) ? (int) $this->db->last_insert_id(MAIN_DB_PREFIX.'dolishopify_log') : 0;
	}

	/**
	 * @param  int    $logId   Log row id
	 * @param  string $message Progress text
	 * @return void
	 */
	protected function logProgress($logId, $message)
	{
		if ($logId > 0) {
			$this->db->query("UPDATE ".MAIN_DB_PREFIX."dolishopify_log SET message = '".$this->db->escape('products: '.$message)."' WHERE rowid = ".((int) $logId));
		}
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
		$msg = 'products'.(!empty($stats['message']) ? ': '.$stats['message'] : '');
		$sql = "UPDATE ".MAIN_DB_PREFIX."dolishopify_log SET date_end = '".$this->db->idate(dol_now())."',"
			." nb_created = ".((int) ($stats['created'] ?? 0)).", nb_updated = ".((int) ($stats['updated'] ?? 0)).", nb_errors = ".((int) ($stats['errors'] ?? 0)).","
			." status = '".(!empty($stats['ok']) ? 'ok' : 'error')."', message = '".$this->db->escape($msg)."' WHERE rowid = ".((int) $logId);
		$this->db->query($sql);
	}
}
