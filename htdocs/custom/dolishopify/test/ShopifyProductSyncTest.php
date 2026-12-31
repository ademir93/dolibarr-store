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
 * \file    htdocs/custom/dolishopify/test/ShopifyProductSyncTest.php
 * \ingroup dolishopify
 * \brief   Product pull tests with recorded JSON responses and in-memory Dolibarr adapters.
 */

use PHPUnit\Framework\TestCase;

require_once dirname(__FILE__).'/ShopifyTestHelper.php';
require_once dirname(__FILE__).'/../class/shopifyproductsync.class.php';

/**
 * Product sync with in-memory products, attributes, extrafields, stock, settings and log.
 */
class InMemoryProductSync extends ShopifyProductSync
{
	/** @var array<int,array<string,mixed>> */
	public $products = array();
	/** @var array<int,array{parent:int,features:array<int,int>}> child id => combination */
	public $combos = array();
	/** @var array<int,array<int,array{value:string,ref:string}>> attribute id => value id => row */
	public $values = array();
	/** @var array<string,string> extrafield name => type */
	public $extrafields = array();
	/** @var array<string,string> */
	public $settings = array();
	/** @var array<int,array<string,mixed>> */
	public $logs = array();
	/** @var array<int,array<string,mixed>> */
	public $movements = array();
	/** @var array<int,bool> inSync value seen at each write */
	public $inSyncSeen = array();
	/** @var int */
	private $nextValueId = 100;
	/** @var array<int,int[]> product id => category ids */
	public $categories = array();

	protected function getProductCategoryIds($productId)
	{
		return $this->categories[$productId] ?? array();
	}

	protected function addProductCategory($productId, $categoryId)
	{
		$this->categories[$productId][] = $categoryId;
	}

	protected function removeProductCategory($productId, $categoryId)
	{
		$this->categories[$productId] = array_values(array_diff($this->categories[$productId], array($categoryId)));
	}

	/**
	 * @return InMemoryShopifyLink
	 */
	public function linkStore()
	{
		return $this->links;
	}

	/**
	 * Seed a Dolibarr product that exists before the first sync.
	 *
	 * @param  string $ref     Ref
	 * @param  float  $price   Price excl. tax
	 * @param  string $barcode Barcode
	 * @return int
	 */
	public function seedProduct($ref, $price, $barcode = '')
	{
		$id = count($this->products) + 1;
		$this->products[$id] = array('ref' => $ref, 'label' => 'Old label', 'description' => '', 'status' => 1, 'barcode' => $barcode, 'price' => $price, 'extra' => array());
		return $id;
	}

	protected function getSetting($name, $default = '')
	{
		return $this->settings[$name] ?? $default;
	}

	protected function setSetting($name, $value)
	{
		$this->settings[$name] = $value;
		return true;
	}

	protected function begin()
	{
	}

	protected function commit()
	{
	}

	protected function rollback()
	{
	}

	protected function productExists($id)
	{
		return isset($this->products[$id]);
	}

	public function findProductByRef($ref)
	{
		foreach ($this->products as $id => $p) {
			if ($p['ref'] === $ref) {
				return $id;
			}
		}
		return 0;
	}

	protected function findProductByBarcode($barcode)
	{
		foreach ($this->products as $id => $p) {
			if ($p['barcode'] !== '' && $p['barcode'] === $barcode) {
				return $id;
			}
		}
		return 0;
	}

	protected function uniqueRef($base)
	{
		$ref = $base;
		$i = 1;
		while ($this->findProductByRef($ref) > 0) {
			$ref = $base.'-'.(++$i);
		}
		return $ref;
	}

	protected function getCombinationParentId($childId)
	{
		return isset($this->combos[$childId]) ? $this->combos[$childId]['parent'] : 0;
	}

	protected function findCombinationChild($parentId, array $features)
	{
		foreach ($this->combos as $child => $c) {
			if ($c['parent'] === $parentId && $c['features'] == $features) {
				return $child;
			}
		}
		return 0;
	}

	protected function getProductPrice($id)
	{
		return (float) $this->products[$id]['price'];
	}

	protected function listAttributeValues($attrId)
	{
		return $this->values[$attrId] ?? array();
	}

	protected function createAttributeValue($attrId, $ref, $value)
	{
		$id = ++$this->nextValueId;
		$this->values[$attrId][$id] = array('value' => $value, 'ref' => $ref);
		return $id;
	}

	protected function extrafieldExists($name)
	{
		return isset($this->extrafields[$name]);
	}

	protected function createExtrafield($name, $label, $type, $size)
	{
		$this->extrafields[$name] = $type;
		return true;
	}

	protected function createDolibarrProduct(array $f)
	{
		$this->inSyncSeen[] = DoliShopifySync::$inSync;
		$id = count($this->products) + 1;
		$this->products[$id] = array('ref' => $f['ref'], 'label' => $f['label'], 'description' => $f['description'], 'status' => $f['status'],
			'barcode' => $f['barcode'] ?? '', 'price' => (float) $f['price'], 'extra' => $f['extrafields']);
		return $id;
	}

	protected function createCombination($parentId, array $features, $ref, $barcode, $priceDelta, $status)
	{
		$this->inSyncSeen[] = DoliShopifySync::$inSync;
		$suffix = '';
		foreach ($features as $attrId => $valueId) {
			$suffix .= '_'.$this->values[$attrId][$valueId]['ref'];
		}
		$id = count($this->products) + 1;
		$parent = $this->products[$parentId];
		$this->products[$id] = array('ref' => $ref !== '' ? $ref : $parent['ref'].$suffix, 'label' => $parent['label'].' '.$suffix, 'description' => '',
			'status' => $status, 'barcode' => $barcode, 'price' => $parent['price'] + $priceDelta, 'extra' => array());
		$this->combos[$id] = array('parent' => $parentId, 'features' => $features);
		return $id;
	}

	protected function updateProductFields($id, array $f, $isChild = false)
	{
		$this->inSyncSeen[] = DoliShopifySync::$inSync;
		$p =& $this->products[$id];
		if (!$isChild) {
			foreach (array('label', 'description') as $k) {
				if (isset($f[$k]) && ($k !== 'label' || $f[$k] !== '')) {
					$p[$k] = $f[$k];
				}
			}
		}
		if (isset($f['status'])) {
			$p['status'] = $f['status'];
		}
		if (!empty($f['barcode']) && $p['barcode'] === '') {
			$p['barcode'] = $f['barcode'];
		}
		foreach ((array) ($f['extrafields'] ?? array()) as $k => $v) {
			$p['extra'][$k] = $v;
		}
		return true;
	}

	public function getWarehouseStock($productId, $warehouseId)
	{
		$s = 0.0;
		foreach ($this->movements as $m) {
			if ($m['product'] === $productId && $m['warehouse'] === $warehouseId) {
				$s += $m['qty'];
			}
		}
		return $s;
	}

	protected function correctStock($productId, $warehouseId, $diff, $label)
	{
		$this->inSyncSeen[] = DoliShopifySync::$inSync;
		$this->movements[] = array('product' => $productId, 'warehouse' => $warehouseId, 'qty' => $diff, 'label' => $label);
		return true;
	}

	protected function logStart($direction)
	{
		$this->logs[] = array('direction' => $direction, 'end' => null, 'progress' => array());
		return count($this->logs);
	}

	protected function logProgress($logId, $message)
	{
		$this->logs[$logId - 1]['progress'][] = $message;
	}

	protected function logEnd($logId, array $stats)
	{
		$this->logs[$logId - 1]['end'] = $stats;
	}
}

/**
 * Class ShopifyProductSyncTest
 */
class ShopifyProductSyncTest extends TestCase
{
	const LOC = 'gid://shopify/Location/1';

	/**
	 * @param  FakeShopifyHttp $http Fake
	 * @return InMemoryProductSync
	 */
	private function sync(FakeShopifyHttp $http)
	{
		$s = new InMemoryProductSync(null, $http->client(), new InMemoryShopifyLink());
		$s->settings = array('DOLISHOPIFY_SIZE_ATTRIBUTE_ID' => '1', 'DOLISHOPIFY_COLOR_ATTRIBUTE_ID' => '2', 'DOLISHOPIFY_WAREHOUSE_ID' => '7', 'DOLISHOPIFY_LOCATION_ID' => self::LOC);
		return $s;
	}

	/**
	 * @param  string $sku   SKU
	 * @param  string $size  Size
	 * @param  string $color Color
	 * @param  string $price Price
	 * @param  int    $qty   Available quantity
	 * @param  int    $n     Number for gids
	 * @return array<string,mixed>
	 */
	private function variantNode($sku, $size, $color, $price, $qty, $n)
	{
		return array('id' => 'gid://shopify/ProductVariant/'.$n, 'sku' => $sku, 'barcode' => '', 'price' => $price,
			'selectedOptions' => array(array('name' => 'Size', 'value' => $size), array('name' => 'color', 'value' => $color)),
			'inventoryItem' => array('id' => 'gid://shopify/InventoryItem/'.$n, 'tracked' => true,
				'inventoryLevel' => array('quantities' => array(array('name' => 'available', 'quantity' => $qty)))));
	}

	/**
	 * Product with 2 options (Size S/M/L, Color Red/Blue) and 6 variants.
	 *
	 * @param  string $title    Title
	 * @param  string $priceAdd Added to every price
	 * @return array<string,mixed> Delta product node
	 */
	private function sixVariantNode($title = 'T-Shirt', $priceAdd = 0)
	{
		$variants = array();
		$n = 0;
		foreach (array('S' => 10, 'M' => 12, 'L' => 14) as $size => $price) {
			foreach (array('Red', 'Blue') as $color) {
				$n++;
				$variants[] = $this->variantNode('TS-'.$size.'-'.strtoupper(substr($color, 0, 1)), $size, $color, number_format($price + $priceAdd, 2, '.', ''), $n * 2, $n);
			}
		}
		return array('id' => 'gid://shopify/Product/1', 'title' => $title, 'handle' => 't-shirt', 'descriptionHtml' => '<p>Soft</p>', 'status' => 'ACTIVE',
			'vendor' => 'Acme', 'productType' => 'Shirt', 'tags' => array('summer', 'cotton'), 'updatedAt' => '2026-12-01T10:00:00Z',
			'seo' => array('title' => 'SEO T', 'description' => 'SEO D'),
			'options' => array(array('name' => 'Size', 'values' => array('S', 'M', 'L')), array('name' => 'color', 'values' => array('Red', 'Blue'))),
			'variants' => array('nodes' => $variants, 'pageInfo' => array('hasNextPage' => false, 'endCursor' => null)),
			'metafields' => array('nodes' => array(
				array('id' => 'gid://shopify/Metafield/1', 'namespace' => 'custom', 'key' => 'material', 'value' => 'Cotton', 'type' => 'single_line_text_field'),
				array('id' => 'gid://shopify/Metafield/2', 'namespace' => 'custom', 'key' => 'undefined', 'value' => 'x', 'type' => 'single_line_text_field'),
			)));
	}

	/**
	 * @return array<string,mixed> Metafield definitions body
	 */
	private function definitions()
	{
		return array('data' => array('metafieldDefinitions' => array('nodes' => array(
			array('namespace' => 'custom', 'key' => 'material', 'name' => 'Material', 'type' => array('name' => 'single_line_text_field')),
		))));
	}

	/**
	 * @param  array<int,array<string,mixed>> $nodes Product nodes
	 * @return array<string,mixed>
	 */
	private function productsBody(array $nodes)
	{
		return array('data' => array('products' => array('nodes' => $nodes, 'pageInfo' => array('hasNextPage' => false, 'endCursor' => null))));
	}

	/**
	 * @param  FakeShopifyHttp                $http  Fake
	 * @param  array<int,array<string,mixed>> $nodes Product nodes
	 * @return void
	 */
	private function queuePull(FakeShopifyHttp $http, array $nodes)
	{
		$http->pushJson(200, $this->definitions());
		$http->pushJson(200, $this->productsBody($nodes));
	}

	/**
	 * @param  InMemoryProductSync $s Sync
	 * @return array<string,float> ref => price
	 */
	private function prices(InMemoryProductSync $s)
	{
		$out = array();
		foreach ($s->products as $p) {
			$out[$p['ref']] = $p['price'];
		}
		return $out;
	}

	/**
	 * @return void
	 */
	public function testTwoOptionsSixVariantsMapToAttributesAndCombinations()
	{
		$http = new FakeShopifyHttp();
		$this->queuePull($http, array($this->sixVariantNode()));
		$s = $this->sync($http);

		$r = $s->pullDelta();

		$this->assertTrue($r['ok'], $r['message']);
		$this->assertSame(1, $r['created']);
		$this->assertCount(7, $s->products, 'parent + 6 variants');
		$this->assertCount(6, $s->combos);
		// Attribute values created under the mapped attributes (option "color" is case-insensitive)
		$this->assertCount(3, $s->values[1]);
		$this->assertCount(2, $s->values[2]);
		$parentId = $s->linkStore()->fetchByGid('product', 'gid://shopify/Product/1')['fk_object'];
		$this->assertSame('t-shirt', $s->products[$parentId]['ref']);
		$this->assertSame(10.0, $s->products[$parentId]['price'], 'parent price = lowest variant price');
		foreach ($s->combos as $child => $c) {
			$this->assertSame($parentId, $c['parent']);
			$this->assertCount(2, $c['features']);
		}
		// Variant prices come from Shopify at creation: parent price + variation
		$this->assertSame(14.0, $s->products[$s->findProductByRef('TS-L-R')]['price']);
		$this->assertSame(10.0, $s->products[$s->findProductByRef('TS-S-B')]['price']);
		// Links: product + 6 variants with the inventory item gid
		$this->assertCount(1, $s->linkStore()->listByType('product'));
		$variantLinks = $s->linkStore()->listByType('variant');
		$this->assertCount(6, $variantLinks);
		$this->assertSame('gid://shopify/InventoryItem/1', $variantLinks[0]['shopify_inventory_item_gid']);
		// Text fields and extrafields
		$this->assertSame('T-Shirt', $s->products[$parentId]['label']);
		$this->assertSame('<p>Soft</p>', $s->products[$parentId]['description']);
		$this->assertSame('Acme', $s->products[$parentId]['extra']['shopify_vendor']);
		$this->assertSame('Shirt', $s->products[$parentId]['extra']['shopify_type']);
		$this->assertSame('summer, cotton', $s->products[$parentId]['extra']['shopify_tags']);
		$this->assertSame('t-shirt', $s->products[$parentId]['extra']['shopify_handle']);
		$this->assertSame('SEO T', $s->products[$parentId]['extra']['shopify_seo_title']);
		// Metafield definition => extrafield; only defined metafields are stored
		$this->assertArrayHasKey('shopify_mf_custom_material', $s->extrafields);
		$this->assertSame('Cotton', $s->products[$parentId]['extra']['shopify_mf_custom_material']);
		$this->assertArrayNotHasKey('shopify_mf_custom_undefined', $s->products[$parentId]['extra']);
		// Cursor saved, writes done with the loop-prevention flag, flag restored
		$this->assertSame('2026-12-01T10:00:00Z', $s->settings[ShopifyProductSync::CURSOR_CONSTANT]);
		$this->assertNotEmpty($s->inSyncSeen);
		$this->assertNotContains(false, $s->inSyncSeen);
		$this->assertFalse(DoliShopifySync::$inSync);
	}

	/**
	 * @return void
	 */
	public function testInitialStockImportedOnceIntoShopifyWarehouse()
	{
		$http = new FakeShopifyHttp();
		$this->queuePull($http, array($this->sixVariantNode()));
		$s = $this->sync($http);
		$s->pullDelta();

		$this->assertCount(6, $s->movements);
		$id = $s->findProductByRef('TS-S-R'); // first variant, qty 2
		$this->assertSame(2.0, $s->getWarehouseStock($id, 7));
		foreach ($s->linkStore()->listByType('variant') as $l) {
			$this->assertNotNull($l['last_stock_qty']);
		}
		$this->assertSame(2.0, (float) $s->linkStore()->fetchByGid('variant', 'gid://shopify/ProductVariant/1')['last_stock_qty']);

		// Shopify quantity changes later: no second import (orders and push own that, tasks 5 and 6)
		$node = $this->sixVariantNode();
		$node['updatedAt'] = '2026-12-02T10:00:00Z';
		$node['variants']['nodes'][0]['inventoryItem']['inventoryLevel']['quantities'][0]['quantity'] = 99;
		$this->queuePull($http, array($node));
		$s->pullDelta();
		$this->assertCount(6, $s->movements);
	}

	/**
	 * @return void
	 */
	public function testMatchesExistingProductBySkuBeforeCreating()
	{
		$http = new FakeShopifyHttp();
		$node = $this->sixVariantNode();
		$node['variants']['nodes'] = array_slice($node['variants']['nodes'], 0, 1);
		$node['options'] = array(array('name' => 'Title', 'values' => array('Default Title')));
		$node['variants']['nodes'][0]['selectedOptions'] = array(array('name' => 'Title', 'value' => 'Default Title'));
		$this->queuePull($http, array($node));
		$s = $this->sync($http);
		$existing = $s->seedProduct('TS-S-R', 5.5);

		$r = $s->pullDelta();

		$this->assertSame(1, $r['updated']);
		$this->assertSame(0, $r['created']);
		$this->assertCount(1, $s->products, 'no new product');
		$this->assertSame($existing, (int) $s->linkStore()->fetchByGid('product', 'gid://shopify/Product/1')['fk_object']);
		$this->assertSame($existing, (int) $s->linkStore()->fetchByGid('variant', 'gid://shopify/ProductVariant/1')['fk_object']);
		$this->assertSame('T-Shirt', $s->products[$existing]['label'], 'text is updated');
		$this->assertSame(5.5, $s->products[$existing]['price'], 'price is not taken from Shopify');
	}

	/**
	 * @return void
	 */
	public function testMatchesByBarcodeWhenSkuIsUnknown()
	{
		$http = new FakeShopifyHttp();
		$node = $this->sixVariantNode();
		$node['variants']['nodes'] = array_slice($node['variants']['nodes'], 0, 1);
		$node['variants']['nodes'][0]['sku'] = 'NEW-SKU';
		$node['variants']['nodes'][0]['barcode'] = '5901234123457';
		$node['options'] = array(array('name' => 'Title', 'values' => array('Default Title')));
		$node['variants']['nodes'][0]['selectedOptions'] = array(array('name' => 'Title', 'value' => 'Default Title'));
		$this->queuePull($http, array($node));
		$s = $this->sync($http);
		$existing = $s->seedProduct('OLD-REF', 3.0, '5901234123457');

		$s->pullDelta();

		$this->assertCount(1, $s->products);
		$this->assertSame('OLD-REF', $s->products[$existing]['ref'], 'ref is not changed');
		$this->assertSame($existing, (int) $s->linkStore()->fetchByGid('variant', 'gid://shopify/ProductVariant/1')['fk_object']);
	}

	/**
	 * @return void
	 */
	public function testVariantsMatchedBySkuReuseTheirParent()
	{
		$http = new FakeShopifyHttp();
		$this->queuePull($http, array($this->sixVariantNode()));
		$first = $this->sync($http);
		$first->pullDelta();

		// A new link store (first sync never ran for this shop) but Dolibarr already has parent + variants
		$http2 = new FakeShopifyHttp();
		$this->queuePull($http2, array($this->sixVariantNode()));
		$second = new InMemoryProductSync(null, $http2->client(), new InMemoryShopifyLink());
		$second->settings = $first->settings;
		$second->products = $first->products;
		$second->combos = $first->combos;
		$second->values = $first->values;
		$second->extrafields = $first->extrafields;

		$r = $second->pullDelta(true);

		$this->assertTrue($r['ok'], $r['message']);
		$this->assertCount(7, $second->products, 'no duplicate parent or variant');
		$this->assertCount(6, $second->combos);
		$this->assertCount(6, $second->linkStore()->listByType('variant'));
	}

	/**
	 * @return void
	 */
	public function testProductWithThirdDifferingOptionIsSkippedAndLogged()
	{
		$http = new FakeShopifyHttp();
		$node = $this->sixVariantNode();
		$node['options'][] = array('name' => 'Material', 'values' => array('Cotton', 'Wool'));
		foreach ($node['variants']['nodes'] as $i => $v) {
			$node['variants']['nodes'][$i]['selectedOptions'][] = array('name' => 'Material', 'value' => $i % 2 ? 'Wool' : 'Cotton');
		}
		$ok = $this->sixVariantNode();
		$ok['id'] = 'gid://shopify/Product/2';
		$ok['updatedAt'] = '2026-12-03T10:00:00Z';
		$ok['variants']['nodes'] = array_slice($ok['variants']['nodes'], 0, 1);
		$ok['options'] = array(array('name' => 'Title', 'values' => array('Default Title')));
		$ok['variants']['nodes'][0]['selectedOptions'] = array(array('name' => 'Title', 'value' => 'Default Title'));
		$ok['variants']['nodes'][0]['sku'] = 'OTHER';
		$this->queuePull($http, array($node, $ok));
		$s = $this->sync($http);

		$r = $s->pullDelta();

		$this->assertSame(1, $r['errors']);
		$this->assertSame(1, $r['created'], 'the other product is still imported');
		$this->assertStringContainsString('Material', $r['message']);
		$this->assertStringContainsString('skipped', $r['message']);
		$this->assertCount(1, $s->products, 'nothing created for the skipped product');
		$this->assertCount(0, $s->combos);
		$this->assertNull($s->linkStore()->fetchByGid('product', 'gid://shopify/Product/1'));
		$this->assertTrue($r['ok'], 'a skipped product does not block the cursor');
		$this->assertSame('2026-12-03T10:00:00Z', $s->settings[ShopifyProductSync::CURSOR_CONSTANT]);
	}

	/**
	 * @return void
	 */
	public function testSizeOptionWithoutConfiguredAttributeIsSkipped()
	{
		$http = new FakeShopifyHttp();
		$this->queuePull($http, array($this->sixVariantNode()));
		$s = $this->sync($http);
		$s->settings['DOLISHOPIFY_SIZE_ATTRIBUTE_ID'] = '0';

		$r = $s->pullDelta();

		$this->assertSame(1, $r['errors']);
		$this->assertCount(0, $s->products);
	}

	/**
	 * @return void
	 */
	public function testSecondRunCreatesNoDuplicatesAndKeepsPrices()
	{
		$http = new FakeShopifyHttp();
		$this->queuePull($http, array($this->sixVariantNode()));
		$s = $this->sync($http);
		$s->pullDelta();
		$before = $this->prices($s);
		$count = count($s->products);

		// Shopify changed title and every price
		$changed = $this->sixVariantNode('T-Shirt v2', 5);
		$changed['updatedAt'] = '2026-12-05T10:00:00Z';
		$this->queuePull($http, array($changed));
		$r = $s->pullDelta();

		$this->assertTrue($r['ok'], $r['message']);
		$this->assertSame(0, $r['created']);
		$this->assertSame(1, $r['updated']);
		$this->assertCount($count, $s->products);
		$this->assertCount(6, $s->combos);
		$this->assertCount(6, $s->linkStore()->listByType('variant'));
		$this->assertCount(1, $s->linkStore()->listByType('product'));
		$this->assertSame($before, $this->prices($s), 'prices are never updated from Shopify');
		$parentId = (int) $s->linkStore()->fetchByGid('product', 'gid://shopify/Product/1')['fk_object'];
		$this->assertSame('T-Shirt v2', $s->products[$parentId]['label']);
		// 6 initial movements only
		$this->assertCount(6, $s->movements);
	}

	/**
	 * @return void
	 */
	public function testNewVariantOnExistingProductGetsItsPriceOnce()
	{
		$http = new FakeShopifyHttp();
		$this->queuePull($http, array($this->sixVariantNode()));
		$s = $this->sync($http);
		$s->pullDelta();

		$node = $this->sixVariantNode();
		$node['updatedAt'] = '2026-12-06T10:00:00Z';
		$node['options'][0]['values'][] = 'XL';
		$node['variants']['nodes'][] = $this->variantNode('TS-XL-R', 'XL', 'Red', '20.00', 3, 7);
		$this->queuePull($http, array($node));
		$s->pullDelta();

		$this->assertCount(8, $s->products);
		$this->assertSame(20.0, $s->products[$s->findProductByRef('TS-XL-R')]['price']);
		$this->assertCount(7, $s->linkStore()->listByType('variant'));
	}

	/**
	 * @return void
	 */
	public function testDirtyProductIsNotOverwrittenByShopify()
	{
		$http = new FakeShopifyHttp();
		$this->queuePull($http, array($this->sixVariantNode()));
		$s = $this->sync($http);
		$s->pullDelta();
		$parentId = (int) $s->linkStore()->fetchByGid('product', 'gid://shopify/Product/1')['fk_object'];
		$s->products[$parentId]['label'] = 'Edited in Dolibarr';
		$s->linkStore()->setDirty('product', $parentId, ShopifyLink::DIRTY_DATA);

		$this->queuePull($http, array($this->sixVariantNode('Shopify title', 1)));
		$s->settings[ShopifyProductSync::CURSOR_CONSTANT] = '';
		$r = $s->pullDelta();

		$this->assertSame(1, $r['skipped']);
		$this->assertSame(0, $r['updated']);
		$this->assertSame('Edited in Dolibarr', $s->products[$parentId]['label']);
	}

	/**
	 * @return void
	 */
	public function testDirtyVariantIsSkippedOthersUpdated()
	{
		$http = new FakeShopifyHttp();
		$this->queuePull($http, array($this->sixVariantNode()));
		$s = $this->sync($http);
		$s->pullDelta();
		$childId = $s->findProductByRef('TS-S-R');
		$s->products[$childId]['status'] = 0;
		$s->linkStore()->setDirty('variant', $childId, ShopifyLink::DIRTY_DATA);

		$this->queuePull($http, array($this->sixVariantNode()));
		$s->settings[ShopifyProductSync::CURSOR_CONSTANT] = '';
		$s->pullDelta();

		$this->assertSame(0, $s->products[$childId]['status'], 'dirty variant keeps its Dolibarr status');
		$this->assertSame(1, $s->products[$s->findProductByRef('TS-M-R')]['status']);
	}

	/**
	 * @return void
	 */
	public function testDeltaQueryUsesSavedCursor()
	{
		$http = new FakeShopifyHttp();
		$this->queuePull($http, array($this->sixVariantNode()));
		$s = $this->sync($http);
		$s->pullDelta();

		$this->queuePull($http, array());
		$s->pullDelta();

		$last = json_decode($http->requests[count($http->requests) - 1]['body'], true);
		$this->assertSame("updated_at:>'2026-12-01T10:00:00Z'", $last['variables']['query']);
		$this->assertStringContainsString('inventoryLevel(locationId: "'.self::LOC.'")', $last['query']);
	}

	/**
	 * @return void
	 */
	public function testMetafieldExtrafieldNamesAndTypes()
	{
		$this->assertSame('shopify_mf_custom_material', ShopifyProductSync::metafieldExtrafieldName('custom', 'material'));
		$this->assertSame('shopify_mf_my_ns_a_b', ShopifyProductSync::metafieldExtrafieldName('My-NS', 'a.b'));
		$this->assertLessThanOrEqual(60, strlen(ShopifyProductSync::metafieldExtrafieldName(str_repeat('a', 50), str_repeat('b', 50))));
		$this->assertSame(array('int', '11'), ShopifyProductSync::metafieldExtrafieldType('number_integer'));
		$this->assertSame('boolean', ShopifyProductSync::metafieldExtrafieldType('boolean')[0]);
		$this->assertSame('text', ShopifyProductSync::metafieldExtrafieldType('json')[0]);
		$this->assertSame(1, ShopifyProductSync::convertMetafieldValue('boolean', 'true'));
		$this->assertSame(0, ShopifyProductSync::convertMetafieldValue('boolean', 'false'));
		$this->assertSame(12, ShopifyProductSync::convertMetafieldValue('number_integer', '12'));
	}

	/**
	 * @param  array<int,array<string,mixed>> $rows JSONL rows
	 * @return string[]
	 */
	private function jsonl(array $rows)
	{
		return array_map(function ($r) {
			return json_encode($r)."\n";
		}, $rows);
	}

	/**
	 * @return void
	 */
	public function testFullSyncStartsPollsAndProcessesBulkResultInBatches()
	{
		$http = new FakeShopifyHttp();
		$s = $this->sync($http);
		$s->settings[ShopifyProductSync::FULL_REQUESTED_CONSTANT] = '1';

		// Bulk file: N simple products, each a product row followed by its variant row
		$rows = array();
		$total = ShopifyProductSync::BATCH_SIZE + 5;
		for ($i = 1; $i <= $total; $i++) {
			$rows[] = array('id' => 'gid://shopify/Product/'.$i, 'title' => 'P'.$i, 'handle' => 'p'.$i, 'descriptionHtml' => '', 'status' => 'ACTIVE', 'vendor' => '', 'productType' => '',
				'tags' => array(), 'updatedAt' => '2026-12-01T10:00:00Z', 'seo' => array('title' => null, 'description' => null), 'options' => array(array('name' => 'Title', 'values' => array('Default Title'))));
			$rows[] = array('id' => 'gid://shopify/ProductVariant/'.$i, '__parentId' => 'gid://shopify/Product/'.$i, 'sku' => 'SKU'.$i, 'barcode' => '', 'price' => '9.90',
				'selectedOptions' => array(array('name' => 'Title', 'value' => 'Default Title')),
				'inventoryItem' => array('id' => 'gid://shopify/InventoryItem/'.$i, 'tracked' => true, 'inventoryLevel' => array('quantities' => array(array('name' => 'available', 'quantity' => 3)))));
			$rows[] = array('id' => 'gid://shopify/Metafield/'.$i, '__parentId' => 'gid://shopify/Product/'.$i, 'namespace' => 'custom', 'key' => 'material', 'value' => 'Wool', 'type' => 'single_line_text_field');
		}
		$http->pushJson(200, $this->definitions());
		$http->pushJson(200, array('data' => array('bulkOperationRunQuery' => array('bulkOperation' => array('id' => 'gid://shopify/BulkOperation/9', 'status' => 'CREATED'), 'userErrors' => array()))));
		$http->pushJson(200, array('data' => array('bulkOperation' => array('id' => 'gid://shopify/BulkOperation/9', 'status' => 'RUNNING', 'errorCode' => null, 'url' => null))));

		// Call 1: operation still running, nothing processed, state kept
		$r = $s->runFullSync(0);
		$this->assertSame('running', $r['state']);
		$this->assertSame('gid://shopify/BulkOperation/9', $s->settings[ShopifyProductSync::FULL_OPERATION_CONSTANT]);
		$this->assertSame('1', $s->settings[ShopifyProductSync::FULL_REQUESTED_CONSTANT]);
		$this->assertCount(0, $s->products);

		// Call 2: completed, result processed
		$http->pushJson(200, array('data' => array('bulkOperation' => array('id' => 'gid://shopify/BulkOperation/9', 'status' => 'COMPLETED', 'errorCode' => null,
			'createdAt' => '2026-12-10T08:00:00Z', 'url' => 'https://storage.example.com/result.jsonl'))));
		$http->streamChunks = $this->jsonl($rows);
		$r = $s->runFullSync(0);

		$this->assertSame('done', $r['state'], $r['message']);
		$this->assertSame($total, $r['created']);
		$this->assertCount($total, $s->products);
		$this->assertSame('Wool', $s->products[1]['extra']['shopify_mf_custom_material']);
		$this->assertSame('0', $s->settings[ShopifyProductSync::FULL_REQUESTED_CONSTANT]);
		$this->assertSame('', $s->settings[ShopifyProductSync::FULL_OPERATION_CONSTANT]);
		$this->assertSame('2026-12-10T08:00:00Z', $s->settings[ShopifyProductSync::CURSOR_CONSTANT]);
		$this->assertSame('full', $s->logs[0]['direction']);
		$this->assertNotEmpty($s->logs[0]['progress']);
		$this->assertStringContainsString((string) ShopifyProductSync::BATCH_SIZE.' products processed', implode("\n", $s->logs[0]['progress']));
		$this->assertTrue($s->logs[0]['end']['ok']);
		$this->assertSame($total, $s->logs[0]['end']['created']);
		$this->assertNotContains(false, $s->inSyncSeen);

		// Nothing requested any more
		$this->assertSame('idle', $s->runFullSync(0)['state']);
	}

	/**
	 * @return void
	 */
	public function testFullSyncReportsFailedBulkOperationAndClearsRequest()
	{
		$http = new FakeShopifyHttp();
		$s = $this->sync($http);
		$s->settings[ShopifyProductSync::FULL_REQUESTED_CONSTANT] = '1';
		$http->pushJson(200, $this->definitions());
		$http->pushJson(200, array('data' => array('bulkOperationRunQuery' => array('bulkOperation' => array('id' => 'gid://shopify/BulkOperation/9', 'status' => 'CREATED'), 'userErrors' => array()))));
		$http->pushJson(200, array('data' => array('bulkOperation' => array('id' => 'gid://shopify/BulkOperation/9', 'status' => 'FAILED', 'errorCode' => 'INTERNAL_SERVER_ERROR', 'url' => null, 'partialDataUrl' => null))));

		$r = $s->runFullSync(0);

		$this->assertSame('error', $r['state']);
		$this->assertStringContainsString('FAILED', $r['message']);
		$this->assertSame('0', $s->settings[ShopifyProductSync::FULL_REQUESTED_CONSTANT]);
		$this->assertSame('', $s->settings[ShopifyProductSync::FULL_OPERATION_CONSTANT]);
		$this->assertFalse($s->logs[0]['end']['ok']);
	}

	/**
	 * Without this, the next category push would remove the product from its Shopify collections.
	 *
	 * @return void
	 */
	public function testImportPutsProductInTheCategoriesOfItsCollections()
	{
		$node = $this->sixVariantNode();
		$node['collections'] = array('nodes' => array(array('id' => 'gid://shopify/Collection/5')));
		$http = new FakeShopifyHttp();
		$this->queuePull($http, array($node));
		$s = $this->sync($http);
		$s->linkStore()->create(array('object_type' => 'category', 'fk_object' => 5, 'shopify_gid' => 'gid://shopify/Collection/5'));

		$s->pullDelta();

		$this->assertSame(array(5), $s->categories[$s->findProductByRef('t-shirt')]);
	}

	/**
	 * @return void
	 */
	public function testStockOnlyDirtyVariantStillTakesShopifyData()
	{
		$http = new FakeShopifyHttp();
		$this->queuePull($http, array($this->sixVariantNode()));
		$s = $this->sync($http);
		$s->pullDelta();
		$childId = $s->findProductByRef('TS-S-R');
		$s->products[$childId]['status'] = 0;
		$s->linkStore()->setDirty('variant', $childId, ShopifyLink::DIRTY_STOCK);

		$this->queuePull($http, array($this->sixVariantNode()));
		$s->settings[ShopifyProductSync::CURSOR_CONSTANT] = '';
		$s->pullDelta();

		$this->assertSame(1, $s->products[$childId]['status']);
	}

	/**
	 * @return void
	 */
	public function testConfiguredOptionNamesAreMapped()
	{
		$s = $this->sync(new FakeShopifyHttp());
		$s->settings['DOLISHOPIFY_SIZE_OPTION_NAME'] = 'Veličina';
		$s->settings['DOLISHOPIFY_COLOR_OPTION_NAME'] = 'Boja';
		$p = array('options' => array(array('name' => 'Boja'), array('name' => 'VELIČINA')), 'variants' => array(
			array('selected' => array('Boja' => 'Crna', 'VELIČINA' => 'M')),
			array('selected' => array('Boja' => 'Crna', 'VELIČINA' => 'L')),
		));

		$r = $s->analyseOptions($p);

		$this->assertTrue($r['ok']);
		$this->assertSame(array('Boja' => 2, 'VELIČINA' => 1), $r['mapped']);
	}

	/**
	 * @return void
	 */
	public function testEmojiAreMadeStorable()
	{
		$p = ShopifyProductSync::normalizeProduct(array('id' => 'gid://shopify/Product/1', 'title' => "Komplet \u{1F4AA}", 'descriptionHtml' => "<p>Leto \u{1F4AA}</p>"), array(), array());

		$this->assertSame('Komplet', $p['title']);
		$this->assertSame('<p>Leto &#128170;</p>', $p['description']);
	}
}
