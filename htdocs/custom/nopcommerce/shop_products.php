<?php
/* Copyright (C) 2026 Demir Agovic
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
 * \file    htdocs/custom/nopcommerce/shop_products.php
 * \ingroup nopcommerce
 * \brief   Products of the webshop with their stock, next to the stock in Dolibarr.
 */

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

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once './class/nopcommerceshop.class.php';
require_once './lib/nopcommerce.lib.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array("products", "stocks", "nopcommerce@nopcommerce"));

// Parameters
$search_product = trim(GETPOST('search_product', 'alphanohtml'));
$search_differs = GETPOSTINT('search_differs');

$limit = GETPOSTINT('limit') ? GETPOSTINT('limit') : $conf->liste_limit;
$limit = min(max($limit, 1), NopCommerceShop::PAGE_SIZE);
$page = GETPOSTISSET('pageplusone') ? (GETPOSTINT('pageplusone') - 1) : GETPOSTINT("page");
$removefilter = GETPOST('button_removefilter_x', 'alpha') || GETPOST('button_removefilter.x', 'alpha') || GETPOST('button_removefilter', 'alpha');
if ($page < 0 || $removefilter || GETPOST('button_search_x', 'alpha') || GETPOST('button_search.x', 'alpha') || GETPOST('button_search', 'alpha')) {
	$page = 0;
}

// Purge search criteria
if ($removefilter) {
	$search_product = '';
	$search_differs = 0;
}

// Access control
if (!isModEnabled('nopcommerce')) {
	accessforbidden();
}
if (!$user->hasRight('nopcommerce', 'read')) {
	accessforbidden();
}
// The page shows the stock of Dolibarr too
if (!$user->hasRight('produit', 'lire') || !$user->hasRight('stock', 'lire')) {
	accessforbidden();
}


/*
 * View
 */

/**
 * Cells with the quantities of one product or size
 *
 * @param	array<string,mixed>	$row		Row or size of NopCommerceShop::stock()
 * @param	float|null			$difference	Webshop minus Dolibarr, null when it is not known
 * @return	string
 */
function nopcommerceShopQuantityCells($row, $difference)
{
	$html = '';
	foreach (array('shop_quantity', 'dolibarr_webshop_quantity', 'dolibarr_other_quantity') as $name) {
		$html .= '<td class="right">'.($row[$name] === null ? '<span class="opacitymedium">-</span>' : price2num($row[$name], 'MS')).'</td>';
	}
	$html .= '<td class="right">'.($difference ? '<span class="warning">'.($difference > 0 ? '+' : '').price2num($difference, 'MS').'</span>' : '').'</td>';

	return $html;
}

$form = new Form($db);

$title = $langs->trans("NopCommerceShopProducts");
llxHeader('', $title, '', '', 0, 0, '', '', '', 'mod-nopcommerce page-shop_products');

$shop = new NopCommerceShop($db);
$answer = $shop->stock();
$rows = $answer === false ? array() : NopCommerceShop::filterStock($answer['rows'], $search_product, $search_differs > 0);
$total = count($rows);
if ($page * $limit >= $total) {
	$page = 0;
}
$rows = array_slice($rows, $page * $limit, $limit);

$param = '&limit='.$limit;
$param .= $search_product !== '' ? '&search_product='.urlencode($search_product) : '';
$param .= $search_differs > 0 ? '&search_differs=1' : '';

print '<form method="POST" id="searchFormList" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="list">';

$num = count($rows) + (($page + 1) * $limit < $total ? 1 : 0);
print_barre_liste($title, $page, $_SERVER["PHP_SELF"], $param, '', '', '', $num, $total, 'product', 0, '', '', $limit, 0, 0, 1);

print '<div class="opacitymedium justify">'.$langs->trans("NopCommerceShopProductsHint").'</div><br>';
if ($answer === false) {
	print nopcommerceShopError($shop);
} elseif (!$answer['complete']) {
	print info_admin($langs->trans("NopCommerceShopProductsCut"), 0, 0, 'warning');
}

print '<div class="div-table-responsive">';
print '<table class="tagtable nobottomiftotal liste">';

// Filter row
print '<tr class="liste_titre_filter">';
print '<td class="liste_titre" colspan="2"><input type="text" class="flat maxwidth200" name="search_product" placeholder="'.dol_escape_htmltag($langs->trans("NopCommerceShopSearchProduct")).'" value="'.dol_escape_htmltag($search_product).'"></td>';
print '<td class="liste_titre" colspan="4"></td>';
print '<td class="liste_titre right">'.$form->selectarray('search_differs', array(1 => $langs->trans("NopCommerceShopOnlyDifferences")), $search_differs, 1, 0, 0, '', 0, 0, 0, '', 'maxwidth125').'</td>';
print '<td class="liste_titre center maxwidthsearch">'.$form->showFilterButtons().'</td>';
print '</tr>';

// Title row. Ordered by name.
print '<tr class="liste_titre">';
print '<td>'.$langs->trans("Product").'</td>';
print '<td>'.$langs->trans("Ref").'</td>';
print '<td class="center">'.$langs->trans("NopCommerceShopInShop").'</td>';
print '<td class="right">'.$langs->trans("NopCommerceShopQuantity").'</td>';
print '<td class="right">'.$langs->trans("NopCommerceShopDolibarrQuantity").'</td>';
print '<td class="right">'.$langs->trans("NopCommerceShopOtherQuantity").'</td>';
print '<td class="right">'.$langs->trans("NopCommerceShopDifference").'</td>';
print '<td></td>';
print '</tr>';

foreach ($rows as $row) {
	$ref = dol_escape_htmltag($row['ref']);
	if ($row['dolibarr_product_id']) {
		$ref = '<a href="'.DOL_URL_ROOT.'/product/card.php?id='.((int) $row['dolibarr_product_id']).'">'.img_picto('', 'product', 'class="pictofixedwidth"').$ref.'</a>';
	}
	if (!$row['in_shop']) {
		$state = 'NopCommerceShopNotInShop';
	} else {
		$state = $row['published'] ? 'NopCommerceShopPublished' : 'NopCommerceShopUnpublished';
	}
	// Without a product on the other side there is nothing to compare, except stock that has no product in the webshop
	$difference = null;
	if ($row['linked'] ? $row['shop_quantity'] !== null : !$row['in_shop']) {
		$difference = (float) $row['shop_quantity'] - (float) $row['dolibarr_webshop_quantity'];
	}

	print '<tr class="oddeven">';
	print '<td class="minwidth200"><strong>'.dol_escape_htmltag($row['product']).'</strong></td>';
	print '<td class="nowraponall">'.$ref.'</td>';
	print '<td class="center nowraponall">'.$langs->trans($state).($row['in_shop'] && !$row['linked'] ? '<br><span class="opacitymedium small">'.$langs->trans("NopCommerceShopNotLinked").'</span>' : '').'</td>';
	print nopcommerceShopQuantityCells($row, $difference);
	print '<td></td>';
	print '</tr>';

	foreach ($row['sizes'] as $size) {
		print '<tr class="oddeven">';
		print '<td class="paddingleft2imp" colspan="3"><span class="paddingleft">&nbsp; &nbsp;'.dol_escape_htmltag($size['size']).'</span></td>';
		print nopcommerceShopQuantityCells($size, $row['linked'] || !$row['in_shop'] ? $size['difference'] : null);
		print '<td></td>';
		print '</tr>';
	}
}

if ($answer !== false && !$rows) {
	print '<tr><td colspan="8"><span class="opacitymedium">'.$langs->trans("NoRecordFound").'</span></td></tr>';
}

print '</table>';
print '</div>';
print '</form>';

llxFooter();
$db->close();
