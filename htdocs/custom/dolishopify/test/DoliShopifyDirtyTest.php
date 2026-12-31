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
 * \file    htdocs/custom/dolishopify/test/DoliShopifyDirtyTest.php
 * \ingroup dolishopify
 * \brief   Dirty flag rules of the trigger, with in-memory Dolibarr adapters.
 */

use PHPUnit\Framework\TestCase;

require_once dirname(__FILE__).'/ShopifyTestHelper.php';
require_once dirname(__FILE__).'/../class/dolishopifydirty.class.php';

/**
 * Dirty rules with in-memory warehouse, combinations and categories.
 */
class InMemoryDirty extends DoliShopifyDirty
{
	/** @var int */
	public $warehouse = 7;
	/** @var array<int,int> child id => parent id */
	public $parents = array();
	/** @var array<int,int[]> product id => category ids */
	public $productCategories = array();

	protected function getWarehouseId()
	{
		return $this->warehouse;
	}

	protected function getCombinationParentId($childId)
	{
		return $this->parents[$childId] ?? 0;
	}

	protected function getProductCategoryIds($productId)
	{
		return $this->productCategories[$productId] ?? array();
	}

	protected function getCategoryProductIds($categoryId)
	{
		$out = array();
		foreach ($this->productCategories as $pid => $cats) {
			if (in_array($categoryId, $cats, true)) {
				$out[] = $pid;
			}
		}
		return $out;
	}
}

/**
 * Class DoliShopifyDirtyTest
 */
class DoliShopifyDirtyTest extends TestCase
{
	/** @var InMemoryShopifyLink */
	private $links;
	/** @var InMemoryDirty */
	private $dirty;

	/**
	 * Product 10 (simple) and parent 20 with children 21, 22, all linked. Category 5 = custom collection, 6 = smart.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		DoliShopifySync::$inSync = false;
		$this->links = new InMemoryShopifyLink();
		$this->links->create(array('object_type' => 'product', 'fk_object' => 10, 'shopify_gid' => 'gid://shopify/Product/10'));
		$this->links->create(array('object_type' => 'variant', 'fk_object' => 10, 'shopify_gid' => 'gid://shopify/ProductVariant/10'));
		$this->links->create(array('object_type' => 'product', 'fk_object' => 20, 'shopify_gid' => 'gid://shopify/Product/20'));
		$this->links->create(array('object_type' => 'variant', 'fk_object' => 21, 'shopify_gid' => 'gid://shopify/ProductVariant/21'));
		$this->links->create(array('object_type' => 'variant', 'fk_object' => 22, 'shopify_gid' => 'gid://shopify/ProductVariant/22'));
		$this->links->create(array('object_type' => 'category', 'fk_object' => 5, 'shopify_gid' => 'gid://shopify/Collection/5', 'is_smart' => 0));
		$this->links->create(array('object_type' => 'category', 'fk_object' => 6, 'shopify_gid' => 'gid://shopify/Collection/6', 'is_smart' => 1));
		$this->dirty = new InMemoryDirty(null, $this->links);
		$this->dirty->parents = array(21 => 20, 22 => 20);
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void
	{
		DoliShopifySync::$inSync = false;
	}

	/**
	 * @param  string $type Object type
	 * @param  int    $id   Dolibarr id
	 * @return int           dirty_fields
	 */
	private function bits($type, $id)
	{
		$r = $this->links->fetchByObject($type, $id);
		return $r ? (int) $r['dirty_fields'] : -1;
	}

	/**
	 * @param  int $id Id
	 * @return stdClass
	 */
	private function product($id)
	{
		$o = new stdClass();
		$o->id = $id;
		$o->element = 'product';
		return $o;
	}

	/**
	 * @param  int         $id      Category id
	 * @param  string|null $key     linkto, unlinkoff or null
	 * @param  int         $product Product id
	 * @return stdClass
	 */
	private function category($id, $key = null, $product = 0)
	{
		$o = new stdClass();
		$o->id = $id;
		$o->context = $key ? array($key => $this->product($product)) : array();
		return $o;
	}

	/**
	 * @return void
	 */
	public function testProductModifyAndPriceModifySetDataBit()
	{
		$this->assertSame(2, $this->dirty->handle('PRODUCT_MODIFY', $this->product(10)));
		$this->assertSame(ShopifyLink::DIRTY_DATA, $this->bits('product', 10));
		$this->assertSame(ShopifyLink::DIRTY_DATA, $this->bits('variant', 10));
		$this->dirty->handle('PRODUCT_PRICE_MODIFY', $this->product(20));
		$this->assertSame(ShopifyLink::DIRTY_DATA, $this->bits('product', 20));
		$this->assertSame(0, $this->bits('variant', 21));
	}

	/**
	 * @return void
	 */
	public function testVariantChildFlagsVariantAndParent()
	{
		$this->assertSame(2, $this->dirty->handle('PRODUCT_PRICE_MODIFY', $this->product(21)));
		$this->assertSame(ShopifyLink::DIRTY_DATA, $this->bits('variant', 21));
		$this->assertSame(ShopifyLink::DIRTY_DATA, $this->bits('product', 20));
		$this->assertSame(0, $this->bits('variant', 22));
	}

	/**
	 * @return void
	 */
	public function testStockMovementOnlyInShopifyWarehouse()
	{
		$m = new stdClass();
		$m->product_id = 21;
		$m->warehouse_id = 3;
		$this->assertSame(0, $this->dirty->handle('STOCK_MOVEMENT', $m));
		$this->assertSame(0, $this->bits('variant', 21));
		$m->warehouse_id = 7;
		$this->assertSame(1, $this->dirty->handle('STOCK_MOVEMENT', $m));
		$this->assertSame(ShopifyLink::DIRTY_STOCK, $this->bits('variant', 21));
		$this->assertSame(0, $this->bits('product', 20));
	}

	/**
	 * @return void
	 */
	public function testCategoryLinkUnlinkAndModifySetCategoryBit()
	{
		// Dolibarr reports link / unlink as CATEGORY_MODIFY with the product in the context
		$this->dirty->handle('CATEGORY_MODIFY', $this->category(5, 'linkto', 10));
		$this->assertSame(ShopifyLink::DIRTY_CATEGORY, $this->bits('product', 10));
		$this->dirty->handle('CATEGORY_UNLINK', $this->category(5, 'unlinkoff', 20));
		$this->assertSame(ShopifyLink::DIRTY_CATEGORY, $this->bits('product', 20));
		// a child flags its parent
		$this->links->clearDirty($this->links->fetchByObject('product', 20)['rowid']);
		$this->dirty->handle('CATEGORY_LINK', $this->category(5, 'linkto', 22));
		$this->assertSame(ShopifyLink::DIRTY_CATEGORY, $this->bits('product', 20));
		// plain category change flags the linked products of the category
		$this->dirty->productCategories = array(10 => array(5), 20 => array(5), 99 => array(5));
		$this->links->clearDirty($this->links->fetchByObject('product', 10)['rowid']);
		$this->assertSame(2, $this->dirty->handle('CATEGORY_MODIFY', $this->category(5)));
		$this->assertSame(ShopifyLink::DIRTY_CATEGORY, $this->bits('product', 10));
	}

	/**
	 * @return void
	 */
	public function testProductCreateInLinkedCollectionCategoryCreatesNewLink()
	{
		$this->dirty->productCategories = array(30 => array(5));
		$this->assertSame(1, $this->dirty->handle('PRODUCT_CREATE', $this->product(30)));
		$row = $this->links->fetchByObject('product', 30);
		$this->assertSame('new:product:30', $row['shopify_gid']);
		$this->assertTrue(ShopifyLink::isNewGid($row['shopify_gid']));
		$this->assertSame(1, (int) $row['dirty']);
		$this->assertSame(ShopifyLink::DIRTY_DATA, (int) $row['dirty_fields']);
	}

	/**
	 * @return void
	 */
	public function testProductCreateOutsideLinkedCategoryOrInSmartCollectionStaysLocal()
	{
		$this->dirty->productCategories = array(30 => array(), 31 => array(6), 32 => array(77));
		foreach (array(30, 31, 32) as $id) {
			$this->assertSame(0, $this->dirty->handle('PRODUCT_CREATE', $this->product($id)));
			$this->assertNull($this->links->fetchByObject('product', $id));
		}
	}

	/**
	 * @return void
	 */
	public function testCategoryLinkOfUnlinkedProductCreatesNewLink()
	{
		$this->dirty->productCategories = array(30 => array(5));
		$this->dirty->handle('CATEGORY_MODIFY', $this->category(5, 'linkto', 30));
		$this->assertSame('new:product:30', $this->links->fetchByObject('product', 30)['shopify_gid']);
		// unlink of an unlinked product creates nothing
		$this->dirty->handle('CATEGORY_MODIFY', $this->category(5, 'unlinkoff', 31));
		$this->assertNull($this->links->fetchByObject('product', 31));
	}

	/**
	 * @return void
	 */
	public function testNothingIsFlaggedWhileInSync()
	{
		$this->dirty->productCategories = array(30 => array(5));
		$m = new stdClass();
		$m->product_id = 10;
		$m->warehouse_id = 7;
		DoliShopifySync::run(function () use ($m) {
			$this->assertSame(0, $this->dirty->handle('PRODUCT_MODIFY', $this->product(10)));
			$this->assertSame(0, $this->dirty->handle('PRODUCT_CREATE', $this->product(30)));
			$this->assertSame(0, $this->dirty->handle('STOCK_MOVEMENT', $m));
			$this->assertSame(0, $this->dirty->handle('CATEGORY_MODIFY', $this->category(5, 'linkto', 10)));
		});
		$this->assertSame(0, $this->bits('product', 10));
		$this->assertSame(0, $this->bits('variant', 10));
		$this->assertNull($this->links->fetchByObject('product', 30));
		// and the flag is released afterwards
		$this->assertSame(2, $this->dirty->handle('PRODUCT_MODIFY', $this->product(10)));
	}
}
