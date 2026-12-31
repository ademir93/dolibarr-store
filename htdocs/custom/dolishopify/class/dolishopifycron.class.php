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
 * \file    htdocs/custom/dolishopify/class/dolishopifycron.class.php
 * \ingroup dolishopify
 * \brief   Scheduled job of the two-way delta sync (every minute).
 *
 * All Dolibarr access is in protected methods so tests run with an in-memory subclass.
 */

require_once dirname(__FILE__).'/dolishopifyconnection.class.php';
require_once dirname(__FILE__).'/shopifylink.class.php';
require_once dirname(__FILE__).'/shopifycollectionsync.class.php';
require_once dirname(__FILE__).'/shopifyproductsync.class.php';
require_once dirname(__FILE__).'/shopifystocksync.class.php';

/**
 * Class DoliShopifyCron
 */
class DoliShopifyCron
{
	const LOCK_CONSTANT = 'DOLISHOPIFY_CRON_LOCK';
	/** A lock older than this (seconds) is stale and is taken over */
	const LOCK_TIMEOUT = 300;
	/** Seconds after the start of a run when no new row is pushed, to end below about 50 seconds */
	const TIME_BUDGET = 45;

	/** @var DoliDB|null */
	public $db;
	/** @var string Output shown in the scheduled job */
	public $output = '';
	/** @var string */
	public $error = '';

	/** @var string Value of the lock held by this object, '' when none */
	private $lockValue = '';

	/**
	 * @param DoliDB|null $db Database
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * One sync run: orders, products and collections from Shopify, then the dirty rows to Shopify.
	 *
	 * @return int 0 if OK (also when there is nothing to do), -1 on error ($this->error set)
	 */
	public function runSync()
	{
		$this->output = '';
		$this->error = '';

		if (!(int) $this->getSetting('DOLISHOPIFY_CRON_ENABLED')) {
			$this->output = 'Cron sync is disabled in the Doli-Shopify setup';
			return 0;
		}
		if (!$this->isConfigured()) {
			$this->output = 'Shopify connection is not configured';
			return 0;
		}
		$start = $this->now();
		if (!$this->acquireLock()) {
			$this->output = 'Skipped: another sync run holds the lock';
			return 0;
		}

		$report = array('created' => 0, 'updated' => 0, 'errors' => 0, 'messages' => array());
		try {
			$mark = $this->lastLogId();
			try {
				$this->runSteps($start, $report);
			} catch (Throwable $e) {
				$report['errors']++;
				$report['messages'][] = get_class($e).': '.$e->getMessage();
			}
			$this->writeRunLog($start, $report);
			$this->purgeIdleLogs($mark);
		} finally {
			$this->releaseLock();
		}

		$this->output = $report['created'].' created, '.$report['updated'].' updated, '.$report['errors'].' errors';
		if ($report['errors'] > 0) {
			$this->error = implode("\n", $report['messages']);
			return -1;
		}
		return 0;
	}

	/**
	 * The sync steps, in order. Each sync class saves its own cursor when its step succeeds.
	 *
	 * @param  int                 $start  Start of the run (unix time)
	 * @param  array<string,mixed> $report Counters and messages (modified)
	 * @return void
	 */
	protected function runSteps($start, array &$report)
	{
		$stock = $this->createStockSync();
		$r = $stock->pullOrders();
		$this->addToReport($report, 'orders', $r, $r['movements'] ?? 0, 0);
		$this->refreshLock();

		$product = $this->createProductSync();
		$product->heartbeat = array($this, 'refreshLock'); // a large import must not look stale
		$collection = $this->createCollectionSync();

		// Collections first: the product import puts products in their categories
		$r = $collection->pull();
		$this->addToReport($report, 'collections', $r, $r['created'], $r['updated']);
		$this->refreshLock();

		if ((int) $this->getSetting(ShopifyProductSync::FULL_REQUESTED_CONSTANT) || $this->getSetting(ShopifyProductSync::FULL_OPERATION_CONSTANT) !== '') {
			$r = $product->runFullSync(0);
			if ($r['state'] === 'error' && empty($r['errors'])) {
				$r['errors'] = 1;
			}
			if ($r['state'] === 'running') {
				$r['message'] = ''; // Shopify still prepares the export: not an error
			}
			$this->addToReport($report, 'full sync', $r, $r['created'], $r['updated']);
		} else {
			$r = $product->pullDelta();
			$this->addToReport($report, 'products', $r, $r['created'], $r['updated']);
		}
		$this->refreshLock();

		$timeUp = function () use ($start) {
			return $this->now() - $start >= self::TIME_BUDGET;
		};
		$stock->stopCheck = $timeUp;
		$product->stopCheck = $timeUp;
		$collection->stopCheck = $timeUp;

		// Stock goes first: it is cheap and a late stock can cause overselling.
		if (!$timeUp()) {
			$r = $stock->pushDirty();
			$this->addToReport($report, 'stock push', $r, 0, $r['pushed']);
		}
		if (!$timeUp()) {
			$r = $product->pushDirty();
			$this->addToReport($report, 'product push', $r, $r['created'], $r['updated']);
		}
		if (!$timeUp()) {
			$r = $collection->pushDirtyMembership();
			$this->addToReport($report, 'collection push', $r, 0, $r['pushed']);
		}
	}

	/**
	 * @param  array<string,mixed> $report  Totals (modified)
	 * @param  string              $step    Step name
	 * @param  array<string,mixed> $r       Result of the step
	 * @param  int                 $created Created by the step
	 * @param  int                 $updated Updated by the step
	 * @return void
	 */
	private function addToReport(array &$report, $step, array $r, $created, $updated)
	{
		$report['created'] += (int) $created;
		$report['updated'] += (int) $updated;
		$errors = (int) ($r['errors'] ?? 0);
		$report['errors'] += $errors;
		// Details are in the log row of the step. Keep the run message short.
		if ($errors > 0) {
			$report['messages'][] = $step.': '.(string) ($r['message'] ?? '');
		}
	}

	/**
	 * @return bool True when a connection test succeeded and the credentials are still there
	 */
	protected function isConfigured()
	{
		if ($this->getSetting('DOLISHOPIFY_SHOP_DOMAIN') === '' || $this->getSetting('DOLISHOPIFY_SHOP_NAME') === '') {
			return false;
		}
		if ($this->getSetting('DOLISHOPIFY_AUTH_MODE') === ShopifyClient::AUTH_CLIENT_CREDENTIALS) {
			return $this->getSetting('DOLISHOPIFY_CLIENT_ID') !== '' && $this->getSetting('DOLISHOPIFY_CLIENT_SECRET') !== '';
		}
		return $this->getSetting('DOLISHOPIFY_ACCESS_TOKEN') !== '';
	}

	// ---- Lock ------------------------------------------------------------------------------------

	/**
	 * Take the lock. The value is the unix time of the last activity of the owner.
	 * Insert and compare-and-swap are atomic, so two processes cannot both win.
	 *
	 * @return bool False when another run holds a lock younger than LOCK_TIMEOUT
	 */
	public function acquireLock()
	{
		$now = (string) $this->now();
		$current = $this->readLock();
		if ($current === null) {
			$ok = $this->insertLock($now);
		} elseif ((int) $now - (int) $current < self::LOCK_TIMEOUT) {
			$ok = false;
		} else {
			$ok = $this->swapLock($current, $now);
		}
		if ($ok) {
			$this->lockValue = $now;
		}
		return $ok;
	}

	/**
	 * Move the time of the held lock to now.
	 *
	 * @return void
	 */
	public function refreshLock()
	{
		$now = (string) $this->now();
		if ($this->lockValue !== '' && $now !== $this->lockValue && $this->swapLock($this->lockValue, $now)) {
			$this->lockValue = $now;
		}
	}

	/**
	 * Release the lock. A lock that another run took over is left alone.
	 *
	 * @return void
	 */
	public function releaseLock()
	{
		if ($this->lockValue !== '') {
			$this->deleteLock($this->lockValue);
			$this->lockValue = '';
		}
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
	 * @param  string $name Constant
	 * @return string
	 */
	protected function getSetting($name)
	{
		return (string) getDolGlobalString($name);
	}

	/**
	 * @return string SQL condition of the lock row
	 */
	private function lockWhere()
	{
		global $conf;
		return "name = '".$this->db->escape(self::LOCK_CONSTANT)."' AND entity = ".((int) $conf->entity);
	}

	/**
	 * Read the lock from the database, not from the constants loaded at startup.
	 *
	 * @return string|null Null when there is no lock
	 */
	protected function readLock()
	{
		$resql = $this->db->query("SELECT value FROM ".MAIN_DB_PREFIX."const WHERE ".$this->lockWhere());
		if (!$resql) {
			throw new RuntimeException($this->db->lasterror());
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);
		return $obj ? (string) $obj->value : null;
	}

	/**
	 * @param  string $value Value
	 * @return bool          False when the row exists already (unique key)
	 */
	protected function insertLock($value)
	{
		global $conf;
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."const (name, value, type, visible, note, entity) VALUES ('"
			.$this->db->escape(self::LOCK_CONSTANT)."', '".$this->db->escape($value)."', 'chaine', 0, '', ".((int) $conf->entity).")";
		return (bool) $this->db->query($sql);
	}

	/**
	 * @param  string $old Expected value
	 * @param  string $new New value
	 * @return bool        True when the row had the expected value
	 */
	protected function swapLock($old, $new)
	{
		$resql = $this->db->query("UPDATE ".MAIN_DB_PREFIX."const SET value = '".$this->db->escape($new)."' WHERE ".$this->lockWhere()." AND value = '".$this->db->escape($old)."'");
		return $resql && $this->db->affected_rows($resql) == 1;
	}

	/**
	 * @param  string $value Delete only when the lock has this value
	 * @return void
	 */
	protected function deleteLock($value)
	{
		$this->db->query("DELETE FROM ".MAIN_DB_PREFIX."const WHERE ".$this->lockWhere()." AND value = '".$this->db->escape($value)."'");
	}

	/**
	 * @return int Highest log rowid before this run
	 */
	protected function lastLogId()
	{
		$resql = $this->db->query("SELECT MAX(rowid) as id FROM ".MAIN_DB_PREFIX."dolishopify_log");
		$obj = $resql ? $this->db->fetch_object($resql) : null;
		return $obj ? (int) $obj->id : 0;
	}

	/**
	 * Summary row of the run (direction 'cron').
	 *
	 * @param  int                 $start  Start (unix time)
	 * @param  array<string,mixed> $report Totals and messages
	 * @return void
	 */
	protected function writeRunLog($start, array $report)
	{
		global $conf;
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."dolishopify_log (entity, date_start, date_end, direction, nb_created, nb_updated, nb_errors, status, message) VALUES ("
			.((int) $conf->entity).", '".$this->db->idate($start)."', '".$this->db->idate($this->now())."', 'cron', "
			.((int) $report['created']).", ".((int) $report['updated']).", ".((int) $report['errors']).", '".($report['errors'] ? 'error' : 'ok')."', '"
			.$this->db->escape(implode("\n", $report['messages']))."')";
		$this->db->query($sql);
	}

	/**
	 * Keep the log readable with a run every minute: drop the empty step rows of this run, and empty
	 * run rows older than one day.
	 *
	 * @param  int $mark Highest log rowid before this run
	 * @return void
	 */
	protected function purgeIdleLogs($mark)
	{
		global $conf;
		$idle = "DELETE FROM ".MAIN_DB_PREFIX."dolishopify_log WHERE entity = ".((int) $conf->entity)
			." AND status = 'ok' AND nb_created = 0 AND nb_updated = 0 AND nb_errors = 0";
		$this->db->query($idle." AND rowid > ".((int) $mark)." AND message IN ('products', 'collections', 'stock push')");
		// An order row with no movement is idle, even when the last order was read again (nb_updated)
		$this->db->query("DELETE FROM ".MAIN_DB_PREFIX."dolishopify_log WHERE entity = ".((int) $conf->entity)
			." AND rowid > ".((int) $mark)." AND message = 'orders' AND status = 'ok' AND nb_created = 0 AND nb_errors = 0");
		$this->db->query($idle." AND direction = 'cron' AND date_start < '".$this->db->idate($this->now() - 86400)."'");
	}

	/**
	 * @return ShopifyStockSync
	 */
	protected function createStockSync()
	{
		return new ShopifyStockSync($this->db, $this->buildClient(), new ShopifyLink($this->db), $this->currentUser());
	}

	/**
	 * @return ShopifyProductSync
	 */
	protected function createProductSync()
	{
		return new ShopifyProductSync($this->db, $this->buildClient(), new ShopifyLink($this->db), $this->currentUser());
	}

	/**
	 * @return ShopifyCollectionSync
	 */
	protected function createCollectionSync()
	{
		return new ShopifyCollectionSync($this->db, $this->buildClient(), new ShopifyLink($this->db), $this->currentUser());
	}

	/** @var ShopifyClient|null One client per run: it keeps the throttle state */
	private $client;

	/**
	 * @return ShopifyClient
	 */
	private function buildClient()
	{
		// The sync classes save their cursors with dolibarr_set_const, not loaded by the cron runner
		require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
		if ($this->client === null) {
			$connection = new DoliShopifyConnection($this->db);
			$this->client = $connection->buildClient();
		}
		return $this->client;
	}

	/**
	 * @return User|null User running the job
	 */
	private function currentUser()
	{
		global $user;
		return $user;
	}
}
