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
 * \file		htdocs/custom/listdesign/lib/listdesign_pos.lib.php
 * \ingroup		listdesign
 * \brief		Functions of the new look of the POS
 */

/**
 * Get the size of products from their variant attributes.
 * The attribute that holds the size has no flag in Dolibarr, so the value itself tells if it is a size.
 *
 * @param	DoliDB	$db		Database handler
 * @param	int[]	$ids	Product ids
 * @return	array<int,string>	Size by product id. No entry for a product without size
 */
function listdesignPosSizes($db, $ids)
{
	$sizes = array();
	$ids = array_filter(array_map('intval', $ids));
	if (empty($ids) || !isModEnabled('variants')) {
		return $sizes;
	}

	$sql = "SELECT c.fk_product_child, v.value";
	$sql .= " FROM ".MAIN_DB_PREFIX."product_attribute_combination as c";
	$sql .= " INNER JOIN ".MAIN_DB_PREFIX."product_attribute_combination2val as cv ON cv.fk_prod_combination = c.rowid";
	$sql .= " INNER JOIN ".MAIN_DB_PREFIX."product_attribute_value as v ON v.rowid = cv.fk_prod_attr_val";
	$sql .= " WHERE c.fk_product_child IN (".$db->sanitize(implode(',', $ids)).")";
	$sql .= " AND c.entity IN (".getEntity('product').")";
	$resql = $db->query($sql);
	if ($resql) {
		while ($obj = $db->fetch_object($resql)) {
			$value = trim($obj->value);
			if (preg_match('/^(XXS|XS|S|M|L|X{1,4}L|\dXL|[2-6]\d)$/i', $value)) {
				$sizes[(int) $obj->fk_product_child] = strtoupper($value);
			}
		}
		$db->free($resql);
	}

	return $sizes;
}

/**
 * Physical stock of products in the warehouse of the terminal, the one a sale takes the products from.
 *
 * @param	DoliDB		$db				Database handler
 * @param	int[]		$ids			Product ids
 * @param	int			$warehouseid	Warehouse of the terminal, 0 for the total of all warehouses
 * @return	array<int,float>			Stock per product id. Services, kits and products without stock management are left out
 */
function listdesignPosStocks($db, $ids, $warehouseid)
{
	$stocks = array();
	$ids = array_filter(array_map('intval', $ids));
	if (empty($ids) || !isModEnabled('stock')) {
		return $stocks;
	}

	$sql = "SELECT p.rowid, SUM(ps.reel) as reel";
	$sql .= " FROM ".MAIN_DB_PREFIX."product as p";
	$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."product_stock as ps ON ps.fk_product = p.rowid";
	if ($warehouseid > 0) {
		$sql .= " AND ps.fk_entrepot = ".((int) $warehouseid);
	}
	$sql .= " WHERE p.rowid IN (".$db->sanitize(implode(',', $ids)).")";
	$sql .= " AND p.stockable_product = 1";
	if (!getDolGlobalInt('STOCK_SUPPORTS_SERVICES')) {
		$sql .= " AND p.fk_product_type = 0";
	}
	if (getDolGlobalInt('PRODUIT_SOUSPRODUITS')) {
		$sql .= " AND NOT EXISTS (SELECT pa.rowid FROM ".MAIN_DB_PREFIX."product_association as pa WHERE pa.fk_product_pere = p.rowid)";
	}
	$sql .= " GROUP BY p.rowid";

	$resql = $db->query($sql);
	if ($resql) {
		while ($obj = $db->fetch_object($resql)) {
			$stocks[(int) $obj->rowid] = (float) price2num((float) $obj->reel, 'MS');
		}
	}
	return $stocks;
}
