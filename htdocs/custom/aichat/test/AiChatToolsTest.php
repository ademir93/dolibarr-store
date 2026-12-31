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
 * \file    htdocs/custom/aichat/test/AiChatToolsTest.php
 * \ingroup aichat
 * \brief   PHPUnit tests for the tools the AI can use, and for the changes it proposes.
 */

global $conf, $user, $langs, $db;

require_once dirname(__FILE__).'/../../../master.inc.php';
require_once dirname(__FILE__).'/../../../product/class/product.class.php';
require_once dirname(__FILE__).'/../../../product/stock/class/entrepot.class.php';
require_once dirname(__FILE__).'/../../../variants/class/ProductAttribute.class.php';
require_once dirname(__FILE__).'/../../../variants/class/ProductAttributeValue.class.php';
require_once dirname(__FILE__).'/../../../variants/class/ProductCombination.class.php';
require_once dirname(__FILE__).'/../../../variants/class/ProductCombination2ValuePair.class.php';
require_once dirname(__FILE__).'/../../../../test/phpunit/CommonClassTest.class.php';
require_once dirname(__FILE__).'/../class/aichatconversation.class.php';
require_once dirname(__FILE__).'/../class/aichattools.class.php';
require_once dirname(__FILE__).'/../class/aichatmcp.class.php';

if (empty($user->id)) {
	$user->fetch(1);
	$user->loadRights();
}
$conf->global->MAIN_DISABLE_ALL_MAILS = 1;


/**
 * Class for PHPUnit tests of the AiChat tools.
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 * @remarks backupGlobals must be disabled so db, conf, user and langs are not erased.
 */
class AiChatToolsTest extends CommonClassTest
{
	/**
	 * @param	User|null	$who	User who chats, the test user by default
	 * @return	AiChatTools
	 */
	private function tools($who = null)
	{
		global $db, $user, $langs;
		$db = $this->savdb;
		$user = $this->savuser;
		$langs->load('aichat@aichat');

		$conversation = new AiChatConversation($db);
		$conversation->create($user, 'Test');

		return new AiChatTools($db, $who ? $who : $user, $conversation);
	}

	/**
	 * @param	float	$price	Price with VAT
	 * @return	Product
	 */
	private function product($price)
	{
		$product = new Product($this->savdb);
		$product->ref = 'AICHAT-'.uniqid();
		$product->label = 'AiChat test';
		$product->type = Product::TYPE_PRODUCT;
		$product->status = 1;
		$product->status_buy = 1;
		$product->price_base_type = 'TTC';
		$product->price_ttc = $price;
		$product->tva_tx = 0;
		$this->assertGreaterThan(0, $product->create($this->savuser), 'Product must be created: '.$product->error);

		return $product;
	}

	/**
	 * Every read tool runs, so that a column that disappears in an upgrade is noticed.
	 *
	 * @return void
	 */
	public function testEveryReadToolRuns()
	{
		$tools = $this->tools();
		$product = $this->product(100);
		$needed = array(
			'get_product' => array('product_id' => $product->id),
			'search_customers' => array('search' => 'a'),
			'sales_report' => array('from' => '2026-01-01', 'to' => '2026-12-31', 'group_by' => 'product'),
		);

		foreach (AiChatTools::definitions() as $definition) {
			$name = $definition['name'];
			if (strpos($name, 'propose_') === 0 || $name == 'get_invoice') {
				continue;	// get_invoice needs an invoice
			}
			if (strpos($name, 'nopcommerce_') === 0 && !isModEnabled('nopcommerce')) {
				continue;
			}
			if (strpos($name, 'nopcommerce_shop_') === 0) {
				continue;	// These call the webshop, see NopCommerceShopTest
			}
			$this->assertIsArray($tools->call($name, isset($needed[$name]) ? $needed[$name] : array()), $name);
		}
		foreach (array('day', 'month', 'customer', 'pos_terminal', 'payment_method') as $group) {
			$this->assertArrayHasKey('rows', $tools->call('sales_report', array('from' => '2026-01-01', 'to' => '2026-12-31', 'group_by' => $group)), $group);
		}
	}

	/**
	 * A proposed price only changes when the user confirms, and only once.
	 *
	 * @return void
	 */
	public function testPriceChangesOnConfirmOnly()
	{
		$tools = $this->tools();
		$product = $this->product(100);

		$proposal = $tools->call('propose_update_product', array('product_id' => $product->id, 'price' => 120, 'price_includes_tax' => true));
		$product->fetch($product->id);
		$this->assertEquals(100, $product->price_ttc, 'A proposal must not change anything');

		$actions = new AiChatActions($this->savdb, $this->savuser);
		// The page can have another language than the AI had
		$langs = $GLOBALS['langs'];
		$lang = $langs->defaultlang;
		$GLOBALS['langs'] = new Translate('', $GLOBALS['conf']);
		$GLOBALS['langs']->setDefaultLang($lang == 'sr_RS' ? 'en_US' : 'sr_RS');
		$result = $actions->confirm($proposal['proposal_id']);
		$GLOBALS['langs'] = $langs;
		$this->assertTrue($result['ok'], $result['message']);
		$product->fetch($product->id);
		$this->assertEquals(120, $product->price_ttc);

		$result = $actions->confirm($proposal['proposal_id']);
		$this->assertFalse($result['ok'], 'A proposal runs once');
	}

	/**
	 * What the user confirms has to be what the card showed.
	 *
	 * @return void
	 */
	public function testStaleProposalIsRefused()
	{
		$tools = $this->tools();
		$product = $this->product(100);

		$proposal = $tools->call('propose_update_product', array('product_id' => $product->id, 'price' => 120, 'price_includes_tax' => true));
		$product->updatePrice(300, 'TTC', $this->savuser, 0);

		$actions = new AiChatActions($this->savdb, $this->savuser);
		$this->assertFalse($actions->confirm($proposal['proposal_id'])['ok']);
		$product->fetch($product->id);
		$this->assertEquals(300, $product->price_ttc);
	}

	/**
	 * Nobody can confirm the proposal of another user.
	 *
	 * @return void
	 */
	public function testAnotherUserCannotConfirm()
	{
		$proposal = $this->tools()->call('propose_remember', array('note' => 'Test note'));

		$other = new User($this->savdb);
		$other->id = $this->savuser->id + 1000000;
		$other->admin = 1;
		$actions = new AiChatActions($this->savdb, $other);
		$this->assertFalse($actions->confirm($proposal['proposal_id'])['ok']);
	}

	/**
	 * The tools check the rights of the user who chats.
	 *
	 * @return void
	 */
	public function testToolsNeedTheRightsOfTheUser()
	{
		$tools = $this->tools(new User($this->savdb));

		foreach (array('search_products', 'list_users', 'search_invoices') as $name) {
			try {
				$tools->call($name, array());
				$this->fail($name.' must be refused');
			} catch (AiChatException $e) {
				$this->assertNotEmpty($e->getMessage());
			}
		}
	}

	/**
	 * Stock never goes below zero from the chat.
	 *
	 * @return void
	 */
	public function testStockBelowZeroIsRefused()
	{
		$tools = $this->tools();
		$product = $this->product(100);
		$warehouse = new Entrepot($this->savdb);
		$warehouse->label = 'AICHAT-'.uniqid();
		$warehouse->statut = Entrepot::STATUS_OPEN_ALL;
		$warehouse->country_id = 1;
		$this->assertGreaterThan(0, $warehouse->create($this->savuser), (string) $warehouse->error);

		$this->expectException(AiChatException::class);
		$tools->call('propose_adjust_stock', array('product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'change' => -1, 'reason' => 'Test'));
	}

	/**
	 * A tool call without the token of a running message is refused.
	 *
	 * @return void
	 */
	public function testUnknownTokenIsRefused()
	{
		global $db;
		$db = $this->savdb;

		$mcp = new AiChatMcp($db);
		$answer = $mcp->handle(json_encode(array('jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => array('name' => 'list_users', 'arguments' => array('chat_token' => 'chat-'.str_repeat('0', 40))))));
		$this->assertTrue($answer['result']['isError']);
	}

	/**
	 * Every name that Hermes lists has to be accepted, or the model is missing from the chat.
	 *
	 * @return void
	 */
	public function testModelIds()
	{
		foreach (array('anthropic/claude-sonnet-5-6', 'anthropic/claude-opus-5-6[1m]', 'openrouter/meta-llama/llama-4:free', 'custom:my-server/model@2') as $id) {
			$this->assertTrue(AiChatHermes::isModelId($id), $id);
		}
		foreach (array('', 'claude', '/claude', 'anthropic/', '../..', "anthropic/a b", "anthropic/a\n", 'anthropic/a"b') as $id) {
			$this->assertFalse(AiChatHermes::isModelId($id), $id);
		}
	}

	/**
	 * The module is for administrators only, also when somebody else was given its rights.
	 *
	 * @return void
	 */
	public function testAdministratorsOnly()
	{
		$who = new User($this->savdb);
		$who->id = 1;
		$who->status = User::STATUS_ENABLED;
		$who->rights = new stdClass();
		$who->rights->aichat = new stdClass();
		$who->rights->aichat->use = 1;
		$who->rights->aichat->log = 1;

		$who->admin = 0;
		$this->assertFalse(aichatIsAdmin($who));
		$this->assertFalse(aichatCanUse($who));
		$who->admin = 1;
		$this->assertTrue(aichatCanUse($who));
		$who->status = User::STATUS_DISABLED;
		$this->assertFalse(aichatIsAdmin($who), 'A disabled administrator');
	}

	/**
	 * The price groups of an article name every size with its own price.
	 *
	 * @return void
	 */
	public function testVariantsByPrice()
	{
		require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductAttribute.class.php';
		require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductAttributeValue.class.php';
		require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductCombination.class.php';

		$tools = $this->tools();
		$article = $this->product(1390);
		$article->fetch($article->id);

		$ofred4xl = 0;
		$ids = array();
		foreach (array('Colour' => array('Red', 'Blue', 'Green', 'White', 'Pink'), 'Size' => array('XL', '3XL', '4XL', '5XL')) as $label => $values) {
			$attribute = new ProductAttribute($this->savdb);
			$attribute->ref = strtoupper('T'.$label.substr(uniqid(), -6));
			$attribute->label = $label;
			$this->assertGreaterThan(0, $attribute->create($this->savuser), (string) $attribute->error);
			foreach ($values as $position => $name) {
				$value = new ProductAttributeValue($this->savdb);
				$value->fk_product_attribute = $attribute->id;
				$value->ref = strtoupper($name);
				$value->value = $name;
				$value->position = $position + 1;
				$this->assertGreaterThan(0, $value->create($this->savuser), (string) $value->error);
				$ids[$name] = array($attribute->id, $value->id);
			}
		}

		// Created in another order than the sizes have
		foreach (array('Red', 'Blue') as $colour) {
			foreach (array('5XL' => 100, '3XL' => 0, 'XL' => 0, '4XL' => ($colour == 'Red' ? 100 : 0)) as $size => $extra) {
				$combination = new ProductCombination($this->savdb);
				$childid = $combination->createProductCombination($this->savuser, $article, array($ids[$colour][0] => $ids[$colour][1], $ids[$size][0] => $ids[$size][1]), array(), false, 0, 0);
				$this->assertGreaterThan(0, $childid, (string) $combination->error);
				if ($colour == 'Red' && $size == '4XL') {
					$ofred4xl = $childid;
				}
				$child = new Product($this->savdb);
				$child->fetch($childid);
				$child->updatePrice(1390 + $extra, 'TTC', $this->savuser, 0);
			}
		}

		$expected = array(
			array('Colour' => 'Red', 'price_with_tax' => 1390.0, 'on_sale' => true, 'Size' => 'XL, 3XL'),
			array('Colour' => 'Red', 'price_with_tax' => 1490.0, 'on_sale' => true, 'Size' => '4XL, 5XL'),
			array('Colour' => 'Blue', 'price_with_tax' => 1390.0, 'on_sale' => true, 'Size' => 'XL, 3XL, 4XL'),
			array('Colour' => 'Blue', 'price_with_tax' => 1490.0, 'on_sale' => true, 'Size' => '5XL'),
		);
		$groups = static function ($list) {
			return array_map(static function ($group) {
				unset($group['total_stock']);
				return $group;
			}, $list);
		};
		$answer = $tools->call('get_product', array('product_id' => $article->id));
		$this->assertSame($expected, $groups($answer['variants_by_price'][0]['groups']));

		// The search has one row for the article, and the variant when only one matches
		$answer = $tools->call('search_products', array('search' => $article->ref));
		$this->assertCount(1, $answer['rows']);
		$this->assertEquals($article->id, $answer['rows'][0]['product_id']);
		$this->assertSame($expected, $groups($answer['rows'][0]['variants_by_price']));
		$this->assertArrayNotHasKey('matching_variants', $answer['rows'][0]);

		$answer = $tools->call('search_products', array('search' => $child->ref));
		$this->assertSame($child->ref, $answer['rows'][0]['matching_variants'][0]['ref']);

		// Colours with the same sizes at the same price share a group in the search
		$child->fetch($ofred4xl);
		$child->updatePrice(1390, 'TTC', $this->savuser, 0);
		$answer = $tools->call('search_products', array('search' => $article->ref));
		$this->assertSame(array(
			array('Colour' => 'Red, Blue', 'price_with_tax' => 1390.0, 'on_sale' => true, 'Size' => 'XL, 3XL, 4XL'),
			array('Colour' => 'Red, Blue', 'price_with_tax' => 1490.0, 'on_sale' => true, 'Size' => '5XL'),
		), $groups($answer['rows'][0]['variants_by_price']));
	}

	/**
	 * The way the shop adds an article: the article, its variants, and the stock of each.
	 *
	 * @return void
	 */
	public function testArticleWithVariantsAndStock()
	{
		$tools = $this->tools();
		$db = $this->savdb;
		$actions = new AiChatActions($db, $this->savuser);
		$suffix = strtoupper(substr(uniqid(), -6));

		$names = array();
		foreach (array('Veličina' => array('M', 'L', '4XL'), 'Boja' => array('Žuta', 'Crna')) as $label => $values) {
			$attribute = new ProductAttribute($db);
			$attribute->ref = strtoupper(dol_string_unaccent($label)).$suffix;
			$attribute->label = $label.' '.$suffix;
			$this->assertGreaterThan(0, $attribute->create($this->savuser), (string) $attribute->error);
			$names[] = $attribute->label;
			foreach ($values as $position => $name) {
				$value = new ProductAttributeValue($db);
				$value->fk_product_attribute = $attribute->id;
				$value->ref = strtoupper(dol_string_unaccent($name));
				$value->value = $name;
				$value->position = $position + 1;
				$this->assertGreaterThan(0, $value->create($this->savuser), (string) $value->error);
			}
		}
		list($size, $colour) = $names;
		$warehouse = new Entrepot($db);
		$warehouse->label = 'AICHAT-'.$suffix;
		$warehouse->statut = 1;
		$this->assertGreaterThan(0, $warehouse->create($this->savuser), (string) $warehouse->error);

		$article = array(
			'ref' => 'AICHAT-'.$suffix,
			'label' => 'Majica '.$suffix,
			'price' => 1390,
			'price_includes_tax' => true,
			// Written without accents and in lower case, and one colour that is new
			'variants' => array(array('attribute' => dol_string_unaccent($size), 'values' => array('4xl', 'm', 'l')), array('attribute' => $colour, 'values' => array('zuta', 'Bela'))),
			'exceptions' => array(
				array('values' => array('4XL'), 'price' => 1490),
				array('values' => array('M'), 'quantity' => 5),
				array('values' => array('L', 'Bela'), 'quantity' => 7),
			),
			'warehouse_id' => $warehouse->id,
		);
		$proposal = $tools->call('propose_create_product', $article);
		$conversation = new AiChatConversation($db);
		$conversation->fetch($db->fetch_object($db->query("SELECT fk_conversation as id FROM ".$db->prefix()."aichat_action WHERE rowid = ".((int) $proposal['proposal_id'])))->id, $this->savuser);
		$instructions = new ReflectionMethod($conversation, 'buildInstructions');
		$instructions->setAccessible(true);
		$text = $instructions->invoke($conversation, $this->savuser, 'token');
		$this->assertStringContainsString('"tool":"propose_create_product","status":"waiting for Confirm"', $text, 'The AI must know what it proposed');
		$product = new Product($db);
		$this->assertSame(0, $product->fetch(0, $article['ref']), 'A proposal must not create anything');
		$result = $actions->confirm($proposal['proposal_id']);
		$this->assertTrue($result['ok'], $result['message']);
		$this->assertGreaterThan(0, $product->fetch(0, $article['ref']));

		$read = function ($id) use ($tools, $size, $colour) {
			$list = array();
			foreach ($tools->call('get_product', array('product_id' => $id))['variants'] as $variant) {
				$child = new Product($this->savdb);
				$child->fetch($variant['product_id']);
				$child->load_stock('nobatch');
				$pairs = array();
				$combination = new ProductCombination($this->savdb);
				$combination->fetchByFkProductChild($child->id);
				$pair = new ProductCombination2ValuePair($this->savdb);
				foreach ($pair->fetchByFkCombination($combination->id) as $item) {
					$value = new ProductAttributeValue($this->savdb);
					$value->fetch($item->fk_prod_attr_val);
					$pairs[$item->fk_prod_attr] = $value->value;
				}
				ksort($pairs);
				$list[implode(' ', $pairs)] = array((float) $child->price_ttc, (float) $child->stock_reel);
			}
			ksort($list);
			return $list;
		};
		$expected = array(
			'4XL Bela' => array(1490.0, 0.0), '4XL Žuta' => array(1490.0, 0.0),
			'L Bela' => array(1390.0, 7.0), 'L Žuta' => array(1390.0, 0.0),
			'M Bela' => array(1390.0, 5.0), 'M Žuta' => array(1390.0, 5.0),
		);
		$this->assertEquals($expected, $read($product->id));

		// The card says which variants the general quantity is for
		$lines = array_column($tools->call('propose_create_product', array('ref' => 'A0-'.$suffix, 'quantity' => 1) + $article)['shown_to_user']['lines'], 'new', 'label');
		$langs = $GLOBALS['langs'];
		$this->assertEquals('3 × 1', $lines[$langs->transnoentitiesnoconv('AiChatStartStockOthers')]);
		$this->assertEquals(20, $lines[$langs->transnoentitiesnoconv('AiChatStartStockTotal')]);
		$this->assertArrayNotHasKey($langs->transnoentitiesnoconv('AiChatStartStockEach'), $lines);

		// A colour later: the sizes come from the article, what exists stays as it is
		$proposal = $tools->call('propose_add_variants', array('product_id' => $product->id, 'variants' => array(array('attribute' => $colour, 'values' => array('Crna', 'Bela'))), 'exceptions' => array(array('values' => array('4XL', 'Crna'), 'price' => 1590)), 'price_includes_tax' => true, 'quantity' => 2, 'warehouse_id' => $warehouse->id));
		$result = $actions->confirm($proposal['proposal_id']);
		$this->assertTrue($result['ok'], $result['message']);
		$expected += array('4XL Crna' => array(1590.0, 2.0), 'L Crna' => array(1390.0, 2.0), 'M Crna' => array(1390.0, 2.0));
		ksort($expected);
		$this->assertEquals($expected, $read($product->id));

		// The stock of several sizes at once
		$changes = array();
		foreach ($tools->call('get_product', array('product_id' => $product->id))['variants'] as $variant) {
			$changes[] = array('product_id' => $variant['product_id'], 'change' => 1);
		}
		$proposal = $tools->call('propose_adjust_stocks', array('warehouse_id' => $warehouse->id, 'changes' => $changes, 'reason' => 'Test'));
		$result = $actions->confirm($proposal['proposal_id']);
		$this->assertTrue($result['ok'], $result['message']);
		foreach ($expected as $name => $values) {
			$expected[$name][1]++;
		}
		$this->assertEquals($expected, $read($product->id));

		// Mistakes are refused before the user sees a card
		$sizes = array(array('attribute' => $size, 'values' => array('M')));
		foreach (array(
			array('propose_create_product', array('variants' => array(array('attribute' => 'Nema '.$suffix, 'values' => array('M'))), 'ref' => 'A1-'.$suffix) + $article),
			array('propose_create_product', array('variants' => $sizes, 'exceptions' => array(array('values' => array('XXL'), 'price' => 5)), 'ref' => 'A2-'.$suffix) + $article),
			array('propose_create_product', array('variants' => $sizes, 'exceptions' => array(), 'quantity' => 3, 'warehouse_id' => null, 'ref' => 'A3-'.$suffix) + $article),
			array('propose_add_variants', array('product_id' => $product->id, 'variants' => $sizes)),
			array('propose_add_variants', array('product_id' => $changes[0]['product_id'], 'variants' => $sizes)),
			array('propose_adjust_stocks', array('warehouse_id' => $warehouse->id, 'changes' => array(array('product_id' => $changes[0]['product_id'], 'change' => -100)), 'reason' => 'Test')),
		) as $number => $call) {
			try {
				$tools->call($call[0], $call[1]);
				$this->fail('Call '.$number.' must be refused');
			} catch (AiChatException $e) {
				$this->assertNotEmpty($e->getMessage());
			}
		}

		// Without a reference and without variants
		$proposal = $tools->call('propose_create_product', array('label' => 'Kaiš '.$suffix, 'price' => 990, 'price_includes_tax' => true, 'quantity' => 4, 'warehouse_id' => $warehouse->id));
		$result = $actions->confirm($proposal['proposal_id']);
		$this->assertTrue($result['ok'], $result['message']);
	}

	/**
	 * Attributes and their values, without a product.
	 *
	 * @return void
	 */
	public function testAttributes()
	{
		$tools = $this->tools();
		$actions = new AiChatActions($this->savdb, $this->savuser);
		$langs = $GLOBALS['langs'];
		$name = 'Štof '.strtr(uniqid(), '0123456789', 'ghijklmnop');
		$values = function () use ($tools, $name) {
			return array_column($tools->call('list_attributes', array())['rows'], 'values', 'attribute')[$name] ?? null;
		};

		$proposal = $tools->call('propose_create_attribute', array('name' => $name, 'values' => array('Pamuk', 'Koža', 'pamuk')));
		$again = $tools->call('propose_create_attribute', array('name' => $name, 'values' => array('Lan')));
		$this->assertNull($values(), 'A proposal must not create anything');
		$result = $actions->confirm($proposal['proposal_id']);
		$this->assertTrue($result['ok'], $result['message']);
		$this->assertSame(array('Pamuk', 'Koža'), $values());
		$this->assertFalse($actions->confirm($again['proposal_id'])['ok'], 'The attribute exists by now');

		// Koza is Koža, Pamuk is there, and Pamuki looks like Pamuk
		$proposal = $tools->call('propose_add_attribute_values', array('attribute' => dol_strtolower($name), 'values' => array('koza', 'Pamuki', 'Lan')));
		$lines = array_column($proposal['shown_to_user']['lines'], 'new', 'label');
		$this->assertSame('Koža', $lines[$langs->transnoentitiesnoconv('AiChatValuesSkipped')]);
		$this->assertSame('Pamuk', $lines[$langs->transnoentitiesnoconv('AiChatSimilar')]);
		$result = $actions->confirm($proposal['proposal_id']);
		$this->assertTrue($result['ok'], $result['message']);
		$this->assertSame(array('Pamuk', 'Koža', 'Pamuki', 'Lan'), $values());

		// One letter more in the name of the attribute is a warning
		$proposal = $tools->call('propose_create_attribute', array('name' => $name.'a', 'values' => array('3XL', '4XL')));
		$lines = array_column($proposal['shown_to_user']['lines'], 'new', 'label');
		$this->assertSame($name, $lines[$langs->transnoentitiesnoconv('AiChatSimilar')]);

		foreach (array(
			array('propose_create_attribute', array('name' => dol_strtoupper($name), 'values' => array('Lan'))),
			array('propose_add_attribute_values', array('attribute' => $name, 'values' => array('LAN'))),
			array('propose_add_attribute_values', array('attribute' => $name.'x', 'values' => array('Lan'))),
			array('propose_add_attribute_values', array('attribute' => $name, 'values' => array('<b>x</b>'))),
			array('propose_add_attribute_values', array('attribute' => $name, 'values' => array())),
		) as $number => $call) {
			try {
				$tools->call($call[0], $call[1]);
				$this->fail('Call '.$number.' must be refused');
			} catch (AiChatException $e) {
				$this->assertNotEmpty($e->getMessage());
			}
		}
	}

	/**
	 * Several sizes move between warehouses with one Confirm, or none of them.
	 *
	 * @return void
	 */
	public function testTransferOfManyProducts()
	{
		global $conf;
		$tools = $this->tools();
		$db = $this->savdb;
		$actions = new AiChatActions($db, $this->savuser);
		$suffix = strtoupper(substr(uniqid(), -6));

		$ids = array();
		foreach (array('A', 'B') as $name) {
			$warehouse = new Entrepot($db);
			$warehouse->label = 'AICHAT-'.$name.$suffix;
			$warehouse->statut = 1;
			$ids[$name] = $warehouse->create($this->savuser);
			$this->assertGreaterThan(0, $ids[$name], (string) $warehouse->error);
		}
		$stock = function ($productid) use ($db, $ids) {
			$list = array();
			foreach ($ids as $name => $id) {
				$obj = $db->fetch_object($db->query("SELECT reel FROM ".$db->prefix()."product_stock WHERE fk_product = ".((int) $productid)." AND fk_entrepot = ".((int) $id)));
				$list[$name] = $obj ? (float) $obj->reel : 0.0;
			}
			return $list;
		};

		$attribute = 'Broj '.strtr($suffix, '0123456789', 'GHIJKLMNOP');
		$result = $actions->confirm($tools->call('propose_create_attribute', array('name' => $attribute, 'values' => array('38', '40', '42')))['proposal_id']);
		$this->assertTrue($result['ok'], $result['message']);
		$result = $actions->confirm($tools->call('propose_create_product', array(
			'ref' => 'AICHAT-T'.$suffix, 'label' => 'Patike', 'price' => 100, 'price_includes_tax' => true, 'warehouse_id' => $ids['A'],
			'variants' => array(array('attribute' => $attribute, 'values' => array('38', '40', '42'))),
			'exceptions' => array(array('values' => array('38'), 'quantity' => 4), array('values' => array('40'), 'quantity' => 6)),
		))['proposal_id']);
		$this->assertTrue($result['ok'], $result['message']);
		$article = new Product($db);
		$article->fetch(0, 'AICHAT-T'.$suffix);
		$sizes = array_column($tools->call('get_product', array('product_id' => $article->id))['variants'], 'product_id');
		$simple = $this->product(50);
		$simple->correct_stock($this->savuser, $ids['A'], 10, 0, 'Test');
		$pair = array('from_warehouse_id' => $ids['A'], 'to_warehouse_id' => $ids['B']);

		// Two quantities, then the rest of the article together with a part of another product
		$proposal = $tools->call('propose_transfer_stock', $pair + array('products' => array(array('product_id' => $sizes[0], 'quantity' => 1), array('product_id' => $sizes[1], 'quantity' => 2))));
		$this->assertSame(array('A' => 4.0, 'B' => 0.0), $stock($sizes[0]), 'A proposal must not move anything');
		$result = $actions->confirm($proposal['proposal_id']);
		$this->assertTrue($result['ok'], $result['message']);
		$this->assertSame(array('A' => 3.0, 'B' => 1.0), $stock($sizes[0]));
		$this->assertSame(array('A' => 4.0, 'B' => 2.0), $stock($sizes[1]));

		$proposal = $tools->call('propose_transfer_stock', $pair + array('products' => array(array('product_id' => $article->id), array('product_id' => $simple->id, 'quantity' => 3))));
		$second = $tools->call('propose_transfer_stock', $pair + array('products' => array(array('product_id' => $simple->id, 'quantity' => 3), array('product_id' => $sizes[0]))));
		// Going to the webshop, each size is queued for it
		$webshop = isModEnabled('nopcommerce');
		$count = function () use ($db) {
			return (int) $db->fetch_object($db->query("SELECT COUNT(*) as nb FROM ".$db->prefix()."nopcommerce_transfer"))->nb;
		};
		if ($webshop) {
			$conf->global->NOPCOMMERCE_SOURCE_WAREHOUSE_ID = $ids['A'];
			$conf->global->NOPCOMMERCE_WEBSHOP_WAREHOUSE_ID = $ids['B'];
			$before = $count();
		}
		$result = $actions->confirm($proposal['proposal_id']);
		$this->assertTrue($result['ok'], $result['message']);
		if ($webshop) {
			$this->assertSame($before + 3, $count());
		}
		$this->assertSame(array('A' => 0.0, 'B' => 4.0), $stock($sizes[0]));
		$this->assertSame(array('A' => 0.0, 'B' => 6.0), $stock($sizes[1]));
		$this->assertSame(array('A' => 0.0, 'B' => 0.0), $stock($sizes[2]));
		$this->assertSame(array('A' => 7.0, 'B' => 3.0), $stock($simple->id));

		// The size is gone by now, so the other product of that card stays too
		$this->assertFalse($actions->confirm($second['proposal_id'])['ok']);
		$this->assertSame(array('A' => 7.0, 'B' => 3.0), $stock($simple->id));

		foreach (array(
			array(array('product_id' => $simple->id, 'quantity' => 8)),
			array(array('product_id' => $simple->id, 'quantity' => 0)),
			array(array('product_id' => $simple->id, 'quantity' => 1), array('product_id' => $simple->id, 'quantity' => 1)),
			array(array('product_id' => $article->id, 'quantity' => 1)),
			array(array('product_id' => $article->id)),
			array(),
		) as $number => $products) {
			try {
				$tools->call('propose_transfer_stock', $pair + array('products' => $products));
				$this->fail('Transfer '.$number.' must be refused');
			} catch (AiChatException $e) {
				$this->assertNotEmpty($e->getMessage());
			}
		}
	}

	/**
	 * Products added in a period, latest first.
	 *
	 * @return void
	 */
	public function testProductsAddedInAPeriod()
	{
		$tools = $this->tools();
		$db = $this->savdb;
		$name = 'Novo'.uniqid();
		$add = function ($number, $day) use ($db, $name) {
			$product = $this->product(10);
			$db->query("UPDATE ".$db->prefix()."product SET label = '".$db->escape($name.' '.$number)."', datec = '".$day."' WHERE rowid = ".((int) $product->id));
			return (int) $product->id;
		};
		// The first minute and the last one of a day belong to it
		$old = $add(1, '2025-03-09 23:59:59');
		$first = $add(2, '2025-03-10 00:00:00');
		$last = $add(3, '2025-03-11 23:59:59');
		$add(4, '2025-03-12 00:00:00');

		$answer = $tools->call('search_products', array('search' => $name, 'created_from' => '2025-03-10', 'created_to' => '2025-03-11'));
		$this->assertEquals(array($last, $first), array_column($answer['rows'], 'product_id'));
		$this->assertSame(2, $answer['total_articles']);
		$this->assertSame('2025-03-11 23:59:59', $answer['rows'][0]['added_on']);
		$this->assertSame($this->savuser->login, $answer['rows'][0]['added_by']);

		// The total covers more than the rows, and a period works without words
		$answer = $tools->call('search_products', array('search' => $name, 'created_from' => '2025-03-10', 'limit' => 1));
		$this->assertCount(1, $answer['rows']);
		$this->assertSame(3, $answer['total_articles']);
		$answer = $tools->call('search_products', array('created_to' => '2025-03-09', 'created_from' => '2025-03-09'));
		$this->assertContainsEquals($old, array_column($answer['rows'], 'product_id'));
		$answer = $tools->call('search_products', array('search' => $name, 'created_from' => '2026-01-01', 'created_to' => '2025-01-01'));
		$this->assertSame(array(), $answer['rows']);

		// Sizes stay together in the row of their article
		$suffix = strtr(strtoupper(substr(uniqid(), -6)), '0123456789', 'GHIJKLMNOP');
		$actions = new AiChatActions($db, $this->savuser);
		$actions->confirm($tools->call('propose_create_attribute', array('name' => 'Broj '.$suffix, 'values' => array('38', '40')))['proposal_id']);
		$result = $actions->confirm($tools->call('propose_create_product', array('ref' => 'AICHAT-N'.$suffix, 'label' => 'Patike', 'price' => 10, 'price_includes_tax' => true, 'variants' => array(array('attribute' => 'Broj '.$suffix, 'values' => array('38', '40')))))['proposal_id']);
		$this->assertTrue($result['ok'], $result['message']);
		$answer = $tools->call('search_products', array('created_from' => dol_print_date(dol_now(), '%Y-%m-%d', 'tzserver'), 'search' => 'AICHAT-N'.$suffix));
		$this->assertSame(1, $answer['total_articles']);
		$this->assertSame('38, 40', $answer['rows'][0]['variants_by_price'][0]['Broj '.$suffix]);

		$this->expectException(AiChatException::class);
		$tools->call('search_products', array('created_from' => 'yesterday'));
	}
}
