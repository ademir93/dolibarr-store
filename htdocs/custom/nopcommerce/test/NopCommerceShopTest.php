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
 * \file    htdocs/custom/nopcommerce/test/NopCommerceShopTest.php
 * \ingroup nopcommerce
 * \brief   Tests of the reports read from the webshop.
 *
 * The webshop is replaced by prepared answers, so no request leaves the test.
 */

require_once dirname(__FILE__).'/NopCommerceApiTestCase.php';
require_once dirname(__FILE__).'/../class/nopcommerceshop.class.php';

/**
 * Shop that answers with what the test prepared
 */
class NopCommerceShopFake extends NopCommerceShop
{
	/** @var array<int,array{0:int,1:string,2:string}> Answers, used one after the other */
	public $answers = array();

	/** @var array<int,array{0:string,1:string}> Address and key of every request */
	public $requests = array();

	/**
	 * @param	string	$url	Address with parameters
	 * @param	string	$key	Key
	 * @return	array{0:int,1:string,2:string}
	 */
	protected function request($url, $key)
	{
		$this->requests[] = array($url, $key);

		return array_shift($this->answers);
	}
}

/**
 * Class NopCommerceShopTest
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 * @remarks	backupGlobals must be disabled to have db,conf,user and lang not erased.
 */
class NopCommerceShopTest extends NopCommerceApiTestCase
{
	const KEY = 'phpunit-key-0123456789-0123456789';

	/**
	 * Return a shop with address and key set.
	 *
	 * @param	array<int,mixed>	$answers	Bodies answered with code 200, or whole answers [code, body, curl error]
	 * @return	NopCommerceShopFake
	 */
	private function shop(array $answers)
	{
		global $conf;

		$conf->global->NOPCOMMERCE_SHOP_URL = 'https://shop.example.com/';
		$conf->global->NOPCOMMERCE_SHOP_KEY = self::KEY;

		$shop = new NopCommerceShopFake($this->savdb);
		foreach ($answers as $answer) {
			$shop->answers[] = isset($answer[0]) ? $answer : array(200, json_encode($answer), '');
		}

		return $shop;
	}

	/**
	 * Product of the webshop as the plugin sends it
	 *
	 * @param	int							$id			nopCommerce id
	 * @param	string						$name		Name
	 * @param	int|null					$quantity	Stock
	 * @param	array<int,array<int,mixed>>	$sizes		Combination id, SKU, size, stock
	 * @return	array<string,mixed>
	 */
	private function shopProduct($id, $name, $quantity, array $sizes = array())
	{
		$list = array();
		foreach ($sizes as $size) {
			$list[] = array('combination_id' => $size[0], 'sku' => $size[1], 'attributes' => array(array('name' => 'Size', 'value' => $size[2])), 'quantity' => $size[3]);
		}

		return array('product_id' => $id, 'name' => $name, 'sku' => 'SKU'.$id, 'published' => true, 'quantity' => $quantity, 'sizes' => $list);
	}

	/**
	 * The key only goes to https, or to a server on the same machine or network.
	 *
	 * @return void
	 */
	public function testAcceptedAddresses()
	{
		foreach (array('https://shop.example.com', 'http://localhost:5501', 'http://nop-prod', 'http://192.168.1.5', 'http://127.0.0.1:5501') as $url) {
			$this->assertTrue((bool) NopCommerceShop::isUrlAccepted($url), $url);
		}
		foreach (array('', 'shop.example.com', 'http://shop.example.com', 'http://8.8.8.8', 'ftp://shop.example.com', 'https://a:b@shop.example.com', 'https://shop.example.com/?a=1') as $url) {
			$this->assertFalse((bool) NopCommerceShop::isUrlAccepted($url), $url);
		}
	}

	/**
	 * The parameters go in the address and the key does not.
	 *
	 * @return void
	 */
	public function testRequestHoldsParametersButNotTheKeyInTheAddress()
	{
		$shop = $this->shop(array(array('total' => 0, 'orders' => array())));

		$this->assertSame(array('total' => 0, 'orders' => array()), $shop->orders(array('from' => '2026-12-01', 'limit' => 5)));
		$this->assertSame(array(array('https://shop.example.com/dolibarr/reports/orders?from=2026-12-01&limit=5', self::KEY)), $shop->requests);
	}

	/**
	 * Every failure gives false and a message, and none of them holds the key.
	 *
	 * @return void
	 */
	public function testFailuresAreExplained()
	{
		$cases = array(
			'did not answer' => array(0, '', 'Connection refused'),
			'refused the key' => array(401, '{"error":"no"}', ''),
			'redirects' => array(301, '', ''),
			'4.90.4' => array(404, '<html></html>', ''),
			'no reports at this address' => array(200, '<html></html>', ''),
			'group_by is wrong' => array(400, '{"error":"group_by is wrong"}', ''),
			'(500)' => array(500, 'oops', ''),
		);
		foreach ($cases as $text => $answer) {
			$shop = $this->shop(array($answer));
			$this->assertFalse($shop->sales(array()), $text);
			$this->assertStringContainsString($text, $shop->error);
			$this->assertStringNotContainsString(self::KEY, $shop->error);
		}
	}

	/**
	 * Without a key nothing is sent.
	 *
	 * @return void
	 */
	public function testNothingIsSentWithoutKey()
	{
		global $conf;

		$shop = $this->shop(array());
		$conf->global->NOPCOMMERCE_SHOP_KEY = '';

		$this->assertFalse($shop->test());
		$this->assertSame(array(), $shop->requests);
		$this->assertStringContainsString('not set', $shop->error);
	}

	/**
	 * Sizes are matched by the combination id of a transfer, by SKU and by the attribute value, and a
	 * size that only Dolibarr has gets its own row.
	 *
	 * @return void
	 */
	public function testStockPutsSizesNextToEachOther()
	{
		global $db;
		$db = $this->savdb;

		$other = $this->makeWebshopWarehouse('shopother');
		$warehouse = $this->makeWebshopWarehouse('shop');
		$nopid = $this->newNopId();
		$parent = $this->makeProduct('shopparent', $nopid);
		$children = $this->makeVariants($parent, 'shop', array('S', 'M', 'L', 'XL'));
		foreach (array('S' => 5, 'M' => 2, 'L' => 7, 'XL' => 1) as $size => $quantity) {
			$this->seed($children[$size], $warehouse, $quantity);
		}
		$this->seed($children['S'], $other, 9);

		$combination = $this->newNopId();
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."nopcommerce_transfer (ref, fk_warehouse_source, fk_warehouse_destination, date_creation, fk_user_creat)";
		$sql .= " VALUES ('PHPUNITSHOP', ".((int) $other).", ".((int) $warehouse).", '".$db->idate(dol_now())."', ".((int) $this->savuser->id).")";
		$this->assertNotFalse($db->query($sql), (string) $db->lasterror());
		$transfer = $db->last_insert_id(MAIN_DB_PREFIX."nopcommerce_transfer");
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."nopcommerce_transferline (fk_nopcommercetransfer, fk_product, qty, nop_combination_id) VALUES (".((int) $transfer).", ".((int) $children['S']).", 1, ".((int) $combination).")";
		$this->assertNotFalse($db->query($sql), (string) $db->lasterror());

		$medium = new Product($db);
		$medium->fetch($children['M']);

		$shop = $this->shop(array(array('total' => 1, 'products' => array($this->shopProduct($nopid, 'Čarape', 14, array(
			array($combination, '', 'Small', 5),	// Only the transfer knows that Small is S
			array(1, $medium->ref, 'Medium', 3),	// SKU
			array(2, '', 'l', 7),					// Attribute value
			array(3, '', 'XXL', 0),					// Not in Dolibarr
		))))));
		$answer = $shop->stock();

		$this->assertNotFalse($answer, $shop->error);
		$this->assertTrue($answer['complete']);
		$row = array_values(array_filter($answer['rows'], function ($row) {
			return $row['product'] === 'Čarape';
		}))[0];
		$this->assertTrue($row['linked']);
		$this->assertTrue($row['differs']);
		$this->assertSame((int) $parent->id, $row['dolibarr_product_id']);
		$this->assertEquals(15, $row['dolibarr_webshop_quantity']);
		$this->assertEquals(9, $row['dolibarr_other_quantity']);

		$sizes = array_column($row['sizes'], null, 'size');
		$this->assertCount(5, $sizes);
		$this->assertEquals(array(5, 5, 9, 0), array_slice(array_values($sizes['Size: Small']), 1));
		$this->assertEquals(array(3, 2, 0, 1), array_slice(array_values($sizes['Size: Medium']), 1));
		$this->assertEquals(array(7, 7, 0, 0), array_slice(array_values($sizes['Size: l']), 1));
		$this->assertNull($sizes['Size: XXL']['dolibarr_webshop_quantity']);
		$this->assertNull($sizes['Size: XL']['shop_quantity']);
		$this->assertEquals(-1, $sizes['Size: XL']['difference']);
	}

	/**
	 * Every page of the webshop is read, and stock without a product in the webshop is shown.
	 *
	 * @return void
	 */
	public function testStockReadsEveryPageAndShowsWhatIsNotInTheShop()
	{
		global $db;
		$db = $this->savdb;

		$warehouse = $this->makeWebshopWarehouse('pages');
		$product = $this->makeProduct('notinshop', 0);
		$this->seed($product->id, $warehouse, 4);

		$shop = $this->shop(array(
			array('total' => 201, 'products' => array($this->shopProduct(1, 'phpunit first', 1))),
			array('total' => 201, 'products' => array($this->shopProduct(2, 'phpunit second', null))),
		));
		$answer = $shop->stock();

		$this->assertNotFalse($answer, $shop->error);
		$this->assertCount(2, $shop->requests);
		$this->assertStringContainsString('page=2', $shop->requests[1][0]);

		$rows = array_column($answer['rows'], null, 'ref');
		$this->assertFalse($rows['SKU1']['linked']);
		$this->assertNull($rows['SKU2']['shop_quantity']);
		$this->assertFalse($rows['SKU2']['differs'], 'The webshop does not count the stock of this product');
		$this->assertFalse($rows[$product->ref]['in_shop']);
		$this->assertEquals(4, $rows[$product->ref]['dolibarr_webshop_quantity']);
		$this->assertTrue($rows[$product->ref]['differs']);
	}

	/**
	 * The search needs every word and does not mind accents.
	 *
	 * @return void
	 */
	public function testFilterStock()
	{
		$rows = array(
			array('product' => 'Crne čarape', 'ref' => 'A1', 'differs' => false),
			array('product' => 'Bele čarape', 'ref' => 'A2', 'differs' => true),
		);

		$this->assertCount(2, NopCommerceShop::filterStock($rows, 'CARAPE', false));
		$this->assertSame('A2', NopCommerceShop::filterStock($rows, 'carape a2', false)[0]['ref']);
		$this->assertSame('A2', NopCommerceShop::filterStock($rows, '', true)[0]['ref']);
		$this->assertSame(array(), NopCommerceShop::filterStock($rows, 'crne a2', false));
	}
}
