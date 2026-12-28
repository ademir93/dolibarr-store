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
 * \file    htdocs/custom/nopcommerce/class/nopcommerceshop.class.php
 * \ingroup nopcommerce
 * \brief   Reads the reports of the webshop
 */

require_once __DIR__.'/nopcommercesync.class.php';

/**
 * Asks the nopCommerce plugin for orders, sales and stock. It only reads: the webshop offers nothing
 * else under these addresses, and it sends no customer data.
 */
class NopCommerceShop
{
	/** Products asked for in one call, the most the webshop gives. */
	const PAGE_SIZE = 200;

	/** Most pages read for one stock report. */
	const MAX_PAGES = 50;

	/** Shortest accepted key, the same as in the webshop. */
	const KEY_MIN_LENGTH = 32;

	/** @var DoliDB Database handler */
	private $db;

	/** @var string Error of the last failed call */
	public $error = '';

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Is the address safe to send the key to: https, or a server on the same machine or network?
	 *
	 * @param	string	$url	Address of the webshop
	 * @return	bool
	 */
	public static function isUrlAccepted($url)
	{
		$parts = parse_url($url);
		if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
			return false;
		}
		$scheme = strtolower($parts['scheme']);
		if ($scheme !== 'http') {
			return $scheme === 'https';
		}

		$host = strtolower(trim($parts['host'], '[]'));
		if (filter_var($host, FILTER_VALIDATE_IP)) {
			return !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
		}

		return strpos($host, '.') === false || preg_match('/\.localhost$/', $host);
	}

	/**
	 * Are the address and the key of the webshop saved?
	 *
	 * @return bool
	 */
	public function isConfigured()
	{
		return getDolGlobalString('NOPCOMMERCE_SHOP_URL') !== '' && getDolGlobalString('NOPCOMMERCE_SHOP_KEY') !== '';
	}

	/**
	 * Check that the webshop answers and accepts the key.
	 *
	 * @return bool
	 */
	public function test()
	{
		return $this->get('orders', array('limit' => 1)) !== false;
	}

	/**
	 * Read orders, latest first.
	 *
	 * @param	array<string,int|string>	$params		from, to, status, payment_status, order_id, page, limit
	 * @return	array<string,mixed>|false				Answer of the webshop, false on error
	 */
	public function orders(array $params)
	{
		return $this->get('orders', $params);
	}

	/**
	 * Read the sales of a period: paid orders minus returns.
	 *
	 * @param	array<string,int|string>	$params		from, to, group_by
	 * @return	array<string,mixed>|false				Answer of the webshop, false on error
	 */
	public function sales(array $params)
	{
		return $this->get('sales', $params);
	}

	/**
	 * Stock of the webshop next to the stock in Dolibarr, one row for each article with its sizes.
	 *
	 * A size of the webshop is matched to a variant by the combination id that the webshop reported for a
	 * transfer, then by its SKU, which is the Dolibarr reference, then by its attribute values.
	 *
	 * @return array{rows:array<int,array<string,mixed>>,complete:bool}|false	Rows ordered by name, false on error
	 */
	public function stock()
	{
		$shop = array();
		$page = 0;
		do {
			$page++;
			$answer = $this->get('stock', array('page' => $page, 'limit' => self::PAGE_SIZE));
			if ($answer === false) {
				return false;
			}
			if (!isset($answer['products']) || !is_array($answer['products'])) {
				$this->error = 'The webshop sent an unexpected answer';
				return false;
			}
			foreach ($answer['products'] as $product) {
				$shop[(int) $product['product_id']] = $product;
			}
			$complete = $page * self::PAGE_SIZE >= (int) $answer['total'] || empty($answer['products']);
		} while (!$complete && $page < self::MAX_PAGES);

		$articles = $this->dolibarrStock();
		if ($articles === false) {
			return false;
		}
		$combinations = $this->knownCombinations();
		if ($combinations === false) {
			return false;
		}

		$linked = array();
		foreach ($articles as $key => $article) {
			if ($article['nop_product_id'] > 0) {
				$linked[$article['nop_product_id']] = $key;
			}
		}

		$rows = array();
		foreach ($shop as $id => $product) {
			$key = isset($linked[$id]) ? $linked[$id] : 0;
			$rows[] = $this->compare($product, $key ? $articles[$key] : null, $combinations);
			unset($articles[$key]);
		}
		// What is left has no product in the webshop. That is only known when every page was read.
		foreach ($complete ? $articles : array() as $article) {
			if (array_sum(array_column($article['units'], 'webshop')) != 0) {
				$rows[] = $this->compare(null, $article, $combinations);
			}
		}

		usort($rows, function ($a, $b) {
			return strnatcasecmp($a['product'], $b['product']);
		});

		return array('rows' => $rows, 'complete' => $complete);
	}

	/**
	 * Keep the rows of stock() that match a search.
	 *
	 * @param	array<int,array<string,mixed>>	$rows			Rows of stock()
	 * @param	string							$search			Words of the name or reference, all must match, accents do not matter
	 * @param	bool							$onlydifferent	Only rows where the webshop and Dolibarr differ
	 * @return	array<int,array<string,mixed>>
	 */
	public static function filterStock(array $rows, $search, $onlydifferent)
	{
		$words = preg_split('/\s+/', self::searchText($search), 8, PREG_SPLIT_NO_EMPTY);

		return array_values(array_filter($rows, function ($row) use ($words, $onlydifferent) {
			if ($onlydifferent && !$row['differs']) {
				return false;
			}
			$text = self::searchText($row['product'].' '.$row['ref']);
			foreach ($words as $word) {
				if (strpos($text, $word) === false) {
					return false;
				}
			}
			return true;
		}));
	}

	/**
	 * Text without case and accents. dol_string_unaccent() leaves some Serbian letters as they are.
	 *
	 * @param	string	$text	Text
	 * @return	string
	 */
	private static function searchText($text)
	{
		$text = strtr($text, array('č' => 'c', 'ć' => 'c', 'ž' => 'z', 'đ' => 'd', 'Č' => 'C', 'Ć' => 'C', 'Ž' => 'Z', 'Đ' => 'D'));

		return dol_strtolower(dol_string_unaccent($text));
	}

	/**
	 * Put one article of the webshop and of Dolibarr together.
	 *
	 * @param	array<string,mixed>|null	$product		Product of the webshop
	 * @param	array<string,mixed>|null	$article		Article of Dolibarr, see dolibarrStock()
	 * @param	array<int,int>				$combinations	Dolibarr product id by combination id
	 * @return	array<string,mixed>
	 */
	private function compare($product, $article, array $combinations)
	{
		$units = $article !== null ? $article['units'] : array();
		$row = array(
			'product' => (string) ($product !== null ? $product['name'] : $article['label']),
			'ref' => (string) ($article !== null ? $article['ref'] : $product['sku']),
			'dolibarr_product_id' => $article !== null ? $article['id'] : null,
			'in_shop' => $product !== null,
			'published' => $product !== null && !empty($product['published']),
			'linked' => $product !== null && $article !== null,
			'shop_quantity' => $product !== null && $product['quantity'] !== null ? (int) $product['quantity'] : null,
			'dolibarr_webshop_quantity' => $article !== null ? (float) array_sum(array_column($units, 'webshop')) : null,
			'dolibarr_other_quantity' => $article !== null ? (float) array_sum(array_column($units, 'other')) : null,
		);

		$sizes = array();
		foreach ($product !== null && !empty($product['sizes']) ? $product['sizes'] : array() as $size) {
			$id = $this->findUnit($size, $units, $combinations);
			$sizes[] = array(
				'size' => self::describe($size['attributes']) !== '' ? self::describe($size['attributes']) : (string) $size['sku'],
				'shop_quantity' => (int) $size['quantity'],
				'dolibarr_webshop_quantity' => $id ? $units[$id]['webshop'] : null,
				'dolibarr_other_quantity' => $id ? $units[$id]['other'] : null,
			);
			if ($id) {
				unset($units[$id]);
			}
		}
		// Sizes that only Dolibarr has. An article without sizes on either side needs no size rows.
		foreach ($units as $id => $unit) {
			if ($unit['is_variant'] && ($sizes || $unit['webshop'] != 0)) {
				$sizes[] = array(
					'size' => $this->describeVariant($id, $unit['ref']),
					'shop_quantity' => null,
					'dolibarr_webshop_quantity' => $unit['webshop'],
					'dolibarr_other_quantity' => $unit['other'],
				);
			}
		}

		$differs = $row['shop_quantity'] !== null || $product === null ? (float) $row['shop_quantity'] != (float) $row['dolibarr_webshop_quantity'] : false;
		foreach ($sizes as &$size) {
			$size['difference'] = (float) $size['shop_quantity'] - (float) $size['dolibarr_webshop_quantity'];
			$differs = $differs || $size['difference'] != 0;
		}
		unset($size);
		$row['differs'] = $differs;
		$row['sizes'] = $sizes;

		return $row;
	}

	/**
	 * Find the Dolibarr product of a size of the webshop.
	 *
	 * @param	array<string,mixed>				$size			Size of the webshop
	 * @param	array<int,array<string,mixed>>	$units			Products of the article that are not matched yet
	 * @param	array<int,int>					$combinations	Dolibarr product id by combination id
	 * @return	int												Product id, 0 when none or several match
	 */
	private function findUnit(array $size, array $units, array $combinations)
	{
		$known = isset($combinations[(int) $size['combination_id']]) ? $combinations[(int) $size['combination_id']] : 0;
		if ($known && isset($units[$known])) {
			return $known;
		}

		$sku = trim((string) $size['sku']);
		foreach ($units as $id => $unit) {
			if ($sku !== '' && strcasecmp($sku, $unit['ref']) == 0) {
				return $id;
			}
		}

		$wanted = array();
		foreach ($size['attributes'] as $attribute) {
			$wanted[] = dol_strtolower(trim((string) $attribute['value']));
		}
		if (!$wanted) {
			return 0;
		}
		sort($wanted);
		$sync = new NopCommerceSync($this->db);
		$found = array();
		foreach ($units as $id => $unit) {
			$values = array();
			foreach ($sync->getVariantAttributes($id) as $attribute) {
				$values[] = dol_strtolower(trim((string) $attribute['value_label']));
			}
			sort($values);
			if ($values === $wanted) {
				$found[] = $id;
			}
		}

		return count($found) == 1 ? $found[0] : 0;
	}

	/**
	 * Attribute values as one text.
	 *
	 * @param	array<int,array{name:?string,value:string}>	$attributes	Attributes sent by the webshop
	 * @return	string													For example "Veličina: M"
	 */
	public static function describe($attributes)
	{
		$texts = array();
		foreach (is_array($attributes) ? $attributes : array() as $attribute) {
			$texts[] = (!empty($attribute['name']) ? $attribute['name'].': ' : '').$attribute['value'];
		}

		return implode(', ', $texts);
	}

	/**
	 * Attribute values of a Dolibarr variant as one text.
	 *
	 * @param	int		$id		Product id
	 * @param	string	$ref	Reference, used when there are no attributes
	 * @return	string
	 */
	private function describeVariant($id, $ref)
	{
		$sync = new NopCommerceSync($this->db);
		$attributes = array();
		foreach ($sync->getVariantAttributes($id) as $attribute) {
			$attributes[] = array('name' => $attribute['attribute_label'], 'value' => $attribute['value_label']);
		}

		return $attributes ? self::describe($attributes) : $ref;
	}

	/**
	 * Stock in Dolibarr of the articles that are linked to the webshop or lie in the webshop warehouse.
	 *
	 * @return array<int,array<string,mixed>>|false	Articles with their units (variants, or the product itself), false on error
	 */
	private function dolibarrStock()
	{
		$warehouse = getDolGlobalInt('NOPCOMMERCE_WEBSHOP_WAREHOUSE_ID');
		if ($warehouse <= 0) {
			$this->error = 'The webshop warehouse is not set in the setup of the nopCommerce module';
			return false;
		}
		$prefix = $this->db->prefix();

		// The link to the webshop is on the parent. Variants carry a copy of it, which is ignored.
		$sql = "SELECT p.rowid, p.ref, p.label, pp.rowid as parent_id, pp.ref as parent_ref, pp.label as parent_label, ef.nopcommerce_external_id as nop_product_id,";
		$sql .= " COALESCE(SUM(CASE WHEN ps.fk_entrepot = ".((int) $warehouse)." THEN ps.reel ELSE 0 END), 0) as webshop,";
		$sql .= " COALESCE(SUM(CASE WHEN ps.fk_entrepot <> ".((int) $warehouse)." THEN ps.reel ELSE 0 END), 0) as other";
		$sql .= " FROM ".$prefix."product as p";
		$sql .= " LEFT JOIN ".$prefix."product_attribute_combination as pc ON pc.fk_product_child = p.rowid";
		$sql .= " LEFT JOIN ".$prefix."product as pp ON pp.rowid = pc.fk_product_parent";
		$sql .= " LEFT JOIN ".$prefix."product_extrafields as ef ON ef.fk_object = COALESCE(pp.rowid, p.rowid)";
		$sql .= " LEFT JOIN ".$prefix."product_stock as ps ON ps.fk_product = p.rowid";
		$sql .= " AND ps.fk_entrepot IN (SELECT e.rowid FROM ".$prefix."entrepot as e WHERE e.entity IN (".getEntity('stock')."))";
		$sql .= " WHERE p.entity IN (".getEntity('product').") AND p.fk_product_type = 0";
		$sql .= " AND NOT EXISTS (SELECT c.rowid FROM ".$prefix."product_attribute_combination as c WHERE c.fk_product_parent = p.rowid)";
		$sql .= " GROUP BY p.rowid, p.ref, p.label, pp.rowid, pp.ref, pp.label, ef.nopcommerce_external_id";
		$sql .= " HAVING ef.nopcommerce_external_id > 0 OR COALESCE(SUM(CASE WHEN ps.fk_entrepot = ".((int) $warehouse)." THEN ps.reel ELSE 0 END), 0) <> 0";
		$sql .= " ORDER BY p.rowid";

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(get_class($this).'::dolibarrStock '.$this->db->lasterror(), LOG_ERR);
			$this->error = 'Dolibarr could not read its stock';
			return false;
		}

		$articles = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$isvariant = !empty($obj->parent_id);
			$id = (int) ($isvariant ? $obj->parent_id : $obj->rowid);
			if (!isset($articles[$id])) {
				$articles[$id] = array(
					'id' => $id,
					'ref' => $isvariant ? $obj->parent_ref : $obj->ref,
					'label' => $isvariant ? $obj->parent_label : $obj->label,
					'nop_product_id' => (int) $obj->nop_product_id,
					'units' => array(),
				);
			}
			$articles[$id]['units'][(int) $obj->rowid] = array(
				'ref' => $obj->ref,
				'is_variant' => $isvariant,
				'webshop' => (float) $obj->webshop,
				'other' => (float) $obj->other,
			);
		}
		$this->db->free($resql);

		return $articles;
	}

	/**
	 * Combination ids that the webshop reported when it recorded a transfer.
	 *
	 * @return array<int,int>|false	Dolibarr product id by combination id, false on error
	 */
	private function knownCombinations()
	{
		$sql = "SELECT nop_combination_id, fk_product FROM ".$this->db->prefix()."nopcommerce_transferline WHERE nop_combination_id > 0 ORDER BY rowid";
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(get_class($this).'::knownCombinations '.$this->db->lasterror(), LOG_ERR);
			$this->error = 'Dolibarr could not read the transfers';
			return false;
		}
		$list = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$list[(int) $obj->nop_combination_id] = (int) $obj->fk_product;
		}
		$this->db->free($resql);

		return $list;
	}

	/**
	 * Read one report.
	 *
	 * @param	string						$report		orders, sales or stock
	 * @param	array<string,int|string>	$params		Parameters
	 * @return	array<string,mixed>|false				Answer, false on error
	 */
	private function get($report, array $params)
	{
		$this->error = '';
		$url = rtrim(getDolGlobalString('NOPCOMMERCE_SHOP_URL'), '/');
		if (!$this->isConfigured()) {
			$this->error = 'The address or the key of the webshop is not set in the setup of the nopCommerce module';
			return false;
		}
		if (!self::isUrlAccepted($url)) {
			$this->error = 'The address of the webshop has to start with https://';
			return false;
		}

		list($code, $body, $curlerror) = $this->request($url.'/dolibarr/reports/'.$report.'?'.http_build_query($params), getDolGlobalString('NOPCOMMERCE_SHOP_KEY'));

		$answer = json_decode($body, true);
		if ($code == 200 && is_array($answer)) {
			return $answer;
		}

		if ($code == 0) {
			$this->error = 'The webshop did not answer: '.$curlerror;
		} elseif ($code == 401) {
			$this->error = 'The webshop refused the key. It has to be the same as the reports key of the Dolibarr plugin in nopCommerce';
		} elseif ($code >= 300 && $code < 400) {
			$this->error = 'The webshop redirects to another address. Use the exact address of the webshop, for example with or without www';
		} elseif ($code == 404 || $code == 200) {
			$this->error = 'The webshop has no reports at this address. The Dolibarr plugin in nopCommerce has to be 4.90.4 or newer';
		} else {
			$this->error = 'The webshop answered with an error ('.$code.')'.(is_array($answer) && isset($answer['error']) && is_string($answer['error']) ? ': '.$answer['error'] : '');
		}
		dol_syslog(get_class($this).'::get '.$report.' '.$this->error, LOG_ERR);

		return false;
	}

	/**
	 * Send the request. Not getURLContent(), because that writes the headers, and so the key, to the log.
	 *
	 * @param	string	$url	Address with parameters
	 * @param	string	$key	Key
	 * @return	array{0:int,1:string,2:string}	HTTP code (0 without an answer), body, error of curl
	 */
	protected function request($url, $key)
	{
		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,	// A redirect would take the key to another address
			CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT => 30,
			CURLOPT_HTTPHEADER => array('X-Reports-Key: '.$key, 'Accept: application/json'),
		));
		$body = curl_exec($ch);
		$result = array((int) curl_getinfo($ch, CURLINFO_HTTP_CODE), (string) $body, curl_error($ch));
		if ($body === false) {
			$result[0] = 0;
		}
		curl_close($ch);

		return $result;
	}
}
