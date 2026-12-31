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
 * \file    htdocs/custom/aichat/class/aichattools.class.php
 * \ingroup aichat
 * \brief   Tools the AI can call
 */

require_once __DIR__.'/aichatactions.class.php';

/**
 * Everything the AI can do in Dolibarr. Reading tools run directly. Tools named propose_xxx go to
 * AiChatActions, which only stores a change that waits for the user.
 *
 * All of them run with the rights of the user who chats.
 */
class AiChatTools
{
	/** Largest number of rows a tool returns. */
	const MAX_ROWS = 200;

	/** @var DoliDB Database handler */
	private $db;
	/** @var User User who chats */
	private $user;
	/** @var AiChatConversation Conversation the call belongs to */
	private $conversation;

	/**
	 * Constructor
	 *
	 * @param DoliDB				$db				Database handler
	 * @param User					$user			User who chats, with its rights loaded
	 * @param AiChatConversation	$conversation	Conversation the call belongs to
	 */
	public function __construct($db, $user, $conversation)
	{
		$this->db = $db;
		$this->user = $user;
		$this->conversation = $conversation;
	}

	/**
	 * Tools in the format of the MCP tools/list answer.
	 *
	 * @return	array<int,array<string,mixed>>
	 */
	public static function definitions()
	{
		$text = array('type' => 'string');
		$int = array('type' => 'integer');
		$num = array('type' => 'number');
		$from = array('type' => 'string', 'description' => 'First day, YYYY-MM-DD');
		$to = array('type' => 'string', 'description' => 'Last day included, YYYY-MM-DD');
		$limit = array('type' => 'integer', 'description' => 'Maximum number of rows, 200 at most');

		$tools = array(
			array('search_products', 'Search products by reference, name or barcode, or list the products added in a period, latest first. Returns one row for each article, with the day it was added to Dolibarr and by whom. variants_by_price has its sizes and colours, already grouped by price, with the total stock of each group. Use get_product for the stock and the id of each size and colour.', array('search' => $text + array('description' => 'Words to look for. Empty lists all products'), 'created_from' => array('type' => 'string', 'description' => 'Only articles added to Dolibarr on or after this day, YYYY-MM-DD. A size or colour added later to an older article does not count'), 'created_to' => array('type' => 'string', 'description' => 'Only articles added on or before this day, YYYY-MM-DD'), 'on_sale_only' => array('type' => 'boolean'), 'limit' => array('type' => 'integer', 'description' => 'Maximum number of articles, 20 by default, 200 at most')), array()),
			array('get_product', 'Read one product: prices, barcode, stock in each warehouse, variants with their stock, the same variants grouped by price, and nopCommerce id.', array('product_id' => $int, 'ref' => $text), array()),
			array('list_attributes', 'List the attributes that variants can have, such as size and colour, with their values.', array(), array()),
			array('list_warehouses', 'List the warehouses with the number of units in each.', array(), array()),
			array('stock_report', 'Stock per product, for one warehouse or for all of them together.', array('warehouse_id' => $int, 'search' => $text, 'max_quantity' => $num + array('description' => 'Only products with at most this quantity, for example 0 for products out of stock'), 'min_quantity' => $num, 'limit' => $limit), array()),
			array('stock_movements', 'List stock movements, latest first.', array('product_id' => $int, 'warehouse_id' => $int, 'from' => $from, 'to' => $to, 'limit' => $limit), array()),
			array('search_customers', 'Search customers and other third parties by name, email, phone or code.', array('search' => $text, 'limit' => $limit), array('search')),
			array('search_invoices', 'List customer invoices and credit notes, latest first. POS sales are invoices too.', array('search' => $text + array('description' => 'Invoice reference or customer name'), 'customer_id' => $int, 'from' => $from, 'to' => $to, 'unpaid_only' => array('type' => 'boolean'), 'limit' => $limit), array()),
			array('get_invoice', 'Read one customer invoice with its lines and payments.', array('invoice_id' => $int, 'ref' => $text), array()),
			array('sales_report', 'Sales totals from validated customer invoices, credit notes deducted. Use it for turnover and best sellers.', array('from' => $from, 'to' => $to, 'group_by' => array('type' => 'string', 'enum' => array('day', 'month', 'product', 'customer', 'pos_terminal', 'payment_method'), 'description' => 'product groups the sizes and colours of an article together. payment_method adds up payments received in the period'), 'limit' => $limit), array('from', 'to', 'group_by')),
			array('list_users', 'List the Dolibarr users.', array('search' => $text), array()),
			array('nopcommerce_guide', 'Read how the nopCommerce integration works. Without a section it returns the list of sections.', array('section' => $text + array('description' => 'Section title from the list')), array()),
			array('nopcommerce_status', 'State of the nopCommerce sync: warehouses used, transfers by status, orders received, database problems.', array(), array()),
			array('nopcommerce_transfers', 'List the product transfers to the webshop, latest first, with errors reported by nopCommerce.', array('status' => array('type' => 'string', 'enum' => array('pending', 'synced', 'failed', 'draft', 'canceled')), 'limit' => $limit), array()),
			array('nopcommerce_orders', 'List products sold on the webshop as reported by nopCommerce, latest first, with quantities returned.', array('order_id' => $int + array('description' => 'nopCommerce order id'), 'from' => $from, 'to' => $to, 'limit' => $limit), array()),
			array('nopcommerce_readiness', 'Find products whose webshop sale would fail: no nopCommerce id, shared ids, no stock.', array(), array()),
			array('nopcommerce_shop_orders', 'Read orders live from the webshop, latest first, paid or not, with products and sizes. It never has the names or contacts of customers.', array('from' => $from, 'to' => $to, 'status' => array('type' => 'string', 'enum' => array('Pending', 'Processing', 'Complete', 'Cancelled')), 'payment_status' => array('type' => 'string', 'enum' => array('Pending', 'Authorized', 'Paid', 'PartiallyRefunded', 'Refunded', 'Voided')), 'order_id' => $int + array('description' => 'nopCommerce order id'), 'page' => $int + array('description' => 'Next orders, from 1'), 'limit' => $limit), array()),
			array('nopcommerce_shop_sales', 'Sales of the webshop only, live: paid orders minus returns. Use it for webshop turnover and best sellers. sales_report has the invoices in Dolibarr instead, such as POS sales. Do not add the two together unless the user asks.', array('from' => $from, 'to' => $to, 'group_by' => array('type' => 'string', 'enum' => array('day', 'month', 'product')), 'limit' => $limit), array('from', 'to', 'group_by')),
			array('nopcommerce_shop_stock', 'Stock of the webshop, live, next to the stock in Dolibarr, for each product and size. difference is webshop minus the webshop warehouse in Dolibarr. An unpaid order, or a transfer or sale that is still waiting to synchronize, also makes a difference.', array('search' => $text + array('description' => 'Words of the product name or reference'), 'only_differences' => array('type' => 'boolean', 'description' => 'Only products where the two differ'), 'limit' => $limit), array()),
		);

		foreach (AiChatActions::definitions() as $definition) {
			$tools[] = $definition;
		}

		$list = array();
		foreach ($tools as $tool) {
			$properties = array('chat_token' => array('type' => 'string', 'description' => 'Value given in your instructions')) + $tool[2];
			$list[] = array(
				'name' => $tool[0],
				'description' => $tool[1],
				'inputSchema' => array('type' => 'object', 'properties' => $properties, 'required' => array_merge(array('chat_token'), $tool[3])),
				// Hermes can ask before it runs a tool that changes something. None of them does.
				'annotations' => array('readOnlyHint' => true, 'openWorldHint' => false),
			);
		}

		return $list;
	}

	/**
	 * Run a tool.
	 *
	 * @param	string				$name		Tool name
	 * @param	array<string,mixed>	$args		Arguments, without the token
	 * @return	array<string,mixed>				Data for the AI
	 * @throws	AiChatException					Wrong arguments, or not allowed
	 */
	public function call($name, array $args)
	{
		foreach (self::definitions() as $definition) {
			if ($definition['name'] !== $name) {
				continue;
			}

			$args = $this->checkArguments($args, $definition['inputSchema']);

			if (strpos($name, 'propose_') === 0) {
				$actions = new AiChatActions($this->db, $this->user);
				return $actions->propose($this->conversation, substr($name, 8), $args);
			}

			$method = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $name))));
			return $this->$method($args);
		}

		throw new AiChatException('Unknown tool '.$name);
	}

	/**
	 * Check the arguments against the schema of the tool. Empty values are dropped, because models
	 * often send them for arguments they do not use.
	 *
	 * @param	array<string,mixed>	$args		Arguments
	 * @param	array<string,mixed>	$schema		Input schema
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function checkArguments(array $args, array $schema)
	{
		$clean = array();
		foreach ($args as $key => $value) {
			if (!isset($schema['properties'][$key]) || $key == 'chat_token') {
				throw new AiChatException('Unknown argument '.$key);
			}
			if ($value === null || $value === '') {
				continue;
			}
			$clean[$key] = $this->checkValue((string) $key, $value, $schema['properties'][$key]);
		}

		foreach ($schema['required'] as $key) {
			if ($key != 'chat_token' && !isset($clean[$key])) {
				throw new AiChatException('Argument '.$key.' is missing');
			}
		}

		return $clean;
	}

	/**
	 * Check one value against its schema.
	 *
	 * @param	string				$key		Name, for the error
	 * @param	mixed				$value		Value
	 * @param	array<string,mixed>	$property	Schema of the value
	 * @return	mixed
	 * @throws	AiChatException
	 */
	private function checkValue($key, $value, array $property)
	{
		if ($property['type'] == 'array') {
			if (is_string($value)) {
				$value = json_decode($value, true);	// Some models send a list as text
			}
			if (!is_array($value) || count($value) > self::MAX_ROWS || array_keys($value) !== array_keys(array_values($value))) {
				throw new AiChatException('Argument '.$key.' has to be a list of '.self::MAX_ROWS.' items at most');
			}
			$list = array();
			foreach ($value as $item) {
				$list[] = $this->checkValue($key, $item, $property['items']);
			}
			return $list;
		}
		if ($property['type'] == 'object') {
			if (!is_array($value)) {
				throw new AiChatException('Argument '.$key.' has to be a list of objects');
			}
			return $this->checkArguments($value, $property);
		}
		if ($property['type'] == 'integer' || $property['type'] == 'number') {
			if (!is_numeric($value) || !is_finite((float) $value) || ($property['type'] == 'integer' && (float) $value != (int) $value)) {
				throw new AiChatException('Argument '.$key.' has to be a '.$property['type']);
			}
			return ($property['type'] == 'integer' ? (int) $value : (float) $value);
		}
		if ($property['type'] == 'boolean') {
			return filter_var($value, FILTER_VALIDATE_BOOLEAN);
		}

		if (!is_scalar($value) || trim((string) $value) === '') {
			throw new AiChatException('Argument '.$key.' has to be a text');
		}
		$value = trim((string) $value);
		if (dol_strlen($value) > 5000) {
			throw new AiChatException('Argument '.$key.' is too long');
		}
		if (!empty($property['enum']) && !in_array($value, $property['enum'], true)) {
			throw new AiChatException('Argument '.$key.' has to be one of: '.implode(', ', $property['enum']));
		}

		return $value;
	}

	/**
	 * Stop when the user lacks a right.
	 *
	 * @param	string	$module		Module, or 'user'
	 * @param	string	$right		First level
	 * @param	string	$subright	Second level
	 * @return	void
	 * @throws	AiChatException
	 */
	private function need($module, $right, $subright = '')
	{
		if (!$this->user->hasRight($module, $right, $subright)) {
			throw new AiChatException('The user has no permission for this in Dolibarr ('.$module.' '.trim($right.' '.$subright).')');
		}
	}

	/**
	 * Run a query and return its rows.
	 *
	 * @param	string	$sql	SQL
	 * @return	array<int,array<string,mixed>>
	 * @throws	AiChatException
	 */
	private function rows($sql)
	{
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog('AiChatTools '.$this->db->lasterror(), LOG_ERR);
			throw new AiChatException('Dolibarr could not read the data');
		}
		$rows = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$rows[] = (array) $obj;
		}
		$this->db->free($resql);

		return $rows;
	}

	/**
	 * Run a query with a row limit, and say when there are more rows.
	 *
	 * @param	string				$sql	SQL without limit
	 * @param	array<string,mixed>	$args	Arguments of the tool, for limit
	 * @return	array{rows:array<int,array<string,mixed>>,more_rows_exist:bool}
	 * @throws	AiChatException
	 */
	private function limited($sql, array $args)
	{
		$limit = isset($args['limit']) ? min(max($args['limit'], 1), self::MAX_ROWS) : 50;
		$rows = $this->rows($sql.$this->db->plimit($limit + 1));
		$more = count($rows) > $limit;

		return array('rows' => array_slice($rows, 0, $limit), 'more_rows_exist' => $more);
	}

	/**
	 * SQL condition: every word is found in one of the fields.
	 *
	 * @param	string[]	$fields	SQL fields
	 * @param	string		$search	Words
	 * @return	string				Condition starting with AND, or nothing
	 */
	private function searchSql(array $fields, $search)
	{
		$sql = '';
		foreach (preg_split('/\s+/', $search, 8, PREG_SPLIT_NO_EMPTY) as $word) {
			$like = " LIKE '%".$this->db->escape($this->db->escapeforlike($word))."%'";
			$sql .= " AND (".implode($like." OR ", $fields).$like.")";
		}

		return $sql;
	}

	/**
	 * SQL condition on a period.
	 *
	 * @param	string				$field	SQL field
	 * @param	array<string,mixed>	$args	Arguments of the tool, with from and to
	 * @return	string						Condition starting with AND, or nothing
	 * @throws	AiChatException
	 */
	private function periodSql($field, array $args)
	{
		$sql = '';
		foreach (array('from', 'to') as $key) {
			if (!isset($args[$key])) {
				continue;
			}
			$reg = array();
			if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $args[$key], $reg) || !checkdate((int) $reg[2], (int) $reg[3], (int) $reg[1])) {
				throw new AiChatException('Argument '.$key.' has to be a date like 2026-12-31');
			}
			$sql .= " AND ".$field.($key == 'from' ? " >= '".$args[$key]." 00:00:00'" : " <= '".$args[$key]." 23:59:59'");
		}

		return $sql;
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function searchProducts(array $args)
	{
		$this->need('produit', 'lire');
		$canreadstock = $this->user->hasRight('stock', 'lire');

		$from = " FROM ".$this->db->prefix()."product as p";
		$from .= " LEFT JOIN ".$this->db->prefix()."product_attribute_combination as pc ON pc.fk_product_child = p.rowid";
		$from .= " LEFT JOIN ".$this->db->prefix()."product as article ON article.rowid = COALESCE(pc.fk_product_parent, p.rowid)";
		$from .= " WHERE p.entity IN (".getEntity('product').") AND p.fk_product_type = 0";
		$from .= $this->searchSql(array('p.ref', 'p.label', 'p.barcode'), isset($args['search']) ? $args['search'] : '');
		if (!empty($args['on_sale_only'])) {
			$from .= " AND p.tosell = 1";
		}
		// The date of the article: Dolibarr gives a variant the date of its article, also when it is added later
		$period = $this->periodSql('article.datec', array_filter(array('from' => $args['created_from'] ?? null, 'to' => $args['created_to'] ?? null)));
		$from .= $period;

		// One row per article. One row per size and colour would be hundreds, and the AI would shorten them.
		$sql = "SELECT COALESCE(pc.fk_product_parent, p.rowid) as article_id, COUNT(pc.fk_product_parent) as matching_variants".$from;
		$sql .= " GROUP BY COALESCE(pc.fk_product_parent, p.rowid) ORDER BY ".($period !== '' ? "MAX(article.datec) DESC, article_id DESC" : "MIN(p.ref)");
		$found = $this->limited($sql, $args + array('limit' => 20));

		$ids = array();
		$few = array();
		foreach ($found['rows'] as $row) {
			$ids[] = (int) $row['article_id'];
			if (!empty($args['search']) && $row['matching_variants'] > 0 && $row['matching_variants'] <= 5) {
				$few[] = (int) $row['article_id'];
			}
		}
		if (empty($ids)) {
			return array('rows' => array(), 'more_rows_exist' => false);
		}

		$columns = "p.rowid as product_id, p.ref, p.label, p.barcode, p.price as price_without_tax, p.price_ttc as price_with_tax, p.tva_tx as vat_rate, p.tosell as on_sale";
		if ($canreadstock) {
			$columns .= ", p.stock as total_stock";
		}

		// A search for one size or for a barcode is about that variant
		$variants = array();
		if ($few) {
			foreach ($this->rows("SELECT ".$columns.", pc.fk_product_parent as article_id".$from." AND pc.fk_product_parent IN (".$this->db->sanitize(implode(',', $few)).") ORDER BY p.ref") as $row) {
				$articleid = (int) $row['article_id'];
				unset($row['article_id']);
				$variants[$articleid][] = $row;
			}
		}

		$groups = array();
		foreach ($this->variantsByPrice($ids, true) as $article) {
			$groups[$article['product_id']] = $article['groups'];
		}

		$articles = array();
		foreach ($this->rows("SELECT ".$columns.", p.datec as added_on, u.login as added_by FROM ".$this->db->prefix()."product as p LEFT JOIN ".$this->db->prefix()."user as u ON u.rowid = p.fk_user_author WHERE p.rowid IN (".$this->db->sanitize(implode(',', $ids)).")") as $row) {
			$id = (int) $row['product_id'];
			if (isset($groups[$id])) {
				// The article itself is never sold, its variants have the prices and the stock
				unset($row['price_without_tax'], $row['price_with_tax']);
				if ($canreadstock) {
					$row['total_stock'] = array_sum(array_column($groups[$id], 'total_stock'));
				}
				$row['variants_by_price'] = $groups[$id];
			}
			if (isset($variants[$id])) {
				$row['matching_variants'] = $variants[$id];
			}
			$articles[$id] = $row;
		}

		$rows = array();
		foreach ($ids as $id) {
			if (isset($articles[$id])) {
				$rows[] = $articles[$id];
			}
		}

		$answer = array('rows' => $rows, 'more_rows_exist' => $found['more_rows_exist']);
		if ($period !== '') {
			$total = $this->rows("SELECT COUNT(DISTINCT article.rowid) as articles".$from);
			$answer = array('total_articles' => (int) $total[0]['articles']) + $answer;
		}

		return $answer;
	}

	/**
	 * Group the variants of articles by price, because the AI makes mistakes when it does that itself.
	 * All variants of an article are in it. In each group only the size has several values, and all of
	 * them are named. Without an attribute called size, the one with the most values is used.
	 *
	 * @param	int[]	$parentids	Ids of the articles. Products without variants are ignored
	 * @param	bool	$merge		Put colours with the same sizes and prices in one group
	 * @return	array<int,array{product_id:int,ref:string,label:string,groups:array<int,array<string,mixed>>}>
	 * @throws	AiChatException
	 */
	private function variantsByPrice(array $parentids, $merge = false)
	{
		if (empty($parentids)) {
			return array();
		}
		$canreadstock = $this->user->hasRight('stock', 'lire');

		$sql = "SELECT parent.rowid as parent_id, parent.ref as parent_ref, parent.label as parent_label, p.rowid as product_id, p.price_ttc, p.tosell, p.stock, a.label as attribute, v.value";
		$sql .= " FROM ".$this->db->prefix()."product_attribute_combination as pc";
		$sql .= " INNER JOIN ".$this->db->prefix()."product as parent ON parent.rowid = pc.fk_product_parent";
		$sql .= " INNER JOIN ".$this->db->prefix()."product as p ON p.rowid = pc.fk_product_child";
		$sql .= " INNER JOIN ".$this->db->prefix()."product_attribute_combination2val as c2v ON c2v.fk_prod_combination = pc.rowid";
		$sql .= " INNER JOIN ".$this->db->prefix()."product_attribute as a ON a.rowid = c2v.fk_prod_attr";
		$sql .= " INNER JOIN ".$this->db->prefix()."product_attribute_value as v ON v.rowid = c2v.fk_prod_attr_val";
		$sql .= " WHERE pc.fk_product_parent IN (".$this->db->sanitize(implode(',', array_map('intval', $parentids))).")";
		$sql .= " AND p.entity IN (".getEntity('product').")";
		$sql .= " ORDER BY parent.ref, a.position, a.rowid, v.position, v.rowid";

		$articles = array();
		foreach ($this->rows($sql) as $row) {
			$parentid = (int) $row['parent_id'];
			if (!isset($articles[$parentid])) {
				$articles[$parentid] = array('ref' => $row['parent_ref'], 'label' => $row['parent_label'], 'values' => array(), 'variants' => array());
			}
			// The rows come in the order of the values, so the values are met in that order too
			$articles[$parentid]['values'][$row['attribute']][$row['value']] = count($articles[$parentid]['values'][$row['attribute']] ?? array());
			$articles[$parentid]['variants'][$row['product_id']]['attributes'][$row['attribute']] = $row['value'];
			$articles[$parentid]['variants'][$row['product_id']]['price'] = round((float) $row['price_ttc'], 2);
			$articles[$parentid]['variants'][$row['product_id']]['on_sale'] = (bool) $row['tosell'];
			$articles[$parentid]['variants'][$row['product_id']]['stock'] = (float) $row['stock'];
		}

		$list = array();
		foreach ($articles as $parentid => $article) {
			$size = '';
			foreach ($article['values'] as $attribute => $values) {
				if (preg_match('/^(veli[cč]in|size|broj)/iu', $attribute)) {
					$size = $attribute;
					break;
				}
				if ($size === '' || count($values) >= count($article['values'][$size])) {
					$size = $attribute;
				}
			}

			$groups = array();
			$order = array();
			foreach ($article['variants'] as $variant) {
				$group = $variant['attributes'];
				$value = isset($group[$size]) ? $group[$size] : '-';
				unset($group[$size]);
				$group['price_with_tax'] = $variant['price'];
				$group['on_sale'] = $variant['on_sale'];
				$key = json_encode($group);
				if (!isset($groups[$key])) {
					$groups[$key] = $group + array($size => array());
					if ($canreadstock) {
						$groups[$key]['total_stock'] = 0;
					}
				}
				$groups[$key][$size][$value] = isset($article['values'][$size][$value]) ? $article['values'][$size][$value] : -1;
				if ($canreadstock) {
					$groups[$key]['total_stock'] += $variant['stock'];
				}
				$position = array();
				foreach ($article['values'] as $attribute => $values) {
					if ($attribute !== $size) {
						$position[] = isset($variant['attributes'][$attribute]) ? $values[$variant['attributes'][$attribute]] : -1;
					}
				}
				$position[] = $variant['price'];
				$order[$key] = $position;
			}
			uksort($groups, static function ($a, $b) use ($order) {
				return $order[$a] <=> $order[$b];
			});
			foreach ($groups as &$group) {
				asort($group[$size]);
				$group[$size] = implode(', ', array_keys($group[$size]));
			}
			unset($group);

			if ($merge && count($article['values']) == 2) {
				$other = array_values(array_diff(array_keys($article['values']), array($size)));
				$other = (string) $other[0];
				$merged = array();
				foreach ($groups as $group) {
					$key = $group['price_with_tax'].'|'.((int) $group['on_sale']).'|'.$group[$size];
					if (isset($merged[$key])) {
						$merged[$key][$other] .= ', '.$group[$other];
						if ($canreadstock) {
							$merged[$key]['total_stock'] += $group['total_stock'];
						}
					} else {
						$merged[$key] = $group;
					}
				}
				$groups = $merged;
			}

			$list[] = array('product_id' => $parentid, 'ref' => $article['ref'], 'label' => $article['label'], 'groups' => array_values($groups));
		}

		return $list;
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function getProduct(array $args)
	{
		$this->need('produit', 'lire');

		$product = AiChatActions::findProduct($this->db, $args);
		$product->fetch_optionals();

		$data = array(
			'product_id' => (int) $product->id,
			'ref' => $product->ref,
			'label' => $product->label,
			'description' => dol_trunc(dol_string_nohtmltag((string) $product->description, 0), 2000),
			'barcode' => $product->barcode,
			'price_without_tax' => (float) $product->price,
			'price_with_tax' => (float) $product->price_ttc,
			'price_is_entered' => ($product->price_base_type == 'TTC' ? 'with tax' : 'without tax'),
			'vat_rate' => (float) $product->tva_tx,
			'on_sale' => (bool) $product->status,
			'on_purchase' => (bool) $product->status_buy,
		);
		if (isset($product->array_options['options_nopcommerce_external_id'])) {
			$data['nopcommerce_id'] = (int) $product->array_options['options_nopcommerce_external_id'];
		}

		$canreadstock = $this->user->hasRight('stock', 'lire');
		if ($canreadstock) {
			$sql = "SELECT e.rowid as warehouse_id, e.ref as warehouse, ps.reel as quantity FROM ".$this->db->prefix()."product_stock as ps";
			$sql .= " INNER JOIN ".$this->db->prefix()."entrepot as e ON e.rowid = ps.fk_entrepot";
			$sql .= " WHERE ps.fk_product = ".((int) $product->id)." AND e.entity IN (".getEntity('stock').") ORDER BY e.ref";
			$data['stock'] = $this->rows($sql);
		}

		$sql = "SELECT p.rowid as product_id, p.ref, p.label, p.price_ttc as price_with_tax".($canreadstock ? ", p.stock as total_stock" : "");
		$sql .= " FROM ".$this->db->prefix()."product_attribute_combination as pc";
		$sql .= " INNER JOIN ".$this->db->prefix()."product as p ON p.rowid = pc.fk_product_child";
		$sql .= " WHERE pc.fk_product_parent = ".((int) $product->id)." AND p.entity IN (".getEntity('product').") ORDER BY p.ref";
		$data['variants'] = $this->rows($sql.$this->db->plimit(self::MAX_ROWS));
		$data['variants_by_price'] = $this->variantsByPrice(array((int) $product->id));

		return $data;
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function listAttributes(array $args)
	{
		$this->need('produit', 'lire');
		if (!isModEnabled('variants')) {
			throw new AiChatException('The module Product variants is not enabled');
		}

		$rows = array();
		foreach (AiChatActions::listAttributes($this->db) as $attribute) {
			$rows[] = array('attribute' => $attribute['label'], 'values' => array_column($attribute['values'], 'value'));
		}

		return array('rows' => $rows);
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function listWarehouses(array $args)
	{
		$this->need('stock', 'lire');

		$sql = "SELECT e.rowid as warehouse_id, e.ref as warehouse, e.lieu as short_name, e.statut as status, SUM(ps.reel) as units";
		$sql .= " FROM ".$this->db->prefix()."entrepot as e";
		$sql .= " LEFT JOIN ".$this->db->prefix()."product_stock as ps ON ps.fk_entrepot = e.rowid";
		$sql .= " WHERE e.entity IN (".getEntity('stock').") GROUP BY e.rowid, e.ref, e.lieu, e.statut ORDER BY e.ref";

		$rows = $this->rows($sql);
		foreach ($rows as &$row) {
			$row['status'] = $row['status'] ? 'open' : 'closed';
			$row['is_webshop_warehouse'] = isModEnabled('nopcommerce') && $row['warehouse_id'] == getDolGlobalInt('NOPCOMMERCE_WEBSHOP_WAREHOUSE_ID');
		}

		return array('rows' => $rows);
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function stockReport(array $args)
	{
		$this->need('produit', 'lire');
		$this->need('stock', 'lire');

		// A parent article holds no stock itself, its sizes do, so it would always look sold out.
		$sql = "SELECT p.rowid as product_id, p.ref, p.label, COALESCE(SUM(ps.reel), 0) as quantity, p.price_ttc as price_with_tax";
		$sql .= " FROM ".$this->db->prefix()."product as p";
		$sql .= " LEFT JOIN ".$this->db->prefix()."product_stock as ps ON ps.fk_product = p.rowid";
		if (isset($args['warehouse_id'])) {
			$sql .= " AND ps.fk_entrepot = ".((int) $args['warehouse_id']);
		} else {
			$sql .= " AND ps.fk_entrepot IN (SELECT e.rowid FROM ".$this->db->prefix()."entrepot as e WHERE e.entity IN (".getEntity('stock')."))";
		}
		$sql .= " WHERE p.entity IN (".getEntity('product').") AND p.fk_product_type = 0";
		$sql .= " AND NOT EXISTS (SELECT pc.rowid FROM ".$this->db->prefix()."product_attribute_combination as pc WHERE pc.fk_product_parent = p.rowid)";
		$sql .= $this->searchSql(array('p.ref', 'p.label', 'p.barcode'), isset($args['search']) ? $args['search'] : '');
		$sql .= " GROUP BY p.rowid, p.ref, p.label, p.price_ttc";
		$having = array();
		if (isset($args['max_quantity'])) {
			$having[] = "COALESCE(SUM(ps.reel), 0) <= ".((float) $args['max_quantity']);
		}
		if (isset($args['min_quantity'])) {
			$having[] = "COALESCE(SUM(ps.reel), 0) >= ".((float) $args['min_quantity']);
		}
		if ($having) {
			$sql .= " HAVING ".implode(" AND ", $having);
		}

		// The totals cover every product found, not only the rows returned.
		$total = $this->rows("SELECT COUNT(*) as products, SUM(t.quantity) as units FROM (".$sql.") as t");

		return array('totals' => $total[0]) + $this->limited($sql." ORDER BY quantity, p.ref", $args);
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function stockMovements(array $args)
	{
		$this->need('stock', 'mouvement', 'lire');

		$sql = "SELECT m.datem as date, p.ref as product, p.label, e.ref as warehouse, m.value as quantity, m.label as reason, m.inventorycode as code, u.login as user";
		$sql .= " FROM ".$this->db->prefix()."stock_mouvement as m";
		$sql .= " INNER JOIN ".$this->db->prefix()."product as p ON p.rowid = m.fk_product";
		$sql .= " INNER JOIN ".$this->db->prefix()."entrepot as e ON e.rowid = m.fk_entrepot";
		$sql .= " LEFT JOIN ".$this->db->prefix()."user as u ON u.rowid = m.fk_user_author";
		$sql .= " WHERE e.entity IN (".getEntity('stock').")".$this->periodSql('m.datem', $args);
		if (isset($args['product_id'])) {
			$sql .= " AND m.fk_product = ".((int) $args['product_id']);
		}
		if (isset($args['warehouse_id'])) {
			$sql .= " AND m.fk_entrepot = ".((int) $args['warehouse_id']);
		}
		$sql .= " ORDER BY m.datem DESC, m.rowid DESC";

		return $this->limited($sql, $args);
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function searchCustomers(array $args)
	{
		$this->need('societe', 'lire');
		$this->need('societe', 'client', 'voir');

		$sql = "SELECT s.rowid as customer_id, s.nom as name, s.code_client as customer_code, s.email, s.phone, s.address, s.zip, s.town, s.client as is_customer, s.fournisseur as is_supplier, s.status as active";
		$sql .= " FROM ".$this->db->prefix()."societe as s WHERE s.entity IN (".getEntity('societe').")";
		$sql .= $this->searchSql(array('s.nom', 's.name_alias', 's.email', 's.phone', 's.code_client'), $args['search']);
		$sql .= " ORDER BY s.nom";

		return $this->limited($sql, $args);
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function searchInvoices(array $args)
	{
		$this->need('facture', 'lire');
		$this->need('societe', 'client', 'voir');

		$sql = "SELECT f.rowid as invoice_id, f.ref, f.datef as date, s.nom as customer, f.type, f.total_ht as total_without_tax, f.total_ttc as total_with_tax, f.paye as paid, f.fk_statut as status, f.module_source, f.pos_source as pos_terminal";
		$sql .= " FROM ".$this->db->prefix()."facture as f";
		$sql .= " LEFT JOIN ".$this->db->prefix()."societe as s ON s.rowid = f.fk_soc";
		$sql .= " WHERE f.entity IN (".getEntity('invoice').")".$this->periodSql('f.datef', $args);
		$sql .= $this->searchSql(array('f.ref', 's.nom'), isset($args['search']) ? $args['search'] : '');
		if (isset($args['customer_id'])) {
			$sql .= " AND f.fk_soc = ".((int) $args['customer_id']);
		}
		if (!empty($args['unpaid_only'])) {
			$sql .= " AND f.paye = 0 AND f.fk_statut = 1";
		}
		$sql .= " ORDER BY f.datef DESC, f.rowid DESC";

		$result = $this->limited($sql, $args);
		foreach ($result['rows'] as &$row) {
			$row['type'] = ($row['type'] == 2 ? 'credit note' : 'invoice');
			$row['status'] = $this->invoiceStatus($row['status']);
			$row['paid'] = (bool) $row['paid'];
		}

		return $result;
	}

	/**
	 * @param	int|string	$status		Status in database
	 * @return	string
	 */
	private function invoiceStatus($status)
	{
		$names = array(0 => 'draft', 1 => 'validated', 2 => 'closed', 3 => 'abandoned');

		return isset($names[(int) $status]) ? $names[(int) $status] : (string) $status;
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function getInvoice(array $args)
	{
		$this->need('facture', 'lire');
		$this->need('societe', 'client', 'voir');
		if (empty($args['invoice_id']) && empty($args['ref'])) {
			throw new AiChatException('Give invoice_id or ref');
		}

		$sql = "SELECT f.rowid as invoice_id, f.ref, f.datef as date, s.nom as customer, f.type, f.total_ht as total_without_tax, f.total_tva as vat, f.total_ttc as total_with_tax, f.paye as paid, f.fk_statut as status, f.pos_source as pos_terminal";
		$sql .= " FROM ".$this->db->prefix()."facture as f";
		$sql .= " LEFT JOIN ".$this->db->prefix()."societe as s ON s.rowid = f.fk_soc";
		$sql .= " WHERE f.entity IN (".getEntity('invoice').")";
		$sql .= !empty($args['invoice_id']) ? " AND f.rowid = ".((int) $args['invoice_id']) : " AND f.ref = '".$this->db->escape($args['ref'])."'";
		$rows = $this->rows($sql);
		if (!$rows) {
			throw new AiChatException('Invoice not found');
		}
		$data = $rows[0];
		$id = (int) $data['invoice_id'];
		$data['type'] = ($data['type'] == 2 ? 'credit note' : 'invoice');
		$data['status'] = $this->invoiceStatus($data['status']);
		$data['paid'] = (bool) $data['paid'];

		$sql = "SELECT p.ref as product, COALESCE(p.label, d.description) as label, d.qty as quantity, d.remise_percent as discount_percent, d.total_ttc as total_with_tax";
		$sql .= " FROM ".$this->db->prefix()."facturedet as d LEFT JOIN ".$this->db->prefix()."product as p ON p.rowid = d.fk_product";
		$data['lines'] = $this->rows($sql." WHERE d.fk_facture = ".$id." ORDER BY d.rang, d.rowid".$this->db->plimit(self::MAX_ROWS));

		$sql = "SELECT p.datep as date, c.code as method, pf.amount FROM ".$this->db->prefix()."paiement_facture as pf";
		$sql .= " INNER JOIN ".$this->db->prefix()."paiement as p ON p.rowid = pf.fk_paiement";
		$sql .= " LEFT JOIN ".$this->db->prefix()."c_paiement as c ON c.id = p.fk_paiement";
		$data['payments'] = $this->rows($sql." WHERE pf.fk_facture = ".$id." ORDER BY p.datep");

		return $data;
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function salesReport(array $args)
	{
		$this->need('facture', 'lire');
		$this->need('societe', 'client', 'voir');

		// Validated or closed. Deposits (type 3) are left out: they are deducted from the final invoice.
		$invoices = $this->db->prefix()."facture as f";
		$where = " WHERE f.entity IN (".getEntity('invoice').") AND f.fk_statut IN (1, 2) AND f.type <> 3".$this->periodSql('f.datef', $args);

		$totals = $this->rows("SELECT COUNT(*) as invoices, SUM(f.total_ht) as total_without_tax, SUM(f.total_tva) as vat, SUM(f.total_ttc) as total_with_tax FROM ".$invoices.$where);
		$sums = "COUNT(*) as invoices, SUM(f.total_ht) as total_without_tax, SUM(f.total_ttc) as total_with_tax";

		switch ($args['group_by']) {
			case 'day':
			case 'month':
				$rows = $this->rows("SELECT f.datef as period, ".$sums." FROM ".$invoices.$where." GROUP BY f.datef ORDER BY f.datef");
				if ($args['group_by'] == 'month') {
					$months = array();
					foreach ($rows as $row) {
						$month = substr($row['period'], 0, 7);
						if (!isset($months[$month])) {
							$months[$month] = array('period' => $month, 'invoices' => 0, 'total_without_tax' => 0, 'total_with_tax' => 0);
						}
						foreach (array('invoices', 'total_without_tax', 'total_with_tax') as $key) {
							$months[$month][$key] = (float) price2num($months[$month][$key] + $row[$key], 'MT');
						}
					}
					$rows = array_values($months);
				}
				$result = array('rows' => array_slice($rows, 0, 400), 'more_rows_exist' => count($rows) > 400);
				break;
			case 'product':
				$sql = "SELECT COALESCE(pp.ref, p.ref) as product, COALESCE(pp.label, p.label) as label, SUM(CASE WHEN f.type = 2 AND d.qty > 0 THEN -d.qty ELSE d.qty END) as quantity, SUM(d.total_ht) as total_without_tax, SUM(d.total_ttc) as total_with_tax";
				$sql .= " FROM ".$invoices." INNER JOIN ".$this->db->prefix()."facturedet as d ON d.fk_facture = f.rowid";
				$sql .= " LEFT JOIN ".$this->db->prefix()."product as p ON p.rowid = d.fk_product";
				$sql .= " LEFT JOIN ".$this->db->prefix()."product_attribute_combination as pc ON pc.fk_product_child = p.rowid";
				$sql .= " LEFT JOIN ".$this->db->prefix()."product as pp ON pp.rowid = pc.fk_product_parent";
				$sql .= $where." GROUP BY COALESCE(pp.ref, p.ref), COALESCE(pp.label, p.label) ORDER BY total_with_tax DESC";
				$result = $this->limited($sql, $args);
				break;
			case 'customer':
				$sql = "SELECT s.nom as customer, ".$sums." FROM ".$invoices." LEFT JOIN ".$this->db->prefix()."societe as s ON s.rowid = f.fk_soc";
				$result = $this->limited($sql.$where." GROUP BY s.rowid, s.nom ORDER BY total_with_tax DESC", $args);
				break;
			case 'pos_terminal':
				$result = $this->limited("SELECT f.module_source as source, f.pos_source as pos_terminal, ".$sums." FROM ".$invoices.$where." GROUP BY f.module_source, f.pos_source ORDER BY total_with_tax DESC", $args);
				foreach ($result['rows'] as &$row) {
					$row['source'] = ($row['source'] == 'takepos' ? 'POS' : 'other');
				}
				break;
			default:
				$sql = "SELECT c.code as payment_method, COUNT(DISTINCT p.rowid) as payments, SUM(pf.amount) as amount FROM ".$this->db->prefix()."paiement_facture as pf";
				$sql .= " INNER JOIN ".$this->db->prefix()."paiement as p ON p.rowid = pf.fk_paiement";
				$sql .= " INNER JOIN ".$invoices." ON f.rowid = pf.fk_facture";
				$sql .= " LEFT JOIN ".$this->db->prefix()."c_paiement as c ON c.id = p.fk_paiement";
				$sql .= " WHERE f.entity IN (".getEntity('invoice').")".$this->periodSql('p.datep', $args)." GROUP BY c.code ORDER BY amount DESC";
				$result = $this->limited($sql, $args);
		}

		return array('totals_of_period' => $totals[0]) + $result;
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function listUsers(array $args)
	{
		$this->need('user', 'user', 'lire');

		$sql = "SELECT u.rowid as user_id, u.login, u.firstname, u.lastname, u.email, u.admin as is_admin, u.statut as active, u.datelastlogin as last_login";
		$sql .= " FROM ".$this->db->prefix()."user as u WHERE u.entity IN (".getEntity('user').")";
		$sql .= $this->searchSql(array('u.login', 'u.firstname', 'u.lastname', 'u.email'), isset($args['search']) ? $args['search'] : '');

		return $this->limited($sql." ORDER BY u.login", array('limit' => self::MAX_ROWS));
	}

	/**
	 * Stop when the nopCommerce module is off or the user cannot read it.
	 *
	 * @return	void
	 * @throws	AiChatException
	 */
	private function needNopCommerce()
	{
		if (!isModEnabled('nopcommerce')) {
			throw new AiChatException('The nopCommerce module is not enabled in Dolibarr');
		}
		$this->need('nopcommerce', 'read');
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function nopcommerceGuide(array $args)
	{
		$this->needNopCommerce();

		$file = dol_buildpath('/nopcommerce/doc/api.md');
		$text = is_readable($file) ? (string) file_get_contents($file) : '';
		$sections = array();
		foreach (preg_split('/^## /m', $text) as $i => $part) {
			$lines = explode("\n", $part, 2);
			$sections[$i == 0 ? 'Introduction' : trim($lines[0])] = trim(isset($lines[1]) ? $lines[1] : '');
		}

		if (!isset($args['section'])) {
			return array('introduction' => $sections['Introduction'], 'sections' => array_keys($sections));
		}
		if (!isset($sections[$args['section']])) {
			throw new AiChatException('Unknown section. Sections: '.implode(' | ', array_keys($sections)));
		}

		return array('section' => $args['section'], 'text' => $sections[$args['section']]);
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function nopcommerceStatus(array $args)
	{
		$this->needNopCommerce();
		dol_include_once('/nopcommerce/class/nopcommerceschema.class.php');

		$schema = new NopCommerceSchema($this->db);
		$health = $schema->check();

		$warehouses = array();
		foreach (array('source_warehouse' => 'NOPCOMMERCE_SOURCE_WAREHOUSE_ID', 'webshop_warehouse' => 'NOPCOMMERCE_WEBSHOP_WAREHOUSE_ID') as $key => $const) {
			$rows = $this->rows("SELECT rowid as warehouse_id, ref as warehouse FROM ".$this->db->prefix()."entrepot WHERE rowid = ".getDolGlobalInt($const));
			$warehouses[$key] = $rows ? $rows[0] : 'not configured';
		}

		$data = $warehouses + array('database_ok' => $health['ok'], 'database_missing' => $health['missing']);

		$data['transfers'] = $this->rows("SELECT status, COUNT(*) as transfers, MAX(date_synced) as last_synced FROM ".$this->db->prefix()."nopcommerce_transfer WHERE entity IN (".getEntity('nopcommercetransfer').") GROUP BY status ORDER BY status");
		foreach ($data['transfers'] as &$row) {
			$row['status'] = array_search((int) $row['status'], self::nopStatuses());
		}
		if ($health['ok']) {
			$orders = $this->rows("SELECT COUNT(*) as orders_received, MAX(date_creation) as last_order FROM ".$this->db->prefix()."nop_order_completed");
			$data += $orders[0];
		}

		return $data;
	}

	/**
	 * Status of a transfer, see NopCommerceTransfer.
	 *
	 * @return	array<string,int>
	 */
	private static function nopStatuses()
	{
		return array('draft' => 0, 'pending' => 1, 'synced' => 2, 'failed' => 3, 'canceled' => 9);
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function nopcommerceTransfers(array $args)
	{
		$this->needNopCommerce();

		$sql = "SELECT t.ref as transfer, t.status, t.date_creation as created, t.date_pulled as last_read_by_webshop, t.date_synced as synced, t.sync_attempts as attempts, t.sync_last_error as error, p.ref as product, p.label, l.qty as quantity, l.nop_product_id, l.sync_error as product_error";
		$sql .= " FROM ".$this->db->prefix()."nopcommerce_transfer as t";
		$sql .= " LEFT JOIN ".$this->db->prefix()."nopcommerce_transferline as l ON l.fk_nopcommercetransfer = t.rowid";
		$sql .= " LEFT JOIN ".$this->db->prefix()."product as p ON p.rowid = l.fk_product";
		$sql .= " WHERE t.entity IN (".getEntity('nopcommercetransfer').")";
		if (isset($args['status'])) {
			$sql .= " AND t.status = ".((int) self::nopStatuses()[$args['status']]);
		}
		$result = $this->limited($sql." ORDER BY t.rowid DESC, l.rowid", $args);
		foreach ($result['rows'] as &$row) {
			$row['status'] = array_search((int) $row['status'], self::nopStatuses());
		}

		return $result;
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function nopcommerceOrders(array $args)
	{
		$this->needNopCommerce();

		$sql = "SELECT o.nop_order_id as order_id, o.date_creation as received, p.ref as product, p.label, i.qty as quantity, i.qty_reversed as quantity_returned, i.nop_external_id as nop_product_id";
		$sql .= " FROM ".$this->db->prefix()."nop_order_completed as o";
		$sql .= " INNER JOIN ".$this->db->prefix()."nop_order_complete_items as i ON i.fk_nop_order_completed = o.rowid";
		$sql .= " LEFT JOIN ".$this->db->prefix()."product as p ON p.rowid = i.fk_product";
		$sql .= " WHERE 1 = 1".$this->periodSql('o.date_creation', $args);
		if (isset($args['order_id'])) {
			$sql .= " AND o.nop_order_id = ".((int) $args['order_id']);
		}

		return $this->limited($sql." ORDER BY o.rowid DESC, i.rowid", $args);
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function nopcommerceReadiness(array $args)
	{
		$this->needNopCommerce();
		dol_include_once('/nopcommerce/class/nopcommercereadiness.class.php');

		$readiness = new NopCommerceReadiness($this->db);
		$report = $readiness->report(100);
		if ($report === false) {
			throw new AiChatException('The report could not be built');
		}

		return $report;
	}

	/**
	 * @return	NopCommerceShop
	 * @throws	AiChatException
	 */
	private function shop()
	{
		$this->needNopCommerce();
		dol_include_once('/nopcommerce/class/nopcommerceshop.class.php');

		return new NopCommerceShop($this->db);
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function nopcommerceShopOrders(array $args)
	{
		$shop = $this->shop();
		$this->periodSql('d', $args);	// Checks the dates

		$args['limit'] = isset($args['limit']) ? min(max($args['limit'], 1), self::MAX_ROWS) : 50;
		$args['page'] = isset($args['page']) ? max($args['page'], 1) : 1;
		$answer = $shop->orders($args);
		if ($answer === false) {
			throw new AiChatException($shop->error);
		}

		foreach ($answer['orders'] as &$order) {
			foreach ($order['items'] as &$item) {
				$item['size'] = NopCommerceShop::describe($item['attributes']);
				unset($item['attributes']);
			}
			unset($item);
		}
		unset($order);

		return $answer + array('more_rows_exist' => $args['page'] * $args['limit'] < $answer['total']);
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function nopcommerceShopSales(array $args)
	{
		$shop = $this->shop();
		$this->periodSql('d', $args);	// Checks the dates

		$answer = $shop->sales(array('from' => $args['from'], 'to' => $args['to'], 'group_by' => $args['group_by']));
		if ($answer === false) {
			throw new AiChatException($shop->error);
		}

		$rows = array();
		foreach ($args['group_by'] == 'product' ? $answer['products'] : $answer['periods'] as $row) {
			$figures = $row['figures'];
			unset($row['figures']);
			if (isset($row['sizes'])) {
				$sizes = array();
				foreach ($row['sizes'] as $size) {
					$sizes[] = array('size' => NopCommerceShop::describe($size['attributes']), 'quantity' => $size['quantity'], 'net_amount' => $size['net_amount']);
				}
				unset($row['sizes']);
				$figures['sizes'] = $sizes;
			}
			$rows[] = $row + $figures;
		}
		// A year has 366 days, so the rows by day are not cut at the usual 50
		$limit = isset($args['limit']) ? min(max($args['limit'], 1), self::MAX_ROWS) : ($args['group_by'] == 'product' ? 50 : 400);

		return array(
			'currency' => $answer['currency'],
			'amounts' => 'with tax',
			'totals_of_period' => $answer['totals'],
			'rows' => array_slice($rows, 0, $limit),
			'more_rows_exist' => count($rows) > $limit,
		);
	}

	/**
	 * @param	array<string,mixed>	$args	Arguments
	 * @return	array<string,mixed>
	 * @throws	AiChatException
	 */
	private function nopcommerceShopStock(array $args)
	{
		$this->need('produit', 'lire');
		$this->need('stock', 'lire');

		$shop = $this->shop();
		$answer = $shop->stock();
		if ($answer === false) {
			throw new AiChatException($shop->error);
		}

		$rows = NopCommerceShop::filterStock($answer['rows'], isset($args['search']) ? $args['search'] : '', !empty($args['only_differences']));
		$totals = array('products' => count($rows), 'shop_units' => 0, 'dolibarr_webshop_units' => 0, 'products_that_differ' => 0);
		foreach ($rows as $row) {
			$totals['shop_units'] += (int) $row['shop_quantity'];
			$totals['dolibarr_webshop_units'] += (float) $row['dolibarr_webshop_quantity'];
			$totals['products_that_differ'] += ($row['differs'] ? 1 : 0);
		}
		$limit = isset($args['limit']) ? min(max($args['limit'], 1), self::MAX_ROWS) : 50;

		return array(
			'totals' => $totals,
			'rows' => array_slice($rows, 0, $limit),
			'more_rows_exist' => count($rows) > $limit,
			'all_products_read' => $answer['complete'],
		);
	}
}
