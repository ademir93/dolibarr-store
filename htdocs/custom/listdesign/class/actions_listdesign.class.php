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
 * \file		htdocs/custom/listdesign/class/actions_listdesign.class.php
 * \ingroup		listdesign
 * \brief		Hooks of List Design: data that the new look of the POS needs and that core does not print.
 *				Nothing printed here is visible: without the javascript of the module, the POS keeps the core look.
 */

dol_include_once('/listdesign/lib/listdesign_pos.lib.php');

/**
 * Class ActionsListdesign
 */
class ActionsListdesign
{
	/**
	 * @var DoliDB Database handler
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
	 * @var mixed[] Hook results
	 */
	public $results = array();

	/**
	 * @var ?string String displayed by executeHook() immediately after return
	 */
	public $resprints;

	/**
	 * @var array<int,string> Cache of the sizes, by product id
	 */
	private $sizes = array();

	/**
	 * @var array<int,int> Cache: 1 if something is left to pay, by invoice id
	 */
	private $topay = array();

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
	 * Data of a sale line of the POS
	 *
	 * @param array<string,mixed>	$parameters		Hook metadata (context, line)
	 * @param Facture				$object			Sale
	 * @param string				$action			Current action
	 * @param HookManager			$hookmanager	Hook manager
	 * @return int									0 = OK
	 */
	public function completeTakePosInvoiceLine($parameters, &$object, &$action, $hookmanager)
	{
		$this->resprints = $this->lineData($parameters, $object, $hookmanager, 0);
		return 0;
	}

	/**
	 * Data of a supplement line of the POS
	 *
	 * @param array<string,mixed>	$parameters		Hook metadata (context, line)
	 * @param Facture				$object			Sale
	 * @param string				$action			Current action
	 * @param HookManager			$hookmanager	Hook manager
	 * @return int									0 = OK
	 */
	public function completeTakePosInvoiceParentLine($parameters, &$object, &$action, $hookmanager)
	{
		$this->resprints = $this->lineData($parameters, $object, $hookmanager, 1);
		return 0;
	}

	/**
	 * Amounts of the sale, for the payment window
	 *
	 * @param array<string,mixed>	$parameters		Hook metadata (context, etc...)
	 * @param Facture				$object			Sale
	 * @param string				$action			Current action
	 * @param HookManager			$hookmanager	Hook manager
	 * @return int									0 = OK
	 */
	public function completePayment($parameters, &$object, &$action, $hookmanager)
	{
		$this->resprints = '';
		if (!in_array('takepospay', (array) $hookmanager->contextarray) || !is_object($object)) {
			return 0;
		}

		$data = array(
			'total' => (float) price2num($object->total_ttc, 'MT'),
			'remain' => $object->id > 0 ? (float) price2num($object->getRemainToPay(), 'MT') : 0,
			'draft' => ($object->id > 0 && $object->status == Facture::STATUS_DRAFT) ? 1 : 0,
			'lines' => is_array($object->lines) ? count($object->lines) : 0,
		);
		$this->resprints = '<script type="application/json" id="posm-pay-data">'.json_encode($data, JSON_HEX_TAG).'</script>';

		return 0;
	}

	/**
	 * Build the data of a line. A template tag is allowed inside a table row and is never displayed.
	 *
	 * @param array<string,mixed>	$parameters		Hook metadata (context, line)
	 * @param Facture				$object			Sale
	 * @param HookManager			$hookmanager	Hook manager
	 * @param int					$child			1 for a supplement
	 * @return string								HTML
	 */
	private function lineData($parameters, $object, $hookmanager, $child)
	{
		global $user;

		if (!in_array('takeposinvoice', (array) $hookmanager->contextarray) || empty($parameters['line'])) {
			return '';
		}
		if (!empty($_SESSION['basiclayout']) && $_SESSION['basiclayout'] == 1) {
			return '';	// Phone page
		}

		$line = $parameters['line'];
		$productid = (int) $line->fk_product;

		if (empty($this->sizes)) {
			$ids = array();
			foreach ($object->lines as $tmpline) {
				$ids[] = (int) $tmpline->fk_product;
			}
			$this->sizes = array(0 => '') + listdesignPosSizes($this->db, $ids);
		}
		if (!isset($this->topay[$object->id])) {
			$this->topay[$object->id] = ($object->status == Facture::STATUS_DRAFT || (float) $object->getRemainToPay() != 0) ? 1 : 0;
		}

		// Same check as takepos/invoice.php, which stays the one that decides
		$canedit = $object->status == Facture::STATUS_DRAFT && $user->hasRight('takepos', 'editlines')
			&& ($user->hasRight('takepos', 'editorderedlines') || $line->special_code != '4');

		$unitprice = getDolGlobalInt('TAKEPOS_CHANGE_PRICE_HT') ? $line->subprice : $line->subprice * (1 + ((float) $line->tva_tx / 100));

		$data = array(
			'product' => $productid,
			'qty' => (float) $line->qty,
			'size' => $this->sizes[$productid] ?? '',
			'unit' => price(price2num($unitprice, 'MT'), 0, '', 1, -1, -1),
			'disc' => (float) $line->remise_percent ? vatrate(price2num($line->remise_percent), true) : '',
			'total' => price($line->total_ttc, 0, '', 1, -1, -1),
			'edit' => $canedit ? 1 : 0,
			'topay' => $this->topay[$object->id],
			'child' => $child,
		);

		$out = '<template class="posm-data"';
		foreach ($data as $key => $value) {
			$out .= ' data-'.$key.'="'.dol_escape_htmltag((string) $value).'"';
		}
		return $out.'></template>';
	}
}
