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
}
