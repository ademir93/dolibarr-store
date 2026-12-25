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
 * \file        htdocs/custom/fastproduct/lib/fastproduct.lib.php
 * \ingroup     fastproduct
 * \brief       Functions for the Quick Create page
 */

/**
 * Build the ref of a new product.
 * Automatic numbering module: use its next value. Otherwise build the ref from the name.
 *
 * @param	DoliDB		$db			Database handler
 * @param	Product		$product	Product being created (label and type set)
 * @param	int			$maxlength	Maximum length of a ref built from the name
 * @return	string					Ref, or '' on error
 */
function fastproductBuildRef($db, $product, $maxlength = 128)
{
	$module = getDolGlobalString('PRODUCT_CODEPRODUCT_ADDON', 'mod_codeproduct_leopard');
	if (substr($module, 0, 16) == 'mod_codeproduct_' && substr($module, -3) == 'php') {
		$module = substr($module, 0, dol_strlen($module) - 4);
	}
	if (dol_include_once('/core/modules/product/'.$module.'.php') > 0) {
		$modCodeProduct = new $module();
		'@phan-var-force ModeleProductCode $modCodeProduct';
		if (!empty($modCodeProduct->code_auto)) {
			$ref = (string) $modCodeProduct->getNextValue($product, $product->type);
			return ($ref === '' || $ref === '-1') ? '' : $ref;
		}
	}

	$slug = dol_strtoupper(dol_string_unaccent($product->label));
	$slug = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '-', $slug), '-');
	if ($slug === '') {
		$slug = 'PRODUCT';
	}

	$suffix = '';
	$i = 1;
	do {
		$ref = dol_substr($slug, 0, $maxlength - strlen($suffix)).$suffix;

		$sql = "SELECT rowid FROM ".$db->prefix()."product";
		$sql .= " WHERE ref = '".$db->escape($ref)."' AND entity IN (".getEntity('product').")";
		$resql = $db->query($sql);
		if (!$resql) {
			return '';
		}
		$exists = $db->num_rows($resql);
		$i++;
		$suffix = '-'.$i;
	} while ($exists);

	return $ref;
}

/**
 * Parse the posted "attributeid-valueid" strings and group the value ids by attribute.
 * Unknown ids, values of another attribute and duplicates are dropped.
 *
 * @param	DoliDB					$db			Database handler
 * @param	string[]				$features	Posted features
 * @return	array<int,int[]>					array(attribute id => value ids)
 */
function fastproductGroupFeatures($db, array $features)
{
	require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductAttribute.class.php';
	require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductAttributeValue.class.php';

	$grouped = array();
	foreach ($features as $feature) {
		$reg = array();
		if (!preg_match('/^(\d+)-(\d+)$/', (string) $feature, $reg)) {
			continue;
		}
		$attrid = (int) $reg[1];
		$valueid = (int) $reg[2];

		$attribute = new ProductAttribute($db);
		$value = new ProductAttributeValue($db);
		if ($attribute->fetch($attrid) <= 0 || $value->fetch($valueid) <= 0 || (int) $value->fk_product_attribute !== $attrid) {
			continue;
		}
		$grouped[$attrid][$valueid] = $valueid;
	}

	return array_map('array_values', $grouped);
}

/**
 * Cartesian product: one value per attribute in each combination.
 *
 * @param	array<int,int[]>		$grouped	array(attribute id => value ids)
 * @return	array<int,array<int,int>>			List of array(attribute id => value id), empty if nothing to combine
 */
function fastproductCartesian(array $grouped)
{
	if (empty($grouped)) {
		return array();
	}

	$combinations = array(array());
	foreach ($grouped as $attrid => $valueids) {
		$next = array();
		foreach ($combinations as $combination) {
			foreach ($valueids as $valueid) {
				$combination[$attrid] = $valueid;
				$next[] = $combination;
			}
		}
		$combinations = $next;
	}

	return $combinations;
}

/**
 * Create the parent product and one variant per combination in a single transaction.
 * The categories are set on the parent and copied to each variant.
 * Any failure rolls back everything.
 *
 * @param	DoliDB						$db				Database handler
 * @param	User						$user			User
 * @param	Product						$product		Parent product, ready to be created
 * @param	array<int,array<int,int>>	$combinations	Combinations from fastproductCartesian()
 * @param	int[]						$categories		Product category ids
 * @param	string[]					$errors			Filled with error keys or messages
 * @return	int											Parent product id, or -1 on error
 */
function fastproductCreate($db, $user, $product, array $combinations, array $categories, array &$errors)
{
	$db->begin();

	$id = $product->create($user);
	if ($id <= 0) {
		$errors = array_merge(array($product->error), $product->errors);
		$db->rollback();
		return -1;
	}

	if (!empty($categories) && $product->setCategories($categories) < 0) {
		$errors = array_merge(array($product->error), $product->errors);
		$db->rollback();
		return -1;
	}

	if (!empty($combinations)) {
		require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductCombination.class.php';
		require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductCombination2ValuePair.class.php';

		// Variants are cloned from the parent, so clone it as stored in database
		$parent = new Product($db);
		if ($parent->fetch($id) <= 0 || $parent->fetchBarCode() < 0) {
			$errors = array_merge(array($parent->error), $parent->errors);
			$db->rollback();
			return -1;
		}

		// No price impact: variants start at the parent price
		$pricevar = 0.0;
		$pricevarpercent = false;
		if (getDolGlobalString('PRODUIT_MULTIPRICES')) {
			$limit = getDolGlobalInt('PRODUIT_MULTIPRICES_LIMIT');
			$pricevar = array_fill(1, $limit, 0.0);
			$pricevarpercent = array_fill(1, $limit, false);
		}

		foreach ($combinations as $combination) {
			$prodcomb = new ProductCombination($db);
			if ($prodcomb->createProductCombination($user, $parent, $combination, array(), $pricevarpercent, $pricevar, 0.0, false, '', !empty($categories)) < 0) {
				$errors = array_merge(array($prodcomb->error), $prodcomb->errors);
				$db->rollback();
				return -1;
			}
		}
	}

	$db->commit();
	return $id;
}

/**
 * Rows of step 2: one per variant, or one for the product itself when it has no variant.
 *
 * @param	DoliDB		$db			Database handler
 * @param	Product		$parent		Parent product
 * @return	array<int,array{product:Product,comb:?ProductCombination,label:string}>|int	Rows indexed by product id, or -1 on error
 */
function fastproductGetRows($db, $parent)
{
	require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductCombination.class.php';
	require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductCombination2ValuePair.class.php';
	require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductAttributeValue.class.php';

	$prodcomb = new ProductCombination($db);
	$combinations = $prodcomb->fetchAllByFkProductParent($parent->id);
	if (!is_array($combinations)) {
		return -1;
	}
	if (empty($combinations)) {
		return array((int) $parent->id => array('product' => $parent, 'comb' => null, 'label' => (string) $parent->label));
	}

	// Creation order follows the order of the attribute values (S, M, L, XL). Sorting by ref would not.
	usort($combinations, function ($a, $b) {
		return (int) $a->id <=> (int) $b->id;
	});

	$rows = array();
	$pair = new ProductCombination2ValuePair($db);
	foreach ($combinations as $combination) {
		$child = new Product($db);
		if ($child->fetch($combination->fk_product_child) <= 0) {
			return -1;
		}
		$pairs = $pair->fetchByFkCombination($combination->id);
		if (!is_array($pairs)) {
			return -1;
		}
		$values = array();
		foreach ($pairs as $valuepair) {
			$value = new ProductAttributeValue($db);
			if ($value->fetch($valuepair->fk_prod_attr_val) > 0) {
				$values[] = $value->value;
			}
		}
		$rows[(int) $child->id] = array('product' => $child, 'comb' => $combination, 'label' => implode(' / ', $values));
	}

	return $rows;
}

/**
 * Read a positive number typed by the user.
 * price2num() alone drops the thousand separator wherever it is, so "2,5" would become 25 when "," is that separator.
 * Here a thousand separator counts only before groups of 3 digits. Otherwise "." and "," are both a decimal point.
 *
 * @param	string		$value		Typed value
 * @return	float|null				Number, or null if the value is not a positive number
 */
function fastproductParseNumber($value)
{
	global $langs;

	$value = (string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $value);

	$dec = $langs->transnoentitiesnoconv('SeparatorDecimal') == ',' ? ',' : '.';
	$thousand = $langs->transnoentitiesnoconv('SeparatorThousand');
	if (($thousand == ',' || $thousand == '.') && $thousand != $dec) {
		$grouped = '/^[1-9]\d{0,2}('.preg_quote($thousand, '/').'\d{3})+('.preg_quote($dec, '/').'\d+)?$/';
		if (preg_match($grouped, $value)) {
			return (float) str_replace(array($thousand, $dec), array('', '.'), $value);
		}
	}

	if (preg_match('/^\d+([.,]\d+)?$/', $value)) {
		return (float) str_replace(',', '.', $value);
	}

	return null;
}

/**
 * Selling price of a product in the given price base type.
 *
 * @param	Product		$product		Product
 * @param	string		$basetype		'HT' or 'TTC'
 * @return	float
 */
function fastproductPrice($product, $basetype)
{
	return (float) price2num($basetype == 'TTC' ? $product->price_ttc : $product->price, 'MU');
}

/**
 * Check that no other product uses a barcode.
 *
 * @param	DoliDB		$db			Database handler
 * @param	string		$barcode	Barcode
 * @param	int			$productid	Id of the product that will get the barcode
 * @return	bool					False if the barcode is used, or on error
 */
function fastproductIsBarcodeFree($db, $barcode, $productid)
{
	$sql = "SELECT rowid FROM ".$db->prefix()."product";
	$sql .= " WHERE barcode = '".$db->escape($barcode)."'";
	$sql .= " AND entity IN (".getEntity('product').")";
	$sql .= " AND rowid <> ".((int) $productid);
	$resql = $db->query($sql);

	return $resql && $db->num_rows($resql) == 0;
}

/**
 * Add the entered quantities to the default warehouse of the parent and save the changed prices and barcodes.
 * All rows are validated first, then written in a single transaction.
 *
 * @param	DoliDB		$db			Database handler
 * @param	User		$user		User
 * @param	Product		$parent		Parent product
 * @param	array<int,array{product:Product,comb:?ProductCombination,label:string}>	$rows	Rows from fastproductGetRows()
 * @param	array<mixed>	$qtys		Posted quantities indexed by product id
 * @param	array<mixed>	$prices		Posted prices indexed by product id
 * @param	array<mixed>	$barcodes	Posted barcodes indexed by product id, empty if the user cannot set barcodes
 * @param	string[]	$errors		Filled with error messages
 * @return	int						1 if OK, -1 on error
 */
function fastproductSaveStockAndPrices($db, $user, $parent, array $rows, array $qtys, array $prices, array $barcodes, array &$errors)
{
	global $langs;

	// Posted ids must be rows of this parent
	foreach (array_merge(array_keys($qtys), array_keys($prices), array_keys($barcodes)) as $postedid) {
		if (!isset($rows[$postedid])) {
			$errors[] = $langs->trans('ErrorQuickCreateUnknownProduct', (int) $postedid);
			return -1;
		}
	}

	$basetype = $parent->price_base_type == 'TTC' ? 'TTC' : 'HT';
	$warehouseid = (int) $parent->fk_default_warehouse;

	$newqtys = array();
	$newprices = array();
	$newbarcodes = array();
	$seenbarcodes = array();
	foreach ($rows as $productid => $row) {
		$qty = isset($qtys[$productid]) && is_string($qtys[$productid]) ? trim($qtys[$productid]) : '';
		if ($qty !== '') {
			$number = fastproductParseNumber($qty);
			if ($number === null) {
				$errors[] = $row['label'].': '.$langs->trans('ErrorFieldFormat', $langs->transnoentitiesnoconv('Quantity'));
			} elseif ((float) price2num($number, 'MS') > 0) {
				$newqtys[$productid] = (float) price2num($number, 'MS');
			}
		}

		// An empty price keeps the current price
		$price = isset($prices[$productid]) && is_string($prices[$productid]) ? trim($prices[$productid]) : '';
		if ($price !== '') {
			$number = fastproductParseNumber($price);
			if ($number === null) {
				$errors[] = $row['label'].': '.$langs->trans('ErrorFieldFormat', $langs->transnoentitiesnoconv('SellingPrice'));
			} elseif ((float) price2num($number, 'MU') !== fastproductPrice($row['product'], $basetype)) {
				$newprices[$productid] = (float) price2num($number, 'MU');
			}
		}

		// An empty barcode removes the current one. A row that is not posted keeps it.
		if (isset($barcodes[$productid]) && is_string($barcodes[$productid])) {
			$barcode = trim($barcodes[$productid]);
			$barcodekey = dol_strtoupper($barcode);
			if ($barcode !== '' && isset($seenbarcodes[$barcodekey])) {
				$errors[] = $row['label'].': '.$langs->trans('ErrorBarCodeAlreadyUsed').' ('.$barcode.')';
			} elseif ($barcode !== trim((string) $row['product']->barcode)) {
				// Without a barcode numbering module, core does not check that the barcode is unique
				if ($barcode !== '' && !fastproductIsBarcodeFree($db, $barcode, $productid)) {
					$errors[] = $row['label'].': '.$langs->trans('ErrorBarCodeAlreadyUsed').' ('.$barcode.')';
				} else {
					$newbarcodes[$productid] = $barcode;
				}
			}
			$seenbarcodes[$barcodekey] = true;
		}
	}

	if (!empty($newqtys)) {
		if (!isModEnabled('stock') || !$user->hasRight('stock', 'mouvement', 'creer')) {
			$errors[] = $langs->trans('NotEnoughPermissions');
		} elseif ($warehouseid <= 0) {
			$errors[] = $langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('Warehouse'));
		}
	}
	// Price levels are out of scope of this page
	if (!empty($newprices) && getDolGlobalString('PRODUIT_MULTIPRICES')) {
		$errors[] = $langs->trans('ErrorQuickCreateMultiprices');
	}
	if (!empty($errors)) {
		return -1;
	}

	$inventorycode = 'FASTPRODUCT-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');

	$db->begin();

	foreach ($rows as $productid => $row) {
		$product = $row['product'];

		if (isset($newprices[$productid])) {
			$newprice = $newprices[$productid];
			$comb = $row['comb'];
			if ($comb !== null) {
				// Store the price as an impact on the parent price, so a later parent price change keeps it
				$comb->variation_price = $newprice - fastproductPrice($parent, $basetype);
				$comb->variation_price_percentage = 0;
				$result = $comb->update($user);
				// update() does not report a failed child price update, so read the price again
				$check = new Product($db);
				if ($result < 0 || $check->fetch($productid) <= 0 || fastproductPrice($check, $basetype) !== $newprice) {
					$errors[] = $row['label'].': '.$langs->trans($comb->error ? $comb->error : 'Error');
				}
			} else {
				// Pass the current values, otherwise updatePrice() resets them
				$minprice = $basetype == 'TTC' ? $product->price_min_ttc : $product->price_min;
				$localtaxes = array($product->localtax1_type, $product->localtax1_tx, $product->localtax2_type, $product->localtax2_tx);
				if ($product->updatePrice($newprice, $basetype, $user, $product->tva_tx, $minprice, 0, $product->tva_npr, $product->price_by_qty, 0, $localtaxes, (string) $product->default_vat_code) <= 0) {
					$errors[] = $row['label'].': '.$langs->trans($product->error ? $product->error : 'Error');
				}
			}
		}

		if (empty($errors) && isset($newbarcodes[$productid])) {
			// Fetch again: a price update above changes the stored product
			$barcodeproduct = new Product($db);
			$result = $barcodeproduct->fetch($productid);
			if ($result > 0) {
				if (empty($barcodeproduct->barcode_type)) {
					// Same type as the parent, or the default type
					$barcodeproduct->barcode_type = $parent->barcode_type ? $parent->barcode_type : getDolGlobalInt('PRODUIT_DEFAULT_BARCODE_TYPE');
				}
				$result = $barcodeproduct->fetchBarCode() < 0 ? -1 : 1;
			}
			if ($result > 0) {
				$barcodeproduct->barcode = $newbarcodes[$productid];
				$result = $barcodeproduct->update($productid, $user);
			}
			if ($result <= 0) {
				$messages = array_unique(array_filter(array_merge(array($barcodeproduct->error), $barcodeproduct->errors)));
				foreach (empty($messages) ? array('Error') : $messages as $message) {
					$errors[] = $row['label'].': '.$langs->trans($message);
				}
			}
		}

		if (empty($errors) && isset($newqtys[$productid])) {
			// Fetch again: a price update above changes the stored product
			$stockproduct = new Product($db);
			if ($stockproduct->fetch($productid) <= 0 || $stockproduct->correct_stock($user, $warehouseid, $newqtys[$productid], 0, $langs->transnoentitiesnoconv('QuickCreateInitialStock'), 0, $inventorycode) <= 0) {
				$errors[] = $row['label'].': '.$langs->trans($stockproduct->error ? $stockproduct->error : 'Error');
			}
		}

		if (!empty($errors)) {
			$db->rollback();
			return -1;
		}
	}

	$db->commit();
	return 1;
}

/**
 * Physical stock of products in each warehouse.
 *
 * @param	DoliDB		$db				Database handler
 * @param	int[]		$productids		Product ids
 * @return	array{warehouses:array<int,string>,qty:array<int,array<int,float>>}|int
 *										Warehouse names indexed by id and sorted by name, and non zero quantities
 *										indexed by product id then warehouse id. -1 on error.
 *										A closed warehouse is listed only if it holds some of these products.
 */
function fastproductGetStockByWarehouse($db, array $productids)
{
	require_once DOL_DOCUMENT_ROOT.'/product/stock/class/entrepot.class.php';

	$productids = array_map('intval', $productids);
	$result = array('warehouses' => array(), 'qty' => array());

	$sql = "SELECT e.rowid, e.ref, e.statut, ps.fk_product, ps.reel";
	$sql .= " FROM ".$db->prefix()."entrepot as e";
	$sql .= " LEFT JOIN ".$db->prefix()."product_stock as ps ON ps.fk_entrepot = e.rowid AND ps.reel <> 0";
	$sql .= " AND ps.fk_product IN (".$db->sanitize(implode(',', $productids)).")";
	$sql .= " WHERE e.entity IN (".getEntity('stock').")";
	$sql .= " ORDER BY e.ref, e.rowid";
	$resql = $db->query($sql);
	if (!$resql) {
		return -1;
	}
	while ($obj = $db->fetch_object($resql)) {
		if ((int) $obj->statut === Entrepot::STATUS_CLOSED && $obj->fk_product === null) {
			continue;
		}
		$result['warehouses'][(int) $obj->rowid] = (string) $obj->ref;
		if ($obj->fk_product !== null) {
			$result['qty'][(int) $obj->fk_product][(int) $obj->rowid] = (float) $obj->reel;
		}
	}
	$db->free($resql);

	return $result;
}
