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
	 * Add the Quick Edit column to the fields of the product list, so it can be hidden from the column selector.
	 *
	 * @param  array<string,mixed> $parameters Hook parameters
	 * @param  CommonObject        $object     Current object
	 * @param  string              $action     Current action
	 * @return int                             0
	 */
	public function completeArrayFields($parameters, &$object, &$action)
	{
		global $langs;

		if (!$this->canShowQuickEdit($parameters)) {
			return 0;
		}
		$langs->load('fastproduct@fastproduct');
		// $parameters['arrayfields'] is a reference to the $arrayfields of the list
		$parameters['arrayfields']['fastproduct.quickedit'] = array(
			'label' => $langs->trans('QuickEdit'),
			'checked' => '1',
			'enabled' => '1',
			'position' => 1100,
		);

		return 0;
	}

	/**
	 * Print the empty search cell of the Quick Edit column.
	 *
	 * @param  array<string,mixed> $parameters Hook parameters
	 * @param  CommonObject        $object     Current object
	 * @param  string              $action     Current action
	 * @return int                             0
	 */
	public function printFieldListOption($parameters, &$object, &$action)
	{
		if ($this->canShowQuickEdit($parameters) && !empty($parameters['arrayfields']['fastproduct.quickedit']['checked'])) {
			$this->resprints = '<td class="liste_titre"></td>';
		}

		return 0;
	}

	/**
	 * Print the title of the Quick Edit column.
	 *
	 * @param  array<string,mixed> $parameters Hook parameters
	 * @param  CommonObject        $object     Current object
	 * @param  string              $action     Current action
	 * @return int                             0
	 */
	public function printFieldListTitle($parameters, &$object, &$action)
	{
		if ($this->canShowQuickEdit($parameters) && !empty($parameters['arrayfields']['fastproduct.quickedit']['checked'])) {
			$this->resprints = getTitleFieldOfList($parameters['arrayfields']['fastproduct.quickedit']['label'], 0, $_SERVER['PHP_SELF'], '', '', '', '', '', '', 'center ', 1);
			$parameters['totalarray']['nbfield']++;
		}

		return 0;
	}

	/**
	 * Print the Quick Edit button of a product row. A variant opens Quick Create on its parent product.
	 * Services get an empty cell, Quick Create only handles products.
	 *
	 * @param  array<string,mixed> $parameters Hook parameters
	 * @param  CommonObject        $object     Current object
	 * @param  string              $action     Current action
	 * @return int                             0
	 */
	public function printFieldListValue($parameters, &$object, &$action)
	{
		global $langs;

		if (!$this->canShowQuickEdit($parameters) || empty($parameters['arrayfields']['fastproduct.quickedit']['checked'])) {
			return 0;
		}

		$obj = $parameters['obj'];
		$out = '<td class="center nowraponall">';
		if ((int) $obj->fk_product_type == Product::TYPE_PRODUCT) {
			$productid = empty($obj->fk_product_parent) ? (int) $obj->rowid : (int) $obj->fk_product_parent;
			$url = dol_buildpath('/fastproduct/quickcreate.php', 1).'?id='.$productid.'&backtopage='.urlencode($_SERVER['REQUEST_URI']);
			$out .= '<a class="butAction butActionSmall marginleftonly marginrightonly" href="'.dol_escape_htmltag($url).'">'.$langs->trans('QuickEdit').'</a>';
		}
		$out .= '</td>';
		$this->resprints = $out;
		if (empty($parameters['i'])) {
			$parameters['totalarray']['nbfield']++;
		}

		return 0;
	}
}
