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
 * \file    htdocs/custom/nopcommerce/shop_sales.php
 * \ingroup nopcommerce
 * \brief   Sales of the webshop in a period: paid orders minus returns.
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

$langs->loadLangs(array("products", "orders", "nopcommerce@nopcommerce"));

// Parameters. Without dates: this month until today.
$search_from = nopcommerceShopDate('search_from');
$search_to = nopcommerceShopDate('search_to');
if ($search_from === '') {
	$search_from = dol_print_date(dol_now(), '%Y-%m-01', 'tzserver');
}
if ($search_to === '') {
	$search_to = dol_print_date(dol_now(), '%Y-%m-%d', 'tzserver');
}
$groups = array(
	'product' => $langs->trans("NopCommerceShopByProduct"),
	'day' => $langs->trans("NopCommerceShopByDay"),
	'month' => $langs->trans("NopCommerceShopByMonth"),
);
$group_by = GETPOST('group_by', 'aZ09');
if (!isset($groups[$group_by])) {
	$group_by = 'product';
}

// Access control
if (!isModEnabled('nopcommerce')) {
	accessforbidden();
}
if (!$user->hasRight('nopcommerce', 'read')) {
	accessforbidden();
}


/*
 * View
 */

$form = new Form($db);

$title = $langs->trans("NopCommerceShopSales");
llxHeader('', $title, '', '', 0, 0, '', '', '', 'mod-nopcommerce page-shop_sales');

$shop = new NopCommerceShop($db);
$answer = $shop->sales(array('from' => $search_from, 'to' => $search_to, 'group_by' => $group_by));

/**
 * Cells with the figures of one row
 *
 * @param	array<string,int|float>	$figures	Figures sent by the webshop
 * @param	string					$currency	Currency code
 * @return	string
 */
function nopcommerceShopFigureCells($figures, $currency)
{
	global $langs;

	$html = '';
	foreach (array('orders', 'quantity_sold', 'quantity_returned', 'quantity') as $name) {
		$html .= '<td class="right">'.((int) $figures[$name]).'</td>';
	}
	foreach (array('amount', 'returned_amount', 'net_amount') as $name) {
		$html .= '<td class="right nowraponall'.($name == 'net_amount' ? ' amount' : '').'">'.price($figures[$name], 0, $langs, 1, -1, 2, $currency).'</td>';
	}

	return $html;
}

print load_fiche_titre($title, '', 'bill');
print '<div class="opacitymedium justify">'.$langs->trans("NopCommerceShopSalesHint").'</div><br>';

print '<form method="POST" id="searchFormList" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="list">';
print '<div class="liste_titre liste_titre_bydiv centpercent">';
print '<div class="divsearchfield">'.$langs->trans("From").' '.nopcommerceShopDateInput($form, 'search_from', $search_from, '').'</div>';
print '<div class="divsearchfield">'.$langs->trans("to").' '.nopcommerceShopDateInput($form, 'search_to', $search_to, '').'</div>';
print '<div class="divsearchfield">'.$form->selectarray('group_by', $groups, $group_by, 0, 0, 0, '', 0, 0, 0, '', 'minwidth125').'</div>';
print '<div class="divsearchfield"><input type="submit" class="button small" value="'.$langs->trans("NopCommerceShopShow").'"></div>';
print '</div>';
print '</form>';

if ($answer === false) {
	print nopcommerceShopError($shop);
} else {
	print '<div class="div-table-responsive">';
	print '<table class="tagtable nobottomiftotal liste">';

	print '<tr class="liste_titre">';
	print '<td>'.$langs->trans($group_by == 'product' ? "Product" : ($group_by == 'day' ? "Day" : "Month")).'</td>';
	print '<td class="right">'.$langs->trans("Orders").'</td>';
	print '<td class="right">'.$langs->trans("NopCommerceShopSold").'</td>';
	print '<td class="right">'.$langs->trans("NopCommerceShopReturned").'</td>';
	print '<td class="right">'.$langs->trans("NopCommerceShopNetQuantity").'</td>';
	print '<td class="right">'.$langs->trans("NopCommerceShopSoldAmount").'</td>';
	print '<td class="right">'.$langs->trans("NopCommerceShopReturnedAmount").'</td>';
	print '<td class="right">'.$langs->trans("NopCommerceShopNetAmount").'</td>';
	print '</tr>';

	$rows = $group_by == 'product' ? $answer['products'] : $answer['periods'];
	foreach ($rows as $row) {
		if ($group_by == 'product') {
			$label = '<strong>'.dol_escape_htmltag((string) $row['name']).'</strong>';
			$label .= !empty($row['sku']) ? ' <span class="opacitymedium">'.dol_escape_htmltag($row['sku']).'</span>' : '';
			$sizes = array();
			foreach ($row['sizes'] as $size) {
				$sizes[] = dol_escape_htmltag(NopCommerceShop::describe($size['attributes'])).'&nbsp;&times;&nbsp;'.((int) $size['quantity']);
			}
			$label .= $sizes ? '<br><span class="small">'.implode(' &nbsp; ', $sizes).'</span>' : '';
		} else {
			$label = nopcommerceShopShowDate($row['period']);
		}
		print '<tr class="oddeven"><td>'.$label.'</td>'.nopcommerceShopFigureCells($row['figures'], $answer['currency']).'</tr>';
	}
	if (!$rows) {
		print '<tr><td colspan="8"><span class="opacitymedium">'.$langs->trans("NoRecordFound").'</span></td></tr>';
	}

	print '<tr class="liste_total"><td>'.$langs->trans("NopCommerceShopPeriodTotal").'</td>'.nopcommerceShopFigureCells($answer['totals'], $answer['currency']).'</tr>';
	print '</table>';
	print '</div>';

	if ($group_by == 'product') {
		print '<div class="opacitymedium small">'.$langs->trans("NopCommerceShopByProductHint").'</div>';
	}
}

llxFooter();
$db->close();
