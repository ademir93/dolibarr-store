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
 * \file    htdocs/custom/dolishopify/class/shopifylink.class.php
 * \ingroup dolishopify
 * \brief   CRUD for llx_dolishopify_link: Dolibarr object <-> Shopify gid, dirty flag helpers.
 *
 * Rows are plain associative arrays (keys = column names).
 */
class ShopifyLink
{
	const TYPE_PRODUCT = 'product';
	const TYPE_VARIANT = 'variant';
	const TYPE_CATEGORY = 'category';
	const TYPE_ATTRIBUTE = 'attribute';
	const TYPE_ATTRVALUE = 'attrvalue';

	const DIRTY_DATA = 1;
	const DIRTY_STOCK = 2;
	const DIRTY_CATEGORY = 4;

	/** Prefix of the placeholder gid of an object that exists in Dolibarr only (decision 2) */
	const NEW_GID_PREFIX = 'new:';

	/** @var DoliDB */
	protected $db;

	/** @var int */
	protected $entity;

	/** @var string */
	public $error = '';

	/**
	 * @param DoliDB   $db     Database
	 * @param int|null $entity Entity (default: current)
	 */
	public function __construct($db, $entity = null)
	{
		global $conf;
		$this->db = $db;
		$this->entity = $entity === null ? (int) $conf->entity : (int) $entity;
	}

	/**
	 * @return string
	 */
	protected function table()
	{
		return MAIN_DB_PREFIX.'dolishopify_link';
	}

	/**
	 * Run a SELECT and return all rows.
	 *
	 * @param  string $where SQL condition (already escaped)
	 * @param  string $tail  ORDER BY / LIMIT
	 * @return array<int,array<string,mixed>>
	 */
	protected function select($where, $tail = '')
	{
		$rows = array();
		$sql = "SELECT * FROM ".$this->table()." WHERE entity = ".$this->entity." AND ".$where." ".$tail;
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return $rows;
		}
		while ($obj = $this->db->fetch_object($resql)) {
			$rows[] = (array) $obj;
		}
		$this->db->free($resql);
		return $rows;
	}

	/**
	 * @param  string $type     Object type
	 * @param  int    $fkObject Dolibarr id
	 * @return array<string,mixed>|null
	 */
	public function fetchByObject($type, $fkObject)
	{
		$rows = $this->select("object_type = '".$this->db->escape($type)."' AND fk_object = ".((int) $fkObject), 'LIMIT 1');
		return $rows ? $rows[0] : null;
	}

	/**
	 * @param  string $type Object type
	 * @param  string $gid  Shopify gid
	 * @return array<string,mixed>|null
	 */
	public function fetchByGid($type, $gid)
	{
		$rows = $this->select("object_type = '".$this->db->escape($type)."' AND shopify_gid = '".$this->db->escape($gid)."'", 'LIMIT 1');
		return $rows ? $rows[0] : null;
	}

	/**
	 * All links of one type.
	 *
	 * @param  string $type Object type
	 * @return array<int,array<string,mixed>>
	 */
	public function listByType($type)
	{
		return $this->select("object_type = '".$this->db->escape($type)."'", 'ORDER BY rowid');
	}

	/**
	 * Create a link. Fields: object_type, fk_object, shopify_gid + any optional column.
	 *
	 * @param  array<string,mixed> $data Row
	 * @return int                       rowid, <= 0 on error
	 */
	public function create(array $data)
	{
		$cols = array('entity' => $this->entity);
		foreach (self::columns() as $c) {
			if (array_key_exists($c, $data)) {
				$cols[$c] = $data[$c];
			}
		}
		$names = array();
		$values = array();
		foreach ($cols as $name => $value) {
			$names[] = $name;
			$values[] = $this->sqlValue($name, $value);
		}
		$sql = "INSERT INTO ".$this->table()." (".implode(', ', $names).") VALUES (".implode(', ', $values).")";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		return (int) $this->db->last_insert_id($this->table());
	}

	/**
	 * Update columns of a link.
	 *
	 * @param  int                 $rowid Link id
	 * @param  array<string,mixed> $data  Columns to change
	 * @return bool
	 */
	public function update($rowid, array $data)
	{
		$sets = array();
		foreach (self::columns() as $c) {
			if (array_key_exists($c, $data)) {
				$sets[] = $c." = ".$this->sqlValue($c, $data[$c]);
			}
		}
		if (!$sets) {
			return true;
		}
		$sql = "UPDATE ".$this->table()." SET ".implode(', ', $sets)." WHERE rowid = ".((int) $rowid)." AND entity = ".$this->entity;
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return false;
		}
		return true;
	}

	/**
	 * @param  int $rowid Link id
	 * @return bool
	 */
	public function delete($rowid)
	{
		$sql = "DELETE FROM ".$this->table()." WHERE rowid = ".((int) $rowid)." AND entity = ".$this->entity;
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return false;
		}
		return true;
	}

	/**
	 * Set dirty bits on a link (OR with existing bits). Does nothing when no link exists.
	 *
	 * @param  string $type     Object type
	 * @param  int    $fkObject Dolibarr id
	 * @param  int    $mask     DIRTY_* bits
	 * @return bool             True if a link was marked
	 */
	public function setDirty($type, $fkObject, $mask)
	{
		$sql = "UPDATE ".$this->table()." SET dirty = 1, dirty_fields = (dirty_fields | ".((int) $mask).")";
		$sql .= " WHERE entity = ".$this->entity." AND object_type = '".$this->db->escape($type)."' AND fk_object = ".((int) $fkObject);
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return false;
		}
		return $this->db->affected_rows($this->db) > 0;
	}

	/**
	 * Clear dirty bits. dirty goes to 0 when no bit is left.
	 *
	 * @param  int $rowid Link id
	 * @param  int $mask  Bits to clear (default: all)
	 * @return bool
	 */
	public function clearDirty($rowid, $mask = 7)
	{
		$sql = "UPDATE ".$this->table()." SET dirty_fields = (dirty_fields & ~".((int) $mask)."),";
		$sql .= " dirty = IF((dirty_fields & ~".((int) $mask).") = 0, 0, 1)";
		$sql .= " WHERE rowid = ".((int) $rowid)." AND entity = ".$this->entity;
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return false;
		}
		return true;
	}

	/**
	 * List dirty rows, oldest change first.
	 *
	 * @param  string|null $type  Object type filter
	 * @param  int         $mask  Only rows with one of these bits (0 = any)
	 * @param  int         $limit Max rows
	 * @return array<int,array<string,mixed>>
	 */
	public function listDirty($type = null, $mask = 0, $limit = 50)
	{
		$where = "dirty = 1";
		if ($type !== null) {
			$where .= " AND object_type = '".$this->db->escape($type)."'";
		}
		if ($mask > 0) {
			$where .= " AND (dirty_fields & ".((int) $mask).") <> 0";
		}
		// Rows in error go last: an unchanged error does not move tms, and they must not block the queue
		return $this->select($where, "ORDER BY (last_error IS NOT NULL) ASC, tms ASC, rowid ASC LIMIT ".max(1, (int) $limit));
	}

	/**
	 * Products and variants whose last sync failed.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function listErrors()
	{
		$out = array();
		foreach (array(self::TYPE_PRODUCT, self::TYPE_VARIANT) as $type) {
			foreach ($this->listByType($type) as $row) {
				if ((string) ($row['last_error'] ?? '') !== '') {
					$out[] = $row;
				}
			}
		}
		return $out;
	}

	/**
	 * Mark every link in error dirty again, so the next run retries the push.
	 * last_error stays until the push succeeds.
	 *
	 * @return int Number of links marked
	 */
	public function retryErrors()
	{
		$rows = $this->listErrors();
		foreach ($rows as $row) {
			$mask = $row['object_type'] === self::TYPE_VARIANT ? self::DIRTY_STOCK : (self::DIRTY_DATA | self::DIRTY_CATEGORY);
			$this->setDirty($row['object_type'], (int) $row['fk_object'], $mask);
		}
		return count($rows);
	}

	/**
	 * Placeholder gid of a link row for an object not yet created in Shopify.
	 *
	 * @param  string $type     Object type
	 * @param  int    $fkObject Dolibarr id
	 * @return string
	 */
	public static function newGid($type, $fkObject)
	{
		return self::NEW_GID_PREFIX.$type.':'.((int) $fkObject);
	}

	/**
	 * @param  string $gid Shopify gid or placeholder
	 * @return bool        True when the object does not exist in Shopify yet
	 */
	public static function isNewGid($gid)
	{
		return strpos((string) $gid, self::NEW_GID_PREFIX) === 0;
	}

	/**
	 * @return string[]
	 */
	public static function columns()
	{
		return array('object_type', 'fk_object', 'shopify_gid', 'shopify_inventory_item_gid', 'shopify_updated_at', 'dirty', 'dirty_fields',
			'last_pushed_at', 'last_pulled_at', 'last_error', 'last_stock_qty', 'is_smart');
	}

	/**
	 * @param  string $name  Column
	 * @param  mixed  $value Value
	 * @return string        SQL literal
	 */
	protected function sqlValue($name, $value)
	{
		if ($value === null) {
			return 'NULL';
		}
		if (in_array($name, array('entity', 'fk_object', 'dirty', 'dirty_fields', 'is_smart'), true)) {
			return (string) ((int) $value);
		}
		if ($name === 'last_stock_qty') {
			return (string) ((float) $value);
		}
		if (in_array($name, array('shopify_updated_at', 'last_pushed_at', 'last_pulled_at'), true)) {
			return "'".$this->db->idate(is_numeric($value) ? (int) $value : strtotime((string) $value))."'";
		}
		return "'".$this->db->escape((string) $value)."'";
	}
}
