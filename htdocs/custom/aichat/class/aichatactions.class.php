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
	/** Most variants, or stock corrections, in one change. The quick create page has the same limit. */
	const MAX_VARIANTS = 200;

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
		$texts = array('type' => 'array', 'items' => $text);
		$variants = array('type' => 'array', 'items' => array('type' => 'object', 'properties' => array('attribute' => $text + array('description' => 'Name from list_attributes'), 'values' => $texts), 'required' => array('attribute', 'values')));
		$exceptions = array(
			'type' => 'array',
			'items' => array('type' => 'object', 'properties' => array('values' => $texts, 'price' => $num, 'quantity' => $num), 'required' => array('values')),
			'description' => 'Variants with another price or quantity. For example values [4XL, 5XL] is both sizes in every colour, and [Red, 4XL] is only the red 4XL',
		);
		$quantity = $num + array('description' => 'Starting stock of each variant, or of the product when it has none. Needs warehouse_id');
		$withtax = array('type' => 'boolean', 'description' => 'true when the price given includes VAT. Ask the user if it is not clear');

		return array(
			array('propose_create_product', 'Prepare a new product, with its sizes and colours if it has them. Every combination of the values becomes a variant. Never create one product for each size. The user has to confirm it.', array('ref' => $text + array('description' => 'Leave out to let Dolibarr make one, unless the user gives it'), 'label' => $text, 'price' => $num, 'price_includes_tax' => $withtax, 'vat_rate' => $num + array('description' => 'Percent. Leave out to use the default rate'), 'barcode' => $text, 'description' => $text, 'on_sale' => $bool, 'variants' => $variants, 'exceptions' => $exceptions, 'quantity' => $quantity, 'warehouse_id' => $int), array('label', 'price', 'price_includes_tax')),
			array('propose_add_variants', 'Prepare more sizes or colours for an existing article. An attribute that is left out gets all the values the article already has. Combinations that exist are skipped. The user has to confirm it.', array('product_id' => $int + array('description' => 'The article, not one of its sizes'), 'variants' => $variants, 'exceptions' => $exceptions, 'price_includes_tax' => $withtax, 'quantity' => $quantity, 'warehouse_id' => $int), array('product_id', 'variants')),
			array('propose_update_product', 'Prepare a change of an existing product. Give only the values that change. The user has to confirm it.', array('product_id' => $int, 'label' => $text, 'price' => $num, 'price_includes_tax' => $withtax, 'vat_rate' => $num, 'barcode' => $text, 'description' => $text, 'on_sale' => $bool), array('product_id')),
			array('propose_adjust_stock', 'Prepare a stock correction of a product in one warehouse. The user has to confirm it.', array('product_id' => $int, 'warehouse_id' => $int, 'change' => $num + array('description' => 'Units to add, negative to remove'), 'reason' => $text), array('product_id', 'warehouse_id', 'change', 'reason')),
			array('propose_create_attribute', 'Prepare a new attribute for variants, such as Materijal, with its values. Only for an attribute that does not exist: use propose_add_attribute_values to add a size or colour. The user has to confirm it.', array('name' => $text, 'values' => $texts), array('name', 'values')),
			array('propose_add_attribute_values', 'Prepare new values for an attribute that exists, such as a new colour. Values that exist are skipped. This does not add them to a product. The user has to confirm it.', array('attribute' => $text + array('description' => 'Name from list_attributes'), 'values' => $texts), array('attribute', 'values')),
			array('propose_adjust_stocks', 'Prepare stock corrections of several products or sizes in one warehouse, all on one card. The user has to confirm it.', array('warehouse_id' => $int, 'changes' => array('type' => 'array', 'items' => array('type' => 'object', 'properties' => array('product_id' => $int, 'change' => $num + array('description' => 'Units to add, negative to remove')), 'required' => array('product_id', 'change'))), 'reason' => $text), array('warehouse_id', 'changes', 'reason')),
			array('propose_transfer_stock', 'Prepare a stock transfer between two warehouses, of one or many products, all on one card. An article with sizes or colours moves all its variants. Leave out the quantity to move all the stock that is in the warehouse. A transfer from the nopCommerce source warehouse to the webshop warehouse also queues the product for the webshop. The user has to confirm it.', array('from_warehouse_id' => $int, 'to_warehouse_id' => $int, 'products' => array('type' => 'array', 'items' => array('type' => 'object', 'properties' => array('product_id' => $int + array('description' => 'A product, one variant, or an article for all its variants'), 'quantity' => $num + array('description' => 'Units of a product or one variant. Never with an article')), 'required' => array('product_id')))), array('from_warehouse_id', 'to_warehouse_id', 'products')),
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
		$prepared['summary']['lang'] = $langs->defaultlang;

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
		global $conf, $langs;

		$langs->loadLangs(array('products', 'stocks', 'companies', 'users', 'errors', 'aichat@aichat'));

		$row = $this->take($id, 'running');
		if (!$row) {
			return array('ok' => false, 'message' => $langs->transnoentitiesnoconv('AiChatAlreadyDecided'), 'conversation' => 0);
		}

		$params = json_decode($row->params, true);
		$ok = true;

		$this->db->begin();
		try {
			// Describe it again in the language of the proposal. The page can have another one, when Dolibarr
			// takes it from the browser, and then the same change would look different.
			$pagelangs = $langs;
			$proposed = json_decode($row->summary, true);
			$lang = empty($proposed['lang']) ? $langs->defaultlang : $proposed['lang'];
			$langs = new Translate('', $conf);
			$langs->setDefaultLang($lang);
			$langs->loadLangs(array('products', 'stocks', 'companies', 'users', 'errors', 'aichat@aichat'));
			try {
				$prepared = $this->prepare($row->code, $params);
				$prepared['summary']['lang'] = $lang;
			} finally {
				$langs = $pagelangs;
			}
			// What the user read has to be what runs. If a price or a name changed since, ask again.
			// The stock quantities are only informative, the change itself is relative.
			if (in_array($row->code, array('update_product', 'add_variants', 'create_attribute', 'add_attribute_values')) && json_encode($prepared['summary']) !== $row->summary) {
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
				if (!isset($params['ref'])) {
					$params['ref'] = $this->newRef($params['label'], !empty($params['variants']));
				}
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
				if (!empty($params['variants'])) {
					$this->describeVariants($this->planVariants($params, null), $add);
				} elseif (!empty($params['exceptions'])) {
					throw new AiChatException('exceptions needs variants');
				}
				$this->describeStock($params, $add);
				$title = 'AiChatCreateProduct';
				break;

			case 'add_variants':
				$this->need('produit', 'creer');
				$product = self::findProduct($this->db, $params);
				$plan = $this->planVariants($params, $product);
				$add($langs->transnoentitiesnoconv('Product'), $product->ref.' - '.$product->label);
				$add($langs->transnoentitiesnoconv($product->price_base_type == 'TTC' ? 'AiChatPriceWithTax' : 'AiChatPriceWithoutTax'), $this->money($plan['price']));
				$this->describeVariants($plan, $add);
				$this->describeStock($params, $add);
				$title = 'AiChatAddVariants';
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

			case 'create_attribute':
				$this->needVariants();
				$known = self::listAttributes($this->db);
				$this->checkName($params['name']);
				if (self::findAttribute($known, $params['name'])) {
					throw new AiChatException('The attribute '.$params['name'].' exists. Use propose_add_attribute_values to add values to it');
				}
				$values = $this->newValues($params['values'], array());
				$add($langs->transnoentitiesnoconv('AiChatAttribute'), $params['name']);
				$add($langs->transnoentitiesnoconv('AiChatValues'), implode(', ', $values['new']));
				$similar = self::similar(array($params['name']), array_column($known, 'label'));
				if ($similar) {
					$add($langs->transnoentitiesnoconv('AiChatSimilar'), implode(', ', $similar));
				}
				$title = 'AiChatCreateAttribute';
				break;

			case 'add_attribute_values':
				$this->needVariants();
				$known = self::listAttributes($this->db);
				$attributeid = self::findAttribute($known, $params['attribute']);
				if (!$attributeid) {
					throw new AiChatException('There is no attribute '.$params['attribute'].'. Dolibarr has: '.implode(', ', array_column($known, 'label')));
				}
				$values = $this->newValues($params['values'], $known[$attributeid]['values']);
				if (!$values['new']) {
					throw new AiChatException($known[$attributeid]['label'].' already has all these values: '.implode(', ', $values['existing']));
				}
				$add($langs->transnoentitiesnoconv('AiChatAttribute'), $known[$attributeid]['label']);
				$add($langs->transnoentitiesnoconv('AiChatNewValues', $known[$attributeid]['label']), implode(', ', $values['new']));
				if ($values['existing']) {
					$add($langs->transnoentitiesnoconv('AiChatValuesSkipped'), implode(', ', $values['existing']));
				}
				$similar = self::similar($values['new'], array_column($known[$attributeid]['values'], 'value'));
				if ($similar) {
					$add($langs->transnoentitiesnoconv('AiChatSimilar'), implode(', ', $similar));
				}
				$title = 'AiChatAddValues';
				break;

			case 'adjust_stocks':
				$this->need('stock', 'mouvement', 'creer');
				$warehouse = $this->warehouse($params['warehouse_id']);
				if (!$params['changes'] || count($params['changes']) > self::MAX_VARIANTS) {
					throw new AiChatException('Give between 1 and '.self::MAX_VARIANTS.' changes');
				}
				$add($langs->transnoentitiesnoconv('Warehouse'), $warehouse->ref);
				$seen = array();
				foreach ($params['changes'] as $change) {
					$product = $this->stockProduct($change['product_id']);
					if ($change['change'] == 0 || isset($seen[$product->id])) {
						throw new AiChatException('Give each product once, with a change that is not 0');
					}
					$seen[$product->id] = true;
					$stock = $this->stockIn($product, $warehouse->id);
					$this->checkEnough($stock, $change['change'], $warehouse);
					$add($product->ref.' - '.$product->label, ($stock + $change['change']).' ('.($change['change'] > 0 ? '+' : '').$change['change'].')', $stock);
				}
				$add($langs->transnoentitiesnoconv('AiChatReason'), $params['reason']);
				$title = 'AiChatAdjustStock';
				break;

			case 'transfer_stock':
				$this->need('stock', 'mouvement', 'creer');
				$from = $this->warehouse($params['from_warehouse_id']);
				$to = $this->warehouse($params['to_warehouse_id']);
				if ($from->id == $to->id) {
					throw new AiChatException($langs->transnoentitiesnoconv('ErrorSrcAndTargetWarehouseMustDiffers'));
				}
				// Saved with the quantities, so that Confirm moves what the card shows
				$params['products'] = $this->transferLines($params['products'], $from);

				$add($langs->transnoentitiesnoconv('WarehouseSource'), $from->ref);
				$add($langs->transnoentitiesnoconv('WarehouseTarget'), $to->ref);
				foreach ($params['products'] as $line) {
					$product = $this->stockProduct($line['product_id']);
					$stockfrom = $this->stockIn($product, $from->id);
					$stockto = $this->stockIn($product, $to->id);
					$this->checkEnough($stockfrom, -$line['quantity'], $from, $product->ref);
					$add($product->ref.' - '.$product->label, $line['quantity'].' ('.$from->ref.': '.$stockfrom.' → '.($stockfrom - $line['quantity']).', '.$to->ref.': '.$stockto.' → '.($stockto + $line['quantity']).')');
				}
				if (count($params['products']) > 1) {
					$add($langs->transnoentitiesnoconv('AiChatUnitsTotal'), array_sum(array_column($params['products'], 'quantity')));
				}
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
				} elseif (isModEnabled('barcode') && getDolGlobalString('BARCODE_PRODUCT_ADDON_NUM') && getDolGlobalInt('PRODUIT_DEFAULT_BARCODE_TYPE') > 0) {
					// The numbering module may refuse a product without barcode: let it make one
					$product->barcode = '-1';
					$product->barcode_type = getDolGlobalInt('PRODUIT_DEFAULT_BARCODE_TYPE');
				}
				if (!empty($product->barcode_type)) {
					$this->check($product->fetchBarCode(), $product);
				}
				if (isset($params['warehouse_id'])) {
					$product->fk_default_warehouse = $params['warehouse_id'];
				}
				$this->check($product->create($this->user), $product);

				if (!empty($params['variants'])) {
					$number = $this->createVariants($params, $product->id);
					return $langs->transnoentitiesnoconv('AiChatProductCreatedVariants', $product->ref, (string) $number);
				}
				if (!empty($params['quantity'])) {
					$this->addStock($product->id, $params['warehouse_id'], $params['quantity']);
				}

				return $langs->transnoentitiesnoconv('AiChatProductCreated', $product->ref, (string) $product->id);

			case 'add_variants':
				$product = self::findProduct($this->db, $params);
				$number = $this->createVariants($params, $product->id);

				return $langs->transnoentitiesnoconv('AiChatVariantsCreated', $product->ref, (string) $number);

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

			case 'create_attribute':
				require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductAttribute.class.php';
				$attribute = new ProductAttribute($this->db);
				$attribute->ref = self::unaccent($params['name']);
				$attribute->label = $params['name'];
				$this->check($attribute->create($this->user), $attribute);
				$values = $this->newValues($params['values'], array());
				foreach ($values['new'] as $name) {
					$this->createValue($attribute->id, $name);
				}

				return $langs->transnoentitiesnoconv('AiChatAttributeCreated', $attribute->label, implode(', ', $values['new']));

			case 'add_attribute_values':
				$known = self::listAttributes($this->db);
				$attributeid = self::findAttribute($known, $params['attribute']);
				$values = $this->newValues($params['values'], $known[$attributeid]['values']);
				foreach ($values['new'] as $name) {
					$this->createValue($attributeid, $name);
				}

				return $langs->transnoentitiesnoconv('AiChatValuesCreated', $known[$attributeid]['label'], implode(', ', $values['new']));

			case 'adjust_stocks':
				$code = 'AICHAT-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');
				foreach ($params['changes'] as $change) {
					$product = $this->stockProduct($change['product_id']);
					$this->check($product->correct_stock($this->user, $params['warehouse_id'], abs($change['change']), $change['change'] > 0 ? 0 : 1, $params['reason'], 0, $code), $product);
				}

				return $langs->transnoentitiesnoconv('AiChatStocksAdjusted', (string) count($params['changes']));

			case 'transfer_stock':
				$code = 'AICHAT-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');
				$webshop = $this->isWebshopTransfer($params);
				foreach ($params['products'] as $line) {
					$product = $this->stockProduct($line['product_id']);
					$this->moveStock($product, $params['from_warehouse_id'], $params['to_warehouse_id'], $line['quantity'], $webshop, $code);
				}
				$units = (string) array_sum(array_column($params['products'], 'quantity'));
				if (count($params['products']) > 1) {
					return $langs->transnoentitiesnoconv($webshop ? 'AiChatStocksTransferredWebshop' : 'AiChatStocksTransferred', (string) count($params['products']), $units);
				}

				return $langs->transnoentitiesnoconv($webshop ? 'AiChatStockTransferredWebshop' : 'AiChatStockTransferred', $product->ref, $units);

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
	 * @param	string		$ref		Product, named in the error when there are several
	 * @return	void
	 * @throws	AiChatException
	 */
	private function checkEnough($stock, $change, $warehouse, $ref = '')
	{
		global $langs;

		if ($change < 0 && $stock + $change < 0) {
			throw new AiChatException(($ref !== '' ? $ref.': ' : '').$langs->transnoentitiesnoconv('AiChatNotEnoughStock', $warehouse->ref, (string) $stock));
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

	/**
	 * Make a reference the way the quick create page does: from the numbering module, or from the name.
	 *
	 * @param	string	$label			Name of the product
	 * @param	bool	$withvariants	Keep room for the sizes and colours that are added to it
	 * @return	string
	 * @throws	AiChatException
	 */
	private function newRef($label, $withvariants)
	{
		dol_include_once('/fastproduct/lib/fastproduct.lib.php');

		$product = new Product($this->db);
		$product->type = Product::TYPE_PRODUCT;
		$product->label = self::unaccent($label);
		$ref = function_exists('fastproductBuildRef') ? fastproductBuildRef($this->db, $product, $withvariants ? 100 : 128) : '';
		if ($ref === '') {
			throw new AiChatException('Give ref, Dolibarr could not make one');
		}

		return $ref;
	}

	/**
	 * Attributes with their values, in the order of Dolibarr.
	 *
	 * @param	DoliDB	$db		Database handler
	 * @return	array<int,array{ref:string,label:string,values:array<int,array{ref:string,value:string}>}>	By row id
	 */
	public static function listAttributes($db)
	{
		$list = array();
		$sql = "SELECT a.rowid, a.ref, a.label, v.rowid as valueid, v.ref as valueref, v.value";
		$sql .= " FROM ".$db->prefix()."product_attribute as a";
		$sql .= " LEFT JOIN ".$db->prefix()."product_attribute_value as v ON v.fk_product_attribute = a.rowid";
		$sql .= " WHERE a.entity IN (".getEntity('product').") ORDER BY a.position, a.rowid, v.position, v.rowid";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			if (!isset($list[(int) $obj->rowid])) {
				$list[(int) $obj->rowid] = array('ref' => (string) $obj->ref, 'label' => (string) $obj->label, 'values' => array());
			}
			if ($obj->valueid) {
				$list[(int) $obj->rowid]['values'][(int) $obj->valueid] = array('ref' => (string) $obj->valueref, 'value' => (string) $obj->value);
			}
		}

		return $list;
	}

	/**
	 * Compare names without case and accents, users often write Velicina for Veličina.
	 *
	 * @param	string	$name	Name
	 * @return	string
	 */
	private static function normalize($name)
	{
		return dol_strtolower(self::unaccent(trim($name)));
	}

	/**
	 * dol_string_unaccent() leaves some Serbian letters as they are.
	 *
	 * @param	string	$name	Name
	 * @return	string
	 */
	private static function unaccent($name)
	{
		return dol_string_unaccent(strtr($name, array('č' => 'c', 'ć' => 'c', 'š' => 's', 'ž' => 'z', 'đ' => 'd', 'Č' => 'C', 'Ć' => 'C', 'Š' => 'S', 'Ž' => 'Z', 'Đ' => 'D')));
	}

	/**
	 * Stop when the user cannot add attributes, or the module is off.
	 *
	 * @return	void
	 * @throws	AiChatException
	 */
	private function needVariants()
	{
		if (!isModEnabled('variants')) {
			throw new AiChatException('The module Product variants is not enabled');
		}
		$this->need('variants', 'write');
	}

	/**
	 * @param	array<int,array{ref:string,label:string,values:array<int,array{ref:string,value:string}>}>	$known	Answer of listAttributes()
	 * @param	string	$name	Name or reference, accents and case do not matter
	 * @return	int				Row id, 0 when there is none
	 */
	private static function findAttribute(array $known, $name)
	{
		foreach ($known as $id => $attribute) {
			if (in_array(self::normalize($name), array(self::normalize($attribute['label']), self::normalize($attribute['ref'])), true)) {
				return $id;
			}
		}

		return 0;
	}

	/**
	 * Check the name of a new attribute or value.
	 *
	 * @param	string	$name	Name
	 * @return	void
	 * @throws	AiChatException
	 */
	private function checkName($name)
	{
		if (dol_strlen($name) > 50 || preg_match('/[<>"\\\\\/,]/', $name) || !preg_match('/[\p{L}\p{N}]/u', $name)) {
			throw new AiChatException('This is not a good name for an attribute, size or colour: '.$name);
		}
	}

	/**
	 * Split names in new values and values that the attribute has.
	 *
	 * @param	string[]	$names	Names asked for
	 * @param	array<int,array{ref:string,value:string}>	$known	Values of the attribute
	 * @return	array{new:string[],existing:string[]}
	 * @throws	AiChatException
	 */
	private function newValues(array $names, array $known)
	{
		if (!$names || count($names) > self::MAX_VARIANTS) {
			throw new AiChatException('Give between 1 and '.self::MAX_VARIANTS.' values');
		}
		$have = array();
		foreach ($known as $value) {
			$have[self::normalize($value['ref'])] = $value['value'];
			$have[self::normalize($value['value'])] = $value['value'];
		}

		$new = array();
		$existing = array();
		foreach ($names as $name) {
			$key = self::normalize($name);
			if (isset($have[$key])) {
				$existing[$key] = $have[$key];
			} elseif (!isset($new[$key])) {
				$this->checkName($name);
				$new[$key] = $name;
			}
		}

		return array('new' => array_values($new), 'existing' => array_values(array_unique($existing)));
	}

	/**
	 * Existing names that differ from a new one by one letter, such as Crna and Crni. Names with a digit
	 * are left out, because 30 and 32 or 3XL and 4XL are different sizes.
	 *
	 * @param	string[]	$names		New names
	 * @param	string[]	$existing	Names in Dolibarr
	 * @return	string[]
	 */
	private static function similar(array $names, array $existing)
	{
		$list = array();
		foreach ($names as $name) {
			foreach ($existing as $other) {
				$a = self::normalize((string) $name);
				$b = self::normalize($other);
				if (min(strlen($a), strlen($b)) >= 4 && !preg_match('/\d/', $a.$b) && levenshtein($a, $b) <= 1) {
					$list[$other] = $other;
				}
			}
		}

		return array_values($list);
	}

	/**
	 * @param	int		$attributeid	Attribute
	 * @param	string	$name			Name of the value
	 * @return	int						Row id
	 * @throws	AiChatException
	 */
	private function createValue($attributeid, $name)
	{
		require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductAttributeValue.class.php';

		$value = new ProductAttributeValue($this->db);
		$value->fk_product_attribute = $attributeid;
		$value->ref = self::unaccent($name);
		$value->value = $name;
		$this->check($value->create($this->user), $value);

		return $value->id;
	}

	/**
	 * Work out which variants to create, with the price and the stock of each.
	 *
	 * @param	array<string,mixed>	$params		Values of the change
	 * @param	Product|null		$product	Existing article, null when it is created too
	 * @return	array{price:float,quantity:float,skipped:int,attributes:array<int,array{label:string,values:array<string,int>,known:string[]}>,variants:array<int,array{values:array<int,string>,price:float,quantity:float}>,exceptions:array<int,array{values:string,number:int,price:float|null,quantity:float|null}>}
	 * @throws	AiChatException
	 */
	private function planVariants(array $params, $product)
	{
		if (!isModEnabled('variants')) {
			throw new AiChatException('The module Product variants is not enabled');
		}
		if (getDolGlobalString('PRODUIT_MULTIPRICES') || getDolGlobalString('PRODUIT_CUSTOMER_PRICES_AND_MULTIPRICES')) {
			throw new AiChatException('This Dolibarr uses several price levels. Create the variants on the product card');
		}

		$known = self::listAttributes($this->db);

		// Values asked for: attribute id => array(value => id, 0 for a value that is not in Dolibarr yet)
		$asked = array();
		foreach ($params['variants'] as $variant) {
			$attributeid = self::findAttribute($known, $variant['attribute']);
			if (!$attributeid) {
				throw new AiChatException('There is no attribute '.$variant['attribute'].'. Dolibarr has: '.implode(', ', array_column($known, 'label')));
			}
			if (isset($asked[$attributeid]) || empty($variant['values'])) {
				throw new AiChatException('Give each attribute once, with its values');
			}
			foreach ($variant['values'] as $name) {
				$valueid = 0;
				// The same name with its accents wins over one that only looks like it
				foreach (array(false, true) as $loose) {
					foreach ($known[$attributeid]['values'] as $id => $value) {
						$same = $loose ? in_array(self::normalize($name), array(self::normalize($value['value']), self::normalize($value['ref'])), true) : dol_strtolower($name) === dol_strtolower($value['value']);
						if (!$valueid && $same) {
							$valueid = $id;
							$name = $value['value'];
						}
					}
				}
				if (!$valueid) {
					$this->need('variants', 'write');
					$this->checkName($name);
				}
				$asked[$attributeid][$name] = $valueid;
			}
		}

		// What the article already has
		$existing = array();
		$price = isset($params['price']) ? (float) $params['price'] : 0.0;
		if ($product) {
			$price = (float) ($product->price_base_type == 'TTC' ? $product->price_ttc : $product->price);

			$sql = "SELECT pc.rowid, pc.fk_product_parent, c2v.fk_prod_attr, c2v.fk_prod_attr_val FROM ".$this->db->prefix()."product_attribute_combination as pc";
			$sql .= " INNER JOIN ".$this->db->prefix()."product_attribute_combination2val as c2v ON c2v.fk_prod_combination = pc.rowid";
			$sql .= " WHERE pc.fk_product_parent = ".((int) $product->id)." OR pc.fk_product_child = ".((int) $product->id);
			$resql = $this->db->query($sql);
			while ($resql && ($obj = $this->db->fetch_object($resql))) {
				if ($obj->fk_product_parent != $product->id) {
					throw new AiChatException('This is one size or colour. Give the product_id of its article, '.((int) $obj->fk_product_parent));
				}
				$existing[(int) $obj->rowid][(int) $obj->fk_prod_attr] = (int) $obj->fk_prod_attr_val;
			}

			if ($existing) {
				$used = array();
				foreach ($existing as $values) {
					foreach ($values as $attributeid => $valueid) {
						$used[$attributeid][$valueid] = $valueid;
					}
				}
				foreach (array_keys($asked) as $attributeid) {
					if (!isset($used[$attributeid])) {
						throw new AiChatException('The variants of this article do not have the attribute '.$known[$attributeid]['label'].'. It cannot be added to them');
					}
				}
				foreach ($used as $attributeid => $valueids) {
					if (!isset($asked[$attributeid])) {
						foreach (isset($known[$attributeid]) ? $known[$attributeid]['values'] : array() as $valueid => $value) {
							if (isset($valueids[$valueid])) {
								$asked[$attributeid][$value['value']] = $valueid;
							}
						}
					}
				}
			} else {
				$product->load_stock('nobatch');
				if ($product->stock_reel != 0) {
					throw new AiChatException('This product has stock of its own. Bring it to 0 first, because the stock of an article with variants is on the variants');
				}
			}
		}

		$number = array_product(array_map('count', $asked));
		if ($number > self::MAX_VARIANTS) {
			throw new AiChatException('This makes '.$number.' variants, '.self::MAX_VARIANTS.' is the maximum for one change');
		}

		// The order of Dolibarr for the attributes and their values, new values last
		$attributes = array();
		foreach ($known as $attributeid => $attribute) {
			if (isset($asked[$attributeid])) {
				$position = array_flip(array_keys($attribute['values']));
				uasort($asked[$attributeid], static function ($a, $b) use ($position) {
					return ($a ? $position[$a] : PHP_INT_MAX) <=> ($b ? $position[$b] : PHP_INT_MAX);
				});
				$attributes[$attributeid] = array('label' => $attribute['label'], 'values' => $asked[$attributeid], 'known' => array_column($attribute['values'], 'value'));
			}
		}

		$combinations = array(array());
		foreach ($attributes as $attributeid => $attribute) {
			$next = array();
			foreach ($combinations as $combination) {
				foreach (array_keys($attribute['values']) as $name) {
					$next[] = $combination + array($attributeid => (string) $name);
				}
			}
			$combinations = $next;
		}

		$variants = array();
		$skipped = 0;
		foreach ($combinations as $combination) {
			$ids = array();
			foreach ($combination as $attributeid => $name) {
				$ids[$attributeid] = $attributes[$attributeid]['values'][$name];
			}
			// == because the order of the attributes does not matter
			if (count(array_filter($existing, static function ($values) use ($ids) {
				return $values == $ids;
			}))) {
				$skipped++;
				continue;
			}
			$variants[] = array('values' => $combination, 'price' => $price, 'quantity' => isset($params['quantity']) ? (float) $params['quantity'] : 0.0);
		}
		if (!$variants) {
			throw new AiChatException('The article already has all these variants');
		}

		$exceptions = $this->applyExceptions($params, $product, $attributes, $variants);

		return array('price' => $price, 'quantity' => isset($params['quantity']) ? (float) $params['quantity'] : 0.0, 'skipped' => $skipped, 'attributes' => $attributes, 'variants' => $variants, 'exceptions' => $exceptions);
	}

	/**
	 * Set the price and the stock of the variants that differ from the others.
	 *
	 * @param	array<string,mixed>	$params			Values of the change
	 * @param	Product|null		$product		Existing article, null when it is created too
	 * @param	array<int,array{label:string,values:array<string,int>,known:string[]}>	$attributes	Attributes of the plan
	 * @param	array<int,array{values:array<int,string>,price:float,quantity:float}>	$variants	Variants of the plan, changed here
	 * @return	array<int,array{values:string,number:int,price:float|null,quantity:float|null}>
	 * @throws	AiChatException
	 */
	private function applyExceptions(array $params, $product, array $attributes, array &$variants)
	{
		$list = array();
		$done = array();
		foreach (isset($params['exceptions']) ? $params['exceptions'] : array() as $exception) {
			if (!isset($exception['price']) && !isset($exception['quantity'])) {
				throw new AiChatException('An exception needs a price or a quantity');
			}
			$wanted = array();
			foreach ($exception['values'] as $asked) {
				$found = false;
				foreach ($attributes as $attributeid => $attribute) {
					foreach (array_keys($attribute['values']) as $name) {
						if (!$found && self::normalize($asked) === self::normalize((string) $name)) {
							$wanted[$attributeid][] = (string) $name;
							$found = true;
						}
					}
				}
				if (!$found) {
					throw new AiChatException('The exception names '.$asked.', which is not one of the values of this change');
				}
			}

			$price = null;
			if (isset($exception['price'])) {
				$this->checkPrice($exception);
				$price = (float) $exception['price'];
				if ($product) {
					if (!isset($params['price_includes_tax'])) {
						throw new AiChatException('Give price_includes_tax with a price');
					}
					// The article keeps its prices with or without tax, and its variants do the same
					$rate = 1 + $product->tva_tx / 100;
					if ($params['price_includes_tax'] && $product->price_base_type != 'TTC') {
						$price = (float) price2num($price / $rate, 'MU');
					} elseif (!$params['price_includes_tax'] && $product->price_base_type == 'TTC') {
						$price = (float) price2num($price * $rate, 'MU');
					}
				}
			}
			$quantity = isset($exception['quantity']) ? (float) $exception['quantity'] : null;

			$number = 0;
			foreach ($variants as $key => $variant) {
				foreach ($wanted as $attributeid => $names) {
					if (!in_array($variant['values'][$attributeid], $names, true)) {
						continue 2;
					}
				}
				foreach (array('price' => $price, 'quantity' => $quantity) as $what => $value) {
					if ($value === null) {
						continue;
					}
					if (isset($done[$what][$key])) {
						throw new AiChatException('Two exceptions give a '.$what.' for '.implode(' ', $variant['values']));
					}
					$done[$what][$key] = true;
					$variants[$key][$what] = $value;
				}
				$number++;
			}
			if (!$number) {
				throw new AiChatException('No new variant is '.implode(' ', $exception['values']));
			}
			$list[] = array('values' => implode(' / ', array_map(static function ($names) {
				return implode(', ', $names);
			}, $wanted)), 'number' => $number, 'price' => $price, 'quantity' => $quantity);
		}

		return $list;
	}

	/**
	 * Show the variants on the card.
	 *
	 * @param	array<string,mixed>	$plan	Answer of planVariants()
	 * @param	callable			$add	Adds a line to the card
	 * @return	void
	 */
	private function describeVariants(array $plan, $add)
	{
		global $langs;

		foreach ($plan['attributes'] as $attribute) {
			$add($attribute['label'], implode(', ', array_keys($attribute['values'])));
			$new = array_keys($attribute['values'], 0, true);
			if ($new) {
				$add($langs->transnoentitiesnoconv('AiChatNewValues', $attribute['label']), implode(', ', $new));
				$similar = self::similar($new, $attribute['known']);
				if ($similar) {
					$add($langs->transnoentitiesnoconv('AiChatSimilar'), implode(', ', $similar));
				}
			}
		}
		$number = (string) count($plan['variants']);
		if ($plan['skipped']) {
			$number .= ' ('.$langs->transnoentitiesnoconv('AiChatVariantsSkipped', (string) $plan['skipped']).')';
		}
		$add($langs->transnoentitiesnoconv('AiChatVariantsNumber'), $number);
		$others = count($plan['variants']);
		foreach ($plan['exceptions'] as $exception) {
			$parts = array();
			if ($exception['price'] !== null) {
				$parts[] = $this->money($exception['price']);
			}
			if ($exception['quantity'] !== null) {
				$others -= $exception['number'];	// Two exceptions never give a quantity for the same variant
				$parts[] = $langs->transnoentitiesnoconv('AiChatStartStock').' '.($exception['number'] > 1 ? $exception['number'].' × ' : '').$exception['quantity'];
			}
			$add($exception['values'], implode(', ', $parts));
		}
		$total = array_sum(array_column($plan['variants'], 'quantity'));
		if ($total > 0) {
			if ($others) {
				$every = ($others == count($plan['variants']));
				$add($langs->transnoentitiesnoconv($every ? 'AiChatStartStockEach' : 'AiChatStartStockOthers'), ($others > 1 ? $others.' × ' : '').$plan['quantity']);
			}
			$add($langs->transnoentitiesnoconv('AiChatStartStockTotal'), $total);
		}
	}

	/**
	 * Check the starting stock and show it on the card.
	 *
	 * @param	array<string,mixed>	$params	Values of the change
	 * @param	callable			$add	Adds a line to the card
	 * @return	void
	 * @throws	AiChatException
	 */
	private function describeStock(array $params, $add)
	{
		global $langs;

		$quantities = isset($params['quantity']) ? array($params['quantity']) : array();
		foreach (isset($params['exceptions']) ? $params['exceptions'] : array() as $exception) {
			if (isset($exception['quantity'])) {
				$quantities[] = $exception['quantity'];
			}
		}
		if (!$quantities) {
			return;
		}
		if (min($quantities) < 0) {
			throw new AiChatException('The quantity cannot be negative');
		}
		if (max($quantities) == 0) {
			return;
		}
		$this->need('stock', 'mouvement', 'creer');
		if (!isset($params['warehouse_id'])) {
			throw new AiChatException('Give warehouse_id with a quantity. Ask the user which warehouse');
		}
		$warehouse = $this->warehouse($params['warehouse_id']);
		$add($langs->transnoentitiesnoconv('Warehouse'), $warehouse->ref);
		if (!empty($params['quantity']) && empty($params['variants'])) {
			$add($langs->transnoentitiesnoconv('AiChatStartStock'), $params['quantity']);
		}
	}

	/**
	 * Create the variants, with their price and stock.
	 *
	 * @param	array<string,mixed>	$params		Values of the change
	 * @param	int					$productid	Article
	 * @return	int								Number of variants created
	 * @throws	AiChatException
	 */
	private function createVariants(array $params, $productid)
	{
		require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductCombination.class.php';
		require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductCombination2ValuePair.class.php';

		// Read the article back: the variants are copies of it
		$article = self::findProduct($this->db, array('product_id' => $productid));
		$this->check($article->fetchBarCode(), $article);

		$plan = $this->planVariants($params, $article);
		foreach ($plan['attributes'] as $attributeid => $attribute) {
			foreach ($attribute['values'] as $name => $valueid) {
				if (!$valueid) {
					$plan['attributes'][$attributeid]['values'][$name] = $this->createValue($attributeid, (string) $name);
				}
			}
		}

		foreach ($plan['variants'] as $variant) {
			$ids = array();
			foreach ($variant['values'] as $attributeid => $name) {
				$ids[$attributeid] = $plan['attributes'][$attributeid]['values'][$name];
			}
			// The price is saved as a difference with the article, so it follows when that price changes
			$difference = (float) price2num($variant['price'] - $plan['price'], 'MU');
			$combination = new ProductCombination($this->db);
			$childid = $combination->createProductCombination($this->user, $article, $ids, array(), false, $difference, 0.0, false, '', true);
			$this->check($childid, $combination);
			if ($variant['quantity'] > 0) {
				$this->addStock($childid, $params['warehouse_id'], $variant['quantity']);
			}
		}

		return count($plan['variants']);
	}

	/**
	 * @param	int		$productid		Product
	 * @param	int		$warehouseid	Warehouse
	 * @param	float	$quantity		Units to add
	 * @return	void
	 * @throws	AiChatException
	 */
	private function addStock($productid, $warehouseid, $quantity)
	{
		global $langs;

		$product = $this->stockProduct($productid);
		$this->check($product->correct_stock($this->user, $warehouseid, $quantity, 0, $langs->transnoentitiesnoconv('AiChatStartStock'), 0, 'AICHAT-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S')), $product);
	}

	/**
	 * Work out which products to move, and how many of each. An article stands for all its variants, and
	 * without a quantity everything in the warehouse is moved.
	 *
	 * @param	array<int,array{product_id:int,quantity?:float}>	$asked	Products asked for
	 * @param	Entrepot	$from	Warehouse they leave
	 * @return	array<int,array{product_id:int,quantity:float}>
	 * @throws	AiChatException
	 */
	private function transferLines(array $asked, $from)
	{
		global $langs;

		$lines = array();
		foreach ($asked as $line) {
			if (isset($line['quantity']) && $line['quantity'] <= 0) {
				throw new AiChatException('The quantity has to be positive');
			}
			$found = array();
			if ($this->hasVariants($line['product_id'])) {
				if (isset($line['quantity'])) {
					throw new AiChatException('Product '.$line['product_id'].' has sizes or colours. Give the product_id of each variant with its quantity, stock_report shows them for one warehouse. Without a quantity all its stock is moved');
				}
				$sql = "SELECT pc.fk_product_child as id, ps.reel FROM ".$this->db->prefix()."product_attribute_combination as pc";
				$sql .= " INNER JOIN ".$this->db->prefix()."product_stock as ps ON ps.fk_product = pc.fk_product_child";
				$sql .= " WHERE pc.fk_product_parent = ".((int) $line['product_id'])." AND ps.fk_entrepot = ".((int) $from->id)." AND ps.reel > 0 ORDER BY pc.rowid";
				$resql = $this->db->query($sql);
				while ($resql && ($obj = $this->db->fetch_object($resql))) {
					$found[] = array('product_id' => (int) $obj->id, 'quantity' => (float) $obj->reel);
				}
				if (!$found) {
					throw new AiChatException($langs->transnoentitiesnoconv('AiChatNotEnoughStock', $from->ref, '0'));
				}
			} else {
				$product = $this->stockProduct($line['product_id']);
				$quantity = isset($line['quantity']) ? $line['quantity'] : $this->stockIn($product, $from->id);
				if ($quantity <= 0) {
					throw new AiChatException($product->ref.': '.$langs->transnoentitiesnoconv('AiChatNotEnoughStock', $from->ref, (string) $quantity));
				}
				$found[] = array('product_id' => (int) $product->id, 'quantity' => (float) $quantity);
			}
			foreach ($found as $one) {
				if (isset($lines[$one['product_id']])) {
					throw new AiChatException('Give each product once');
				}
				$lines[$one['product_id']] = $one;
			}
		}
		if (!$lines || count($lines) > self::MAX_VARIANTS) {
			throw new AiChatException('This moves '.count($lines).' products or sizes. One transfer takes 1 to '.self::MAX_VARIANTS.', make several proposals for more');
		}

		return array_values($lines);
	}

	/**
	 * Move stock with the same steps as the native transfer page. There, a page hook of the nopCommerce
	 * module announces the transfer to the webshop; this is not that page.
	 *
	 * @param	Product	$product	Product or variant
	 * @param	int		$fromid		Warehouse it leaves
	 * @param	int		$toid		Warehouse it goes to
	 * @param	float	$quantity	Units
	 * @param	bool	$webshop	True to queue it for the webshop
	 * @param	string	$code		Inventory code, the same for the whole transfer
	 * @return	void
	 * @throws	AiChatException
	 */
	private function moveStock($product, $fromid, $toid, $quantity, $webshop, $code)
	{
		global $langs;

		$label = $langs->transnoentitiesnoconv('AiChatTransferLabel', $product->ref);
		$price = (float) $product->pmp;
		if ($webshop) {
			dol_include_once('/nopcommerce/class/nopcommercecapture.class.php');
			NopCommerceCapture::expect($product->id, $fromid, $toid);
		}
		try {
			$this->check($product->correct_stock($this->user, $fromid, $quantity, 1, $label, $price, $code), $product);
			$this->check($product->correct_stock($this->user, $toid, $quantity, 0, $label, $price, $code), $product);
		} finally {
			if ($webshop) {
				NopCommerceCapture::forget();
			}
		}
	}
}
