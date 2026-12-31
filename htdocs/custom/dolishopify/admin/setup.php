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
 * \file    htdocs/custom/dolishopify/admin/setup.php
 * \ingroup dolishopify
 * \brief   Doli-Shopify setup page: Shopify connection settings and Test connection.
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

require_once DOL_DOCUMENT_ROOT."/core/lib/admin.lib.php";
require_once DOL_DOCUMENT_ROOT."/variants/class/ProductAttribute.class.php";
require_once '../lib/dolishopify.lib.php';
require_once '../class/dolishopifyconnection.class.php';
require_once '../class/shopifylink.class.php';
require_once '../class/shopifycollectionsync.class.php';
require_once '../class/shopifyproductsync.class.php';
require_once '../class/dolishopifycron.class.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array("errors", "admin", "dolishopify@dolishopify"));

if (!$user->admin && !$user->hasRight('dolishopify', 'config', 'write')) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$connection = new DoliShopifyConnection($db);


/*
 * Actions
 */

if (in_array($action, array('update', 'testconnection'))) {
	$error = 0;

	$domain = ShopifyClient::normalizeShopDomain(GETPOST('DOLISHOPIFY_SHOP_DOMAIN', 'alphanohtml'));
	$apiVersion = trim(GETPOST('DOLISHOPIFY_API_VERSION', 'alphanohtml'));
	$authMode = GETPOST('DOLISHOPIFY_AUTH_MODE', 'aZ09') === ShopifyClient::AUTH_CLIENT_CREDENTIALS ? ShopifyClient::AUTH_CLIENT_CREDENTIALS : ShopifyClient::AUTH_TOKEN;

	if ($domain === '') {
		setEventMessages($langs->trans("DoliShopifyErrorShopDomain"), null, 'errors');
		$error++;
	}
	// 2026-04: stock push input. 2026-10 removes the "barcode" field used here.
	if (!preg_match('/^\d{4}-\d{2}$/', $apiVersion) || $apiVersion < '2026-04' || $apiVersion > '2026-07') {
		setEventMessages($langs->trans("DoliShopifyErrorApiVersion"), null, 'errors');
		$error++;
	}

	if (!$error) {
		$db->begin();

		$previousDomain = getDolGlobalString('DOLISHOPIFY_SHOP_DOMAIN');
		$plain = array(
			'DOLISHOPIFY_SHOP_DOMAIN' => $domain,
			'DOLISHOPIFY_API_VERSION' => $apiVersion,
			'DOLISHOPIFY_AUTH_MODE' => $authMode,
			'DOLISHOPIFY_CLIENT_ID' => trim(GETPOST('DOLISHOPIFY_CLIENT_ID', 'alphanohtml')),
			'DOLISHOPIFY_LOCATION_ID' => GETPOST('DOLISHOPIFY_LOCATION_ID', 'alphanohtml'),
			'DOLISHOPIFY_SIZE_ATTRIBUTE_ID' => (string) GETPOSTINT('DOLISHOPIFY_SIZE_ATTRIBUTE_ID'),
			'DOLISHOPIFY_COLOR_ATTRIBUTE_ID' => (string) GETPOSTINT('DOLISHOPIFY_COLOR_ATTRIBUTE_ID'),
			'DOLISHOPIFY_SIZE_OPTION_NAME' => trim(GETPOST('DOLISHOPIFY_SIZE_OPTION_NAME', 'alphanohtml')),
			'DOLISHOPIFY_COLOR_OPTION_NAME' => trim(GETPOST('DOLISHOPIFY_COLOR_OPTION_NAME', 'alphanohtml')),
			'DOLISHOPIFY_PRICE_LEVEL' => (string) max(1, GETPOSTINT('DOLISHOPIFY_PRICE_LEVEL')),
			'DOLISHOPIFY_CRON_ENABLED' => (string) GETPOSTINT('DOLISHOPIFY_CRON_ENABLED'),
		);
		foreach ($plain as $key => $value) {
			if (dolibarr_set_const($db, $key, $value, 'chaine', 0, '', $conf->entity) <= 0) {
				$error++;
			}
		}

		// Secrets: an empty field keeps the stored value; the "remove" box clears it.
		foreach (array('DOLISHOPIFY_ACCESS_TOKEN', 'DOLISHOPIFY_CLIENT_SECRET') as $key) {
			if (GETPOSTINT($key.'_clear')) {
				$connection->saveSecret($key, '');
			} else {
				$value = trim(GETPOST($key, 'none'));
				if ($value !== '' && !$connection->saveSecret($key, $value)) {
					$error++;
				}
			}
		}

		// A new shop or new credentials make the cached client-credentials token invalid.
		if ($previousDomain !== $domain || GETPOST('DOLISHOPIFY_CLIENT_SECRET', 'none') !== '' || GETPOST('DOLISHOPIFY_CLIENT_ID', 'alphanohtml') !== getDolGlobalString('DOLISHOPIFY_CLIENT_ID')) {
			$connection->saveSecret('DOLISHOPIFY_CC_TOKEN', '');
			dolibarr_set_const($db, 'DOLISHOPIFY_CC_TOKEN_EXPIRES', '0', 'chaine', 0, '', $conf->entity);
		}

		if ($error) {
			$db->rollback();
			setEventMessages($langs->trans("Error"), null, 'errors');
		} else {
			$db->commit();
			setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
		}
	}

	if (!$error && $action == 'testconnection') {
		$test = $connection->testConnection();
		if (!$test['ok']) {
			setEventMessages($langs->trans("DoliShopifyTestFailed", $test['error']), null, 'errors');
		} else {
			setEventMessages($langs->trans("DoliShopifyTestOk", $test['shopName'], $test['currency']), null, 'mesgs');
			if ($test['warehouseCreated']) {
				setEventMessages($langs->trans("DoliShopifyWarehouseCreated", $test['shopName']), null, 'mesgs');
			}
			foreach ($test['warnings'] as $warning) {
				if ($warning == 'CurrencyMismatch') {
					setEventMessages($langs->trans("DoliShopifyWarnCurrency", $test['currency'], getDolGlobalString('MAIN_MONNAIE')), null, 'warnings');
				} else {
					setEventMessages($langs->trans("DoliShopifyWarn".$warning), null, 'warnings');
				}
			}
		}
	}

	header("Location: ".$_SERVER["PHP_SELF"]);
	exit;
}


if ($action == 'synccollections') {
	if (!$user->hasRight('dolishopify', 'config', 'write')) {
		accessforbidden();
	}
	$sync = new ShopifyCollectionSync($db, $connection->buildClient(), new ShopifyLink($db), $user);
	$result = $sync->pull(GETPOSTINT('full') ? true : false);
	if ($result['ok']) {
		setEventMessages($langs->trans("DoliShopifyCollectionsSynced", $result['created'], $result['updated']), null, 'mesgs');
	} else {
		setEventMessages($langs->trans("DoliShopifyCollectionsSyncFailed", $result['created'], $result['updated'], $result['errors']), explode("\n", $result['message']), 'errors');
	}
	header("Location: ".$_SERVER["PHP_SELF"]);
	exit;
}


if (in_array($action, array('syncallproducts', 'continuefullsync'))) {
	if (!$user->hasRight('dolishopify', 'config', 'write')) {
		accessforbidden();
	}
	if ($action == 'syncallproducts') {
		// The scheduled job (or "Check now") starts the bulk operation. See ShopifyProductSync::runFullSync().
		dolibarr_set_const($db, ShopifyProductSync::FULL_REQUESTED_CONSTANT, '1', 'chaine', 0, '', $conf->entity);
		setEventMessages($langs->trans("DoliShopifyFullSyncRequested"), null, 'mesgs');
	} else {
		// Same lock as the scheduled job: two processes must not import the same result
		$cron = new DoliShopifyCron($db);
		if (!$cron->acquireLock()) {
			setEventMessages($langs->trans("DoliShopifySyncBusy"), null, 'warnings');
			header("Location: ".$_SERVER["PHP_SELF"]);
			exit;
		}
		try {
			// Collections first: the import puts products in their categories
			$client = $connection->buildClient();
			$collections = new ShopifyCollectionSync($db, $client, new ShopifyLink($db), $user);
			$collections->pull();
			$sync = new ShopifyProductSync($db, $client, new ShopifyLink($db), $user);
			$sync->heartbeat = array($cron, 'refreshLock');
			$result = $sync->runFullSync(20);
		} finally {
			$cron->releaseLock();
		}
		if ($result['state'] == 'running') {
			setEventMessages($langs->trans("DoliShopifyFullSyncRunning"), null, 'warnings');
		} elseif ($result['state'] == 'done') {
			setEventMessages($langs->trans("DoliShopifyFullSyncDone", $result['created'], $result['updated'], $result['skipped'], $result['errors']), null, 'mesgs');
		} elseif ($result['state'] == 'error') {
			setEventMessages($langs->trans("DoliShopifyFullSyncFailed"), explode("\n", $result['message']), 'errors');
		}
	}
	header("Location: ".$_SERVER["PHP_SELF"]);
	exit;
}


/*
 * View
 */

$form = new Form($db);

// Dolibarr attributes for the Size / Color selects. Default: match by ref or label.
$attributes = array();
$defaultSize = 0;
$defaultColor = 0;
$attribute = new ProductAttribute($db);
foreach ($attribute->fetchAll() as $attr) {
	$attributes[$attr->id] = $attr->label.' ('.$attr->ref.')';
	foreach (array($attr->ref, $attr->label) as $name) {
		if (strcasecmp(trim((string) $name), 'size') === 0 && !$defaultSize) {
			$defaultSize = $attr->id;
		}
		if (strcasecmp(trim((string) $name), 'color') === 0 && !$defaultColor) {
			$defaultColor = $attr->id;
		}
	}
}

$locations = array();
foreach ((array) json_decode(getDolGlobalString('DOLISHOPIFY_LOCATIONS'), true) as $loc) {
	$locations[$loc['id']] = $loc['name'];
}

$authMode = getDolGlobalString('DOLISHOPIFY_AUTH_MODE', ShopifyClient::AUTH_TOKEN);
$stored = $langs->trans("DoliShopifySecretStored");

$title = $langs->trans("DoliShopifySetup");
llxHeader('', $title, '', '', 0, 0, '', '', '', 'mod-dolishopify page-admin_setup');

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre($title, $linkback, 'title_setup');

$head = dolishopifyAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $langs->trans("DoliShopifySetup"), -1, 'stock');

print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'" autocomplete="off">';
print '<input type="hidden" name="token" value="'.newToken().'">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td class="titlefield">'.$langs->trans("Parameter").'</td><td>'.$langs->trans("Value").'</td></tr>';

// Row helper
$row = function ($key, $input) use ($form, $langs) {
	print '<tr class="oddeven"><td>'.$form->textwithpicto($langs->trans($key), $langs->trans($key.'Tooltip')).'</td><td>'.$input.'</td></tr>';
};
// Secret field: never echo the value. Show only that one is stored.
$secret = function ($key) use ($stored, $langs) {
	$html = '<input type="password" class="minwidth300" name="'.$key.'" value="" autocomplete="new-password"';
	$html .= ' placeholder="'.dol_escape_htmltag(getDolGlobalString($key) !== '' ? $stored : '').'">';
	if (getDolGlobalString($key) !== '') {
		$html .= ' <label><input type="checkbox" name="'.$key.'_clear" value="1"> '.$langs->trans("DoliShopifySecretRemove").'</label>';
	}
	return $html;
};

$row('DOLISHOPIFY_SHOP_DOMAIN', '<input type="text" class="minwidth300" name="DOLISHOPIFY_SHOP_DOMAIN" placeholder="mystore.myshopify.com" value="'.dol_escape_htmltag(getDolGlobalString('DOLISHOPIFY_SHOP_DOMAIN')).'">');
$row('DOLISHOPIFY_API_VERSION', '<input type="text" class="maxwidth100" name="DOLISHOPIFY_API_VERSION" value="'.dol_escape_htmltag(getDolGlobalString('DOLISHOPIFY_API_VERSION', DoliShopifyConnection::DEFAULT_API_VERSION)).'">');
$row('DOLISHOPIFY_AUTH_MODE', $form->selectarray('DOLISHOPIFY_AUTH_MODE', array(
	ShopifyClient::AUTH_TOKEN => $langs->trans("DoliShopifyAuthToken"),
	ShopifyClient::AUTH_CLIENT_CREDENTIALS => $langs->trans("DoliShopifyAuthClientCredentials"),
), $authMode, 0, 0, 0, '', 0, 0, 0, '', 'minwidth300', 1));
$row('DOLISHOPIFY_ACCESS_TOKEN', $secret('DOLISHOPIFY_ACCESS_TOKEN'));
$row('DOLISHOPIFY_CLIENT_ID', '<input type="text" class="minwidth300" name="DOLISHOPIFY_CLIENT_ID" value="'.dol_escape_htmltag(getDolGlobalString('DOLISHOPIFY_CLIENT_ID')).'">');
$row('DOLISHOPIFY_CLIENT_SECRET', $secret('DOLISHOPIFY_CLIENT_SECRET'));

if (empty($locations)) {
	$locationHtml = '<span class="opacitymedium">'.$langs->trans("DoliShopifyLocationAfterTest").'</span>';
	$locationHtml .= '<input type="hidden" name="DOLISHOPIFY_LOCATION_ID" value="'.dol_escape_htmltag(getDolGlobalString('DOLISHOPIFY_LOCATION_ID')).'">';
} else {
	$locationHtml = $form->selectarray('DOLISHOPIFY_LOCATION_ID', $locations, getDolGlobalString('DOLISHOPIFY_LOCATION_ID'), 1, 0, 0, '', 0, 0, 0, '', 'minwidth300', 1);
}
$row('DOLISHOPIFY_LOCATION_ID', $locationHtml);

$row('DOLISHOPIFY_SIZE_ATTRIBUTE_ID', $form->selectarray('DOLISHOPIFY_SIZE_ATTRIBUTE_ID', $attributes, getDolGlobalInt('DOLISHOPIFY_SIZE_ATTRIBUTE_ID', $defaultSize), 1, 0, 0, '', 0, 0, 0, '', 'minwidth200', 1));
$row('DOLISHOPIFY_COLOR_ATTRIBUTE_ID', $form->selectarray('DOLISHOPIFY_COLOR_ATTRIBUTE_ID', $attributes, getDolGlobalInt('DOLISHOPIFY_COLOR_ATTRIBUTE_ID', $defaultColor), 1, 0, 0, '', 0, 0, 0, '', 'minwidth200', 1));

foreach (array('DOLISHOPIFY_SIZE_OPTION_NAME' => 'Size', 'DOLISHOPIFY_COLOR_OPTION_NAME' => 'Color') as $key => $default) {
	$row($key, '<input type="text" class="minwidth200" name="'.$key.'" value="'.dol_escape_htmltag(getDolGlobalString($key, $default)).'">');
}

if (getDolGlobalString('PRODUIT_MULTIPRICES')) {
	$levels = array();
	for ($i = 1; $i <= max(1, getDolGlobalInt('PRODUIT_MULTIPRICES_LIMIT', 1)); $i++) {
		$levels[$i] = $langs->trans("PriceLevel").' '.$i;
	}
	$row('DOLISHOPIFY_PRICE_LEVEL', $form->selectarray('DOLISHOPIFY_PRICE_LEVEL', $levels, getDolGlobalInt('DOLISHOPIFY_PRICE_LEVEL', 1), 0, 0, 0, '', 0, 0, 0, '', 'minwidth100', 1));
}
$row('DOLISHOPIFY_CRON_ENABLED', $form->selectyesno('DOLISHOPIFY_CRON_ENABLED', getDolGlobalInt('DOLISHOPIFY_CRON_ENABLED'), 1));

print '</table>';

print '<br><div class="center">';
print '<button type="submit" class="button button-save" name="action" value="update">'.$langs->trans("Save").'</button> ';
print '<button type="submit" class="button" name="action" value="testconnection">'.$langs->trans("DoliShopifyTestConnection").'</button>';
print '</div>';
print '</form>';

if ($user->hasRight('dolishopify', 'config', 'write') && getDolGlobalString('DOLISHOPIFY_SHOP_NAME')) {
	print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'" class="center">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="synccollections">';
	print '<label><input type="checkbox" name="full" value="1"> '.$langs->trans("DoliShopifyFullResync").'</label> ';
	print '<button type="submit" class="button">'.$langs->trans("DoliShopifySyncCollections").'</button>';
	print '</form>';
}

if (getDolGlobalString('DOLISHOPIFY_SHOP_NAME')) {
	// Full product sync: button and progress read from llx_dolishopify_log
	$requested = getDolGlobalInt(ShopifyProductSync::FULL_REQUESTED_CONSTANT);
	print '<br><table class="noborder centpercent">';
	print '<tr class="liste_titre"><td colspan="2">'.$langs->trans("DoliShopifySyncAllProducts").'</td></tr>';
	$resql = $db->query("SELECT status, date_start, date_end, nb_created, nb_updated, nb_errors, message FROM ".MAIN_DB_PREFIX."dolishopify_log WHERE entity = ".((int) $conf->entity)." AND direction = 'full' ORDER BY rowid DESC LIMIT 1");
	$last = $resql ? $db->fetch_object($resql) : null;
	print '<tr class="oddeven"><td class="titlefield">'.$langs->trans("Status").'</td><td>';
	if ($requested && (!$last || $last->status != 'running')) {
		print $langs->trans("DoliShopifyFullSyncWaiting");
	} elseif ($last) {
		print dol_escape_htmltag($last->status).' - '.dol_print_date($db->jdate($last->date_start), 'dayhour');
		if ($last->date_end) {
			print ' &rarr; '.dol_print_date($db->jdate($last->date_end), 'dayhour');
		}
		print '<br>'.$langs->trans("DoliShopifyFullSyncCounts", $last->nb_created, $last->nb_updated, $last->nb_errors);
		print '<br><span class="opacitymedium small">'.dol_nl2br(dol_escape_htmltag(dol_trunc((string) $last->message, 600))).'</span>';
	} else {
		print '<span class="opacitymedium">'.$langs->trans("DoliShopifyFullSyncNever").'</span>';
	}
	print '</td></tr></table>';
	if ($user->hasRight('dolishopify', 'config', 'write')) {
		print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'" class="center">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<button type="submit" class="button" name="action" value="syncallproducts"'.($requested ? ' disabled' : '').'>'.$langs->trans("DoliShopifySyncAllProducts").'</button> ';
		if ($requested) {
			print '<button type="submit" class="button" name="action" value="continuefullsync">'.$langs->trans("DoliShopifyFullSyncCheckNow").'</button>';
		}
		print '</form>';
	}
}

// Status of the last successful test
if (getDolGlobalString('DOLISHOPIFY_SHOP_NAME')) {
	print '<br>';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><td class="titlefield" colspan="2">'.$langs->trans("DoliShopifyConnectionStatus").'</td></tr>';
	print '<tr class="oddeven"><td>'.$langs->trans("DoliShopifyShopName").'</td><td>'.dol_escape_htmltag(getDolGlobalString('DOLISHOPIFY_SHOP_NAME')).' ('.dol_escape_htmltag(getDolGlobalString('DOLISHOPIFY_SHOP_CURRENCY')).')</td></tr>';
	$warehouseId = getDolGlobalInt('DOLISHOPIFY_WAREHOUSE_ID');
	if ($warehouseId > 0) {
		require_once DOL_DOCUMENT_ROOT.'/product/stock/class/entrepot.class.php';
		$warehouse = new Entrepot($db);
		$warehouse->fetch($warehouseId);
		print '<tr class="oddeven"><td>'.$langs->trans("Warehouse").'</td><td>'.($warehouse->id > 0 ? $warehouse->getNomUrl(1) : '<span class="warning">'.$langs->trans("DoliShopifyWarnWarehouseMissing").'</span>').'</td></tr>';
	}
	if (getDolGlobalInt('DOLISHOPIFY_TAXES_INCLUDED')) {
		print '<tr class="oddeven"><td colspan="2"><span class="warning">'.$langs->trans("DoliShopifyWarnTaxesIncluded").'</span></td></tr>';
	}
	print '</table>';
}

print dol_get_fiche_end();

llxFooter();
$db->close();
