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
 * \file		htdocs/custom/listdesign/ajax/pos.php
 * \ingroup		listdesign
 * \brief		Read-only data for the new look of the POS: "All products" page, tile details and product count
 */

if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}
if (!defined('NOBROWSERNOTIF')) {
	define('NOBROWSERNOTIF', '1');
}

require '../../../main.inc.php';
/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var HookManager $hookmanager
 * @var Translate $langs
 * @var User $user
 */
require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
dol_include_once('/listdesign/lib/listdesign_pos.lib.php');

$action = GETPOST('action', 'aZ09');
$category = GETPOST('category', 'aZ09');
$limit = GETPOSTINT('limit');
$offset = max(0, GETPOSTINT('offset'));

// Same check as takepos/ajax/ajax.php
if (!isModEnabled('takepos') || !$user->hasRight('takepos', 'run')) {
	accessforbidden();
}

$hookmanager->initHooks(array('takeposproductsearch'));


/*
 * View
 */

top_httphead('application/json');

$terminal = empty($_SESSION['takeposterminal']) ? '' : $_SESSION['takeposterminal'];

/**
 * Build the FROM and WHERE of the products shown on the POS.
 *
 * @param	int		$categoryid		Category id, 0 for all products of the POS (all categories under the root category, like the search of core)
 * @param	string	$terminal		Terminal
 * @return	string					SQL
 */
function listdesignPosProductsSql($categoryid, $terminal)
{
	global $db, $hookmanager;

	$sql = " FROM ".MAIN_DB_PREFIX."product as p";
	$sql .= " WHERE p.entity IN (".getEntity('product').")";
	$sql .= " AND p.tosell = 1";

	$ids = array();
	if ($categoryid > 0) {
		$ids[] = $categoryid;
	} elseif (getDolGlobalInt('TAKEPOS_ROOT_CATEGORY_ID') > 0) {
		$categstatic = new Categorie($db);
		$tree = $categstatic->get_full_arbo('product', getDolGlobalInt('TAKEPOS_ROOT_CATEGORY_ID'), 1);
		foreach ((is_array($tree) ? $tree : array()) as $val) {
			$ids[] = (int) $val['id'];
		}
	}
	if (!empty($ids)) {
		$sql .= " AND EXISTS (SELECT cp.fk_product FROM ".MAIN_DB_PREFIX."categorie_product as cp";
		$sql .= " WHERE cp.fk_product = p.rowid AND cp.fk_categorie IN (".$db->sanitize(implode(',', $ids))."))";
	}

	if (getDolGlobalInt('TAKEPOS_PRODUCT_IN_STOCK') == 1) {
		$sql .= " AND (EXISTS (SELECT ps.rowid FROM ".MAIN_DB_PREFIX."product_stock as ps WHERE ps.fk_product = p.rowid";
		$sql .= " AND ps.fk_entrepot = ".((int) getDolGlobalInt('CASHDESK_ID_WAREHOUSE'.$terminal))." AND ps.reel > 0)";
		if (getDolGlobalInt('PRODUIT_SOUSPRODUITS')) {
			// Virtual products are always shown, like in core
			$sql .= " OR EXISTS (SELECT pa.rowid FROM ".MAIN_DB_PREFIX."product_association as pa WHERE pa.fk_product_pere = p.rowid)";
		}
		$sql .= ")";
	}

	// Same hook as the product search of core
	$parameters = array();
	$reshook = $hookmanager->executeHooks('printFieldListWhere', $parameters);
	if ($reshook >= 0) {
		$sql .= $hookmanager->resPrint;
	}

	return $sql;
}

if ($action == 'getProducts') {
	// Same answer as action getProducts of takepos/ajax/ajax.php, for all products
	$pricelevel = 1;
	if (GETPOSTINT('thirdpartyid') > 0) {
		$thirdparty = new Societe($db);
		if ($thirdparty->fetch(GETPOSTINT('thirdpartyid')) > 0) {
			$pricelevel = $thirdparty->price_level;
		}
	}

	$sortfield = getDolGlobalString('TAKEPOS_SORTPRODUCTFIELD');
	if (!in_array($sortfield, array('rowid', 'ref', 'label', 'datec', 'tms'))) {
		$sortfield = 'rowid';
	}

	$sql = "SELECT p.rowid".listdesignPosProductsSql(0, $terminal);
	$sql .= $db->order('p.'.$sortfield.($sortfield == 'rowid' ? '' : ',p.rowid'), 'ASC'.($sortfield == 'rowid' ? '' : ',ASC'));
	if ($limit > 0 || $offset > 0) {
		$sql .= $db->plimit($limit + 1, $offset);	// +1 like Categorie::getObjectsInCateg()
	}

	$res = array();
	$resql = $db->query($sql);
	if ($resql) {
		while ($obj = $db->fetch_object($resql)) {
			$prod = new Product($db);
			if ($prod->fetch($obj->rowid) <= 0) {
				continue;
			}
			unset($prod->fields);
			unset($prod->db);

			$prod->price_formated = price(price2num(empty($prod->multiprices[$pricelevel]) ? $prod->price : $prod->multiprices[$pricelevel], 'MT'), 1, $langs, 1, -1, -1, $conf->currency);
			$prod->price_ttc_formated = price(price2num(empty($prod->multiprices_ttc[$pricelevel]) ? $prod->price_ttc : $prod->multiprices_ttc[$pricelevel], 'MT'), 1, $langs, 1, -1, -1, $conf->currency);

			$res[] = $prod;
		}
	}
	echo json_encode($res);
} elseif ($action == 'info') {
	// Size, photo and stock of the products of a page, photo of the subcategories, number of products of the open category
	$result = array('products' => array(), 'categories' => array(), 'total' => null);

	$ids = array_slice(array_filter(array_map('intval', explode(',', GETPOST('ids', 'intcomma')))), 0, 200);
	$sizes = listdesignPosSizes($db, $ids);
	$stocks = listdesignPosStocks($db, $ids, getDolGlobalInt('CASHDESK_ID_WAREHOUSE'.$terminal));
	foreach ($ids as $id) {
		$prod = new Product($db);
		if ($prod->fetch($id) <= 0) {
			continue;
		}
		$dir = $conf->product->multidir_output[$prod->entity ?? $conf->entity] ?? '';
		$result['products'][$id] = array(
			'size' => $sizes[$id] ?? '',
			'photo' => ($dir && $prod->is_photo_available($dir)) ? 1 : 0,
			'stock' => $stocks[$id] ?? null,
		);
	}

	$categids = array_slice(array_filter(array_map('intval', explode(',', GETPOST('categids', 'intcomma')))), 0, 200);
	foreach ($categids as $id) {
		$categ = new Categorie($db);
		if ($categ->fetch($id) <= 0) {
			continue;
		}
		$dir = $conf->categorie->multidir_output[$categ->entity ?? $conf->entity] ?? '';
		$result['categories'][$id] = array('photo' => ($dir && $categ->isAnyPhotoAvailable($dir)) ? 1 : 0);
	}

	if ($category == 'posmall' || (int) $category > 0) {
		$resql = $db->query("SELECT COUNT(p.rowid) as nb".listdesignPosProductsSql((int) $category, $terminal));
		if ($resql) {
			$obj = $db->fetch_object($resql);
			$result['total'] = (int) $obj->nb;
		}
	}
	echo json_encode($result);
} else {
	echo json_encode(array());
}

$db->close();
