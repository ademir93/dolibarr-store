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
 * Any failure rolls back everything.
 *
 * @param	DoliDB						$db				Database handler
 * @param	User						$user			User
 * @param	Product						$product		Parent product, ready to be created
 * @param	array<int,array<int,int>>	$combinations	Combinations from fastproductCartesian()
 * @param	string[]					$errors			Filled with error keys or messages
 * @return	int											Parent product id, or -1 on error
 */
function fastproductCreate($db, $user, $product, array $combinations, array &$errors)
{
	$db->begin();

	$id = $product->create($user);
	if ($id <= 0) {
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
			if ($prodcomb->createProductCombination($user, $parent, $combination, array(), $pricevarpercent, $pricevar, 0.0) < 0) {
				$errors = array_merge(array($prodcomb->error), $prodcomb->errors);
				$db->rollback();
				return -1;
			}
		}
	}

	$db->commit();
	return $id;
}
