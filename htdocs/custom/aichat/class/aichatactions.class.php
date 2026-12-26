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
 * \file    htdocs/custom/aichat/class/aichatactions.class.php
 * \ingroup aichat
 * \brief   Changes proposed by the AI and confirmed by the user
 */

require_once __DIR__.'/aichatexception.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';

/**
 * A change goes through two steps that never share a request.
 *
 * propose() is reached by the AI. It checks the values, stores them, and writes the summary the
 * user will read. The summary comes from the checked values and from the database, never from a text
 * of the AI, so what the user confirms is what runs.
 *
 * confirm() is only reached from the browser of the user, with a CSRF token. It checks everything
 * again, because time has passed, and runs the change with the rights of that user.
 */
class AiChatActions
{
	/** Time a proposal can be confirmed, in seconds. */
	const MAX_AGE = 86400;

	/** @var DoliDB Database handler */
	private $db;
	/** @var User User who chats */
	private $user;

	/**
	 * Constructor
	 *
	 * @param DoliDB	$db		Database handler
	 * @param User		$user	User who chats, with its rights loaded
	 */
	public function __construct($db, $user)
	{
		$this->db = $db;
		$this->user = $user;
	}

	/**
	 * Tools that propose a change: name, description, arguments, required arguments.
	 *
	 * @return	array<int,array{0:string,1:string,2:array<string,mixed>,3:string[]}>
	 */
	public static function definitions()
	{
		$text = array('type' => 'string');
		$int = array('type' => 'integer');
		$num = array('type' => 'number');
		$bool = array('type' => 'boolean');
		$withtax = array('type' => 'boolean', 'description' => 'true when the price given includes VAT. Ask the user if it is not clear');

		return array(
			array('propose_create_product', 'Prepare a new product without sizes or colours. The user has to confirm it.', array('ref' => $text, 'label' => $text, 'price' => $num, 'price_includes_tax' => $withtax, 'vat_rate' => $num + array('description' => 'Percent. Leave out to use the default rate'), 'barcode' => $text, 'description' => $text, 'on_sale' => $bool), array('ref', 'label', 'price', 'price_includes_tax')),
			array('propose_update_product', 'Prepare a change of an existing product. Give only the values that change. The user has to confirm it.', array('product_id' => $int, 'label' => $text, 'price' => $num, 'price_includes_tax' => $withtax, 'vat_rate' => $num, 'barcode' => $text, 'description' => $text, 'on_sale' => $bool), array('product_id')),
			array('propose_adjust_stock', 'Prepare a stock correction of a product in one warehouse. The user has to confirm it.', array('product_id' => $int, 'warehouse_id' => $int, 'change' => $num + array('description' => 'Units to add, negative to remove'), 'reason' => $text), array('product_id', 'warehouse_id', 'change', 'reason')),
			array('propose_transfer_stock', 'Prepare a stock transfer between two warehouses. A transfer from the nopCommerce source warehouse to the webshop warehouse also queues the product for the webshop. The user has to confirm it.', array('product_id' => $int, 'from_warehouse_id' => $int, 'to_warehouse_id' => $int, 'quantity' => $num), array('product_id', 'from_warehouse_id', 'to_warehouse_id', 'quantity')),
			array('propose_create_customer', 'Prepare a new customer. The user has to confirm it.', array('name' => $text, 'email' => $text, 'phone' => $text, 'address' => $text, 'zip' => $text, 'town' => $text), array('name')),
			array('propose_create_user', 'Prepare a new Dolibarr user, without password, permissions or administrator role: a person sets those on the user card. The user has to confirm it.', array('login' => $text, 'firstname' => $text, 'lastname' => $text, 'email' => $text), array('login', 'lastname')),
			array('propose_remember', 'Prepare a note that every later chat will know, for example a preference or a rule of the shop. The user has to confirm it.', array('note' => $text), array('note')),
		);
	}

	/**
	 * Store a change that waits for the user.
	 *
	 * @param	AiChatConversation	$conversation	Conversation
	 * @param	string				$code			Kind of change
	 * @param	array<string,mixed>	$params			Arguments, already checked against the schema
	 * @return	array<string,mixed>					Answer for the AI
	 * @throws	AiChatException
	 */
	public function propose($conversation, $code, array $params)
	{
		global $conf, $langs;

		$langs->loadLangs(array('products', 'stocks', 'companies', 'users', 'aichat@aichat'));

		$prepared = $this->prepare($code, $params);

		$sql = "INSERT INTO ".$this->db->prefix()."aichat_action (entity, fk_conversation, fk_user, code, params, summary, status, date_creation) VALUES (";
		$sql .= ((int) $conf->entity).", ".((int) $conversation->id).", ".((int) $this->user->id).", '".$this->db->escape($code)."'";
		$sql .= ", '".$this->db->escape(json_encode($prepared['params']))."', '".$this->db->escape(json_encode($prepared['summary']))."'";
		$sql .= ", 'proposed', '".$this->db->idate(dol_now())."')";
		if (!$this->db->query($sql)) {
			throw new AiChatException('The proposal could not be saved');
		}

		return array(
			'proposal_id' => (int) $this->db->last_insert_id($this->db->prefix()."aichat_action"),
			'state' => 'Waiting for the user to press Confirm. Nothing has changed yet.',
			'shown_to_user' => $prepared['summary'],
		);
	}

	/**
	 * Run a proposed change.
	 *
	 * @param	int		$id		Row id of the proposal
	 * @return	array{ok:bool,message:string,conversation:int}
	 */
	public function confirm($id)
	{
		global $langs;

		$langs->loadLangs(array('products', 'stocks', 'companies', 'users', 'errors', 'aichat@aichat'));

		$row = $this->take($id, 'running');
		if (!$row) {
			return array('ok' => false, 'message' => $langs->transnoentitiesnoconv('AiChatAlreadyDecided'), 'conversation' => 0);
		}

		$params = json_decode($row->params, true);
		$ok = true;

		$this->db->begin();
		try {
			$prepared = $this->prepare($row->code, $params);
			// What the user read has to be what runs. If a price or a name changed since, ask again.
			// The stock quantities are only informative, the change itself is relative.
			if ($row->code == 'update_product' && json_encode($prepared['summary']) !== $row->summary) {
				throw new AiChatException($langs->transnoentitiesnoconv('AiChatDataChanged'));
			}
			$message = $this->execute($row->code, $prepared['params']);
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollback();
			$ok = false;
			$message = $langs->transnoentitiesnoconv('Error');
			if ($e instanceof AiChatException) {
				$message = $e->getMessage();
			}
			dol_syslog('AiChatActions::confirm '.$row->code.' '.$e->getMessage(), LOG_ERR);
		}

		$sql = "UPDATE ".$this->db->prefix()."aichat_action SET status = '".($ok ? 'done' : 'failed')."', result = '".$this->db->escape($message)."' WHERE rowid = ".((int) $id);
		$this->db->query($sql);

		return array('ok' => $ok, 'message' => $message, 'conversation' => (int) $row->fk_conversation);
	}

	/**
	 * Refuse a proposed change.
	 *
	 * @param	int		$id		Row id of the proposal
	 * @return	int				Id of the conversation, 0 when it was already decided
	 */
	public function reject($id)
	{
		$row = $this->take($id, 'rejected');

		return $row ? (int) $row->fk_conversation : 0;
	}

	/**
	 * Move a proposal of this user out of the state "proposed". Of two requests only one succeeds,
	 * so a double click does not run a change twice.
	 *
	 * @param	int		$id			Row id
	 * @param	string	$status		New status
	 * @return	stdClass|null		The proposal, null when it cannot be taken
	 */
	private function take($id, $status)
	{
		global $conf;

		$where = " WHERE rowid = ".((int) $id)." AND fk_user = ".((int) $this->user->id)." AND entity = ".((int) $conf->entity);

		$sql = "UPDATE ".$this->db->prefix()."aichat_action SET status = '".$this->db->escape($status)."', date_decision = '".$this->db->idate(dol_now())."'";
		$sql .= $where." AND status = 'proposed' AND date_creation > '".$this->db->idate(dol_now() - self::MAX_AGE)."'";
		$resql = $this->db->query($sql);
		if (!$resql || $this->db->affected_rows($resql) != 1) {
			return null;
		}

		$resql = $this->db->query("SELECT code, params, summary, fk_conversation FROM ".$this->db->prefix()."aichat_action".$where);

		return $resql ? $this->db->fetch_object($resql) : null;
	}

	/**
	 * Proposals of a conversation, oldest first.
	 *
	 * @param	int		$conversationid		Conversation
	 * @return	array<int,array<string,mixed>>
	 */
	public function listOfConversation($conversationid)
	{
		$list = array();
		$sql = "SELECT rowid, summary, status, result, date_creation FROM ".$this->db->prefix()."aichat_action";
		$sql .= " WHERE fk_conversation = ".((int) $conversationid)." AND fk_user = ".((int) $this->user->id)." ORDER BY rowid";
		$resql = $this->db->query($sql);
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$date = (int) $this->db->jdate($obj->date_creation);
			$list[] = array(
				'id' => (int) $obj->rowid,
				'summary' => json_decode($obj->summary, true),
				'status' => ($obj->status == 'proposed' && $date < dol_now() - self::MAX_AGE) ? 'expired' : $obj->status,
				'result' => (string) $obj->result,
				'date' => $date,
			);
		}

		return $list;
	}

	/**
	 * Load a product by id or reference.
	 *
	 * @param	DoliDB				$db		Database handler
	 * @param	array<string,mixed>	$args	product_id or ref
	 * @return	Product
	 * @throws	AiChatException
	 */
	public static function findProduct($db, array $args)
	{
		$product = new Product($db);
		if (empty($args['product_id']) && empty($args['ref'])) {
			throw new AiChatException('Give product_id or ref');
		}
		$result = !empty($args['product_id']) ? $product->fetch($args['product_id']) : $product->fetch(0, $args['ref']);
		if ($result <= 0 || !in_array((int) $product->entity, array_map('intval', explode(',', getEntity('product'))))) {
			throw new AiChatException('Product not found');
		}

		return $product;
	}

	/**
	 * Stop when the user lacks a right.
	 *
	 * @param	string	$module		Module
	 * @param	string	$right		First level
	 * @param	string	$subright	Second level
	 * @return	void
	 * @throws	AiChatException
	 */
	private function need($module, $right, $subright = '')
	{
		global $langs;

		if (!$this->user->hasRight($module, $right, $subright)) {
			throw new AiChatException($langs->transnoentitiesnoconv('NotEnoughPermissions').' ('.$module.' '.trim($right.' '.$subright).')');
		}
	}

	/**
	 * Check the rights and the values of a change, and describe it.
	 *
	 * @param	string				$code		Kind of change
	 * @param	array<string,mixed>	$params		Values
	 * @return	array{params:array<string,mixed>,summary:array{title:string,lines:array<int,array{label:string,old:string,new:string}>}}
	 * @throws	AiChatException
	 */
	private function prepare($code, array $params)
	{
		global $conf, $langs, $mysoc;

		$lines = array();
		$add = static function ($label, $new, $old = '') use (&$lines) {
			$lines[] = array('label' => $label, 'old' => (string) $old, 'new' => (string) $new);
		};
		$yesno = static function ($value) use ($langs) {
			return $langs->transnoentitiesnoconv($value ? 'Yes' : 'No');
		};

		switch ($code) {
			case 'create_product':
				$this->need('produit', 'creer');
				if (preg_match('/[\s\/\\\\<>"\']/', $params['ref'])) {
					throw new AiChatException($langs->transnoentitiesnoconv('AiChatBadRef'));
				}
				$existing = new Product($this->db);
				if ($existing->fetch(0, $params['ref']) > 0) {
					throw new AiChatException($langs->transnoentitiesnoconv('ErrorProductAlreadyExists', $params['ref']));
				}
				if (!isset($params['vat_rate'])) {
					$params['vat_rate'] = (float) get_default_tva($mysoc, $mysoc);
				}
				$params['on_sale'] = !isset($params['on_sale']) || $params['on_sale'];
				$this->checkPrice($params);
				$this->checkBarcode($params, 0);

				$add($langs->transnoentitiesnoconv('Ref'), $params['ref']);
				$add($langs->transnoentitiesnoconv('Label'), $params['label']);
				$add($langs->transnoentitiesnoconv($params['price_includes_tax'] ? 'AiChatPriceWithTax' : 'AiChatPriceWithoutTax'), $this->money($params['price']));
				$add($langs->transnoentitiesnoconv('VATRate'), $params['vat_rate'].'%');
				if (isset($params['barcode'])) {
					$add($langs->transnoentitiesnoconv('BarCode'), $params['barcode']);
				}
				if (isset($params['description'])) {
					$add($langs->transnoentitiesnoconv('Description'), $params['description']);
				}
				$add($langs->transnoentitiesnoconv('AiChatOnSale'), $yesno($params['on_sale']));
				$title = 'AiChatCreateProduct';
				break;

			case 'update_product':
				$this->need('produit', 'creer');
				$product = self::findProduct($this->db, $params);
				if (count($params) < 2) {
					throw new AiChatException('Give at least one value to change');
				}
				if (isset($params['price']) != isset($params['price_includes_tax'])) {
					throw new AiChatException('Give price and price_includes_tax together');
				}
				if ((isset($params['price']) || isset($params['vat_rate'])) && (getDolGlobalString('PRODUIT_MULTIPRICES') || getDolGlobalString('PRODUIT_CUSTOMER_PRICES_AND_MULTIPRICES'))) {
					throw new AiChatException('This Dolibarr uses several price levels. Change the price on the product card');
				}
				$this->checkPrice($params);
				$this->checkBarcode($params, $product->id);

				$add($langs->transnoentitiesnoconv('Product'), $product->ref.' - '.$product->label);
				if (isset($params['label'])) {
					$add($langs->transnoentitiesnoconv('Label'), $params['label'], $product->label);
				}
				if (isset($params['price'])) {
					$old = $params['price_includes_tax'] ? $product->price_ttc : $product->price;
					$add($langs->transnoentitiesnoconv($params['price_includes_tax'] ? 'AiChatPriceWithTax' : 'AiChatPriceWithoutTax'), $this->money($params['price']), $this->money($old));
				}
				if (isset($params['vat_rate'])) {
					$add($langs->transnoentitiesnoconv('VATRate'), $params['vat_rate'].'%', (float) $product->tva_tx.'%');
				}
				if (isset($params['barcode'])) {
					$add($langs->transnoentitiesnoconv('BarCode'), $params['barcode'], $product->barcode ? $product->barcode : '-');
				}
				if (isset($params['description'])) {
					$add($langs->transnoentitiesnoconv('Description'), $params['description'], $product->description ? dol_string_nohtmltag($product->description, 0) : '-');
				}
				if (isset($params['on_sale'])) {
					$add($langs->transnoentitiesnoconv('AiChatOnSale'), $yesno($params['on_sale']), $yesno($product->status));
				}
				if ($this->hasVariants($product->id) && (isset($params['price']) || isset($params['vat_rate']) || isset($params['on_sale']))) {
					$add($langs->transnoentitiesnoconv('AiChatVariants'), $langs->transnoentitiesnoconv('AiChatVariantsFollow'));
				}
				$title = 'AiChatUpdateProduct';
				break;

			case 'adjust_stock':
				$this->need('stock', 'mouvement', 'creer');
				$product = $this->stockProduct($params['product_id']);
				$warehouse = $this->warehouse($params['warehouse_id']);
				if ($params['change'] == 0) {
					throw new AiChatException('The change cannot be 0');
				}
				$stock = $this->stockIn($product, $warehouse->id);
				$this->checkEnough($stock, $params['change'], $warehouse);

				$add($langs->transnoentitiesnoconv('Product'), $product->ref.' - '.$product->label);
				$add($langs->transnoentitiesnoconv('Warehouse'), $warehouse->ref);
				$add($langs->transnoentitiesnoconv('AiChatChange'), ($params['change'] > 0 ? '+' : '').$params['change']);
				$add($langs->transnoentitiesnoconv('Stock'), $stock + $params['change'], $stock);
				$add($langs->transnoentitiesnoconv('AiChatReason'), $params['reason']);
				$title = 'AiChatAdjustStock';
				break;

			case 'transfer_stock':
				$this->need('stock', 'mouvement', 'creer');
				$product = $this->stockProduct($params['product_id']);
				$from = $this->warehouse($params['from_warehouse_id']);
				$to = $this->warehouse($params['to_warehouse_id']);
				if ($from->id == $to->id) {
					throw new AiChatException($langs->transnoentitiesnoconv('ErrorSrcAndTargetWarehouseMustDiffers'));
				}
				if ($params['quantity'] <= 0) {
					throw new AiChatException('The quantity has to be positive');
				}
				$stockfrom = $this->stockIn($product, $from->id);
				$stockto = $this->stockIn($product, $to->id);
				$this->checkEnough($stockfrom, -$params['quantity'], $from);

				$add($langs->transnoentitiesnoconv('Product'), $product->ref.' - '.$product->label);
				$add($langs->transnoentitiesnoconv('Qty'), $params['quantity']);
				$add($langs->transnoentitiesnoconv('WarehouseSource').': '.$from->ref, $stockfrom - $params['quantity'], $stockfrom);
				$add($langs->transnoentitiesnoconv('WarehouseTarget').': '.$to->ref, $stockto + $params['quantity'], $stockto);
				if ($this->isWebshopTransfer($params)) {
					$add('nopCommerce', $langs->transnoentitiesnoconv('AiChatQueuedForWebshop'));
				}
				$title = 'AiChatTransferStock';
				break;

			case 'create_customer':
				$this->need('societe', 'creer');
				$this->checkEmail($params);
				$add($langs->transnoentitiesnoconv('ThirdPartyName'), $params['name']);
				foreach (array('email' => 'Email', 'phone' => 'Phone', 'address' => 'Address', 'zip' => 'Zip', 'town' => 'Town') as $key => $label) {
					if (isset($params[$key])) {
						$add($langs->transnoentitiesnoconv($label), $params[$key]);
					}
				}
				$title = 'AiChatCreateCustomer';
				break;

			case 'create_user':
				$this->need('user', 'user', 'creer');
				$this->checkEmail($params);
				$existing = new User($this->db);
				if ($existing->fetch(0, $params['login']) > 0) {
					throw new AiChatException($langs->transnoentitiesnoconv('ErrorLoginAlreadyExists', $params['login']));
				}
				foreach (array('login' => 'Login', 'lastname' => 'Lastname', 'firstname' => 'Firstname', 'email' => 'Email') as $key => $label) {
					if (isset($params[$key])) {
						$add($langs->transnoentitiesnoconv($label), $params[$key]);
					}
				}
				$add($langs->transnoentitiesnoconv('Permissions'), $langs->transnoentitiesnoconv('AiChatUserNoRights'));
				$title = 'AiChatCreateUser';
				break;

			case 'remember':
				$this->need('aichat', 'use');
				if (dol_strlen($params['note']) > 1000) {
					throw new AiChatException('A note has 1000 characters at most');
				}
				$add($langs->transnoentitiesnoconv('Note'), $params['note']);
				$title = 'AiChatRemember';
				break;

			default:
				throw new AiChatException('Unknown change '.$code);
		}

		return array('params' => $params, 'summary' => array('title' => $langs->transnoentitiesnoconv($title), 'lines' => $lines));
	}

	/**
	 * Run a change. It has just been checked by prepare(), and runs inside a transaction.
	 *
	 * @param	string				$code		Kind of change
	 * @param	array<string,mixed>	$params		Checked values
	 * @return	string							Message for the user
	 * @throws	AiChatException
	 */
	private function execute($code, array $params)
	{
		global $conf, $langs;

		switch ($code) {
			case 'create_product':
				$product = new Product($this->db);
				$product->ref = $params['ref'];
				$product->label = $params['label'];
				$product->description = isset($params['description']) ? $params['description'] : '';
				$product->type = Product::TYPE_PRODUCT;
				$product->status = $params['on_sale'] ? 1 : 0;
				$product->status_buy = 1;
				$product->tva_tx = $params['vat_rate'];
				$product->price_base_type = $params['price_includes_tax'] ? 'TTC' : 'HT';
				if ($params['price_includes_tax']) {
					$product->price_ttc = $params['price'];
				} else {
					$product->price = $params['price'];
				}
				if (isset($params['barcode'])) {
					$product->barcode = $params['barcode'];
					$product->barcode_type = getDolGlobalInt('PRODUIT_DEFAULT_BARCODE_TYPE');
				}
				$this->check($product->create($this->user), $product);

				return $langs->transnoentitiesnoconv('AiChatProductCreated', $product->ref, (string) $product->id);

			case 'update_product':
				$product = self::findProduct($this->db, $params);
				$product->fetch_optionals();
				$product->oldcopy = dol_clone($product, 1);
				if (isset($params['label'])) {
					$product->label = $params['label'];
				}
				if (isset($params['description'])) {
					$product->description = $params['description'];
				}
				if (isset($params['barcode'])) {
					$product->barcode = $params['barcode'];
					if (empty($product->barcode_type)) {
						$product->barcode_type = getDolGlobalInt('PRODUIT_DEFAULT_BARCODE_TYPE');
					}
				}
				if (isset($params['on_sale'])) {
					$product->status = $params['on_sale'] ? 1 : 0;
				}
				$this->check($product->update($product->id, $this->user), $product);

				if (isset($params['price']) || isset($params['vat_rate'])) {
					if (isset($params['price'])) {
						$base = $params['price_includes_tax'] ? 'TTC' : 'HT';
						$price = $params['price'];
					} else {
						$base = $product->price_base_type == 'TTC' ? 'TTC' : 'HT';
						$price = $base == 'TTC' ? $product->price_ttc : $product->price;
					}
					$minprice = $base == 'TTC' ? $product->price_min_ttc : $product->price_min;
					$vat = isset($params['vat_rate']) ? $params['vat_rate'] : $product->tva_tx;
					$this->check($product->updatePrice($price, $base, $this->user, $vat, $minprice), $product);

					// Product::update() only passes the status on to the variants, not the price.
					if (isModEnabled('variants') && $this->hasVariants($product->id)) {
						require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductCombination.class.php';
						$fresh = self::findProduct($this->db, $params);
						$combination = new ProductCombination($this->db);
						foreach ($combination->fetchAllByFkProductParent($product->id) as $child) {
							$this->check($child->updateProperties($fresh, $this->user), $child);
						}
					}
				}

				return $langs->transnoentitiesnoconv('AiChatProductUpdated', $product->ref);

			case 'adjust_stock':
				$product = $this->stockProduct($params['product_id']);
				$result = $product->correct_stock($this->user, $params['warehouse_id'], abs($params['change']), $params['change'] > 0 ? 0 : 1, $params['reason'], 0, 'AICHAT-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S'));
				$this->check($result, $product);

				return $langs->transnoentitiesnoconv('AiChatStockAdjusted', $product->ref, (string) $this->stockIn($product, $params['warehouse_id']));

			case 'transfer_stock':
				$product = $this->stockProduct($params['product_id']);
				$code = 'AICHAT-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');
				$label = $langs->transnoentitiesnoconv('AiChatTransferLabel', $product->ref);
				$price = (float) $product->pmp;

				// Same steps as the native transfer page. There, a page hook of the nopCommerce
				// module announces the transfer to the webshop; this is not that page.
				$webshop = $this->isWebshopTransfer($params);
				if ($webshop) {
					dol_include_once('/nopcommerce/class/nopcommercecapture.class.php');
					NopCommerceCapture::expect($product->id, $params['from_warehouse_id'], $params['to_warehouse_id']);
				}
				try {
					$this->check($product->correct_stock($this->user, $params['from_warehouse_id'], $params['quantity'], 1, $label, $price, $code), $product);
					$this->check($product->correct_stock($this->user, $params['to_warehouse_id'], $params['quantity'], 0, $label, $price, $code), $product);
				} finally {
					if ($webshop) {
						NopCommerceCapture::forget();
					}
				}

				return $langs->transnoentitiesnoconv($webshop ? 'AiChatStockTransferredWebshop' : 'AiChatStockTransferred', $product->ref, (string) $params['quantity']);

			case 'create_customer':
				require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
				$customer = new Societe($this->db);
				$customer->name = $params['name'];
				$customer->client = 1;
				$customer->fournisseur = 0;
				$customer->code_client = 'auto';
				$customer->status = 1;
				$customer->country_id = 0;
				foreach (array('email', 'phone', 'address', 'zip', 'town') as $key) {
					if (isset($params[$key])) {
						$customer->$key = $params[$key];
					}
				}
				$this->check($customer->create($this->user), $customer);

				return $langs->transnoentitiesnoconv('AiChatCustomerCreated', $customer->name);

			case 'create_user':
				$newuser = new User($this->db);
				$newuser->login = $params['login'];
				$newuser->lastname = $params['lastname'];
				$newuser->firstname = isset($params['firstname']) ? $params['firstname'] : '';
				$newuser->email = isset($params['email']) ? $params['email'] : '';
				$newuser->admin = 0;
				$newuser->entity = $conf->entity;
				$this->check($newuser->create($this->user), $newuser);

				return $langs->transnoentitiesnoconv('AiChatUserCreated', $newuser->login);

			case 'remember':
				$sql = "INSERT INTO ".$this->db->prefix()."aichat_note (entity, note, fk_user, date_creation)";
				$sql .= " VALUES (".((int) $conf->entity).", '".$this->db->escape($params['note'])."', ".((int) $this->user->id).", '".$this->db->idate(dol_now())."')";
				if (!$this->db->query($sql)) {
					throw new AiChatException($this->db->lasterror());
				}

				return $langs->transnoentitiesnoconv('AiChatRemembered');
		}

		throw new AiChatException('Unknown change '.$code);
	}

	/**
	 * Stop when a Dolibarr method failed.
	 *
	 * @param	int			$result		Its return value
	 * @param	object		$object		Object holding the error
	 * @return	void
	 * @throws	AiChatException
	 */
	private function check($result, $object)
	{
		global $langs;

		if ($result < 0) {
			$errors = array_filter(array_merge(array($object->error), is_array($object->errors) ? $object->errors : array()));
			$errors = array_map(static function ($error) use ($langs) {
				return dol_string_nohtmltag($langs->transnoentitiesnoconv($error));
			}, array_unique($errors));
			throw new AiChatException($errors ? implode('. ', $errors) : $langs->transnoentitiesnoconv('Error'));
		}
	}

	/**
	 * @param	float|string	$amount		Amount
	 * @return	string						Amount with the currency code
	 */
	private function money($amount)
	{
		global $conf, $langs;

		return price(price2num($amount, 'MU'), 0, $langs, 1, -1, -1).' '.$conf->currency;
	}

	/**
	 * @param	array<string,mixed>	$params		Values
	 * @return	void
	 * @throws	AiChatException
	 */
	private function checkPrice(array $params)
	{
		if (isset($params['price']) && $params['price'] < 0) {
			throw new AiChatException('The price cannot be negative');
		}
		if (isset($params['vat_rate'])) {
			global $mysoc;

			$sql = "SELECT t.rowid FROM ".$this->db->prefix()."c_tva as t INNER JOIN ".$this->db->prefix()."c_country as c ON c.rowid = t.fk_pays";
			$sql .= " WHERE t.active = 1 AND c.code = '".$this->db->escape($mysoc->country_code)."' AND t.taux = ".((float) $params['vat_rate']);
			$resql = $this->db->query($sql);
			if ($params['vat_rate'] != 0 && (!$resql || !$this->db->num_rows($resql))) {
				throw new AiChatException('VAT rate '.$params['vat_rate'].' does not exist for '.$mysoc->country_code);
			}
		}
	}

	/**
	 * @param	array<string,mixed>	$params		Values
	 * @param	int					$productid	Product that may already hold the barcode
	 * @return	void
	 * @throws	AiChatException
	 */
	private function checkBarcode(array $params, $productid)
	{
		global $langs;

		if (!isset($params['barcode'])) {
			return;
		}
		$sql = "SELECT ref FROM ".$this->db->prefix()."product WHERE entity IN (".getEntity('product').") AND barcode = '".$this->db->escape($params['barcode'])."' AND rowid <> ".((int) $productid);
		$resql = $this->db->query($sql);
		$obj = $resql ? $this->db->fetch_object($resql) : null;
		if ($obj) {
			throw new AiChatException($langs->transnoentitiesnoconv('AiChatBarcodeUsed', $obj->ref));
		}
	}

	/**
	 * @param	array<string,mixed>	$params		Values
	 * @return	void
	 * @throws	AiChatException
	 */
	private function checkEmail(array $params)
	{
		global $langs;

		if (isset($params['email']) && !isValidEmail($params['email'])) {
			throw new AiChatException($langs->transnoentitiesnoconv('ErrorBadEMail', $params['email']));
		}
	}

	/**
	 * @param	int		$productid	Product
	 * @return	bool
	 */
	private function hasVariants($productid)
	{
		$resql = $this->db->query("SELECT rowid FROM ".$this->db->prefix()."product_attribute_combination WHERE fk_product_parent = ".((int) $productid).$this->db->plimit(1));

		return $resql && $this->db->num_rows($resql) > 0;
	}

	/**
	 * Load a product whose stock can be moved from here.
	 *
	 * @param	int		$id		Product
	 * @return	Product
	 * @throws	AiChatException
	 */
	private function stockProduct($id)
	{
		$product = self::findProduct($this->db, array('product_id' => $id));
		if ($product->type != Product::TYPE_PRODUCT) {
			throw new AiChatException('A service has no stock');
		}
		if ($this->hasVariants($product->id)) {
			throw new AiChatException('This article has sizes or colours, and its stock is on them. Give the product_id of the variant');
		}
		if ($product->hasbatch()) {
			throw new AiChatException('This product is managed by lots. Move its stock on the product card');
		}

		return $product;
	}

	/**
	 * @param	int		$id		Warehouse
	 * @return	Entrepot
	 * @throws	AiChatException
	 */
	private function warehouse($id)
	{
		require_once DOL_DOCUMENT_ROOT.'/product/stock/class/entrepot.class.php';

		$warehouse = new Entrepot($this->db);
		if ($warehouse->fetch($id) <= 0 || !in_array((int) $warehouse->entity, array_map('intval', explode(',', getEntity('stock'))))) {
			throw new AiChatException('Warehouse not found');
		}

		return $warehouse;
	}

	/**
	 * @param	Product	$product		Product
	 * @param	int		$warehouseid	Warehouse
	 * @return	float					Units in the warehouse
	 */
	private function stockIn($product, $warehouseid)
	{
		$resql = $this->db->query("SELECT reel FROM ".$this->db->prefix()."product_stock WHERE fk_product = ".((int) $product->id)." AND fk_entrepot = ".((int) $warehouseid));
		$obj = $resql ? $this->db->fetch_object($resql) : null;

		return $obj ? (float) $obj->reel : 0.0;
	}

	/**
	 * Removing more than there is would be a mistake, even where Dolibarr allows negative stock.
	 *
	 * @param	float		$stock		Units in the warehouse
	 * @param	float		$change		Units added, negative when removed
	 * @param	Entrepot	$warehouse	Warehouse
	 * @return	void
	 * @throws	AiChatException
	 */
	private function checkEnough($stock, $change, $warehouse)
	{
		global $langs;

		if ($change < 0 && $stock + $change < 0) {
			throw new AiChatException($langs->transnoentitiesnoconv('AiChatNotEnoughStock', $warehouse->ref, (string) $stock));
		}
	}

	/**
	 * Is it a transfer that has to be announced to nopCommerce?
	 *
	 * @param	array<string,mixed>	$params		Values of the transfer
	 * @return	bool
	 */
	private function isWebshopTransfer(array $params)
	{
		return isModEnabled('nopcommerce')
			&& getDolGlobalInt('NOPCOMMERCE_SOURCE_WAREHOUSE_ID') > 0
			&& $params['from_warehouse_id'] == getDolGlobalInt('NOPCOMMERCE_SOURCE_WAREHOUSE_ID')
			&& $params['to_warehouse_id'] == getDolGlobalInt('NOPCOMMERCE_WEBSHOP_WAREHOUSE_ID');
	}
}
