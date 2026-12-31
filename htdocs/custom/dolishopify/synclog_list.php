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
 * \file    htdocs/custom/dolishopify/synclog_list.php
 * \ingroup dolishopify
 * \brief   Shopify sync log page: sync runs and links in error.
 */

// Load Dolibarr environment
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include str_replace("..", "", $_SERVER["CONTEXT_DOCUMENT_ROOT"])."/main.inc.php";
}
$tmp = empty($_SERVER["SCRIPT_FILENAME"]) ? "" : $_SERVER["SCRIPT_FILENAME"];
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

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
dol_include_once('/dolishopify/class/shopifylink.class.php');

$langs->loadLangs(array("products", "dolishopify@dolishopify"));

if (!isModEnabled('dolishopify') || !$user->hasRight('dolishopify', 'log', 'read')) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$canRetry = $user->hasRight('dolishopify', 'config', 'write');
$limit = GETPOSTINT('limit') ? GETPOSTINT('limit') : $conf->liste_limit;
$page = GETPOSTISSET('pageplusone') ? (GETPOSTINT('pageplusone') - 1) : GETPOSTINT('page');
if ($page < 0 || GETPOST('button_search', 'alpha') || GETPOST('button_removefilter', 'alpha')) {
	$page = 0;
}

$searchFrom = dol_mktime(0, 0, 0, GETPOSTINT('search_frommonth'), GETPOSTINT('search_fromday'), GETPOSTINT('search_fromyear'));
$searchTo = dol_mktime(23, 59, 59, GETPOSTINT('search_tomonth'), GETPOSTINT('search_today'), GETPOSTINT('search_toyear'));
$directions = array('cron' => 'cron', 'pull' => 'pull', 'push' => 'push', 'full' => 'full');
$statuses = array('running' => 'running', 'ok' => 'ok', 'error' => 'error');
$searchDirection = GETPOST('search_direction', 'aZ09');
$searchStatus = GETPOST('search_status', 'aZ09');
$searchErrors = GETPOSTINT('search_errors');
if (GETPOST('button_removefilter', 'alpha')) {
	$searchFrom = $searchTo = '';
	$searchDirection = $searchStatus = '';
	$searchErrors = 0;
}

$links = new ShopifyLink($db);


/*
 * Actions
 */

if ($action == 'retryerrors') {
	if (!$canRetry) {
		accessforbidden();
	}
	$n = $links->retryErrors();
	setEventMessages($langs->trans("DoliShopifyRetryMarked", $n), null, 'mesgs');
	header("Location: ".$_SERVER["PHP_SELF"]);
	exit;
}


/*
 * View
 */

$form = new Form($db);
$title = $langs->trans("DoliShopifySyncLog");
llxHeader('', $title, '', '', 0, 0, '', '', '', 'mod-dolishopify page-synclog_list');

$where = " WHERE entity = ".((int) $conf->entity);
$param = '';
if ($searchFrom) {
	$where .= " AND date_start >= '".$db->idate($searchFrom)."'";
	$param .= '&search_fromday='.GETPOSTINT('search_fromday').'&search_frommonth='.GETPOSTINT('search_frommonth').'&search_fromyear='.GETPOSTINT('search_fromyear');
}
if ($searchTo) {
	$where .= " AND date_start <= '".$db->idate($searchTo)."'";
	$param .= '&search_today='.GETPOSTINT('search_today').'&search_tomonth='.GETPOSTINT('search_tomonth').'&search_toyear='.GETPOSTINT('search_toyear');
}
if (isset($directions[$searchDirection])) {
	$where .= " AND direction = '".$db->escape($searchDirection)."'";
	$param .= '&search_direction='.urlencode($searchDirection);
}
if (isset($statuses[$searchStatus])) {
	$where .= " AND status = '".$db->escape($searchStatus)."'";
	$param .= '&search_status='.urlencode($searchStatus);
}
if ($searchErrors) {
	$where .= " AND (nb_errors > 0 OR status = 'error')";
	$param .= '&search_errors=1';
}
if ($limit != $conf->liste_limit) {
	$param .= '&limit='.((int) $limit);
}

$total = 0;
$resql = $db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."dolishopify_log".$where);
if ($resql) {
	$total = (int) $db->fetch_object($resql)->nb;
}
if ($page * $limit >= $total) {
	$page = 0;
}

$sql = "SELECT date_start, date_end, direction, status, nb_created, nb_updated, nb_errors, message FROM ".MAIN_DB_PREFIX."dolishopify_log".$where;
$sql .= " ORDER BY rowid DESC".$db->plimit($limit + 1, $page * $limit);
$resql = $db->query($sql);
if (!$resql) {
	dol_print_error($db);
	exit;
}
$num = $db->num_rows($resql);

print '<form method="GET" action="'.$_SERVER["PHP_SELF"].'">';
print_barre_liste($title, $page, $_SERVER["PHP_SELF"], $param, '', '', '', $num, $total, 'stock', 0, '', '', $limit);

print '<div class="div-table-responsive"><table class="tagtable liste centpercent">';

print '<tr class="liste_titre_filter">';
print '<td class="liste_titre">';
print $form->selectDate($searchFrom ? $searchFrom : -1, 'search_from', 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', $langs->trans('From'));
print '<br>';
print $form->selectDate($searchTo ? $searchTo : -1, 'search_to', 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', $langs->trans('to'));
print '</td><td class="liste_titre"></td>';
print '<td class="liste_titre">'.$form->selectarray('search_direction', $directions, $searchDirection, 1).'</td>';
print '<td class="liste_titre">'.$form->selectarray('search_status', $statuses, $searchStatus, 1).'</td>';
print '<td class="liste_titre" colspan="3"><label><input type="checkbox" name="search_errors" value="1"'.($searchErrors ? ' checked' : '').'> '.$langs->trans("DoliShopifyErrorsOnly").'</label></td>';
print '<td class="liste_titre right">'.$form->showFilterButtons().'</td>';
print '</tr>';

print '<tr class="liste_titre">';
foreach (array('DateStart', 'DateEnd', 'DoliShopifyDirection', 'Status', 'DoliShopifyCreated', 'DoliShopifyUpdated', 'Errors', 'DoliShopifyMessage') as $key) {
	print '<th class="liste_titre">'.$langs->trans($key).'</th>';
}
print '</tr>';

$i = 0;
while ($i < min($num, $limit) && ($obj = $db->fetch_object($resql))) {
	print '<tr class="oddeven">';
	print '<td class="nowraponall">'.dol_print_date($db->jdate($obj->date_start), 'dayhoursec').'</td>';
	print '<td class="nowraponall">'.($obj->date_end ? dol_print_date($db->jdate($obj->date_end), 'dayhoursec') : '').'</td>';
	print '<td>'.dol_escape_htmltag($obj->direction).'</td>';
	print '<td><span class="'.($obj->status == 'error' ? 'error' : '').'">'.dol_escape_htmltag($obj->status).'</span></td>';
	print '<td>'.((int) $obj->nb_created).'</td>';
	print '<td>'.((int) $obj->nb_updated).'</td>';
	print '<td>'.((int) $obj->nb_errors).'</td>';
	print '<td class="small">'.dol_nl2br(dol_escape_htmltag(dol_trunc((string) $obj->message, 600))).'</td>';
	print '</tr>';
	$i++;
}
if ($num == 0) {
	print '<tr class="oddeven"><td colspan="8"><span class="opacitymedium">'.$langs->trans("DoliShopifyNoLog").'</span></td></tr>';
}
$db->free($resql);
print '</table></div>';
print '</form>';

// Links in error
$errors = $links->listErrors();
print '<br>';
print load_fiche_titre($langs->trans("DoliShopifyLinksInError").' ('.count($errors).')', '', '');
print '<div class="div-table-responsive"><table class="noborder centpercent">';
print '<tr class="liste_titre"><th>'.$langs->trans("Product").'</th><th>'.$langs->trans("Type").'</th><th>'.$langs->trans("DoliShopifyShopifyId").'</th><th>'.$langs->trans("Error").'</th></tr>';
$product = new Product($db);
foreach (array_slice($errors, 0, 200) as $row) {
	$label = $product->fetch((int) $row['fk_object']) > 0 ? $product->getNomUrl(1) : '#'.((int) $row['fk_object']);
	print '<tr class="oddeven"><td>'.$label.'</td><td>'.dol_escape_htmltag($row['object_type']).'</td>';
	print '<td class="small">'.dol_escape_htmltag($row['shopify_gid']).'</td><td class="small">'.dol_escape_htmltag($row['last_error']).'</td></tr>';
}
if (!$errors) {
	print '<tr class="oddeven"><td colspan="4"><span class="opacitymedium">'.$langs->trans("DoliShopifyNoLinkInError").'</span></td></tr>';
}
print '</table></div>';

if ($errors && $canRetry) {
	print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'" class="center">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="retryerrors">';
	print '<div class="opacitymedium">'.$langs->trans("DoliShopifyRetryHelp").'</div>';
	print '<button type="submit" class="button">'.$langs->trans("DoliShopifyRetryErrors").'</button>';
	print '</form>';
}

llxFooter();
$db->close();
