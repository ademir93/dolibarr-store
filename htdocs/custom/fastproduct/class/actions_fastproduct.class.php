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
 * \file    htdocs/custom/fastproduct/class/actions_fastproduct.class.php
 * \ingroup fastproduct
 * \brief   Hooks for the Fast Product module.
 */

/**
 * Class ActionsFastproduct
 */
class ActionsFastproduct
{
	/**
	 * @var DoliDB Database handler.
	 */
	public $db;

	/**
	 * @var string Error code (or message)
	 */
	public $error = '';

	/**
	 * @var string[] Errors
	 */
	public $errors = array();

	/**
	 * @var string[] Warnings
	 */
	public $warnings = array();

	/**
	 * @var array<int,array<string,mixed>> Hook results
	 */
	public $results = array();

	/**
	 * @var string HTML printed by the hook
	 */
	public $resprints = '';

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Move the Quick Create entry right after the Statistics entry of the Products block.
	 * Dolibarr appends module entries at the end of the block, which is below Tags/categories
	 * when CATEGORY_EDIT_IN_MENU_NOT_IN_POPUP is on.
	 *
	 * @param  array<string,mixed>              $parameters Hook parameters
	 * @param  array<int,array<string,mixed>>   $menuitems  Left menu entries
	 * @return int                                          0 to keep the menu as is, 1 to replace it with $this->results
	 */
	public function menuLeftMenuItems($parameters, &$menuitems)
	{
		$this->results = array();

		if ($parameters['mainmenu'] != 'products') {
			return 0;
		}

		$items = array_values($menuitems);
		$from = null;
		$statistics = null;
		foreach ($items as $key => $item) {
			if ($item['leftmenu'] == 'fastproduct') {
				$from = $key;
			} elseif (strpos($item['url'], '/product/stats/card.php') === 0 && strpos($item['url'], 'type=0') !== false) {
				$statistics = $key;
			}
		}
		// No entry (user without the right) or no Statistics entry: nothing to move.
		if ($from === null || $statistics === null) {
			return 0;
		}

		$entry = array_splice($items, $from, 1);
		if ($from < $statistics) {
			$statistics--;
		}

		// Insert after Statistics and its own sub-entries.
		$to = $statistics + 1;
		while (isset($items[$to]) && $items[$to]['level'] > $items[$statistics]['level']) {
			$to++;
		}
		// Core sorts the menu by 'position' after this hook: take the one of Statistics,
		// else the module position (1000+) sends the entry back to the end of the block.
		$entry[0]['position'] = $items[$statistics]['position'];
		array_splice($items, $to, 0, $entry);

		$this->results = $items;

		return 1;
	}

	/**
	 * Check that the Quick Edit column can be shown on the product list.
	 *
	 * @param  array<string,mixed> $parameters Hook parameters
	 * @return bool                            True on the product list for a user who can use Quick Create
	 */
	private function canShowQuickEdit($parameters)
	{
		global $user;

		return in_array('productservicelist', explode(':', (string) $parameters['context']))
			&& isModEnabled('fastproduct')
			&& $user->hasRight('produit', 'creer');
	}

	/**
	 * Check that the Stock column can be shown on the product list.
	 *
	 * @param  array<string,mixed> $parameters Hook parameters
	 * @return bool                            True on the product list for a user who can read stocks
	 */
	private function canShowStock($parameters)
	{
		global $user;

		return in_array('productservicelist', explode(':', (string) $parameters['context']))
			&& isModEnabled('fastproduct')
			&& isModEnabled('stock')
			&& $user->hasRight('stock', 'lire');
	}

	/**
	 * Limit the default columns of the product list to the ones used in the store.
	 * The other columns stay available in the column selector, and a selection saved by a user wins.
	 *
	 * @param  array<string,mixed> $parameters Hook parameters
	 * @return void
	 */
	private function setDefaultColumns($parameters)
	{
		global $type;

		// The product list and the service list share the same page and hook context.
		if (!in_array('productservicelist', explode(':', (string) $parameters['context'])) || (string) $type === '1') {
			return;
		}

		// p.sellprice1 replaces p.sellprice when price levels are enabled.
		$defaults = array('p.ref', 'p.barcode', 'p.sellprice', 'p.sellprice1', 'p.stock', 'ef.nopcommerce_external_id');
		foreach ($parameters['arrayfields'] as $key => $field) {
			$parameters['arrayfields'][$key]['checked'] = in_array($key, $defaults, true) ? '1' : '0';
		}
	}

	/**
	 * Set the default columns of the product list and add the Stock and Quick Edit columns to its fields,
	 * so they can be hidden from the column selector.
	 *
	 * @param  array<string,mixed> $parameters Hook parameters
	 * @param  CommonObject        $object     Current object
	 * @param  string              $action     Current action
	 * @return int                             0
	 */
	public function completeArrayFields($parameters, &$object, &$action)
	{
		global $langs;

		$this->setDefaultColumns($parameters);

		$langs->load('fastproduct@fastproduct');
		// $parameters['arrayfields'] is a reference to the $arrayfields of the list
		if ($this->canShowStock($parameters)) {
			$parameters['arrayfields']['fastproduct.stock'] = array(
				'label' => $langs->trans('StockByWarehouse'),
				'checked' => '1',
				'enabled' => '1',
				'position' => 1090,
			);
		}
		if ($this->canShowQuickEdit($parameters)) {
			$parameters['arrayfields']['fastproduct.quickedit'] = array(
				'label' => $langs->trans('QuickEdit'),
				'checked' => '1',
				'enabled' => '1',
				'position' => 1100,
			);
		}

		return 0;
	}

	/**
	 * Add the stock of each product with all its variants to the query of the product list.
	 *
	 * @param  array<string,mixed> $parameters Hook parameters
	 * @param  CommonObject        $object     Current object
	 * @param  string              $action     Current action
	 * @return int                             0
	 */
	public function printFieldListSelect($parameters, &$object, &$action)
	{
		$this->resprints = '';
		if (!$this->canShowStock($parameters)) {
			return 0;
		}

		$sum = "SELECT SUM(fps.reel) FROM ".$this->db->prefix()."product_stock as fps";
		$sum .= " INNER JOIN ".$this->db->prefix()."entrepot as fpe ON fpe.rowid = fps.fk_entrepot AND fpe.entity IN (".getEntity('stock').")";
		$total = "COALESCE((".$sum." WHERE fps.fk_product = p.rowid), 0)";
		if (isModEnabled('variants')) {
			$total .= " + COALESCE((".$sum;
			$total .= " INNER JOIN ".$this->db->prefix()."product_attribute_combination as fpc ON fpc.fk_product_child = fps.fk_product";
			$total .= " WHERE fpc.fk_product_parent = p.rowid), 0)";
		}
		$this->resprints = ", ".$total." as fastproduct_totalstock";

		return 0;
	}

	/**
	 * Sort the product list by the total stock when the user sorts by physical stock.
	 * This is the last hook before core adds the sort to the query.
	 *
	 * @param  array<string,mixed> $parameters Hook parameters
	 * @param  CommonObject        $object     Current object
	 * @param  string              $action     Current action
	 * @return int                             0
	 */
	public function printFieldListWhere($parameters, &$object, &$action)
	{
		global $sortfield;

		$this->resprints = '';
		if ($sortfield === 'p.stock' && $this->canShowStock($parameters)) {
			$sortfield = 'fastproduct_totalstock,p.ref';
		}

		return 0;
	}

	/**
	 * Give the sort field of core back after the query, for the links and the arrow of the column titles.
	 *
	 * @param  array<string,mixed> $parameters Hook parameters
	 * @param  CommonObject        $object     Current object
	 * @param  string              $action     Current action
	 * @return int                             0
	 */
	public function printFieldListSearchParam($parameters, &$object, &$action)
	{
		global $sortfield;

		$this->resprints = '';
		if ($sortfield === 'fastproduct_totalstock,p.ref') {
			$sortfield = 'p.stock';
		}

		return 0;
	}

	/**
	 * Use the total stock as physical stock of a row of the product list.
	 *
	 * @param  array<string,mixed> $parameters Hook parameters
	 * @param  CommonObject        $object     Product object used by core for all rows
	 * @param  string              $action     Current action
	 * @return int                             0, core still fills the object
	 */
	public function loadStaticObject($parameters, &$object, &$action)
	{
		if (!$this->canShowStock($parameters) || !isset($parameters['staticdata']->fastproduct_totalstock)) {
			return 0;
		}

		if (!$object instanceof FastProductListProduct) {
			dol_include_once('/fastproduct/class/fastproductlistproduct.class.php');
			$object = new FastProductListProduct($this->db);
		}
		$object->totalstock = (float) price2num($parameters['staticdata']->fastproduct_totalstock, 'MS');

		return 0;
	}

	/**
	 * Print the empty search cells of the Stock and Quick Edit columns.
	 *
	 * @param  array<string,mixed> $parameters Hook parameters
	 * @param  CommonObject        $object     Current object
	 * @param  string              $action     Current action
	 * @return int                             0
	 */
	public function printFieldListOption($parameters, &$object, &$action)
	{
		$this->resprints = '';
		if ($this->canShowStock($parameters) && !empty($parameters['arrayfields']['fastproduct.stock']['checked'])) {
			$this->resprints .= '<td class="liste_titre"></td>';
		}
		if ($this->canShowQuickEdit($parameters) && !empty($parameters['arrayfields']['fastproduct.quickedit']['checked'])) {
			$this->resprints .= '<td class="liste_titre"></td>';
		}

		return 0;
	}

	/**
	 * Print the titles of the Stock and Quick Edit columns, and load the script of the stock popup.
	 *
	 * @param  array<string,mixed> $parameters Hook parameters
	 * @param  CommonObject        $object     Current object
	 * @param  string              $action     Current action
	 * @return int                             0
	 */
	public function printFieldListTitle($parameters, &$object, &$action)
	{
		$this->resprints = '';
		if ($this->canShowStock($parameters) && !empty($parameters['arrayfields']['fastproduct.stock']['checked'])) {
			$this->resprints .= getTitleFieldOfList($parameters['arrayfields']['fastproduct.stock']['label'], 0, $_SERVER['PHP_SELF'], '', '', '', '', '', '', 'center ', 1);
			$jsfile = '/fastproduct/js/stockpopup.js';
			$this->resprints .= '<script src="'.dol_buildpath($jsfile, 1).'?v='.((int) filemtime(dol_buildpath($jsfile, 0))).'"></script>';
			$parameters['totalarray']['nbfield']++;
		}
		if ($this->canShowQuickEdit($parameters) && !empty($parameters['arrayfields']['fastproduct.quickedit']['checked'])) {
			$this->resprints .= getTitleFieldOfList($parameters['arrayfields']['fastproduct.quickedit']['label'], 0, $_SERVER['PHP_SELF'], '', '', '', '', '', '', 'center ', 1);
			$parameters['totalarray']['nbfield']++;
		}

		return 0;
	}

	/**
	 * Print the Stock and Quick Edit buttons of a product row. A variant opens them on its parent product.
	 * Services get empty cells: Quick Create and the stock popup only handle products.
	 *
	 * @param  array<string,mixed> $parameters Hook parameters
	 * @param  CommonObject        $object     Current object
	 * @param  string              $action     Current action
	 * @return int                             0
	 */
	public function printFieldListValue($parameters, &$object, &$action)
	{
		global $langs;

		$this->resprints = '';
		$showstock = $this->canShowStock($parameters) && !empty($parameters['arrayfields']['fastproduct.stock']['checked']);
		$showquickedit = $this->canShowQuickEdit($parameters) && !empty($parameters['arrayfields']['fastproduct.quickedit']['checked']);
		if (!$showstock && !$showquickedit) {
			return 0;
		}

		$obj = $parameters['obj'];
		$isproduct = (int) $obj->fk_product_type == Product::TYPE_PRODUCT;
		$productid = empty($obj->fk_product_parent) ? (int) $obj->rowid : (int) $obj->fk_product_parent;
		$class = 'butAction butActionSmall marginleftonly marginrightonly';

		if ($showstock) {
			$this->resprints .= '<td class="center nowraponall">';
			if ($isproduct) {
				$this->resprints .= '<a class="'.$class.' fastproduct-stock-button" href="'.DOL_URL_ROOT.'/product/stock/product.php?id='.$productid.'"';
				$this->resprints .= ' data-popup-url="'.dol_escape_htmltag(dol_buildpath('/fastproduct/ajax/stockbywarehouse.php', 1).'?id='.$productid).'"';
				$this->resprints .= ' data-error="'.dol_escape_htmltag($langs->trans('Error')).'">'.$langs->trans('ShowStockByWarehouse').'</a>';
			}
			$this->resprints .= '</td>';
			if (empty($parameters['i'])) {
				$parameters['totalarray']['nbfield']++;
			}
		}

		if ($showquickedit) {
			$this->resprints .= '<td class="center nowraponall">';
			if ($isproduct) {
				$url = dol_buildpath('/fastproduct/quickcreate.php', 1).'?id='.$productid.'&backtopage='.urlencode($_SERVER['REQUEST_URI']);
				$this->resprints .= '<a class="'.$class.'" href="'.dol_escape_htmltag($url).'">'.$langs->trans('QuickEdit').'</a>';
			}
			$this->resprints .= '</td>';
			if (empty($parameters['i'])) {
				$parameters['totalarray']['nbfield']++;
			}
		}

		return 0;
	}
}
