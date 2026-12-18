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
 * \file    htdocs/custom/dolishopify/test/ShopifyProductPushTest.php
 * \ingroup dolishopify
 * \brief   Product push tests (Dolibarr -> Shopify) with recorded JSON and in-memory Dolibarr adapters.
 */

use PHPUnit\Framework\TestCase;

require_once dirname(__FILE__).'/ShopifyTestHelper.php';
require_once dirname(__FILE__).'/../class/shopifyproductsync.class.php';

if (!defined('MAIN_DB_PREFIX')) {
	define('MAIN_DB_PREFIX', 'llx_');
}

/**
 * Product push with in-memory products, children, categories and stock.
 */
class InMemoryPushSync extends ShopifyProductSync
{
	/** @var array<string,string> */
	public $settings = array();
	/** @var array<int,array<string,mixed>> id => ref, barcode, label, description, status, price, price_ttc, extra, stock */
	public $products = array();
	/** @var array<int,int[]> parent id => child ids */
	public $children = array();
	/** @var array<int,array<int,string>> child id => attribute id => value */
	public $attrs = array();
	/** @var array<int,int[]> product id => category ids */
	public $categories = array();
	/** @var bool */
	public $multiprices = false;
	/** @var array<int,array<string,mixed>> */
	public $logs = array();

	protected function getSetting($name, $default = '')
	{
		return $this->settings[$name] ?? $default;
	}

	protected function getCombinationParentId($childId)
	{
		foreach ($this->children as $parent => $kids) {
			if (in_array($childId, $kids, true)) {
				return $parent;
			}
		}
		return 0;
	}

	protected function fetchPushBase($id)
	{
		if (!isset($this->products[$id])) {
			return null;
		}
		$p = $this->products[$id];
		return array('ref' => $p['ref'], 'barcode' => $p['barcode'], 'label' => $p['label'], 'description' => $p['description'], 'status' => $p['status'],
			'extra' => $p['extra'] + array('shopify_vendor' => '', 'shopify_type' => '', 'shopify_tags' => '', 'shopify_handle' => '', 'shopify_seo_title' => '', 'shopify_seo_desc' => ''));
	}

	protected function fetchPushChildren($parentId)
	{
		$out = array();
		foreach ($this->children[$parentId] ?? array() as $cid) {
			$out[] = array('id' => $cid, 'ref' => $this->products[$cid]['ref'], 'barcode' => $this->products[$cid]['barcode'], 'price' => $this->getPushPrice($cid), 'attrs' => $this->attrs[$cid]);
		}
		return $out;
	}

	public function getWarehouseStock($productId, $warehouseId)
	{
		return (float) ($this->products[$productId]['stock'] ?? 0);
	}

	protected function useMultiprices()
	{
		return $this->multiprices;
	}

	/** @var array<int,string> SQL seen by fetchScalar */
	public $sql = array();
	/** @var string Value returned by fetchScalar */
	public $scalar = '';

	protected function fetchScalar($sql)
	{
		$this->sql[] = $sql;
		return $this->scalar;
	}

	protected function getProductCategoryIds($productId)
	{
		return $this->categories[$productId] ?? array();
	}

	protected function logStart($direction)
	{
		$this->logs[] = array('end' => null);
		return count($this->logs);
	}

	protected function logEnd($logId, array $stats)
	{
		$this->logs[$logId - 1]['end'] = $stats;
	}

	/**
	 * Expose the real price query.
	 *
	 * @param  int $id Product
	 * @return float
	 */
	public function realPrice($id)
	{
		return $this->callRealPrice($id);
	}

	/**
	 * @param  int $id Product
	 * @return float
	 */
	private function callRealPrice($id)
	{
		return parent::getPushPrice($id);
	}

	/**
	 * Price comes from the in-memory product unless a test reads the real query.
	 *
	 * @param  int $id Product
	 * @return float
	 */
	protected function getPushPrice($id)
	{
		return (float) $this->products[$id]['price'];
	}

	/**
	 * @return InMemoryShopifyLink
	 */
	public function linkStore()
	{
		return $this->links;
	}
}

/**
 * Class ShopifyProductPushTest
 */
class ShopifyProductPushTest extends TestCase
{
	const LOC = 'gid://shopify/Location/1';
	const COLL = 'gid://shopify/Collection/5';

	/**
	 * @param  FakeShopifyHttp $http Fake
	 * @return InMemoryPushSync
	 */
	private function sync(FakeShopifyHttp $http)
	{
		$s = new InMemoryPushSync(null, $http->client(), new InMemoryShopifyLink());
		$s->settings = array('DOLISHOPIFY_SIZE_ATTRIBUTE_ID' => '1', 'DOLISHOPIFY_COLOR_ATTRIBUTE_ID' => '2', 'DOLISHOPIFY_WAREHOUSE_ID' => '7', 'DOLISHOPIFY_LOCATION_ID' => self::LOC);
		$s->linkStore()->create(array('object_type' => 'category', 'fk_object' => 5, 'shopify_gid' => self::COLL, 'is_smart' => 0));
		return $s;
	}

	/**
	 * @param  string $ref   Ref
	 * @param  float  $price Price excluding tax
	 * @param  int    $stock Stock
	 * @return array<string,mixed>
	 */
	private function product($ref, $price, $stock = 0)
	{
		return array('ref' => $ref, 'barcode' => '', 'label' => 'Label '.$ref, 'description' => '<p>d</p>', 'status' => 1, 'price' => $price,
			'price_ttc' => round($price * 1.21, 2), 'extra' => array(), 'stock' => $stock);
	}

	/**
	 * @param  FakeShopifyHttp $http Fake
	 * @return void
	 */
	private function queueDefinitions(FakeShopifyHttp $http)
	{
		$http->pushJson(200, array('data' => array('metafieldDefinitions' => array('nodes' => array()))));
	}

	/**
	 * Answer of the check done before productSet on an existing product.
	 *
	 * @param  FakeShopifyHttp             $http     Fake
	 * @param  array<string,string[]>      $options  Shopify option name => values
	 * @param  string[]                    $variants Variant gid numbers
	 * @return void
	 */
	private function queueShape(FakeShopifyHttp $http, array $options = array('Title' => array('Default Title')), array $variants = array())
	{
		$o = array();
		foreach ($options as $name => $values) {
			$o[] = array('name' => $name, 'optionValues' => array_map(function ($v) {
				return array('name' => $v);
			}, $values));
		}
		$nodes = array_map(function ($n) {
			return array('id' => 'gid://shopify/ProductVariant/'.$n);
		}, $variants);
		$http->pushJson(200, array('data' => array('product' => array('options' => $o, 'variants' => array('nodes' => $nodes, 'pageInfo' => array('hasNextPage' => false))))));
	}

	/**
	 * @param  array<int,array{string,string}> $variants sku, variant gid number
	 * @param  string                          $gid      Product gid
	 * @return array<string,mixed>
	 */
	private function productSetResponse(array $variants, $gid = 'gid://shopify/Product/900')
	{
		$nodes = array();
		foreach ($variants as $v) {
			$nodes[] = array('id' => 'gid://shopify/ProductVariant/'.$v[1], 'sku' => $v[0], 'barcode' => '', 'inventoryItem' => array('id' => 'gid://shopify/InventoryItem/'.$v[1]));
		}
		return array('data' => array('productSet' => array('product' => array('id' => $gid, 'variants' => array('nodes' => $nodes)), 'userErrors' => array())));
	}

	/**
	 * @param  FakeShopifyHttp $http  Fake
	 * @param  string          $match Text in the query
	 * @return array<string,mixed>|null Variables of the first request containing the text
	 */
	private function variablesOf(FakeShopifyHttp $http, $match)
	{
		foreach ($http->requests as $r) {
			$b = json_decode((string) $r['body'], true);
			if (is_array($b) && strpos((string) ($b['query'] ?? ''), $match) !== false) {
				return $b['variables'] ?? array();
			}
		}
		return null;
	}

	/**
	 * @return void
	 */
	public function testNewProductInLinkedCategoryIsCreatedWithGidsCollectionAndStock()
	{
		$http = new FakeShopifyHttp();
		$this->queueDefinitions($http);
		$http->pushJson(200, $this->productSetResponse(array(array('NEW-1', '901'))));
		$http->pushJson(200, array('data' => array('collectionAddProducts' => array('collection' => array('id' => self::COLL), 'userErrors' => array()))));
		$s = $this->sync($http);
		$s->products[30] = $this->product('NEW-1', 10.0, 4);
		$s->categories[30] = array(5);
		$s->linkStore()->create(array('object_type' => 'product', 'fk_object' => 30, 'shopify_gid' => 'new:product:30', 'dirty' => 1, 'dirty_fields' => ShopifyLink::DIRTY_DATA));

		$r = $s->pushDirty();

		$this->assertSame(1, $r['created']);
		$this->assertSame(0, $r['errors']);
		$in = $this->variablesOf($http, 'productSet')['input'];
		$this->assertArrayNotHasKey('id', $in);
		$this->assertSame('ACTIVE', $in['status']);
		$this->assertSame('NEW-1', $in['variants'][0]['sku']);
		$this->assertSame(array(array('locationId' => self::LOC, 'name' => 'available', 'quantity' => 4)), $in['variants'][0]['inventoryQuantities']);
		$add = $this->variablesOf($http, 'collectionAddProducts');
		$this->assertSame(self::COLL, $add['id']);
		$this->assertSame(array('gid://shopify/Product/900'), $add['productIds']);

		$pl = $s->linkStore()->fetchByObject('product', 30);
		$this->assertSame('gid://shopify/Product/900', $pl['shopify_gid']);
		$this->assertSame(0, (int) $pl['dirty']);
		$vl = $s->linkStore()->fetchByObject('variant', 30);
		$this->assertSame('gid://shopify/ProductVariant/901', $vl['shopify_gid']);
		$this->assertSame('gid://shopify/InventoryItem/901', $vl['shopify_inventory_item_gid']);
		$this->assertEquals(4, $vl['last_stock_qty']);
	}

	/**
	 * @return void
	 */
	public function testNewProductNoLongerInLinkedCategoryIsDroppedNotPushed()
	{
		$http = new FakeShopifyHttp();
		$s = $this->sync($http);
		$s->products[30] = $this->product('NEW-1', 10.0);
		$s->categories[30] = array(99);
		$s->linkStore()->create(array('object_type' => 'product', 'fk_object' => 30, 'shopify_gid' => 'new:product:30', 'dirty' => 1, 'dirty_fields' => ShopifyLink::DIRTY_DATA));

		$r = $s->pushDirty();

		$this->assertSame(1, $r['skipped']);
		$this->assertCount(0, $http->requests);
		$this->assertNull($s->linkStore()->fetchByObject('product', 30));
	}

	/**
	 * @return void
	 */
	public function testPriceIsSentExcludingTax()
	{
		$http = new FakeShopifyHttp();
		$this->queueDefinitions($http);
		$this->queueShape($http);
		$http->pushJson(200, $this->productSetResponse(array(array('P-1', '801')), 'gid://shopify/Product/800'));
		$s = $this->sync($http);
		$s->products[40] = $this->product('P-1', 19.9, 0);
		$s->linkStore()->create(array('object_type' => 'product', 'fk_object' => 40, 'shopify_gid' => 'gid://shopify/Product/800', 'dirty' => 1, 'dirty_fields' => ShopifyLink::DIRTY_DATA));

		$s->pushDirty();

		$in = $this->variablesOf($http, 'productSet')['input'];
		$this->assertSame('gid://shopify/Product/800', $in['id']);
		$this->assertSame('19.90', $in['variants'][0]['price']);
		$this->assertNotSame('24.08', $in['variants'][0]['price'], 'price_ttc must never be sent');
	}

	/**
	 * The real price query reads the HT column only.
	 *
	 * @return void
	 */
	public function testPriceQueryNeverReadsPriceTtc()
	{
		$http = new FakeShopifyHttp();
		$s = $this->sync($http);
		$s->scalar = '12.5';
		$this->assertSame(12.5, $s->realPrice(40));
		$s->multiprices = true;
		$s->settings['DOLISHOPIFY_PRICE_LEVEL'] = '3';
		$this->assertSame(12.5, $s->realPrice(40));
		foreach ($s->sql as $sql) {
			$this->assertStringNotContainsString('price_ttc', $sql);
		}
		$this->assertStringContainsString('price_level = 3', $s->sql[1]);
	}

	/**
	 * @return void
	 */
	public function testVariantsPushSizeColorOptionsAndExistingVariantIds()
	{
		$http = new FakeShopifyHttp();
		$this->queueDefinitions($http);
		$this->queueShape($http, array('Size' => array('S'), 'Color' => array('Red')), array('11'));
		$http->pushJson(200, $this->productSetResponse(array(array('T-S-RED', '11'), array('T-L-RED', '12')), 'gid://shopify/Product/10'));
		$s = $this->sync($http);
		$s->products[50] = $this->product('T', 10.0);
		$s->products[51] = $this->product('T-S-RED', 11.0, 3);
		$s->products[52] = $this->product('T-L-RED', 13.0, 2);
		$s->children[50] = array(51, 52);
		$s->attrs[51] = array(1 => 'S', 2 => 'Red');
		$s->attrs[52] = array(1 => 'L', 2 => 'Red');
		$s->linkStore()->create(array('object_type' => 'product', 'fk_object' => 50, 'shopify_gid' => 'gid://shopify/Product/10', 'dirty' => 1, 'dirty_fields' => ShopifyLink::DIRTY_DATA));
		$s->linkStore()->create(array('object_type' => 'variant', 'fk_object' => 51, 'shopify_gid' => 'gid://shopify/ProductVariant/11', 'dirty' => 1, 'dirty_fields' => ShopifyLink::DIRTY_DATA));

		$r = $s->pushDirty();

		$this->assertSame(1, $r['updated']);
		$in = $this->variablesOf($http, 'productSet')['input'];
		$this->assertSame(array('Size', 'Color'), array_column($in['productOptions'], 'name'));
		$this->assertSame(array(array('name' => 'S'), array('name' => 'L')), $in['productOptions'][0]['values']);
		$this->assertSame('gid://shopify/ProductVariant/11', $in['variants'][0]['id']);
		$this->assertArrayNotHasKey('inventoryQuantities', $in['variants'][0]);
		$this->assertArrayNotHasKey('inventoryItem', $in['variants'][0], 'tracking of an existing variant is not changed');
		$this->assertSame(array('tracked' => true), $in['variants'][1]['inventoryItem']);
		$this->assertArrayNotHasKey('id', $in['variants'][1]);
		$this->assertSame(2, $in['variants'][1]['inventoryQuantities'][0]['quantity']);
		$this->assertSame('13.00', $in['variants'][1]['price']);
		$this->assertSame(0, (int) $s->linkStore()->fetchByObject('variant', 51)['dirty']);
		$this->assertSame('gid://shopify/ProductVariant/12', $s->linkStore()->fetchByObject('variant', 52)['shopify_gid']);
	}

	/**
	 * @return void
	 */
	public function testAttributeOtherThanSizeColorIsSkippedAndLogged()
	{
		$http = new FakeShopifyHttp();
		$this->queueDefinitions($http);
		$s = $this->sync($http);
		$s->products[50] = $this->product('T', 10.0);
		$s->products[51] = $this->product('T-A', 11.0);
		$s->products[52] = $this->product('T-B', 11.0);
		$s->children[50] = array(51, 52);
		$s->attrs[51] = array(1 => 'S', 9 => 'Wood');
		$s->attrs[52] = array(1 => 'L', 9 => 'Steel');
		$s->linkStore()->create(array('object_type' => 'product', 'fk_object' => 50, 'shopify_gid' => 'gid://shopify/Product/10', 'dirty' => 1, 'dirty_fields' => ShopifyLink::DIRTY_DATA));

		$r = $s->pushDirty();

		$this->assertSame(1, $r['errors']);
		$this->assertFalse($r['ok']);
		$this->assertStringContainsString('other than Size/Color', $r['message']);
		$this->assertNull($this->variablesOf($http, 'productSet'));
		$row = $s->linkStore()->fetchByObject('product', 50);
		$this->assertStringContainsString('other than Size/Color', $row['last_error']);
		$this->assertSame(0, (int) $row['dirty'], 'unpushable row must not block the queue');
	}

	/**
	 * @return void
	 */
	public function testFailureKeepsRowDirtyAndStoresError()
	{
		$http = new FakeShopifyHttp();
		$this->queueDefinitions($http);
		$this->queueShape($http);
		$http->pushJson(200, array('data' => array('productSet' => array('product' => null, 'userErrors' => array(array('field' => array('input', 'title'), 'message' => 'Title is too long', 'code' => 'X'))))));
		$s = $this->sync($http);
		$s->products[40] = $this->product('P-1', 5.0);
		$s->linkStore()->create(array('object_type' => 'product', 'fk_object' => 40, 'shopify_gid' => 'gid://shopify/Product/800', 'dirty' => 1, 'dirty_fields' => ShopifyLink::DIRTY_DATA));

		$r = $s->pushDirty();

		$this->assertSame(1, $r['errors']);
		$row = $s->linkStore()->fetchByObject('product', 40);
		$this->assertSame(1, (int) $row['dirty']);
		$this->assertStringContainsString('Title is too long', $row['last_error']);
	}

	/**
	 * @return void
	 */
	public function testLimitCapsRowsPerRun()
	{
		$http = new FakeShopifyHttp();
		$this->queueDefinitions($http);
		$this->queueShape($http);
		$http->pushJson(200, $this->productSetResponse(array(array('P-1', '801')), 'gid://shopify/Product/800'));
		$s = $this->sync($http);
		foreach (array(40, 41) as $i => $id) {
			$s->products[$id] = $this->product('P-'.($i + 1), 5.0);
			$s->linkStore()->create(array('object_type' => 'product', 'fk_object' => $id, 'shopify_gid' => 'gid://shopify/Product/80'.$i, 'dirty' => 1, 'dirty_fields' => ShopifyLink::DIRTY_DATA));
		}
		$r = $s->pushDirty(1);
		$this->assertSame(1, $r['updated']);
		$this->assertSame(1, (int) $s->linkStore()->fetchByObject('product', 41)['dirty']);
		$this->assertSame(50, DoliShopifySync::PUSH_LIMIT);
	}

	/**
	 * productSet would delete the unsynced option, so it is not used.
	 *
	 * @return void
	 */
	public function testUnsyncedShopifyOptionIsNotDeletedByPush()
	{
		$http = new FakeShopifyHttp();
		$this->queueDefinitions($http);
		$this->queueShape($http, array('Material' => array('Cotton')), array('801'));
		$http->pushJson(200, array('data' => array('productUpdate' => array('product' => array('id' => 'gid://shopify/Product/800'), 'userErrors' => array()))));
		$http->pushJson(200, array('data' => array('productVariantsBulkUpdate' => array('product' => array('id' => 'gid://shopify/Product/800'), 'userErrors' => array()))));
		$s = $this->sync($http);
		$s->products[40] = $this->product('P-1', 19.9);
		$s->linkStore()->create(array('object_type' => 'product', 'fk_object' => 40, 'shopify_gid' => 'gid://shopify/Product/800', 'dirty' => 1, 'dirty_fields' => ShopifyLink::DIRTY_DATA));
		$s->linkStore()->create(array('object_type' => 'variant', 'fk_object' => 40, 'shopify_gid' => 'gid://shopify/ProductVariant/801'));

		$r = $s->pushDirty();

		$this->assertSame(1, $r['updated']);
		$this->assertNull($this->variablesOf($http, 'productSet('));
		$this->assertArrayNotHasKey('variants', $this->variablesOf($http, 'productUpdate')['product']);
		$this->assertSame('19.90', $this->variablesOf($http, 'productVariantsBulkUpdate')['variants'][0]['price']);
		$this->assertSame(0, (int) $s->linkStore()->fetchByObject('product', 40)['dirty']);
	}

	/**
	 * A store with localised option names keeps its names and their order.
	 *
	 * @return void
	 */
	public function testConfiguredOptionNamesAndShopifyOrderAreKept()
	{
		$http = new FakeShopifyHttp();
		$this->queueDefinitions($http);
		$this->queueShape($http, array('Boja' => array('Crna'), 'Veličina' => array('M')), array('11'));
		$http->pushJson(200, $this->productSetResponse(array(array('T-M', '11')), 'gid://shopify/Product/10'));
		$s = $this->sync($http);
		$s->settings['DOLISHOPIFY_SIZE_OPTION_NAME'] = 'Veličina';
		$s->settings['DOLISHOPIFY_COLOR_OPTION_NAME'] = 'Boja';
		$s->products[50] = $this->product('T', 10.0);
		$s->products[51] = $this->product('T-M', 11.0);
		$s->children[50] = array(51);
		$s->attrs[51] = array(1 => 'M', 2 => 'Crna');
		$s->linkStore()->create(array('object_type' => 'product', 'fk_object' => 50, 'shopify_gid' => 'gid://shopify/Product/10', 'dirty' => 1, 'dirty_fields' => ShopifyLink::DIRTY_DATA));
		$s->linkStore()->create(array('object_type' => 'variant', 'fk_object' => 51, 'shopify_gid' => 'gid://shopify/ProductVariant/11'));

		$s->pushDirty();

		$this->assertSame(array('Boja', 'Veličina'), array_column($this->variablesOf($http, 'productSet(')['input']['productOptions'], 'name'));
	}
}
