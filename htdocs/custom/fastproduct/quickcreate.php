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
 * \file        htdocs/custom/fastproduct/quickcreate.php
 * \ingroup     fastproduct
 * \brief       Quick Create page: create a product from a short form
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

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/genericobject.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/ajax.lib.php';
require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductCombination.class.php';
dol_include_once('/fastproduct/lib/fastproduct.lib.php');

// Load translation files required by the page
$langs->loadLangs(array('products', 'stocks', 'other', 'errors', 'fastproduct@fastproduct'));

$action = GETPOST('action', 'aZ09');
$cancel = GETPOST('cancel', 'alpha');
$id = GETPOSTINT('id');
$backtopage = GETPOST('backtopage', 'alpha');
// Query string part that keeps backtopage across the two steps
$backtopageparam = $backtopage ? '&backtopage='.urlencode($backtopage) : '';

// Security check
if (!isModEnabled('fastproduct') || !$user->hasRight('produit', 'creer')) {
	accessforbidden();
}

// Same barcode permission checks as product/card.php
$createbarcode = (isModEnabled('barcode') && getDolGlobalString('BARCODE_USE_ON_PRODUCT'));
if (getDolGlobalString('MAIN_USE_ADVANCED_PERMS') && !$user->hasRight('barcode', 'creer_advance')) {
	$createbarcode = 0;
}

// Maximum number of variants created in one submit
$maxcombinations = 200;

$showbarcode = (isModEnabled('barcode') && getDolGlobalString('BARCODE_USE_ON_PRODUCT'));
if (getDolGlobalString('MAIN_USE_ADVANCED_PERMS') && !$user->hasRight('barcode', 'lire_advance')) {
	$showbarcode = 0;
}


/*
 * Actions
 */

if ($cancel) {
	// On step 1 there is no product id, so a backtopage that expects one cannot be used
	$urlcancel = DOL_URL_ROOT.'/product/index.php?leftmenu=product';
	if ($backtopage && strpos($backtopage, '__ID__') === false) {
		$urlcancel = $backtopage;
	}
	header('Location: '.$urlcancel);
	exit;
}

// Step 2 works on a parent product
$parent = null;
$rows = array();
$parenterror = '';
if ($id > 0) {
	$parent = new Product($db);
	$prodcomb = new ProductCombination($db);
	if ($parent->fetch($id) <= 0) {
		$parenterror = 'ErrorRecordNotFound';
	} elseif ($prodcomb->fetchByFkProductChild($id, 1) > 0) {
		$parenterror = 'ErrorQuickCreateNotAParent';
	} else {
		$rows = fastproductGetRows($db, $parent);
		if (!is_array($rows)) {
			$parenterror = 'Error';
			$rows = array();
		}
	}
}

if ($action == 'savestock' && $parent !== null && $parenterror === '') {
	$errors = array();
	$barcodes = ($createbarcode && $showbarcode) ? GETPOST('barcode', 'array:alphanohtml') : array();
	if (fastproductSaveStockAndPrices($db, $user, $parent, $rows, GETPOST('qty', 'array'), GETPOST('price', 'array'), $barcodes, $errors) > 0) {
		setEventMessages($langs->trans('QuickCreateSaved'), null, 'mesgs');
		$urlsaved = $_SERVER['PHP_SELF'].'?id='.((int) $parent->id);
		if ($backtopage) {
			$urlsaved = str_replace('__ID__', (string) ((int) $parent->id), $backtopage);
		}
		header('Location: '.$urlsaved);
		exit;
	}
	setEventMessages(null, $errors, 'errors');
	// The rolled back save may have changed the objects in memory
	$parent->fetch($id);
	$rows = fastproductGetRows($db, $parent);
}

if ($action == 'add') {
	$error = 0;

	$label = trim(GETPOST('label', getDolGlobalString('MAIN_SECURITY_ALLOW_UNSECURED_LABELS_WITH_HTML') ? 'restricthtml' : 'alphanohtml'));
	$price = trim(GETPOST('price', 'alphanohtml'));
	$price_base_type = GETPOST('price_base_type', 'aZ09') == 'TTC' ? 'TTC' : 'HT';
	$fk_default_warehouse = GETPOSTINT('fk_default_warehouse');
	$categories = isModEnabled('category') ? GETPOST('categories', 'array:int') : array();

	if ($label === '') {
		setEventMessages($langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('Name')), null, 'errors');
		$error++;
	}
	if (isModEnabled('stock') && $fk_default_warehouse <= 0) {
		setEventMessages($langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('Warehouse')), null, 'errors');
		$error++;
	}
	// An empty price means 0
	$pricenumber = $price === '' ? 0.0 : fastproductParseNumber($price);
	if ($pricenumber === null) {
		setEventMessages($langs->trans('ErrorFieldFormat', $langs->transnoentitiesnoconv('SellingPrice')), null, 'errors');
		$error++;
	}

	$combinations = array();
	$features = GETPOST('features', 'array');
	if (isModEnabled('variants') && !empty($features)) {
		$grouped = fastproductGroupFeatures($db, $features);
		// Count before building the list, so a huge selection is refused cheaply
		$nbcombinations = empty($grouped) ? 0 : array_product(array_map('count', $grouped));
		if ($nbcombinations == 0) {
			setEventMessages($langs->trans('ErrorFieldFormat', $langs->transnoentitiesnoconv('Variations')), null, 'errors');
			$error++;
		} elseif ($nbcombinations > $maxcombinations) {
			setEventMessages($langs->trans('ErrorTooManyCombinations', $nbcombinations, $maxcombinations), null, 'errors');
			$error++;
		} else {
			$combinations = fastproductCartesian($grouped);
		}
	}

	$product = new Product($db);
	$product->entity = $conf->entity;
	$product->type = Product::TYPE_PRODUCT;
	$product->label = $label;
	$product->status = 1;
	$product->status_buy = 1;
	$product->stockable_product = 1;
	$product->price_base_type = $price_base_type;
	if ($price_base_type == 'TTC') {
		$product->price_ttc = (float) $pricenumber;
	} else {
		$product->price = (float) $pricenumber;
	}
	// Default VAT rate, can be "20" or "20 (CODE)"
	$vat = (string) get_default_tva($mysoc, $mysoc);
	$reg = array();
	if (preg_match('/\((.*)\)/', $vat, $reg)) {
		$product->default_vat_code = $reg[1];
	}
	$product->tva_npr = preg_match('/\*/', $vat) ? 1 : 0;
	$product->tva_tx = (float) $vat;
	$localtaxes = getLocalTaxesFromRate($vat, 0, $mysoc, $mysoc);
	if (!empty($localtaxes)) {
		$product->localtax1_type = $localtaxes[0];
		$product->localtax1_tx = $localtaxes[1];
		$product->localtax2_type = $localtaxes[2];
		$product->localtax2_tx = $localtaxes[3];
	}
	if (isModEnabled('stock')) {
		$product->fk_default_warehouse = $fk_default_warehouse;
	}

	// Barcode (same as product/card.php, save of the create form)
	$fk_barcode_type = 0;
	if ($createbarcode && $showbarcode) {
		$fk_barcode_type = GETPOSTINT('fk_barcode_type');
		$product->barcode = GETPOST('barcode');
	} elseif (isModEnabled('barcode') && getDolGlobalString('BARCODE_USE_ON_PRODUCT') && getDolGlobalString('BARCODE_PRODUCT_ADDON_NUM') && getDolGlobalInt('PRODUIT_DEFAULT_BARCODE_TYPE') > 0) {
		// The user cannot enter a barcode, but the numbering module may require one: let it generate the value
		$fk_barcode_type = getDolGlobalInt('PRODUIT_DEFAULT_BARCODE_TYPE');
		$product->barcode = '-1';
	}
	if ($createbarcode || $fk_barcode_type > 0) {
		$product->barcode_type = $fk_barcode_type;
		// Set barcode_type_xxx from barcode_type id
		$stdobject = new GenericObject($db);
		$stdobject->element = 'product';
		$stdobject->barcode_type = $fk_barcode_type;
		$result = $stdobject->fetchBarCode();
		if ($result < 0) {
			$error++;
			$mesg = 'Failed to get bar code type information ';
			setEventMessages($mesg.$stdobject->error, $stdobject->errors, 'errors');
		}
		$product->barcode_type_code = $stdobject->barcode_type_code;
		$product->barcode_type_coder = $stdobject->barcode_type_coder;
		$product->barcode_type_label = $stdobject->barcode_type_label;
	}

	if (!$error) {
		// With variants, keep room for the value refs appended to the parent ref
		$product->ref = fastproductBuildRef($db, $product, empty($combinations) ? 128 : 100);
		if ($product->ref === '') {
			setEventMessages($langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('Ref')), null, 'errors');
			$error++;
		}
	}

	if (!$error) {
		$errors = array();
		$newid = fastproductCreate($db, $user, $product, $combinations, $categories, $errors);
		if ($newid > 0) {
			setEventMessages($langs->trans('QuickCreateProductCreated', $product->ref, count($combinations)), null, 'mesgs');
			header('Location: '.$_SERVER['PHP_SELF'].'?id='.$newid.$backtopageparam);
			exit;
		}
		$messages = array();
		foreach (array_unique(array_filter($errors)) as $errorkey) {
			$messages[] = $langs->trans($errorkey);
		}
		setEventMessages(null, empty($messages) ? array($langs->trans('Error')) : $messages, 'errors');
	}
}


/*
 * View
 */

$form = new Form($db);

$object = new Product($db);
$object->type = Product::TYPE_PRODUCT;

llxHeader('', $langs->trans('QuickCreateTitle'), '', '', 0, 0, '', '', '', 'mod-fastproduct page-quickcreate');

// Step 2: quantity, price and barcode per variant
if ($id > 0) {
	if ($parenterror !== '') {
		print '<div class="error">'.$langs->trans($parenterror).'</div>';
		print '<div class="tabsAction"><a class="butAction" href="'.$_SERVER['PHP_SELF'].'">'.$langs->trans('QuickCreateAnother').'</a></div>';
		llxFooter();
		$db->close();
		exit;
	}

	$basetype = $parent->price_base_type == 'TTC' ? 'TTC' : 'HT';
	$basetypelabel = $langs->trans($basetype);
	$warehouseid = (int) $parent->fk_default_warehouse;
	$showstock = (isModEnabled('stock') && $warehouseid > 0);
	$canaddstock = ($showstock && $user->hasRight('stock', 'mouvement', 'creer'));
	$caneditprice = !getDolGlobalString('PRODUIT_MULTIPRICES');

	// Step-1 data, read only
	print load_fiche_titre($langs->trans('QuickCreateTitle'), '', 'product');
	print dol_get_fiche_head();
	print '<table class="border centpercent">';
	print '<tr><td class="titlefieldcreate">'.$langs->trans('Name').'</td><td>'.$parent->getNomUrl(1).' - '.dol_escape_htmltag($parent->label).'</td></tr>';
	if ($showstock) {
		require_once DOL_DOCUMENT_ROOT.'/product/stock/class/entrepot.class.php';
		$warehouse = new Entrepot($db);
		print '<tr><td>'.$langs->trans('Warehouse').'</td><td>'.($warehouse->fetch($warehouseid) > 0 ? $warehouse->getNomUrl(1) : '').'</td></tr>';
	}
	print '<tr><td>'.$langs->trans('SellingPrice').'</td><td>'.price(fastproductPrice($parent, $basetype)).' '.$basetypelabel.'</td></tr>';
	if ($showbarcode) {
		print '<tr><td>'.$langs->trans('BarcodeValue').'</td><td>'.dol_escape_htmltag($parent->barcode).'</td></tr>';
	}
	print '</table>';
	print dol_get_fiche_end();
	print '<p><a href="'.DOL_URL_ROOT.'/product/card.php?id='.((int) $parent->id).'">'.$langs->trans('Card').'</a></p>';

	// Quantity, price and barcode per variant
	print load_fiche_titre($langs->trans('QuickCreateStockAndPrices'), '', '');
	print '<form action="'.$_SERVER['PHP_SELF'].'?id='.((int) $parent->id).'" method="POST" name="formstock">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="savestock">';
	print '<input type="hidden" name="id" value="'.((int) $parent->id).'">';
	print '<input type="hidden" name="backtopage" value="'.dol_escape_htmltag($backtopage).'">';

	// Keep the entered values when the save failed
	$postedqty = $action == 'savestock' ? GETPOST('qty', 'array') : array();
	$postedprice = $action == 'savestock' ? GETPOST('price', 'array') : array();
	$postedbarcode = $action == 'savestock' ? GETPOST('barcode', 'array:alphanohtml') : array();

	// Helper field, not posted: its value is copied to the quantity of each variant
	if ($canaddstock && count($rows) > 1 && !empty($conf->use_javascript_ajax)) {
		print '<div class="marginbottomonly">';
		print '<label for="qtyforall">'.$langs->trans('QuickCreateQuantityForAll').'</label> ';
		print '<input type="text" inputmode="decimal" id="qtyforall" class="maxwidth75 right" autocomplete="off">';
		print '</div>';
	}

	print '<div class="div-table-responsive-no-min">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<td>'.$langs->trans('QuickCreateVariant').'</td>';
	if ($showstock) {
		print '<td class="right">'.$langs->trans('QuickCreateCurrentStock').'</td>';
		print '<td class="right">'.$langs->trans('QuickCreateQuantityToAdd').'</td>';
	}
	if ($showbarcode) {
		print '<td>'.$langs->trans('BarcodeValue').'</td>';
	}
	print '<td class="right">'.$langs->trans('SellingPrice').' ('.$basetypelabel.')</td>';
	print '</tr>';

	foreach ($rows as $productid => $row) {
		$rowproduct = $row['product'];
		print '<tr class="oddeven">';
		print '<td>'.dol_escape_htmltag($row['label']).' <span class="opacitymedium small">'.dol_escape_htmltag($rowproduct->ref).'</span></td>';
		if ($showstock) {
			$rowproduct->load_stock();
			$stock = isset($rowproduct->stock_warehouse[$warehouseid]) ? $rowproduct->stock_warehouse[$warehouseid]->real : 0;
			print '<td class="right">'.price2num($stock, 'MS').'</td>';
			$qty = isset($postedqty[$productid]) ? $postedqty[$productid] : '';
			print '<td class="right"><input type="text" inputmode="decimal" name="qty['.((int) $productid).']" class="maxwidth75 right" value="'.dol_escape_htmltag($qty).'"'.($canaddstock ? '' : ' disabled').'></td>';
		}
		if ($showbarcode) {
			$barcode = isset($postedbarcode[$productid]) ? $postedbarcode[$productid] : $rowproduct->barcode;
			print '<td class="nowraponall">'.img_picto('', 'barcode', 'class="pictofixedwidth"').'<input type="text" name="barcode['.((int) $productid).']" class="maxwidth150 variantbarcode" maxlength="180" autocomplete="off" value="'.dol_escape_htmltag($barcode).'"'.($createbarcode ? '' : ' disabled').'></td>';
		}
		$price = isset($postedprice[$productid]) ? $postedprice[$productid] : price(fastproductPrice($rowproduct, $basetype));
		print '<td class="right"><input type="text" inputmode="decimal" name="price['.((int) $productid).']" class="maxwidth100 right" value="'.dol_escape_htmltag($price).'"'.($caneditprice ? '' : ' disabled').'></td>';
		print '</tr>';
	}

	print '</table>';
	print '</div>';

	print '<div class="center">';
	print '<input type="submit" class="button button-save" value="'.$langs->trans('Save').'">';
	print ' <a class="button" href="'.$_SERVER['PHP_SELF'].($backtopage ? '?backtopage='.urlencode($backtopage) : '').'">'.$langs->trans('QuickCreateAnother').'</a>';
	print '</div>';
	print '</form>';

	if (!empty($conf->use_javascript_ajax)) {
		print '<script>
		jQuery(function($) {
			$("#qtyforall").on("input", function() {
				$("form[name=formstock] input[name^=\'qty[\']:enabled").val(this.value);
			}).on("keydown", function(e) {
				if (e.key === "Enter") {
					e.preventDefault();
				}
			});
			// A barcode scanner ends with Enter: go to the next variant instead of submitting the form
			$(".variantbarcode").on("keydown", function(e) {
				if (e.key === "Enter") {
					e.preventDefault();
					var fields = $(".variantbarcode:enabled");
					fields.eq(fields.index(this) + 1).trigger("focus").trigger("select");
				}
			});
		});
		</script>';
	}

	llxFooter();
	$db->close();
	exit;
}

// Load object modBarCodeProduct
$res = 0;
$modBarCodeProduct = null;
if (isModEnabled('barcode') && getDolGlobalString('BARCODE_USE_ON_PRODUCT') && getDolGlobalString('BARCODE_PRODUCT_ADDON_NUM')) {
	$module = strtolower(getDolGlobalString('BARCODE_PRODUCT_ADDON_NUM'));
	$dirbarcode = array_merge(array('/core/modules/barcode/'), $conf->modules_parts['barcode']);
	foreach ($dirbarcode as $dirroot) {
		$res = dol_include_once($dirroot.$module.'.php');
		if ($res) {
			break;
		}
	}
	if ($res > 0) {
		$modBarCodeProduct = new $module();
		'@phan-var-force ModeleNumRefBarCode $modBarCodeProduct';
	}
}

// Link to the full create form of the product module
$urladvanced = DOL_URL_ROOT.'/product/card.php?leftmenu=product&action=create&type='.Product::TYPE_PRODUCT.$backtopageparam;
$linkadvanced = '<a href="'.dol_escape_htmltag($urladvanced).'">'.$langs->trans('QuickCreateAdvanced').'</a>';

print load_fiche_titre($langs->trans('QuickCreateTitle'), $linkadvanced, 'product');

print '<form action="'.$_SERVER["PHP_SELF"].'" method="POST" name="formquickcreate">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="add">';
print '<input type="hidden" name="backtopage" value="'.dol_escape_htmltag($backtopage).'">';
if (!empty($modBarCodeProduct->code_auto)) {
	print '<input type="hidden" name="barcode_auto" value="1">';
}

print dol_get_fiche_head();

print '<table class="border centpercent">';

// Name
print '<tr><td class="titlefieldcreate fieldrequired">'.$langs->trans('Name').'</td><td>';
print '<input type="text" name="label" class="minwidth300 maxwidth400onsmartphone" maxlength="255" value="'.dol_escape_htmltag(GETPOST('label', 'alphanohtml')).'" autofocus>';
print '</td></tr>';

// Categories (same field as product/card.php, create form)
if (isModEnabled('category')) {
	print '<tr><td>'.$langs->trans('Categories').'</td><td>';
	print $form->selectCategories(Categorie::TYPE_PRODUCT, 'categories', $object);
	print '</td></tr>';
}

// Warehouse
if (isModEnabled('stock')) {
	require_once DOL_DOCUMENT_ROOT.'/product/class/html.formproduct.class.php';
	$formproduct = new FormProduct($db);

	// 'ifone' preselects the warehouse when only one open warehouse exists
	$fk_default_warehouse = GETPOSTISSET('fk_default_warehouse') ? GETPOSTINT('fk_default_warehouse') : 'ifone';

	print '<tr><td class="fieldrequired">'.$langs->trans('Warehouse').'</td><td>';
	print img_picto($langs->trans('Warehouse'), 'stock', 'class="pictofixedwidth"');
	print $formproduct->selectWarehouses($fk_default_warehouse, 'fk_default_warehouse', 'warehouseopen', 1, 0, 0, '', 0, 0, array(), 'minwidth300 widthcentpercentminusxx maxwidth500');
	print '</td></tr>';
}

// Variations
if (isModEnabled('variants')) {
	require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductAttribute.class.php';
	require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductAttributeValue.class.php';

	$selectedfeatures = GETPOST('features', 'array');
	$prodattr = new ProductAttribute($db);
	$prodattrval = new ProductAttributeValue($db);

	print '<tr><td>'.$form->textwithpicto($langs->trans('Variations'), $langs->trans('VariationsHelp')).'</td><td>';
	print '<select id="features" name="features[]" class="flat minwidth300 widthcentpercentminusxx maxwidth500" multiple>';
	foreach ($prodattr->fetchAll() as $attribute) {
		print '<optgroup label="'.dol_escape_htmltag($attribute->label).'">';
		foreach ($prodattrval->fetchAllByProductAttribute($attribute->id) as $attributevalue) {
			// Same "attributeid-valueid" format as variants/combinations.php
			$key = $attribute->id.'-'.$attributevalue->id;
			print '<option value="'.$key.'"'.(in_array($key, $selectedfeatures) ? ' selected' : '').'>';
			print dol_escape_htmltag($attributevalue->value);
			print '</option>';
		}
		print '</optgroup>';
	}
	print '</select>';
	print ajax_combobox('features');
	print '</td></tr>';
}

// Price
print '<tr><td>'.$langs->trans('SellingPrice').'</td><td>';
print '<input name="price" class="maxwidth75" value="'.dol_escape_htmltag(GETPOST('price')).'"> ';
$price_base_type = GETPOSTISSET('price_base_type') ? GETPOST('price_base_type', 'aZ09') : getDolGlobalString('PRODUCT_PRICE_BASE_TYPE');
print $form->selectPriceBaseType($price_base_type, 'price_base_type');
print ajax_combobox('select_price_base_type');
print '</td></tr>';

// Barcode (copied from product/card.php, create form)
if ($showbarcode) {
	print '<tr><td>'.$langs->trans('BarcodeType').'</td><td>';
	if (GETPOSTISSET('fk_barcode_type')) {
		$fk_barcode_type = GETPOST('fk_barcode_type') ? GETPOST('fk_barcode_type') : 0;
	} else {
		if (empty($fk_barcode_type) && getDolGlobalString('PRODUIT_DEFAULT_BARCODE_TYPE')) {
			$fk_barcode_type = getDolGlobalInt("PRODUIT_DEFAULT_BARCODE_TYPE");
		} else {
			$fk_barcode_type = 0;
		}
	}
	require_once DOL_DOCUMENT_ROOT.'/core/class/html.formbarcode.class.php';
	$formbarcode = new FormBarCode($db);
	print $formbarcode->selectBarcodeType($fk_barcode_type, 'fk_barcode_type', 1);
	print '</td>';
	print '</tr>';

	print '<tr>';
	print '<td'.((is_object($modBarCodeProduct) && $modBarCodeProduct->code_null) ? '' : ' class="fieldrequired"').'>'.$langs->trans("BarcodeValue").'</td><td>';
	$tmpcode = GETPOSTISSET('barcode') ? GETPOST('barcode') : $object->barcode;
	if (empty($tmpcode) && is_object($modBarCodeProduct) && !empty($modBarCodeProduct->code_auto)) {
		$tmpcode = $modBarCodeProduct->getNextValue($object, $fk_barcode_type);
	}
	print img_picto('', 'barcode', 'class="pictofixedwidth"');
	// Without the right to set a barcode, the posted value is ignored, so the field is read only
	print '<input class="maxwidth150" type="text" name="barcode" value="'.dol_escape_htmltag($tmpcode).'"'.($createbarcode ? '' : ' disabled').'>';
	print '</td></tr>';
}

print '</table>';

print dol_get_fiche_end();

print $form->buttonsSaveCancel('Create');

print '</form>';

llxFooter();
$db->close();
