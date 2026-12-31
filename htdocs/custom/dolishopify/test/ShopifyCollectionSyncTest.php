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
 * \file    htdocs/custom/dolishopify/test/ShopifyCollectionSyncTest.php
 * \ingroup dolishopify
 * \brief   Collection sync tests with recorded JSON responses and in-memory Dolibarr adapters.
 */

use PHPUnit\Framework\TestCase;

require_once dirname(__FILE__).'/ShopifyTestHelper.php';
require_once dirname(__FILE__).'/../class/shopifycollectionsync.class.php';

/**
 * Collection sync with in-memory categories, settings and log.
 */
class InMemoryCollectionSync extends ShopifyCollectionSync
{
	/** @var array<int,array<string,mixed>> id => label, description, parent */
	public $categories = array();
	/** @var array<string,string> */
	public $settings = array();
	/** @var array<int,array<int>> product id => category ids */
	public $productCategories = array();
	/** @var array<int,array<string,mixed>> */
	public $logs = array();
	/** @var array<int,bool> inSync flag value seen at each category write */
	public $inSyncSeen = array();

	/**
	 * @return array<string,array<string,mixed>> category links by gid
	 */
	public function links()
	{
		$out = array();
		foreach ($this->links->listByType('category') as $l) {
			$out[$l['shopify_gid']] = $l;
		}
		return $out;
	}

	/**
	 * @return InMemoryShopifyLink
	 */
	public function linkStore()
	{
		return $this->links;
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

	protected function categoryExists($id)
	{
		return isset($this->categories[$id]);
	}

	protected function findCategoryByLabel($label, $parentId)
	{
		foreach ($this->categories as $id => $c) {
			if ($c['label'] === $label && $c['parent'] === $parentId) {
				return $id;
			}
		}
		return 0;
	}

	protected function createCategory($label, $description, $parentId)
	{
		$this->inSyncSeen[] = DoliShopifySync::$inSync;
		$id = count($this->categories) + 1;
		$this->categories[$id] = array('label' => $label, 'description' => $description, 'parent' => $parentId);
		return $id;
	}

	protected function updateCategory($id, $label, $description)
	{
		$this->inSyncSeen[] = DoliShopifySync::$inSync;
		$this->categories[$id]['label'] = $label;
		$this->categories[$id]['description'] = $description;
		return true;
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

	protected function addProductCategory($productId, $categoryId)
	{
		$this->productCategories[$productId][] = $categoryId;
	}

	protected function removeProductCategory($productId, $categoryId)
	{
		$this->productCategories[$productId] = array_values(array_diff($this->productCategories[$productId], array($categoryId)));
	}

	protected function logStart($direction)
	{
		$this->logs[] = array('direction' => $direction, 'end' => null);
		return count($this->logs);
	}

	protected function logEnd($logId, array $stats)
	{
		$this->logs[$logId - 1]['end'] = $stats;
	}
}

/**
 * Class ShopifyCollectionSyncTest
 */
class ShopifyCollectionSyncTest extends TestCase
{
	/**
	 * @param  array<int,array<string,mixed>> $nodes Collection nodes
	 * @return array<string,mixed>
	 */
	private function collectionsBody(array $nodes)
	{
		return array('data' => array('collections' => array('nodes' => $nodes, 'pageInfo' => array('hasNextPage' => false, 'endCursor' => null))));
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function firstImport()
	{
		return array(
			array('id' => 'gid://shopify/Collection/1', 'title' => 'Summer', 'handle' => 'summer', 'descriptionHtml' => '<p>Hot</p>', 'updatedAt' => '2026-12-01T10:00:00Z', 'ruleSet' => null),
			array('id' => 'gid://shopify/Collection/2', 'title' => 'Sale', 'handle' => 'sale', 'descriptionHtml' => '', 'updatedAt' => '2026-12-02T10:00:00Z', 'ruleSet' => array('appliedDisjunctively' => false)),
		);
	}

	/**
	 * @param  FakeShopifyHttp $http Fake
	 * @return InMemoryCollectionSync
	 */
	private function sync(FakeShopifyHttp $http)
	{
		return new InMemoryCollectionSync(null, $http->client(), new InMemoryShopifyLink());
	}

	/**
	 * @return void
	 */
	public function testFirstImportCreatesParentAndCategories()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, $this->collectionsBody($this->firstImport()));
		$sync = $this->sync($http);

		$r = $sync->pull();

		$this->assertTrue($r['ok']);
		$this->assertSame(2, $r['created']);
		$this->assertSame(0, $r['updated']);
		$this->assertCount(3, $sync->categories); // Shopify + 2
		$this->assertSame('Shopify', $sync->categories[1]['label']);
		$this->assertSame(1, $sync->categories[2]['parent']);
		$this->assertSame('<p>Hot</p>', $sync->categories[2]['description']);
		$smart = $sync->links();
		$this->assertSame(0, (int) $smart['gid://shopify/Collection/1']['is_smart']);
		$this->assertSame(1, (int) $smart['gid://shopify/Collection/2']['is_smart']);
		$this->assertSame('2026-12-02T10:00:00Z', $sync->settings['DOLISHOPIFY_COLLECTIONS_CURSOR']);
		$this->assertSame('ok', $sync->logs[0]['end']['ok'] ? 'ok' : 'error');
		$this->assertTrue($sync->inSyncSeen[0]);
		$this->assertFalse(DoliShopifySync::$inSync);
	}

	/**
	 * @return void
	 */
	public function testSecondRunUpdatesAndCreatesNoDuplicates()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, $this->collectionsBody($this->firstImport()));
		$changed = $this->firstImport();
		$changed[0]['title'] = 'Summer 2027';
		$changed[0]['descriptionHtml'] = '<p>Hotter</p>';
		$changed[0]['updatedAt'] = '2026-12-05T10:00:00Z';
		$http->pushJson(200, $this->collectionsBody(array($changed[0])));
		$sync = $this->sync($http);

		$sync->pull();
		$r = $sync->pull();

		$this->assertTrue($r['ok']);
		$this->assertSame(0, $r['created']);
		$this->assertSame(1, $r['updated']);
		$this->assertCount(3, $sync->categories);
		$this->assertSame('Summer 2027', $sync->categories[2]['label']);
		$this->assertSame('<p>Hotter</p>', $sync->categories[2]['description']);
		$this->assertCount(2, $sync->links());
		// delta: second request carries the saved cursor
		$vars = json_decode($http->requests[1]['body'], true)['variables'];
		$this->assertSame("updated_at:>'2026-12-02T10:00:00Z'", $vars['query']);
		$this->assertSame('2026-12-05T10:00:00Z', $sync->settings['DOLISHOPIFY_COLLECTIONS_CURSOR']);
	}

	/**
	 * @return void
	 */
	public function testFullImportRunTwiceHasNoDuplicates()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, $this->collectionsBody($this->firstImport()));
		$http->pushJson(200, $this->collectionsBody($this->firstImport()));
		$sync = $this->sync($http);

		$sync->pull(true);
		$r = $sync->pull(true);

		$this->assertSame(2, $r['updated']);
		$this->assertCount(3, $sync->categories);
	}

	/**
	 * @return void
	 */
	public function testPushMembershipTouchesCustomCollectionsOnly()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, $this->collectionsBody($this->firstImport()));
		$sync = $this->sync($http);
		$sync->pull();
		$links = $sync->linkStore();
		$p = $links->create(array('object_type' => 'product', 'fk_object' => 50, 'shopify_gid' => 'gid://shopify/Product/50'));
		$links->setDirty('product', 50, ShopifyLink::DIRTY_CATEGORY | ShopifyLink::DIRTY_DATA);
		// Product is now in Summer (custom, cat 2) and Sale (smart, cat 3). Shopify says it is in Sale only.
		$sync->productCategories[50] = array(2, 3);

		$http->pushJson(200, array('data' => array('product' => array('collections' => array('nodes' => array(array('id' => 'gid://shopify/Collection/2')))))));
		$http->pushJson(200, array('data' => array('collectionAddProducts' => array('collection' => array('id' => 'x'), 'userErrors' => array()))));

		$r = $sync->pushDirtyMembership();

		$this->assertTrue($r['ok']);
		$this->assertSame(1, $r['pushed']);
		$this->assertCount(3, $http->requests); // pull, product collections, add (no call for smart Sale)
		$add = json_decode($http->requests[2]['body'], true);
		$this->assertStringContainsString('collectionAddProducts', $add['query']);
		$this->assertSame('gid://shopify/Collection/1', $add['variables']['id']);
		$this->assertSame(array('gid://shopify/Product/50'), $add['variables']['productIds']);
		$this->assertSame(ShopifyLink::DIRTY_DATA, $links->rows[$p]['dirty_fields']);
		$this->assertSame(1, $links->rows[$p]['dirty']);
	}

	/**
	 * @return void
	 */
	public function testPushRemovesFromCustomCollectionAndKeepsDirtyOnError()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, $this->collectionsBody($this->firstImport()));
		$sync = $this->sync($http);
		$sync->pull();
		$links = $sync->linkStore();
		$p = $links->create(array('object_type' => 'product', 'fk_object' => 50, 'shopify_gid' => 'gid://shopify/Product/50'));
		$links->setDirty('product', 50, ShopifyLink::DIRTY_CATEGORY);
		$sync->productCategories[50] = array(); // removed from every category

		$http->pushJson(200, array('data' => array('product' => array('collections' => array('nodes' => array(array('id' => 'gid://shopify/Collection/1'), array('id' => 'gid://shopify/Collection/2')))))));
		$http->pushJson(200, array('data' => array('collectionRemoveProducts' => array('job' => null, 'userErrors' => array(array('field' => array('id'), 'message' => 'nope'))))));

		$r = $sync->pushDirtyMembership();

		$this->assertFalse($r['ok']);
		$this->assertSame(1, $r['errors']);
		$this->assertCount(3, $http->requests); // smart Collection/2 not removed
		$this->assertSame(1, $links->rows[$p]['dirty']);
		$this->assertSame(ShopifyLink::DIRTY_CATEGORY, $links->rows[$p]['dirty_fields']);
	}

	/**
	 * @return void
	 */
	public function testPullAssignsMembersAndLeavesDirtyProducts()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, $this->collectionsBody(array($this->firstImport()[0])));
		$http->pushJson(200, array('data' => array('collection' => array('products' => array(
			'nodes' => array(array('id' => 'gid://shopify/Product/1'), array('id' => 'gid://shopify/Product/2')),
			'pageInfo' => array('hasNextPage' => false, 'endCursor' => null))))));
		$sync = $this->sync($http);
		$sync->linkStore()->create(array('object_type' => 'product', 'fk_object' => 10, 'shopify_gid' => 'gid://shopify/Product/1'));
		$sync->linkStore()->create(array('object_type' => 'product', 'fk_object' => 20, 'shopify_gid' => 'gid://shopify/Product/2', 'dirty' => 1, 'dirty_fields' => ShopifyLink::DIRTY_CATEGORY));

		$this->assertTrue($sync->pull()['ok']);

		$this->assertSame(array(2), $sync->productCategories[10]);
		$this->assertArrayNotHasKey(20, $sync->productCategories);
	}

	/**
	 * @return void
	 */
	public function testEqualTitlesGetDistinctLabelsAndStayStable()
	{
		$nodes = $this->firstImport();
		$nodes[1]['title'] = 'Summer';
		$http = new FakeShopifyHttp();
		$http->pushJson(200, $this->collectionsBody($nodes));
		$http->pushJson(200, $this->collectionsBody($nodes));
		$sync = $this->sync($http);

		$sync->pull();
		$r = $sync->pull();

		$this->assertTrue($r['ok']);
		$this->assertSame(array('Shopify', 'Summer', 'Summer (sale)'), array_values(array_column($sync->categories, 'label')));
	}
}
