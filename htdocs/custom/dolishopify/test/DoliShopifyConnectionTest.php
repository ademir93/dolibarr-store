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
 * \file    htdocs/custom/dolishopify/test/DoliShopifyConnectionTest.php
 * \ingroup dolishopify
 * \brief   Tests of "Test connection": warehouse created only once, warnings, saved settings.
 */

use PHPUnit\Framework\TestCase;

require_once dirname(__FILE__).'/ShopifyTestHelper.php';

/**
 * Class DoliShopifyConnectionTest
 */
class DoliShopifyConnectionTest extends TestCase
{
	/**
	 * @param  FakeShopifyHttp $http     Fake
	 * @param  string          $name     Shop name
	 * @param  string          $currency Currency
	 * @param  bool            $taxes    taxesIncluded
	 * @param  int             $nbLoc    Number of active locations
	 * @return void
	 */
	private function pushShop(FakeShopifyHttp $http, $name = 'Demo Store', $currency = 'EUR', $taxes = false, $nbLoc = 2)
	{
		$locations = array();
		for ($i = 1; $i <= $nbLoc; $i++) {
			$locations[] = array('id' => 'gid://shopify/Location/'.$i, 'name' => 'Loc '.$i, 'isActive' => true);
		}
		$locations[] = array('id' => 'gid://shopify/Location/99', 'name' => 'Old', 'isActive' => false);
		$http->pushJson(200, array('data' => array(
			'shop' => array('name' => $name, 'currencyCode' => $currency, 'taxesIncluded' => $taxes, 'myshopifyDomain' => 'demo.myshopify.com'),
			'locations' => array('nodes' => $locations),
		)));
	}

	/**
	 * @return void
	 */
	public function testWarehouseIsCreatedOnlyOnce()
	{
		$http = new FakeShopifyHttp();
		$this->pushShop($http);
		$this->pushShop($http);
		$this->pushShop($http);
		$service = new InMemoryShopifyConnection();

		$first = $service->testConnection($http->client());
		$second = $service->testConnection($http->client());
		$third = $service->testConnection($http->client());

		$this->assertTrue($first['ok']);
		$this->assertTrue($first['warehouseCreated']);
		$this->assertFalse($second['warehouseCreated']);
		$this->assertFalse($third['warehouseCreated']);
		$this->assertSame(1, $service->createCalls);
		$this->assertCount(1, $service->warehouses);
		$this->assertSame('Shopify (Demo Store)', $service->warehouses[1]);
		$this->assertSame('1', $service->settings['DOLISHOPIFY_WAREHOUSE_ID']);
		$this->assertSame(1, $second['warehouseId']);
	}

	/**
	 * @return void
	 */
	public function testExistingWarehouseWithSameLabelIsReusedWhenIdWasLost()
	{
		$http = new FakeShopifyHttp();
		$this->pushShop($http);
		$service = new InMemoryShopifyConnection();
		$service->warehouses[7] = 'Shopify (Demo Store)';

		$r = $service->testConnection($http->client());

		$this->assertTrue($r['ok']);
		$this->assertFalse($r['warehouseCreated']);
		$this->assertSame(0, $service->createCalls);
		$this->assertSame('7', $service->settings['DOLISHOPIFY_WAREHOUSE_ID']);
	}

	/**
	 * @return void
	 */
	public function testStoredWarehouseIdIsKeptAndDeletedOneIsOnlyWarned()
	{
		$http = new FakeShopifyHttp();
		$this->pushShop($http);
		$service = new InMemoryShopifyConnection();
		$service->settings['DOLISHOPIFY_WAREHOUSE_ID'] = '42';

		$r = $service->testConnection($http->client());

		$this->assertTrue($r['ok']);
		$this->assertSame(0, $service->createCalls, 'A stored id is never replaced silently');
		$this->assertContains('WarehouseMissing', $r['warnings']);
		$this->assertSame('42', $service->settings['DOLISHOPIFY_WAREHOUSE_ID']);
	}

	/**
	 * @return void
	 */
	public function testShopNameAndLocationsAreSaved()
	{
		$http = new FakeShopifyHttp();
		$this->pushShop($http, 'Demo Store', 'EUR', false, 2);
		$service = new InMemoryShopifyConnection();

		$r = $service->testConnection($http->client());

		$this->assertSame('Demo Store', $service->settings['DOLISHOPIFY_SHOP_NAME']);
		$this->assertCount(2, $r['locations'], 'Inactive location is left out');
		$this->assertCount(2, json_decode($service->settings['DOLISHOPIFY_LOCATIONS'], true));
		$this->assertArrayNotHasKey('DOLISHOPIFY_LOCATION_ID', $service->settings, 'With several locations the user chooses');
		$this->assertStringContainsString('taxesIncluded', json_decode($http->requests[0]['body'], true)['query']);
	}

	/**
	 * @return void
	 */
	public function testSingleLocationIsPreselected()
	{
		$http = new FakeShopifyHttp();
		$this->pushShop($http, 'Demo Store', 'EUR', false, 1);
		$service = new InMemoryShopifyConnection();

		$service->testConnection($http->client());

		$this->assertSame('gid://shopify/Location/1', $service->settings['DOLISHOPIFY_LOCATION_ID']);
	}

	/**
	 * @return void
	 */
	public function testTaxesIncludedWarning()
	{
		$http = new FakeShopifyHttp();
		$this->pushShop($http, 'Demo Store', 'EUR', true);
		$this->pushShop($http, 'Demo Store', 'EUR', false);
		$service = new InMemoryShopifyConnection();

		$this->assertContains('TaxesIncluded', $service->testConnection($http->client())['warnings']);
		$this->assertNotContains('TaxesIncluded', $service->testConnection($http->client())['warnings']);
	}

	/**
	 * @return void
	 */
	public function testCurrencyMismatchWarning()
	{
		$http = new FakeShopifyHttp();
		$this->pushShop($http, 'Demo Store', 'USD');
		$this->pushShop($http, 'Demo Store', 'eur');
		$service = new InMemoryShopifyConnection();
		$service->mainCurrency = 'EUR';

		$this->assertContains('CurrencyMismatch', $service->testConnection($http->client())['warnings']);
		$this->assertNotContains('CurrencyMismatch', $service->testConnection($http->client())['warnings']);
	}

	/**
	 * @return void
	 */
	public function testFailedConnectionCreatesNothing()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(401, array('errors' => '[API] Invalid API key or access token'));
		$service = new InMemoryShopifyConnection();

		$r = $service->testConnection($http->client());

		$this->assertFalse($r['ok']);
		$this->assertNotSame('', $r['error']);
		$this->assertSame(0, $service->createCalls);
		$this->assertArrayNotHasKey('DOLISHOPIFY_SHOP_NAME', $service->settings);
	}

	/**
	 * @return void
	 */
	public function testOnlySecretConstantsCanBeSavedAsSecret()
	{
		$service = new InMemoryShopifyConnection();

		$this->assertFalse($service->saveSecret('DOLISHOPIFY_SHOP_DOMAIN', 'x'));
		$this->assertTrue($service->saveSecret('DOLISHOPIFY_ACCESS_TOKEN', 'shpat_x'));
	}
}
