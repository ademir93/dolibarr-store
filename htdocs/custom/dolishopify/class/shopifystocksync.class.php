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
 * \file    htdocs/custom/dolishopify/class/shopifystocksync.class.php
 * \ingroup dolishopify
 * \brief   Stock sync. Order-based stock import (Shopify -> Dolibarr) and stock push (Dolibarr -> Shopify).
 *
 * Shopify orders are never turned into Dolibarr orders, invoices or third parties (decision 3).
 * Each order only produces stock movements in the Shopify warehouse:
 *  - new order: remove the quantity of every line whose variant is linked (decision 4);
 *  - cancelled order: add back what is still sold, once;
 *  - refund with restock: add back the refunded quantity, once per refund id.
 *
 * Per order, the state is kept in llx_dolishopify_order.fk_stock_movements as JSON:
 *   {"sold":{variantGid:{"product":id,"qty":n}}, "restocked":{variantGid:n},
 *    "refunds":{refundGid:true}, "cancelled":bool, "movements":[ids]}
 * "restocked" never exceeds "sold", so cancel + refund cannot add back more than was removed.
 *
 * All Dolibarr access is in protected methods so tests run with an in-memory subclass.
 */

require_once dirname(__FILE__).'/shopifyclient.class.php';
require_once dirname(__FILE__).'/shopifylink.class.php';
require_once dirname(__FILE__).'/dolishopifysync.class.php';

/**
 * Class ShopifyStockSync
 */
class ShopifyStockSync
{
	const CURSOR_CONSTANT = 'DOLISHOPIFY_ORDERS_CURSOR';
	/** Orders created before this time are already part of the imported stock */
	const START_CONSTANT = 'DOLISHOPIFY_ORDERS_START';
	const WAREHOUSE_CONSTANT = 'DOLISHOPIFY_WAREHOUSE_ID';
	const PAGE_SIZE = 50;

	/** @var DoliDB|null */
	protected $db;
	/** @var ShopifyClient */
	protected $client;
	/** @var ShopifyLink */
	protected $links;
	/** @var User|null */
	protected $user;

	/** @var string */
	public $error = '';

	/** @var callable|null Returns true when the time budget of the run is used up: push loops stop */
	public $stopCheck = null;

	/** @var string Label written to the sync log */
	protected $logLabel = 'orders';

	/**
	 * @param DoliDB|null   $db     Database
	 * @param ShopifyClient $client Shopify client
	 * @param ShopifyLink   $links  Link store
	 * @param User|null     $user   Dolibarr user used for stock movements
	 */
	public function __construct($db, ShopifyClient $client, ShopifyLink $links, $user = null)
	{
		$this->db = $db;
		$this->client = $client;
		$this->links = $links;
		$this->user = $user;
	}

	/**
	 * Pull orders changed since the saved cursor and apply their stock effect.
	 *
	 * First run (no cursor): the cursor is set to now and no order is imported. Older orders are
	 * already part of the initial stock import. The query uses ">=" on the cursor: an order can be
	 * seen again, which is harmless because each order and refund is applied once.
	 *
	 * @return array{ok:bool,orders:int,movements:int,skipped:int,errors:int,message:string}
	 */
	public function pullOrders()
	{
		$stats = array('ok' => true, 'orders' => 0, 'movements' => 0, 'skipped' => 0, 'errors' => 0, 'message' => '');
		$logId = $this->logStart('pull');
		$messages = array();

		$warehouseId = (int) $this->getSetting(self::WAREHOUSE_CONSTANT);
		if ($warehouseId <= 0) {
			return $this->finish($logId, $stats, 'No Shopify warehouse configured', true);
		}

		$cursor = $this->getSetting(self::CURSOR_CONSTANT);
		if ($cursor === '') {
			$now = gmdate('Y-m-d\TH:i:s\Z', $this->now());
			$this->setSetting(self::START_CONSTANT, $now);
			$this->setSetting(self::CURSOR_CONSTANT, $now);
			return $this->finish($logId, $stats, 'Orders cursor initialised, older orders are not imported', false);
		}

		$query = 'query($first:Int!,$after:String,$query:String){ orders(first:$first, after:$after, query:$query, sortKey:UPDATED_AT){'
			.' nodes{ id name createdAt updatedAt cancelledAt'
			.' lineItems(first:250){ nodes{ id quantity variant{ id } } }'
			.' refunds{ id createdAt refundLineItems(first:250){ nodes{ quantity restockType lineItem{ id variant{ id } } } } } }'
			.' pageInfo{ hasNextPage endCursor } } }';
		$search = "updated_at:>='".$cursor."'";
		$maxUpdated = $cursor;
		$after = null;
		do {
			$res = $this->client->graphql($query, array('first' => self::PAGE_SIZE, 'after' => $after, 'query' => $search));
			if (!$res['ok'] || !isset($res['data']['orders'])) {
				$stats['errors']++;
				$messages[] = $res['error'] !== '' ? $res['error'] : 'Unexpected orders response';
				break;
			}
			$page = $res['data']['orders'];
			foreach ((array) $page['nodes'] as $node) {
				$r = $this->applyOrder($node, $warehouseId);
				if ($r === null) {
					$stats['errors']++;
					$messages[] = ($node['name'] ?? $node['id']).': '.$this->error;
					continue; // keep the cursor behind this order so it is retried
				}
				$stats['orders']++;
				$stats['movements'] += $r['movements'];
				$stats['skipped'] += count($r['unknown']);
				foreach ($r['unknown'] as $u) {
					$messages[] = ($node['name'] ?? $node['id']).': unknown variant '.$u.' ignored';
				}
				if (!empty($node['updatedAt']) && strcmp($node['updatedAt'], $maxUpdated) > 0) {
					$maxUpdated = $node['updatedAt'];
				}
			}
			$more = !empty($page['pageInfo']['hasNextPage']);
			$after = $more ? $page['pageInfo']['endCursor'] : null;
		} while ($more);

		// Move the cursor only when every order was applied, so a failed one is retried.
		if ($stats['errors'] == 0 && $maxUpdated !== $cursor) {
			$this->setSetting(self::CURSOR_CONSTANT, $maxUpdated);
		}
		return $this->finish($logId, $stats, implode("\n", $messages), $stats['errors'] > 0);
	}

	/**
	 * Push the stock of variants flagged "stock" to the Shopify location. Max $limit rows.
	 *
	 * Uses inventorySetQuantities (name "available") with changeFromQuantity = last_stock_qty, so a sale
	 * that Shopify took in between is never overwritten. On a mismatch the row stays dirty and gets
	 * last_error: the next run pulls the orders first, which moves last_stock_qty, then retries.
	 * A row without a known last_stock_qty is sent without comparison.
	 *
	 * @param  int $limit Max rows
	 * @return array{ok:bool,pushed:int,mismatch:int,errors:int,message:string}
	 */
	public function pushDirty($limit = DoliShopifySync::PUSH_LIMIT)
	{
		$stats = array('ok' => true, 'pushed' => 0, 'mismatch' => 0, 'errors' => 0, 'message' => '');
		$this->logLabel = 'stock push';
		$logId = $this->logStart('push');
		$messages = array();

		$warehouseId = (int) $this->getSetting(self::WAREHOUSE_CONSTANT);
		$location = $this->getSetting('DOLISHOPIFY_LOCATION_ID');
		if ($warehouseId <= 0 || $location === '') {
			$stats['errors'] = 1;
			$stats['ok'] = false;
			$stats['message'] = 'No Shopify warehouse or location configured';
			$this->logEndPush($logId, $stats);
			return $stats;
		}

		foreach ($this->links->listDirty(ShopifyLink::TYPE_VARIANT, ShopifyLink::DIRTY_STOCK, $limit) as $row) {
			if ($this->stopCheck && ($this->stopCheck)()) {
				break; // the rest stays dirty for the next run
			}
			$rowid = (int) $row['rowid'];
			if ($row['shopify_inventory_item_gid'] === null || $row['shopify_inventory_item_gid'] === '') {
				$this->pushStockError($row, 'Variant has no inventory item', $stats, $messages);
				continue;
			}
			$qty = (int) round($this->getWarehouseStock((int) $row['fk_object'], $warehouseId));
			$known = ($row['last_stock_qty'] ?? null) !== null;
			if ($known && $qty === (int) round((float) $row['last_stock_qty'])) {
				$this->links->clearDirty($rowid, ShopifyLink::DIRTY_STOCK); // already the same on both sides
				$this->links->update($rowid, array('last_error' => null));
				continue;
			}
			// changeFromQuantity null = no comparison (no known value yet)
			$line = array('inventoryItemId' => $row['shopify_inventory_item_gid'], 'locationId' => $location, 'quantity' => $qty,
				'changeFromQuantity' => $known ? (int) round((float) $row['last_stock_qty']) : null);
			$input = array('name' => 'available', 'reason' => 'correction', 'quantities' => array($line));

			$res = $this->client->graphql('mutation($input:InventorySetQuantitiesInput!,$key:String!){ inventorySetQuantities(input:$input) @idempotent(key:$key){ inventoryAdjustmentGroup{ id } userErrors{ field message code } } }',
				array('input' => $input, 'key' => bin2hex(random_bytes(16))));
			if ($res['ok']) {
				$this->links->update($rowid, array('last_stock_qty' => $qty, 'last_pushed_at' => $this->now(), 'last_error' => null));
				$this->links->clearDirty($rowid, ShopifyLink::DIRTY_STOCK);
				$stats['pushed']++;
				continue;
			}
			if (self::isCompareMismatch($res)) {
				$stats['mismatch']++;
				$msg = 'Stock changed in Shopify since the last sync (compare quantity mismatch); retried after the next order pull';
				$this->links->update($rowid, array('last_error' => $msg));
				$messages[] = 'variant '.$row['fk_object'].': '.$msg;
				continue;
			}
			$this->pushStockError($row, $res['error'], $stats, $messages);
		}

		$stats['ok'] = $stats['errors'] == 0;
		$stats['message'] = implode("\n", $messages);
		$this->logEndPush($logId, $stats);
		return $stats;
	}

	/**
	 * @param  array<string,mixed> $res Client result
	 * @return bool                     True when Shopify refused because compareQuantity does not match
	 */
	protected static function isCompareMismatch(array $res)
	{
		foreach ((array) ($res['userErrors'] ?? array()) as $e) {
			if (in_array($e['code'] ?? '', array('CHANGE_FROM_QUANTITY_STALE', 'COMPARE_QUANTITY_STALE'), true)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param  array<string,mixed> $row      Variant link
	 * @param  string              $error    Error
	 * @param  array<string,mixed> $stats    Stats (modified)
	 * @param  string[]            $messages Messages (modified)
	 * @return void
	 */
	private function pushStockError(array $row, $error, array &$stats, array &$messages)
	{
		$stats['errors']++;
		$messages[] = 'variant '.$row['fk_object'].': '.$error;
		$this->links->update((int) $row['rowid'], array('last_error' => $error));
	}

	/**
	 * @param  int                 $logId Log row
	 * @param  array<string,mixed> $stats Push stats
	 * @return void
	 */
	private function logEndPush($logId, array $stats)
	{
		// logEnd() counts "orders" as updated rows: for a push that is the number of pushed variants
		$this->logEnd($logId, array('orders' => $stats['pushed'], 'movements' => 0, 'errors' => $stats['errors'], 'ok' => $stats['ok'], 'message' => $stats['message']));
		$this->logLabel = 'orders';
	}

	/**
	 * Apply one order: sale, cancel, refunds. Runs in one transaction.
	 *
	 * @param  array<string,mixed> $node        Order node
	 * @param  int                 $warehouseId Shopify warehouse
	 * @return array{movements:int,unknown:string[]}|null Null on error ($this->error set)
	 */
	protected function applyOrder(array $node, $warehouseId)
	{
		$gid = (string) $node['id'];
		$name = (string) ($node['name'] ?? $gid);
		$unknown = array();

		$this->begin();
		try {
			$row = $this->loadOrder($gid);
			$isNew = $row === null;
			$state = $isNew ? self::emptyState() : $row['state'];
			$before = count($state['movements']);

			$r = DoliShopifySync::run(function () use ($node, $name, $warehouseId, $isNew, &$state, &$unknown) {
				if ($isNew) {
					// An order older than the sync start is already in the imported stock: record it only
					$start = $this->getSetting(self::START_CONSTANT);
					$old = $start !== '' && !empty($node['createdAt']) && strcmp($node['createdAt'], $start) < 0;
					$this->sellLines($node, $name, $warehouseId, $state, $unknown, !$old);
					if ($old) {
						$this->recordImported($node, $name, $warehouseId, $start, $state);
					}
				}
				foreach ((array) ($node['refunds'] ?? array()) as $refund) {
					$this->restockRefund($refund, $name, $warehouseId, $state);
				}
				if (!empty($node['cancelledAt']) && empty($state['cancelled'])) {
					$this->restockRemaining($name, $warehouseId, $state);
					$state['cancelled'] = true;
				}
				return true;
			});

			$status = !empty($state['cancelled']) ? 'cancelled' : 'done';
			if (!$this->saveOrder($gid, $name, $status, $state, $isNew)) {
				throw new RuntimeException('Cannot save order record: '.$this->error);
			}
			$this->commit();
			return array('movements' => count($state['movements']) - $before, 'unknown' => $unknown);
		} catch (Throwable $e) {
			$this->rollback();
			$this->error = $e->getMessage();
			return null;
		}
	}

	/**
	 * Remove the quantity of each linked line from the warehouse.
	 *
	 * @param  array<string,mixed> $node        Order node
	 * @param  string              $name        Order name
	 * @param  int                 $warehouseId Warehouse
	 * @param  array<string,mixed> $state       Order state (modified)
	 * @param  string[]            $unknown     Unknown variants (modified)
	 * @param  bool                $apply       False: record the sale without a stock movement
	 * @return void
	 */
	protected function sellLines(array $node, $name, $warehouseId, array &$state, array &$unknown, $apply = true)
	{
		$qtyByVariant = array();
		foreach ((array) ($node['lineItems']['nodes'] ?? array()) as $line) {
			$vgid = $line['variant']['id'] ?? '';
			$qty = (float) ($line['quantity'] ?? 0);
			if ($qty <= 0) {
				continue;
			}
			$link = $vgid === '' ? null : $this->links->fetchByGid(ShopifyLink::TYPE_VARIANT, $vgid);
			if (!$link || !$this->productExists((int) $link['fk_object'])) {
				$unknown[] = $vgid !== '' ? $vgid : 'line '.($line['id'] ?? '?');
				continue;
			}
			$qtyByVariant[$vgid] = ($qtyByVariant[$vgid] ?? 0) + $qty;
		}
		foreach ($qtyByVariant as $vgid => $qty) {
			$link = $this->links->fetchByGid(ShopifyLink::TYPE_VARIANT, $vgid);
			$productId = (int) $link['fk_object'];
			if ($apply) {
				$this->move($productId, $warehouseId, -$qty, 'Shopify order '.$name, $link, $state);
			}
			$state['sold'][$vgid] = array('product' => $productId, 'qty' => $qty);
		}
	}

	/**
	 * Mark the refunds and the cancellation that happened before the sync start as already applied.
	 *
	 * @param  array<string,mixed> $node        Order node
	 * @param  string              $name        Order name
	 * @param  int                 $warehouseId Warehouse
	 * @param  string              $start       Sync start (ISO 8601)
	 * @param  array<string,mixed> $state       Order state (modified)
	 * @return void
	 */
	protected function recordImported(array $node, $name, $warehouseId, $start, array &$state)
	{
		foreach ((array) ($node['refunds'] ?? array()) as $refund) {
			if (!empty($refund['createdAt']) && strcmp($refund['createdAt'], $start) < 0) {
				$this->restockRefund($refund, $name, $warehouseId, $state, false);
			}
		}
		if (!empty($node['cancelledAt']) && strcmp($node['cancelledAt'], $start) < 0) {
			$this->restockRemaining($name, $warehouseId, $state, false);
			$state['cancelled'] = true;
		}
	}

	/**
	 * Add back the restocked lines of one refund, once per refund id.
	 *
	 * @param  array<string,mixed> $refund      Refund node
	 * @param  string              $name        Order name
	 * @param  int                 $warehouseId Warehouse
	 * @param  array<string,mixed> $state       Order state (modified)
	 * @param  bool                $apply       False: record without a stock movement
	 * @return void
	 */
	protected function restockRefund(array $refund, $name, $warehouseId, array &$state, $apply = true)
	{
		$rid = (string) ($refund['id'] ?? '');
		if ($rid === '' || isset($state['refunds'][$rid])) {
			return;
		}
		$add = array();
		foreach ((array) ($refund['refundLineItems']['nodes'] ?? array()) as $rl) {
			if (($rl['restockType'] ?? 'NO_RESTOCK') === 'NO_RESTOCK') {
				continue;
			}
			$vgid = $rl['lineItem']['variant']['id'] ?? '';
			if ($vgid === '' || !isset($state['sold'][$vgid])) {
				continue; // never removed here, so nothing to add back
			}
			$add[$vgid] = ($add[$vgid] ?? 0) + (float) $rl['quantity'];
		}
		foreach ($add as $vgid => $qty) {
			$this->restock($vgid, $qty, 'Shopify refund '.$name, $warehouseId, $state, $apply);
		}
		$state['refunds'][$rid] = true;
	}

	/**
	 * Cancel: add back everything sold and not yet restocked.
	 *
	 * @param  string              $name        Order name
	 * @param  int                 $warehouseId Warehouse
	 * @param  array<string,mixed> $state       Order state (modified)
	 * @param  bool                $apply       False: record without a stock movement
	 * @return void
	 */
	protected function restockRemaining($name, $warehouseId, array &$state, $apply = true)
	{
		foreach ($state['sold'] as $vgid => $s) {
			$this->restock($vgid, $s['qty'], 'Shopify order '.$name.' cancelled', $warehouseId, $state, $apply);
		}
	}

	/**
	 * Add back at most (sold - restocked).
	 *
	 * @param  string              $vgid        Variant gid
	 * @param  float               $qty         Wanted quantity
	 * @param  string              $label       Movement label
	 * @param  int                 $warehouseId Warehouse
	 * @param  array<string,mixed> $state       Order state (modified)
	 * @param  bool                $apply       False: record without a stock movement
	 * @return void
	 */
	protected function restock($vgid, $qty, $label, $warehouseId, array &$state, $apply = true)
	{
		$remaining = $state['sold'][$vgid]['qty'] - ($state['restocked'][$vgid] ?? 0);
		$qty = min($qty, $remaining);
		if ($qty <= 0.0000001) {
			return;
		}
		$productId = (int) $state['sold'][$vgid]['product'];
		if ($apply && $this->productExists($productId)) {
			$link = $this->links->fetchByGid(ShopifyLink::TYPE_VARIANT, $vgid);
			if (!$link) {
				throw new RuntimeException('Variant link lost for '.$vgid);
			}
			$this->move($productId, $warehouseId, $qty, $label, $link, $state);
		}
		$state['restocked'][$vgid] = ($state['restocked'][$vgid] ?? 0) + $qty;
	}

	/**
	 * One stock movement, then update last_stock_qty so the push step does not echo it to Shopify.
	 * Shopify already applied the same change, so last_stock_qty moves by the same delta. A pending
	 * Dolibarr-side change stays visible to the push.
	 *
	 * @param  int                 $productId   Product
	 * @param  int                 $warehouseId Warehouse
	 * @param  float               $delta       Signed quantity
	 * @param  string              $label       Movement label
	 * @param  array<string,mixed> $link        Variant link row
	 * @param  array<string,mixed> $state       Order state (modified)
	 * @return void
	 */
	protected function move($productId, $warehouseId, $delta, $label, array $link, array &$state)
	{
		$stockBefore = $this->getWarehouseStock($productId, $warehouseId);
		$mvtId = $this->correctStock($productId, $warehouseId, $delta, $label);
		if ($mvtId <= 0) {
			throw new RuntimeException('Stock movement failed for product '.$productId.': '.$this->error);
		}
		$state['movements'][] = $mvtId;
		$last = ($link['last_stock_qty'] ?? null) !== null ? (float) $link['last_stock_qty'] : $stockBefore;
		$this->links->update((int) $link['rowid'], array('last_stock_qty' => $last + $delta));
	}

	/**
	 * @return array<string,mixed>
	 */
	protected static function emptyState()
	{
		return array('sold' => array(), 'restocked' => array(), 'refunds' => array(), 'cancelled' => false, 'movements' => array());
	}

	/**
	 * Decode the JSON state stored in the order row.
	 *
	 * @param  string|null $json JSON
	 * @return array<string,mixed>
	 */
	protected static function decodeState($json)
	{
		$d = json_decode((string) $json, true);
		return is_array($d) ? array_merge(self::emptyState(), $d) : self::emptyState();
	}

	/**
	 * @param  int                 $logId   Log row
	 * @param  array<string,mixed> $stats   Stats
	 * @param  string              $message Message
	 * @param  bool                $failed  True if the run failed
	 * @return array{ok:bool,orders:int,movements:int,skipped:int,errors:int,message:string}
	 */
	private function finish($logId, array $stats, $message, $failed)
	{
		$stats['ok'] = !$failed;
		if ($failed && $stats['errors'] == 0) {
			$stats['errors'] = 1;
		}
		$stats['message'] = $message;
		$this->logEnd($logId, $stats);
		return $stats;
	}

	// ---- Dolibarr adapters (overridden in tests) ----------------------------------------------

	/**
	 * @return int Unix time
	 */
	protected function now()
	{
		return time();
	}

	/**
	 * @param  string $name    Constant
	 * @param  string $default Default
	 * @return string
	 */
	protected function getSetting($name, $default = '')
	{
		return (string) getDolGlobalString($name, $default);
	}

	/**
	 * @param  string $name  Constant
	 * @param  string $value Value
	 * @return bool
	 */
	protected function setSetting($name, $value)
	{
		global $conf;
		return dolibarr_set_const($this->db, $name, $value, 'chaine', 0, '', $conf->entity) > 0;
	}

	/**
	 * @param  int $id Product id
	 * @return bool    False when the product was deleted in Dolibarr
	 */
	protected function productExists($id)
	{
		$resql = $this->db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."product WHERE rowid = ".((int) $id));
		return $resql && $this->db->num_rows($resql) > 0;
	}

	/**
	 * @return void
	 */
	protected function begin()
	{
		$this->db->begin();
	}

	/**
	 * @return void
	 */
	protected function commit()
	{
		$this->db->commit();
	}

	/**
	 * @return void
	 */
	protected function rollback()
	{
		$this->db->rollback();
	}

	/**
	 * @param  string $gid Order gid
	 * @return array{rowid:int,status:string,state:array<string,mixed>}|null
	 */
	protected function loadOrder($gid)
	{
		global $conf;
		$sql = "SELECT rowid, status, fk_stock_movements FROM ".MAIN_DB_PREFIX."dolishopify_order"
			." WHERE entity = ".((int) $conf->entity)." AND shopify_order_gid = '".$this->db->escape($gid)."'";
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException($this->db->lasterror());
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);
		if (!$obj) {
			return null;
		}
		return array('rowid' => (int) $obj->rowid, 'status' => (string) $obj->status, 'state' => self::decodeState($obj->fk_stock_movements));
	}

	/**
	 * @param  string              $gid    Order gid
	 * @param  string              $name   Order name
	 * @param  string              $status done or cancelled
	 * @param  array<string,mixed> $state  State
	 * @param  bool                $isNew  Insert or update
	 * @return bool
	 */
	protected function saveOrder($gid, $name, $status, array $state, $isNew)
	{
		global $conf;
		$json = $this->db->escape(json_encode($state));
		if ($isNew) {
			$sql = "INSERT INTO ".MAIN_DB_PREFIX."dolishopify_order (entity, shopify_order_gid, order_name, processed_at, status, fk_stock_movements)"
				." VALUES (".((int) $conf->entity).", '".$this->db->escape($gid)."', '".$this->db->escape($name)."', '".$this->db->idate(dol_now())."',"
				." '".$this->db->escape($status)."', '".$json."')";
		} else {
			$sql = "UPDATE ".MAIN_DB_PREFIX."dolishopify_order SET status = '".$this->db->escape($status)."', fk_stock_movements = '".$json."'"
				." WHERE entity = ".((int) $conf->entity)." AND shopify_order_gid = '".$this->db->escape($gid)."'";
		}
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return false;
		}
		return true;
	}

	/**
	 * @param  int $productId   Product id
	 * @param  int $warehouseId Warehouse id
	 * @return float
	 */
	protected function getWarehouseStock($productId, $warehouseId)
	{
		$resql = $this->db->query("SELECT reel FROM ".MAIN_DB_PREFIX."product_stock WHERE fk_product = ".((int) $productId)." AND fk_entrepot = ".((int) $warehouseId));
		$v = 0.0;
		if ($resql) {
			$obj = $this->db->fetch_object($resql);
			$v = $obj ? (float) $obj->reel : 0.0;
			$this->db->free($resql);
		}
		return $v;
	}

	/**
	 * Create one stock movement.
	 *
	 * @param  int    $productId   Product id
	 * @param  int    $warehouseId Warehouse id
	 * @param  float  $diff        Quantity to add (negative to remove)
	 * @param  string $label       Movement label
	 * @return int                 Movement id, 0 on error ($this->error set)
	 */
	protected function correctStock($productId, $warehouseId, $diff, $label)
	{
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
		$p = new Product($this->db);
		if ($p->fetch($productId) <= 0) {
			$this->error = 'Product '.$productId.' not found';
			return 0;
		}
		// The sale already happened in Shopify, so it is recorded even when Dolibarr forbids negative stock.
		global $conf;
		$disallow = $conf->global->STOCK_DISALLOW_NEGATIVE_TRANSFER ?? null;
		$conf->global->STOCK_DISALLOW_NEGATIVE_TRANSFER = 0;
		try {
			$result = $p->correct_stock($this->user, $warehouseId, abs($diff), $diff > 0 ? 0 : 1, $label, 0, 'DOLISHOPIFY');
		} finally {
			$conf->global->STOCK_DISALLOW_NEGATIVE_TRANSFER = $disallow;
		}
		if ($result <= 0) {
			$this->error = $p->error ?: implode(', ', $p->errors);
			return 0;
		}
		// correct_stock does not return the movement id: read the newest matching row.
		$resql = $this->db->query("SELECT MAX(rowid) as id FROM ".MAIN_DB_PREFIX."stock_mouvement WHERE fk_product = ".((int) $productId)
			." AND fk_entrepot = ".((int) $warehouseId)." AND label = '".$this->db->escape($label)."'");
		$id = 0;
		if ($resql) {
			$obj = $this->db->fetch_object($resql);
			$id = $obj ? (int) $obj->id : 0;
			$this->db->free($resql);
		}
		return $id > 0 ? $id : 1;
	}

	/**
	 * @param  string $direction pull
	 * @return int               Log row id (0 if none)
	 */
	protected function logStart($direction)
	{
		global $conf;
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."dolishopify_log (entity, date_start, direction, status, message)"
			." VALUES (".((int) $conf->entity).", '".$this->db->idate(dol_now())."', '".$this->db->escape($direction)."', 'running', '".$this->db->escape($this->logLabel)."')";
		return $this->db->query($sql) ? (int) $this->db->last_insert_id(MAIN_DB_PREFIX.'dolishopify_log') : 0;
	}

	/**
	 * @param  int                 $logId Log row id
	 * @param  array<string,mixed> $stats orders, movements, errors, ok, message
	 * @return void
	 */
	protected function logEnd($logId, array $stats)
	{
		if ($logId <= 0) {
			return;
		}
		$msg = $this->logLabel.(!empty($stats['message']) ? ': '.$stats['message'] : '');
		$sql = "UPDATE ".MAIN_DB_PREFIX."dolishopify_log SET date_end = '".$this->db->idate(dol_now())."',"
			." nb_created = ".((int) ($stats['movements'] ?? 0)).", nb_updated = ".((int) ($stats['orders'] ?? 0)).", nb_errors = ".((int) ($stats['errors'] ?? 0)).","
			." status = '".(!empty($stats['ok']) ? 'ok' : 'error')."', message = '".$this->db->escape($msg)."' WHERE rowid = ".((int) $logId);
		$this->db->query($sql);
	}
}
