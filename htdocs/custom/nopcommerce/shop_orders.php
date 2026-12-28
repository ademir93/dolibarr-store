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
 * \file    htdocs/custom/nopcommerce/shop_orders.php
 * \ingroup nopcommerce
 * \brief   Orders of the webshop, read live.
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

$langs->loadLangs(array("orders", "bills", "products", "nopcommerce@nopcommerce"));

// Parameters
$search_order = GETPOSTINT('search_order');
$search_from = nopcommerceShopDate('search_from');
$search_to = nopcommerceShopDate('search_to');
$search_status = GETPOST('search_status', 'aZ09');
$search_payment = GETPOST('search_payment', 'aZ09');

$limit = GETPOSTINT('limit') ? GETPOSTINT('limit') : $conf->liste_limit;
$limit = min(max($limit, 1), NopCommerceShop::PAGE_SIZE);
$page = GETPOSTISSET('pageplusone') ? (GETPOSTINT('pageplusone') - 1) : GETPOSTINT("page");
$removefilter = GETPOST('button_removefilter_x', 'alpha') || GETPOST('button_removefilter.x', 'alpha') || GETPOST('button_removefilter', 'alpha');
if ($page < 0 || $removefilter || GETPOST('button_search_x', 'alpha') || GETPOST('button_search.x', 'alpha') || GETPOST('button_search', 'alpha')) {
	$page = 0;
}

// Purge search criteria
if ($removefilter) {
	$search_order = 0;
	$search_from = '';
	$search_to = '';
	$search_status = '';
	$search_payment = '';
}

$statuses = array();
foreach (array('Pending', 'Processing', 'Complete', 'Cancelled') as $value) {
	$statuses[$value] = nopcommerceShopStatus('Order', $value);
}
$payments = array();
foreach (array('Pending', 'Authorized', 'Paid', 'PartiallyRefunded', 'Refunded', 'Voided') as $value) {
	$payments[$value] = nopcommerceShopStatus('Payment', $value);
}
if (!isset($statuses[$search_status])) {
	$search_status = '';
}
if (!isset($payments[$search_payment])) {
	$search_payment = '';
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

$title = $langs->trans("NopCommerceShopOrders");
llxHeader('', $title, '', '', 0, 0, '', '', '', 'mod-nopcommerce page-shop_orders');

$shop = new NopCommerceShop($db);
$answer = $shop->orders(array_filter(array(
	'order_id' => $search_order > 0 ? $search_order : '',
	'from' => $search_from,
	'to' => $search_to,
	'status' => $search_status,
	'payment_status' => $search_payment,
	'page' => $page + 1,
	'limit' => $limit,
)));
$orders = $answer === false ? array() : $answer['orders'];
$total = $answer === false ? 0 : (int) $answer['total'];

$param = '&limit='.$limit;
$param .= $search_order > 0 ? '&search_order='.$search_order : '';
$param .= nopcommerceShopDateParam('search_from', $search_from).nopcommerceShopDateParam('search_to', $search_to);
$param .= $search_status !== '' ? '&search_status='.urlencode($search_status) : '';
$param .= $search_payment !== '' ? '&search_payment='.urlencode($search_payment) : '';

print '<form method="POST" id="searchFormList" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="list">';

$num = count($orders) + (($page + 1) * $limit < $total ? 1 : 0);
print_barre_liste($title, $page, $_SERVER["PHP_SELF"], $param, '', '', '', $num, $total, 'order', 0, '', '', $limit, 0, 0, 1);

print '<div class="opacitymedium justify">'.$langs->trans("NopCommerceShopOrdersHint").'</div><br>';
if ($answer === false) {
	print nopcommerceShopError($shop);
}

print '<div class="div-table-responsive">';
print '<table class="tagtable nobottomiftotal liste">';

// Filter row
print '<tr class="liste_titre_filter">';
print '<td class="liste_titre"><input type="text" class="flat maxwidth50" name="search_order" value="'.($search_order > 0 ? $search_order : '').'"></td>';
print '<td class="liste_titre center">';
print '<div class="nowrapfordate">'.nopcommerceShopDateInput($form, 'search_from', $search_from, $langs->trans('From')).'</div>';
print '<div class="nowrapfordate">'.nopcommerceShopDateInput($form, 'search_to', $search_to, $langs->trans('to')).'</div>';
print '</td>';
print '<td class="liste_titre" colspan="3"></td>';
print '<td class="liste_titre center">'.$form->selectarray('search_status', $statuses, $search_status, 1, 0, 0, '', 0, 0, 0, '', 'maxwidth125').'</td>';
print '<td class="liste_titre center">'.$form->selectarray('search_payment', $payments, $search_payment, 1, 0, 0, '', 0, 0, 0, '', 'maxwidth125').'</td>';
print '<td class="liste_titre" colspan="2"></td>';
print '<td class="liste_titre center maxwidthsearch">'.$form->showFilterButtons().'</td>';
print '</tr>';

// Title row. The webshop gives the orders latest first, so there is nothing to sort.
print '<tr class="liste_titre">';
print '<td>'.$langs->trans("Order").'</td>';
print '<td class="center">'.$langs->trans("Date").'</td>';
print '<td>'.$langs->trans("Products").'</td>';
print '<td class="right">'.$langs->trans("Qty").'</td>';
print '<td class="right">'.$langs->trans("NopCommerceShopReturned").'</td>';
print '<td class="center">'.$langs->trans("Status").'</td>';
print '<td class="center">'.$langs->trans("Payment").'</td>';
print '<td class="center">'.$langs->trans("NopCommerceShopShipping").'</td>';
print '<td class="right">'.$langs->trans("Total").'</td>';
print '<td class="right">'.$langs->trans("NopCommerceShopRefunded").'</td>';
print '</tr>';

foreach ($orders as $order) {
	$products = array();
	foreach ($order['items'] as $item) {
		$size = NopCommerceShop::describe($item['attributes']);
		$products[] = dol_escape_htmltag($item['name']).($size !== '' ? ' <span class="opacitymedium">'.dol_escape_htmltag($size).'</span>' : '').'&nbsp;&times;&nbsp;'.((int) $item['quantity']);
	}
	$returned = array_sum(array_column($order['items'], 'returned_quantity'));

	print '<tr class="oddeven">';
	print '<td class="nowraponall">'.dol_escape_htmltag((string) $order['order_number']).'</td>';
	print '<td class="center nowraponall">'.nopcommerceShopShowDate($order['created']).'</td>';
	print '<td class="minwidth200">'.implode('<br>', $products).'</td>';
	print '<td class="right">'.array_sum(array_column($order['items'], 'quantity')).'</td>';
	print '<td class="right">'.($returned ? $returned : '').'</td>';
	print '<td class="center">'.dol_escape_htmltag(nopcommerceShopStatus('Order', $order['order_status'])).'</td>';
	print '<td class="center">'.dol_escape_htmltag(nopcommerceShopStatus('Payment', $order['payment_status'])).'</td>';
	print '<td class="center">'.dol_escape_htmltag(nopcommerceShopStatus('Shipping', $order['shipping_status'])).'</td>';
	print '<td class="right nowraponall amount">'.price($order['total'], 0, $langs, 1, -1, 2, $answer['currency']).'</td>';
	print '<td class="right nowraponall">'.($order['refunded'] > 0 ? price($order['refunded'], 0, $langs, 1, -1, 2, $answer['currency']) : '').'</td>';
	print '</tr>';
}

if ($answer !== false && !$orders) {
	print '<tr><td colspan="10"><span class="opacitymedium">'.$langs->trans("NoRecordFound").'</span></td></tr>';
}

print '</table>';
print '</div>';
print '</form>';

llxFooter();
$db->close();
