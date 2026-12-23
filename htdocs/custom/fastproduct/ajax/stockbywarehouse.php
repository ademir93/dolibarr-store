<?php
/* Copyright (C) 2026		MyStore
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
 * \file        htdocs/custom/fastproduct/ajax/stockbywarehouse.php
 * \ingroup     fastproduct
 * \brief       HTML content of the popup showing the stock of each variant in each warehouse. Read only.
 */

if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}

// Load Dolibarr environment
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include str_replace("..", "", $_SERVER["CONTEXT_DOCUMENT_ROOT"])."/main.inc.php";
}
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
dol_include_once('/fastproduct/lib/fastproduct.lib.php');

$langs->loadLangs(array('products', 'stocks', 'errors', 'fastproduct@fastproduct'));

$id = GETPOSTINT('id');

// Security check
if (!isModEnabled('fastproduct') || !isModEnabled('stock') || !$user->hasRight('stock', 'lire') || $id <= 0) {
	accessforbidden('', 0, 0);
}
restrictedArea($user, 'produit|service', $id, 'product&product');


/*
 * View
 */

top_httphead();

$parent = new Product($db);
$rows = -1;
$stock = -1;
if ($parent->fetch($id) > 0) {
	if (isModEnabled('variants')) {
		$rows = fastproductGetRows($db, $parent);
	} else {
		$rows = array((int) $parent->id => array('product' => $parent, 'comb' => null, 'label' => (string) $parent->label));
	}
}
if (is_array($rows)) {
	// The parent can hold stock of its own. Without its row, that stock would be hidden.
	$stock = fastproductGetStockByWarehouse($db, array_merge(array((int) $parent->id), array_keys($rows)));
	if (is_array($stock) && !isset($rows[(int) $parent->id]) && !empty($stock['qty'][(int) $parent->id])) {
		$rows[(int) $parent->id] = array('product' => $parent, 'comb' => null, 'label' => (string) $parent->label);
	}
}

print '<div class="fastproduct-stock" data-title="'.dol_escape_htmltag($parent->ref.($parent->label != $parent->ref ? ' - '.$parent->label : '')).'">';

if (!is_array($rows) || !is_array($stock)) {
	print '<div class="error">'.$langs->trans('Error').'</div>';
} else {
	$totals = array_fill_keys(array_keys($stock['warehouses']), 0.0);

	// The values in data-value are used to sort the rows
	print '<div class="div-table-responsive-no-min">';
	print '<table class="noborder centpercent">';
	print '<thead><tr class="liste_titre">';
	print '<th><a href="#" class="fastproduct-sort">'.$langs->trans('QuickCreateVariant').'</a></th>';
	foreach ($stock['warehouses'] as $name) {
		print '<th class="right"><a href="#" class="fastproduct-sort">'.dol_escape_htmltag($name).'</a></th>';
	}
	print '<th class="right"><a href="#" class="fastproduct-sort">'.$langs->trans('Total').'</a></th>';
	print '</tr></thead>';

	print '<tbody>';
	$position = 0;
	foreach ($rows as $productid => $row) {
		$rowtotal = 0.0;
		print '<tr class="oddeven">';
		print '<td data-value="'.($position++).'">'.dol_escape_htmltag($row['label']);
		print '<br><a class="opacitymedium small" href="'.DOL_URL_ROOT.'/product/stock/product.php?id='.((int) $productid).'">'.dol_escape_htmltag($row['product']->ref).'</a></td>';
		foreach ($stock['warehouses'] as $warehouseid => $name) {
			$qty = isset($stock['qty'][$productid][$warehouseid]) ? $stock['qty'][$productid][$warehouseid] : 0.0;
			$rowtotal += $qty;
			$totals[$warehouseid] += $qty;
			print '<td class="right'.($qty == 0 ? ' opacitymedium' : '').'" data-value="'.price2num($qty, 'MS').'">'.price(price2num($qty, 'MS'), 0, $langs, 1, 0).'</td>';
		}
		print '<td class="right" data-value="'.price2num($rowtotal, 'MS').'"><strong>'.price(price2num($rowtotal, 'MS'), 0, $langs, 1, 0).'</strong></td>';
		print '</tr>';
	}
	print '</tbody>';

	print '<tfoot><tr class="liste_total">';
	print '<td>'.$langs->trans('Total').'</td>';
	foreach ($totals as $total) {
		print '<td class="right">'.price(price2num($total, 'MS'), 0, $langs, 1, 0).'</td>';
	}
	print '<td class="right">'.price(price2num(array_sum($totals), 'MS'), 0, $langs, 1, 0).'</td>';
	print '</tr></tfoot>';
	print '</table>';
	print '</div>';
}

print '</div>';

$db->close();
