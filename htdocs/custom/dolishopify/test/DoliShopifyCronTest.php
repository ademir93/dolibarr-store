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
 * \file    htdocs/custom/dolishopify/test/DoliShopifyCronTest.php
 * \ingroup dolishopify
 * \brief   Scheduled job tests: lock, step order, time budget, retry of links in error.
 */

use PHPUnit\Framework\TestCase;

require_once dirname(__FILE__).'/ShopifyTestHelper.php';
require_once dirname(__FILE__).'/../class/dolishopifycron.class.php';

/**
 * One fake for the three sync classes: records the calls.
 */
class FakeSyncSteps
{
	/** @var string[] */
	public $calls = array();
	/** @var callable|null */
	public $stopCheck = null;
	/** @var callable|null */
	public $heartbeat = null;
	/** @var InMemoryCron */
	public $cron;
	/** @var string Call that throws */
	public $throwOn = '';
	/** @var int Seconds the order pull takes */
	public $pullSeconds = 0;

	private function call($name)
	{
		$this->calls[] = $name;
		if ($this->throwOn === $name) {
			throw new RuntimeException('boom in '.$name);
		}
		return array('ok' => true, 'created' => 0, 'updated' => 0, 'pushed' => 0, 'errors' => 0, 'message' => '', 'state' => 'running');
	}

	public function pullOrders()
	{
		$this->cron->clock += $this->pullSeconds;
		return $this->call('pullOrders');
	}

	public function runFullSync()
	{
		return $this->call('runFullSync');
	}

	public function pullDelta()
	{
		return $this->call('pullDelta');
	}

	public function pull()
	{
		return $this->call('pullCollections');
	}

	public function pushDirty()
	{
		return $this->call('pushDirty');
	}

	public function pushDirtyMembership()
	{
		return $this->call('pushMembership');
	}
}

/**
 * Cron with in-memory settings, lock and log.
 */
class InMemoryCron extends DoliShopifyCron
{
	/** @var array<string,string> */
	public $settings = array('DOLISHOPIFY_CRON_ENABLED' => '1', 'DOLISHOPIFY_SHOP_DOMAIN' => 'demo.myshopify.com',
		'DOLISHOPIFY_SHOP_NAME' => 'Demo', 'DOLISHOPIFY_ACCESS_TOKEN' => 'x');
	/** @var string|null */
	public $lock = null;
	/** @var int */
	public $clock = 1800000000;
	/** @var array<int,array<string,mixed>> */
	public $runLogs = array();
	/** @var FakeSyncSteps */
	public $steps;

	public function __construct()
	{
		parent::__construct(null);
		$this->steps = new FakeSyncSteps();
		$this->steps->cron = $this;
	}

	protected function now()
	{
		return $this->clock;
	}

	protected function getSetting($name)
	{
		return $this->settings[$name] ?? '';
	}

	protected function readLock()
	{
		return $this->lock;
	}

	protected function insertLock($value)
	{
		if ($this->lock !== null) {
			return false;
		}
		$this->lock = $value;
		return true;
	}

	protected function swapLock($old, $new)
	{
		if ($this->lock !== $old) {
			return false;
		}
		$this->lock = $new;
		return true;
	}

	protected function deleteLock($value)
	{
		if ($this->lock === $value) {
			$this->lock = null;
		}
	}

	protected function lastLogId()
	{
		return 0;
	}

	protected function writeRunLog($start, array $report)
	{
		$this->runLogs[] = $report;
	}

	protected function purgeIdleLogs($mark)
	{
	}

	protected function createStockSync()
	{
		return $this->steps;
	}

	protected function createProductSync()
	{
		return $this->steps;
	}

	protected function createCollectionSync()
	{
		return $this->steps;
	}
}

/**
 * Class DoliShopifyCronTest
 */
class DoliShopifyCronTest extends TestCase
{
	public function testRunsStepsInOrderAndReleasesLock()
	{
		$cron = new InMemoryCron();
		$this->assertSame(0, $cron->runSync());
		$this->assertSame(array('pullOrders', 'pullCollections', 'pullDelta', 'pushDirty', 'pushDirty', 'pushMembership'), $cron->steps->calls);
		$this->assertNull($cron->lock);
		$this->assertCount(1, $cron->runLogs);
	}

	public function testFullSyncReplacesDeltaPulls()
	{
		$cron = new InMemoryCron();
		$cron->settings['DOLISHOPIFY_FULL_SYNC_REQUESTED'] = '1';
		$this->assertSame(0, $cron->runSync());
		$this->assertContains('runFullSync', $cron->steps->calls);
		$this->assertNotContains('pullDelta', $cron->steps->calls);
		$this->assertLessThan(array_search('runFullSync', $cron->steps->calls, true), array_search('pullCollections', $cron->steps->calls, true), 'categories exist before the import');
	}

	public function testDisabledOrNotConfiguredDoesNothing()
	{
		foreach (array('DOLISHOPIFY_CRON_ENABLED', 'DOLISHOPIFY_SHOP_NAME', 'DOLISHOPIFY_ACCESS_TOKEN') as $key) {
			$cron = new InMemoryCron();
			unset($cron->settings[$key]);
			$this->assertSame(0, $cron->runSync());
			$this->assertSame(array(), $cron->steps->calls, $key);
			$this->assertNull($cron->lock);
		}
	}

	public function testLockBlocksParallelRun()
	{
		$cron = new InMemoryCron();
		$cron->lock = (string) ($cron->clock - 299);
		$this->assertSame(0, $cron->runSync());
		$this->assertSame(array(), $cron->steps->calls);
		$this->assertSame((string) ($cron->clock - 299), $cron->lock, 'the lock of the other run is kept');
	}

	public function testStaleLockIsTakenOver()
	{
		$cron = new InMemoryCron();
		$cron->lock = (string) ($cron->clock - 300);
		$this->assertSame(0, $cron->runSync());
		$this->assertContains('pullOrders', $cron->steps->calls);
		$this->assertNull($cron->lock);
	}

	public function testExceptionReleasesLockAndIsLogged()
	{
		$cron = new InMemoryCron();
		$cron->steps->throwOn = 'pullDelta';
		$this->assertSame(-1, $cron->runSync());
		$this->assertStringContainsString('boom in pullDelta', $cron->error);
		$this->assertNull($cron->lock);
		$this->assertSame(1, $cron->runLogs[0]['errors']);
	}

	public function testRefreshedLockIsReleased()
	{
		$cron = new InMemoryCron();
		$cron->steps->pullSeconds = 10;
		$this->assertSame(0, $cron->runSync());
		$this->assertNull($cron->lock);
	}

	public function testNoPushWhenTimeBudgetIsUsedUp()
	{
		$cron = new InMemoryCron();
		$cron->steps->pullSeconds = DoliShopifyCron::TIME_BUDGET;
		$this->assertSame(0, $cron->runSync());
		$this->assertNotContains('pushDirty', $cron->steps->calls);
		$this->assertNotContains('pushMembership', $cron->steps->calls);
	}

	public function testRetryMarksLinksInErrorDirty()
	{
		$links = new InMemoryShopifyLink();
		$p = $links->create(array('object_type' => ShopifyLink::TYPE_PRODUCT, 'fk_object' => 1, 'shopify_gid' => 'p1', 'last_error' => 'x'));
		$v = $links->create(array('object_type' => ShopifyLink::TYPE_VARIANT, 'fk_object' => 2, 'shopify_gid' => 'v2', 'last_error' => 'y'));
		$ok = $links->create(array('object_type' => ShopifyLink::TYPE_PRODUCT, 'fk_object' => 3, 'shopify_gid' => 'p3', 'last_error' => ''));

		$this->assertSame(2, $links->retryErrors());
		$this->assertSame(ShopifyLink::DIRTY_DATA | ShopifyLink::DIRTY_CATEGORY, $links->rows[$p]['dirty_fields']);
		$this->assertSame(ShopifyLink::DIRTY_STOCK, $links->rows[$v]['dirty_fields']);
		$this->assertEmpty($links->rows[$ok]['dirty']);
	}
}
