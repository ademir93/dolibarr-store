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
		$result = $actions->confirm($proposal['proposal_id']);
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
}
