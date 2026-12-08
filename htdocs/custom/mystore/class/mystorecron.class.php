<?php
/* Copyright (C) 2026
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    htdocs/custom/mystore/class/mystorecron.class.php
 * \ingroup mystore
 * \brief   Scheduled jobs of the MyStore module.
 */

require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';

/**
 * Methods called by the Dolibarr cron module (llx_cronjob, jobtype 'method').
 *
 * Each public job method returns 0 on success and a non-zero value on error,
 * and leaves a human-readable summary in $this->output (or $this->error).
 */
class MyStoreCron
{
	/**
	 * @var DoliDB Database handler
	 */
	public $db;

	/**
	 * @var string Summary shown in the scheduled job "last output" field
	 */
	public $output = '';

	/**
	 * @var string Last error message
	 */
	public $error = '';

	/**
	 * @var string[] Error messages
	 */
	public $errors = array();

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
	 * POS Bind Store: link every product that has stock in the configured
	 * warehouses to the configured product category, so new products moved into
	 * a shop warehouse show up on the TakePOS terminal without manual tagging.
	 *
	 * Settings (MyStore setup page):
	 *  - MYSTORE_POSBIND_CATEGORY   product category id
	 *  - MYSTORE_POSBIND_WAREHOUSES comma-separated warehouse ids
	 *
	 * Only adds links. Existing categories of a product are never removed.
	 *
	 * @return int 0 if OK, <>0 if KO
	 */
	public function posBindStore()
	{
		global $langs;

		$langs->load('mystore@mystore');

		$categoryId = getDolGlobalInt('MYSTORE_POSBIND_CATEGORY');
		$warehouseIds = array();
		foreach (explode(',', getDolGlobalString('MYSTORE_POSBIND_WAREHOUSES')) as $id) {
			if ((int) $id > 0) {
				$warehouseIds[] = (int) $id;
			}
		}

		if ($categoryId <= 0 || empty($warehouseIds)) {
			// Not configured yet: nothing to do, but not a failure either.
			$this->output = $langs->trans('MyStorePosBindNotConfigured');
			return 0;
		}

		$category = new Categorie($this->db);
		// Categorie::$type holds the numeric type id from llx_categorie.type.
		if ($category->fetch($categoryId) <= 0 || (int) $category->type !== (int) $category->MAP_ID[Categorie::TYPE_PRODUCT]) {
			$this->error = $langs->trans('MyStorePosBindCategoryNotFound', $categoryId);
			$this->errors[] = $this->error;
			return -1;
		}

		// Products with positive stock in one of the warehouses that are not yet
		// linked to the category.
		$sql = "SELECT DISTINCT ps.fk_product";
		$sql .= " FROM ".MAIN_DB_PREFIX."product_stock AS ps";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."product AS p ON p.rowid = ps.fk_product";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."categorie_product AS cp";
		$sql .= " ON cp.fk_product = ps.fk_product AND cp.fk_categorie = ".((int) $categoryId);
		$sql .= " WHERE ps.fk_entrepot IN (".$this->db->sanitize(implode(',', $warehouseIds)).")";
		$sql .= " AND ps.reel > 0";
		$sql .= " AND p.entity IN (".getEntity('product').")";
		$sql .= " AND cp.fk_product IS NULL";
		$sql .= " ORDER BY ps.fk_product ASC";

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			$this->errors[] = $this->error;
			return -1;
		}

		$productIds = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$productIds[] = (int) $obj->fk_product;
		}
		$this->db->free($resql);

		$linked = 0;
		foreach ($productIds as $productId) {
			$product = new Product($this->db);
			if ($product->fetch($productId) <= 0) {
				$this->errors[] = 'Product '.$productId.': '.$product->error;
				continue;
			}

			// add_type() runs in its own transaction and fires CATEGORY_MODIFY.
			$result = $category->add_type($product, Categorie::TYPE_PRODUCT);
			if ($result > 0) {
				$linked++;
			} else {
				$this->errors[] = $product->ref.': '.$category->error;
			}
		}

		$this->output = $langs->trans('MyStorePosBindDone', $linked, $category->label);

		if (!empty($this->errors)) {
			$this->error = implode("\n", $this->errors);
			$this->output .= "\n".$this->error;
			return -1;
		}

		return 0;
	}
}
