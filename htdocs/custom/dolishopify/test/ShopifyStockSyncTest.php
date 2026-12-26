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
 * \file    htdocs/custom/dolishopify/test/ShopifyStockSyncTest.php
 * \ingroup dolishopify
 * \brief   Order-based stock import tests with recorded JSON and in-memory Dolibarr adapters.
 */

use PHPUnit\Framework\TestCase;

require_once dirname(__FILE__).'/ShopifyTestHelper.php';
require_once dirname(__FILE__).'/../class/shopifystocksync.class.php';

/**
 * Stock sync with in-memory settings, stock, movements and order records.
 */
class InMemoryStockSync extends ShopifyStockSync
{
	/** @var array<string,string> */
	public $settings = array('DOLISHOPIFY_WAREHOUSE_ID' => '7', 'DOLISHOPIFY_ORDERS_CURSOR' => '2026-12-01T00:00:00Z');
	/** @var array<int,float> product id => stock in warehouse 7 */
	public $stock = array();
	/** @var array<int,array<string,mixed>> */
	public $movements = array();
	/** @var array<string,array<string,mixed>> gid => name, status, state */
	public $orders = array();
	/** @var array<int,bool> inSync seen at each movement */
	public $inSyncSeen = array();
	/** @var array<int,array<string,mixed>> */
	public $logs = array();
	/** @var int Fail the Nth movement (0 = never) */
	public $failOnMovement = 0;
	/** @var int */
	public $clock = 1800000000;
	/** @var int[] Products deleted in Dolibarr */
	public $deleted = array();

	protected function productExists($id)
	{
		return !in_array($id, $this->deleted, true);
	}

	protected function now()
	{
		return $this->clock;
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
		$this->snapshot = array($this->stock, $this->movements, $this->orders);
	}

	protected function commit()
	{
		$this->snapshot = null;
	}

	protected function rollback()
	{
		list($this->stock, $this->movements, $this->orders) = $this->snapshot;
	}

	/** @var array<int,mixed>|null */
	private $snapshot;

	protected function loadOrder($gid)
	{
		return isset($this->orders[$gid]) ? array('rowid' => 1, 'status' => $this->orders[$gid]['status'], 'state' => $this->orders[$gid]['state']) : null;
	}

	protected function saveOrder($gid, $name, $status, array $state, $isNew)
	{
		$this->orders[$gid] = array('name' => $name, 'status' => $status, 'state' => $state);
		return true;
	}

	protected function getWarehouseStock($productId, $warehouseId)
	{
		return $this->stock[$productId] ?? 0.0;
	}

	protected function correctStock($productId, $warehouseId, $diff, $label)
	{
		if ($this->failOnMovement > 0 && count($this->movements) + 1 === $this->failOnMovement) {
			$this->error = 'boom';
			return 0;
		}
		$this->inSyncSeen[] = DoliShopifySync::$inSync;
		$this->stock[$productId] = ($this->stock[$productId] ?? 0.0) + $diff;
		$this->movements[] = array('product' => $productId, 'warehouse' => $warehouseId, 'diff' => $diff, 'label' => $label);
		return count($this->movements);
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
	 * @return InMemoryShopifyLink
	 */
	public function linkStore()
	{
		return $this->links;
	}
}

/**
 * Class ShopifyStockSyncTest
 */
class ShopifyStockSyncTest extends TestCase
{
	const V1 = 'gid://shopify/ProductVariant/1';
	const V2 = 'gid://shopify/ProductVariant/2';

	/**
	 * @param  array<int,array<string,mixed>> $orders Order nodes
	 * @return array<string,mixed>
	 */
	private function body(array $orders)
	{
		return array('data' => array('orders' => array('nodes' => $orders, 'pageInfo' => array('hasNextPage' => false, 'endCursor' => null))));
	}

	/**
	 * @param  string                         $id    Order gid
	 * @param  array<int,array<string,mixed>> $lines [variantGid|null, quantity]
	 * @param  array<string,mixed>            $extra Extra node keys
	 * @return array<string,mixed>
	 */
	private function order($id, array $lines, array $extra = array())
	{
		$nodes = array();
		foreach ($lines as $i => $l) {
			$nodes[] = array('id' => 'gid://shopify/LineItem/'.$id.$i, 'quantity' => $l[1], 'variant' => $l[0] === null ? null : array('id' => $l[0]));
		}
		return $extra + array('id' => 'gid://shopify/Order/'.$id, 'name' => '#'.$id, 'updatedAt' => '2026-12-10T10:00:00Z', 'cancelledAt' => null,
			'lineItems' => array('nodes' => $nodes), 'refunds' => array());
	}

	/**
	 * @param  string $id            Refund gid suffix
	 * @param  string $variant       Variant gid
	 * @param  int    $qty           Quantity
	 * @param  string $restockType   RETURN, CANCEL or NO_RESTOCK
	 * @return array<string,mixed>
	 */
	private function refund($id, $variant, $qty, $restockType)
	{
		return array('id' => 'gid://shopify/Refund/'.$id, 'refundLineItems' => array('nodes' => array(
			array('quantity' => $qty, 'restockType' => $restockType, 'lineItem' => array('id' => 'x', 'variant' => array('id' => $variant))),
		)));
	}

	/**
	 * @param  FakeShopifyHttp $http Fake
	 * @return InMemoryStockSync
	 */
	private function sync(FakeShopifyHttp $http)
	{
		$links = new InMemoryShopifyLink();
		$links->create(array('object_type' => 'variant', 'fk_object' => 11, 'shopify_gid' => self::V1, 'last_stock_qty' => 10));
		$links->create(array('object_type' => 'variant', 'fk_object' => 12, 'shopify_gid' => self::V2, 'last_stock_qty' => 5));
		$s = new InMemoryStockSync(null, $http->client(), $links);
		$s->stock = array(11 => 10.0, 12 => 5.0);
		return $s;
	}

	/**
	 * @return void
	 */
	public function testNewOrderRemovesStockAndUpdatesLastStockQty()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, $this->body(array($this->order('1001', array(array(self::V1, 3), array(self::V2, 1))))));
		$sync = $this->sync($http);

		$r = $sync->pullOrders();

		$this->assertTrue($r['ok']);
		$this->assertSame(1, $r['orders']);
		$this->assertSame(2, $r['movements']);
		$this->assertSame(7.0, $sync->stock[11]);
		$this->assertSame(4.0, $sync->stock[12]);
		$this->assertSame('Shopify order #1001', $sync->movements[0]['label']);
		$this->assertSame(7, $sync->movements[0]['warehouse']);
		$this->assertSame(7.0, (float) $sync->linkStore()->fetchByGid('variant', self::V1)['last_stock_qty']);
		$this->assertSame('done', $sync->orders['gid://shopify/Order/1001']['status']);
		$this->assertCount(2, $sync->orders['gid://shopify/Order/1001']['state']['movements']);
		$this->assertSame('2026-12-10T10:00:00Z', $sync->settings['DOLISHOPIFY_ORDERS_CURSOR']);
		$this->assertTrue($sync->inSyncSeen[0]);
		$this->assertFalse(DoliShopifySync::$inSync);
	}

	/**
	 * @return void
	 */
	public function testSameOrderTwiceGivesOneMovement()
	{
		$http = new FakeShopifyHttp();
		$o = $this->order('1001', array(array(self::V1, 3)));
		$http->pushJson(200, $this->body(array($o)));
		$http->pushJson(200, $this->body(array($o)));
		$sync = $this->sync($http);

		$sync->pullOrders();
		$r = $sync->pullOrders();

		$this->assertTrue($r['ok']);
		$this->assertCount(1, $sync->movements);
		$this->assertSame(7.0, $sync->stock[11]);
	}

	/**
	 * @return void
	 */
	public function testCancelRestocksOnce()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, $this->body(array($this->order('1001', array(array(self::V1, 3))))));
		$cancelled = $this->order('1001', array(array(self::V1, 3)), array('cancelledAt' => '2026-12-11T09:00:00Z', 'updatedAt' => '2026-12-11T09:00:00Z'));
		$http->pushJson(200, $this->body(array($cancelled)));
		$http->pushJson(200, $this->body(array($cancelled)));
		$sync = $this->sync($http);

		$sync->pullOrders();
		$sync->pullOrders();
		$sync->pullOrders();

		$this->assertCount(2, $sync->movements);
		$this->assertSame(3.0, $sync->movements[1]['diff']);
		$this->assertSame(10.0, $sync->stock[11]);
		$this->assertSame('cancelled', $sync->orders['gid://shopify/Order/1001']['status']);
		$this->assertSame(10.0, (float) $sync->linkStore()->fetchByGid('variant', self::V1)['last_stock_qty']);
	}

	/**
	 * @return void
	 */
	public function testRefundWithRestockAddsBackPartialOnce()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, $this->body(array($this->order('1001', array(array(self::V1, 3))))));
		$refunded = $this->order('1001', array(array(self::V1, 3)), array('refunds' => array($this->refund('9', self::V1, 1, 'RETURN'))));
		$http->pushJson(200, $this->body(array($refunded)));
		$http->pushJson(200, $this->body(array($refunded)));
		$sync = $this->sync($http);

		$sync->pullOrders();
		$sync->pullOrders();
		$sync->pullOrders();

		$this->assertCount(2, $sync->movements);
		$this->assertSame(1.0, $sync->movements[1]['diff']);
		$this->assertSame(8.0, $sync->stock[11]);
		$this->assertSame('done', $sync->orders['gid://shopify/Order/1001']['status']);
	}

	/**
	 * @return void
	 */
	public function testRefundWithoutRestockChangesNothing()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, $this->body(array($this->order('1001', array(array(self::V1, 3))))));
		$refunded = $this->order('1001', array(array(self::V1, 3)), array('refunds' => array($this->refund('9', self::V1, 2, 'NO_RESTOCK'))));
		$http->pushJson(200, $this->body(array($refunded)));
		$sync = $this->sync($http);

		$sync->pullOrders();
		$sync->pullOrders();

		$this->assertCount(1, $sync->movements);
		$this->assertSame(7.0, $sync->stock[11]);
		$this->assertSame(7.0, (float) $sync->linkStore()->fetchByGid('variant', self::V1)['last_stock_qty']);
	}

	/**
	 * @return void
	 */
	public function testRefundThenCancelNeverRestocksMoreThanSold()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, $this->body(array($this->order('1001', array(array(self::V1, 3))))));
		$both = $this->order('1001', array(array(self::V1, 3)), array(
			'cancelledAt' => '2026-12-12T09:00:00Z',
			'refunds' => array($this->refund('9', self::V1, 1, 'RETURN')),
		));
		$http->pushJson(200, $this->body(array($both)));
		$sync = $this->sync($http);

		$sync->pullOrders();
		$sync->pullOrders();

		$this->assertSame(10.0, $sync->stock[11]); // 3 removed, 1 + 2 added back
	}

	/**
	 * @return void
	 */
	public function testUnknownVariantIsLoggedAndRunContinues()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, $this->body(array($this->order('1001', array(array('gid://shopify/ProductVariant/999', 2), array(self::V1, 1), array(null, 1))))));
		$sync = $this->sync($http);

		$r = $sync->pullOrders();

		$this->assertTrue($r['ok']);
		$this->assertSame(2, $r['skipped']);
		$this->assertSame(1, $r['movements']);
		$this->assertSame(9.0, $sync->stock[11]);
		$this->assertStringContainsString('unknown variant gid://shopify/ProductVariant/999', $r['message']);
	}

	/**
	 * @return void
	 */
	public function testFailedMovementRollsBackOrderAndKeepsCursor()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, $this->body(array($this->order('1001', array(array(self::V1, 3), array(self::V2, 1))))));
		$http->pushJson(200, $this->body(array($this->order('1001', array(array(self::V1, 3), array(self::V2, 1))))));
		$sync = $this->sync($http);
		$sync->failOnMovement = 2;

		$r = $sync->pullOrders();

		$this->assertFalse($r['ok']);
		$this->assertSame(1, $r['errors']);
		$this->assertSame(10.0, $sync->stock[11]);
		$this->assertArrayNotHasKey('gid://shopify/Order/1001', $sync->orders);
		$this->assertSame('2026-12-01T00:00:00Z', $sync->settings['DOLISHOPIFY_ORDERS_CURSOR']);

		$sync->failOnMovement = 0;
		$r = $sync->pullOrders(); // retried, applied once
		$this->assertTrue($r['ok']);
		$this->assertSame(7.0, $sync->stock[11]);
		$this->assertSame(4.0, $sync->stock[12]);
	}

	/**
	 * @return void
	 */
	public function testFirstRunOnlyInitialisesCursor()
	{
		$http = new FakeShopifyHttp();
		$sync = $this->sync($http);
		$sync->settings['DOLISHOPIFY_ORDERS_CURSOR'] = '';

		$r = $sync->pullOrders();

		$this->assertTrue($r['ok']);
		$this->assertSame(0, $r['orders']);
		$this->assertCount(0, $http->requests);
		$this->assertSame(gmdate('Y-m-d\TH:i:s\Z', 1800000000), $sync->settings['DOLISHOPIFY_ORDERS_CURSOR']);
	}

	/**
	 * @return void
	 */
	public function testNoWarehouseFailsWithoutRequest()
	{
		$http = new FakeShopifyHttp();
		$sync = $this->sync($http);
		$sync->settings['DOLISHOPIFY_WAREHOUSE_ID'] = '0';

		$r = $sync->pullOrders();

		$this->assertFalse($r['ok']);
		$this->assertCount(0, $http->requests);
	}

	/**
	 * @param  FakeShopifyHttp $http Fake
	 * @param  float|null      $last last_stock_qty
	 * @return InMemoryStockSync
	 */
	private function pushSync(FakeShopifyHttp $http, $last)
	{
		$links = new InMemoryShopifyLink();
		$links->create(array('object_type' => 'variant', 'fk_object' => 11, 'shopify_gid' => self::V1, 'shopify_inventory_item_gid' => 'gid://shopify/InventoryItem/1',
			'last_stock_qty' => $last, 'dirty' => 1, 'dirty_fields' => ShopifyLink::DIRTY_STOCK));
		$s = new InMemoryStockSync(null, $http->client(), $links);
		$s->settings['DOLISHOPIFY_LOCATION_ID'] = 'gid://shopify/Location/1';
		$s->stock = array(11 => 8.0);
		return $s;
	}

	/**
	 * @return void
	 */
	public function testPushSendsAvailableWithCompareQuantityAndClearsDirty()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, array('data' => array('inventorySetQuantities' => array('inventoryAdjustmentGroup' => array('id' => 'g'), 'userErrors' => array()))));
		$s = $this->pushSync($http, 10);

		$r = $s->pushDirty();

		$this->assertSame(1, $r['pushed']);
		$body = json_decode($http->requests[0]['body'], true);
		$input = $body['variables']['input'];
		$this->assertSame('available', $input['name']);
		$this->assertSame(array('inventoryItemId' => 'gid://shopify/InventoryItem/1', 'locationId' => 'gid://shopify/Location/1', 'quantity' => 8, 'changeFromQuantity' => 10), $input['quantities'][0]);
		$this->assertStringContainsString('@idempotent(key:$key)', $body['query']);
		$this->assertNotEmpty($body['variables']['key']);
		$row = $s->linkStore()->fetchByObject('variant', 11);
		$this->assertSame(0, (int) $row['dirty']);
		$this->assertEquals(8, $row['last_stock_qty']);
	}

	/**
	 * @return void
	 */
	public function testPushCompareQuantityMismatchDoesNotOverwriteAndStaysDirty()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, array('data' => array('inventorySetQuantities' => array('inventoryAdjustmentGroup' => null,
			'userErrors' => array(array('field' => array('input', 'quantities', '0', 'changeFromQuantity'), 'message' => 'The quantity has changed.', 'code' => 'CHANGE_FROM_QUANTITY_STALE'))))));
		$s = $this->pushSync($http, 10);

		$r = $s->pushDirty();

		$this->assertSame(0, $r['pushed']);
		$this->assertSame(1, $r['mismatch']);
		$this->assertSame(0, $r['errors']);
		$row = $s->linkStore()->fetchByObject('variant', 11);
		$this->assertSame(1, (int) $row['dirty']);
		$this->assertSame(ShopifyLink::DIRTY_STOCK, (int) $row['dirty_fields']);
		$this->assertEquals(10, $row['last_stock_qty'], 'last known value is not replaced');
		$this->assertStringContainsString('compare quantity mismatch', $row['last_error']);
	}

	/**
	 * @return void
	 */
	public function testPushWithoutKnownLastQtySkipsComparison()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, array('data' => array('inventorySetQuantities' => array('inventoryAdjustmentGroup' => array('id' => 'g'), 'userErrors' => array()))));
		$s = $this->pushSync($http, null);
		$s->pushDirty();
		$input = json_decode($http->requests[0]['body'], true)['variables']['input'];
		$this->assertArrayHasKey('changeFromQuantity', $input['quantities'][0]);
		$this->assertNull($input['quantities'][0]['changeFromQuantity']);
	}

	/**
	 * @return void
	 */
	public function testPushSameQuantityOnBothSidesSendsNothing()
	{
		$http = new FakeShopifyHttp();
		$s = $this->pushSync($http, 8);
		$r = $s->pushDirty();
		$this->assertSame(0, $r['pushed']);
		$this->assertCount(0, $http->requests);
		$this->assertSame(0, (int) $s->linkStore()->fetchByObject('variant', 11)['dirty']);
	}

	/**
	 * An order older than the sync start is in the imported stock already.
	 *
	 * @return void
	 */
	public function testOrderOlderThanSyncStartMovesNothingUntilLaterCancel()
	{
		$old = array('createdAt' => '2026-11-20T10:00:00Z');
		$http = new FakeShopifyHttp();
		$http->pushJson(200, $this->body(array($this->order('900', array(array(self::V1, 3)), $old))));
		$http->pushJson(200, $this->body(array($this->order('900', array(array(self::V1, 3)), $old + array('cancelledAt' => '2026-12-11T10:00:00Z')))));
		$s = $this->sync($http);
		$s->settings[ShopifyStockSync::START_CONSTANT] = '2026-12-01T00:00:00Z';

		$this->assertSame(0, $s->pullOrders()['movements']);
		$this->assertEquals(10, $s->stock[11]);

		$this->assertSame(1, $s->pullOrders()['movements']);
		$this->assertEquals(13, $s->stock[11]);
	}

	/**
	 * A product deleted in Dolibarr must not block the cursor.
	 *
	 * @return void
	 */
	public function testOrderForDeletedProductIsIgnored()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, $this->body(array($this->order('1002', array(array(self::V1, 3), array(self::V2, 1))))));
		$s = $this->sync($http);
		$s->deleted = array(11);

		$r = $s->pullOrders();

		$this->assertTrue($r['ok']);
		$this->assertSame(1, $r['movements']);
		$this->assertSame(1, $r['skipped']);
		$this->assertSame('2026-12-10T10:00:00Z', $s->settings[ShopifyStockSync::CURSOR_CONSTANT]);
	}
}
