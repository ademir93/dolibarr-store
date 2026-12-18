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
 * \file    htdocs/custom/dolishopify/test/ShopifyClientTest.php
 * \ingroup dolishopify
 * \brief   Tests of ShopifyClient with a fake HTTP layer: throttle, token refresh, errors, bulk.
 */

use PHPUnit\Framework\TestCase;

require_once dirname(__FILE__).'/ShopifyTestHelper.php';

/**
 * Class ShopifyClientTest
 */
class ShopifyClientTest extends TestCase
{
	/**
	 * @param  int $available currentlyAvailable
	 * @return array<string,mixed>
	 */
	private function cost($available)
	{
		return array('requestedQueryCost' => 100, 'actualQueryCost' => 10, 'throttleStatus' => array('maximumAvailable' => 2000.0, 'currentlyAvailable' => $available, 'restoreRate' => 100.0));
	}

	/**
	 * @return array<string,mixed>
	 */
	private function throttledBody()
	{
		return array('errors' => array(array('message' => 'Throttled', 'extensions' => array('code' => 'THROTTLED'))), 'extensions' => array('cost' => $this->cost(0)));
	}

	/**
	 * @return void
	 */
	public function testAccessTokenModeSendsHeaderToVersionedEndpoint()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, array('data' => array('shop' => array('name' => 'X')), 'extensions' => array('cost' => $this->cost(1900))));

		$r = $http->client()->graphql('{ shop { name } }');

		$this->assertTrue($r['ok']);
		$this->assertSame('X', $r['data']['shop']['name']);
		$this->assertCount(1, $http->requests);
		$this->assertSame('https://demo-shop.myshopify.com/admin/api/2026-07/graphql.json', $http->requests[0]['url']);
		$this->assertContains('X-Shopify-Access-Token: shpat_test', $http->requests[0]['headers']);
		$this->assertSame(array(), $http->sleeps, 'A full bucket does not sleep');
	}

	/**
	 * @return void
	 */
	public function testThrottledIsRetriedAndSucceeds()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, $this->throttledBody());
		$http->pushJson(200, $this->throttledBody());
		$http->pushJson(200, array('data' => array('ok' => true), 'extensions' => array('cost' => $this->cost(1900))));

		$r = $http->client()->graphql('{ a }');

		$this->assertTrue($r['ok']);
		$this->assertSame(2, $r['retries']);
		$this->assertCount(3, $http->requests);
		$this->assertCount(2, $http->sleeps, 'One sleep per retry');
		foreach ($http->sleeps as $sleep) {
			$this->assertGreaterThan(0, $sleep);
		}
	}

	/**
	 * @return void
	 */
	public function testThrottledGivesUpAfterThreeRetries()
	{
		$http = new FakeShopifyHttp();
		for ($i = 0; $i < 5; $i++) {
			$http->pushJson(200, $this->throttledBody());
		}

		$r = $http->client()->graphql('{ a }');

		$this->assertFalse($r['ok']);
		$this->assertSame(3, $r['retries']);
		$this->assertCount(4, $http->requests, '1 call + 3 retries, no more');
		$this->assertStringContainsString('throttled', strtolower($r['error']));
	}

	/**
	 * @return void
	 */
	public function testHttp429IsRetriedWithRetryAfter()
	{
		$http = new FakeShopifyHttp();
		$http->push(array('status' => 429, 'headers' => array('retry-after' => '4'), 'body' => ''));
		$http->pushJson(200, array('data' => array('ok' => true)));

		$r = $http->client()->graphql('{ a }');

		$this->assertTrue($r['ok']);
		$this->assertSame(array(4.0), $http->sleeps);
	}

	/**
	 * @return void
	 */
	public function testLowBucketSleepsBeforeNextCall()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, array('data' => array('ok' => true), 'extensions' => array('cost' => $this->cost(20))));

		$http->client(ShopifyClient::AUTH_TOKEN, array('lowWatermark' => 120))->graphql('{ a }');

		$this->assertCount(1, $http->sleeps);
		$this->assertEqualsWithDelta(1.0, $http->sleeps[0], 0.001, '(120 - 20) / 100 per second');
	}

	/**
	 * @return void
	 */
	public function testClientCredentialsFetchesTokenOnceAndReusesIt()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, array('access_token' => 'tok1', 'scope' => 'read_products', 'expires_in' => 86399));
		$http->pushJson(200, array('data' => array('n' => 1)));
		$http->pushJson(200, array('data' => array('n' => 2)));
		$saved = array();

		$client = $http->client(ShopifyClient::AUTH_CLIENT_CREDENTIALS, array('tokenSaver' => function ($t, $e) use (&$saved) {
			$saved[] = array($t, $e);
		}));
		$this->assertTrue($client->graphql('{ a }')['ok']);
		$this->assertTrue($client->graphql('{ b }')['ok']);

		$this->assertCount(3, $http->requests, 'token request + two queries');
		$this->assertSame('https://demo-shop.myshopify.com/admin/oauth/access_token', $http->requests[0]['url']);
		parse_str($http->requests[0]['body'], $form);
		$this->assertSame(array('grant_type' => 'client_credentials', 'client_id' => 'cid', 'client_secret' => 'csecret'), $form);
		$this->assertContains('X-Shopify-Access-Token: tok1', $http->requests[2]['headers']);
		$this->assertCount(1, $saved);
		$this->assertSame('tok1', $saved[0][0]);
		$this->assertSame((int) $http->now + 86399, $saved[0][1]);
	}

	/**
	 * @return void
	 */
	public function testClientCredentialsRefreshesTokenBeforeExpiry()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, array('access_token' => 'tok1', 'expires_in' => 86399));
		$http->pushJson(200, array('data' => array('n' => 1)));
		$http->pushJson(200, array('access_token' => 'tok2', 'expires_in' => 86399));
		$http->pushJson(200, array('data' => array('n' => 2)));

		$client = $http->client(ShopifyClient::AUTH_CLIENT_CREDENTIALS);
		$client->graphql('{ a }');
		// 60 seconds before real expiry: inside the refresh margin, so it must refresh
		$http->now += 86399 - 60;
		$client->graphql('{ b }');

		$this->assertCount(4, $http->requests);
		$this->assertContains('X-Shopify-Access-Token: tok1', $http->requests[1]['headers']);
		$this->assertContains('X-Shopify-Access-Token: tok2', $http->requests[3]['headers']);
		$this->assertSame('tok2', $client->getTokenState()['token']);
	}

	/**
	 * @return void
	 */
	public function testValidCachedTokenIsUsedWithoutTokenRequest()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, array('data' => array('n' => 1)));

		$client = $http->client(ShopifyClient::AUTH_CLIENT_CREDENTIALS, array('cachedToken' => 'cached', 'cachedTokenExpiresAt' => (int) $http->now + 7200));
		$this->assertTrue($client->graphql('{ a }')['ok']);

		$this->assertCount(1, $http->requests);
		$this->assertContains('X-Shopify-Access-Token: cached', $http->requests[0]['headers']);
	}

	/**
	 * @return void
	 */
	public function testRejectedTokenIsRefreshedOnceOn401()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(401, array('errors' => '[API] Invalid API key or access token'));
		$http->pushJson(200, array('access_token' => 'fresh', 'expires_in' => 86399));
		$http->pushJson(200, array('data' => array('n' => 1)));

		$client = $http->client(ShopifyClient::AUTH_CLIENT_CREDENTIALS, array('cachedToken' => 'stale', 'cachedTokenExpiresAt' => (int) $http->now + 7200));
		$r = $client->graphql('{ a }');

		$this->assertTrue($r['ok']);
		$this->assertContains('X-Shopify-Access-Token: fresh', $http->requests[2]['headers']);
	}

	/**
	 * @return void
	 */
	public function testTokenRequestFailureIsReturnedNotThrown()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(400, array('error' => 'shop_not_permitted', 'error_description' => 'Client credentials cannot be performed on this shop.'));

		$r = $http->client(ShopifyClient::AUTH_CLIENT_CREDENTIALS)->graphql('{ a }');

		$this->assertFalse($r['ok']);
		$this->assertStringContainsString('Client credentials cannot be performed', $r['error']);
		$this->assertCount(1, $http->requests, 'No query is sent without a token');
	}

	/**
	 * @return void
	 */
	public function testGraphqlErrorsAndUserErrorsAreStructured()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, array('errors' => array(array('message' => 'Field x doesn\'t exist', 'extensions' => array('code' => 'undefinedField')))));
		$http->pushJson(200, array('data' => array('productSet' => array('product' => null, 'userErrors' => array(array('field' => array('input', 'title'), 'message' => 'Title can\'t be blank', 'code' => 'BLANK'))))));

		$client = $http->client();
		$r1 = $client->graphql('{ x }');
		$r2 = $client->graphql('mutation { productSet }');

		$this->assertFalse($r1['ok']);
		$this->assertSame('undefinedField', $r1['errors'][0]['extensions']['code']);
		$this->assertFalse($r2['ok']);
		$this->assertCount(1, $r2['userErrors']);
		$this->assertSame('BLANK', $r2['userErrors'][0]['code']);
		$this->assertSame('productSet', $r2['userErrors'][0]['path']);
		$this->assertStringContainsString('blank', $r2['error']);
	}

	/**
	 * @return void
	 */
	public function testEmptyUserErrorsIsOk()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, array('data' => array('m' => array('userErrors' => array()))));

		$this->assertTrue($http->client()->graphql('mutation { m }')['ok']);
	}

	/**
	 * @return void
	 */
	public function testTransportFailureAndBadShopNeverThrow()
	{
		$http = new FakeShopifyHttp();
		$http->push(array('status' => 0, 'body' => '', 'error' => 'Could not resolve host'));
		$r = $http->client()->graphql('{ a }');
		$this->assertFalse($r['ok']);
		$this->assertStringContainsString('Could not resolve host', $r['error']);

		$bad = new ShopifyClient('evil.example.com', '2026-07', ShopifyClient::AUTH_TOKEN, array('accessToken' => 't', 'transport' => $http->transport()));
		$r = $bad->graphql('{ a }');
		$this->assertFalse($r['ok']);
		$this->assertCount(1, $http->requests, 'Nothing is sent to a non-myshopify host');
	}

	/**
	 * @return void
	 */
	public function testShopDomainNormalization()
	{
		$this->assertSame('mystore.myshopify.com', ShopifyClient::normalizeShopDomain('MyStore'));
		$this->assertSame('mystore.myshopify.com', ShopifyClient::normalizeShopDomain('https://mystore.myshopify.com/'));
		$this->assertSame('', ShopifyClient::normalizeShopDomain('mystore.myshopify.com.evil.com'));
		$this->assertSame('', ShopifyClient::normalizeShopDomain(''));
	}

	/**
	 * @return void
	 */
	public function testBulkOperationStartPollAndStreamAcrossChunkBoundaries()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, array('data' => array('bulkOperationRunQuery' => array('bulkOperation' => array('id' => 'gid://shopify/BulkOperation/1', 'status' => 'CREATED'), 'userErrors' => array()))));
		$http->pushJson(200, array('data' => array('bulkOperation' => array('id' => 'gid://shopify/BulkOperation/1', 'status' => 'RUNNING', 'url' => null))));
		$http->pushJson(200, array('data' => array('bulkOperation' => array('id' => 'gid://shopify/BulkOperation/1', 'status' => 'COMPLETED', 'url' => 'https://storage.example.com/result.jsonl'))));
		// Lines split in the middle of a JSON document and of a multibyte character
		$http->streamChunks = array("{\"id\":\"gid://shopify/Product/1\",\"title\":\"Caf", "\xC3\xA9\"}\n{\"id\":\"gid://shopify/ProductVariant/2\",\"__par", "entId\":\"gid://shopify/Product/1\"}\n\n{\"id\":\"gid://shopify/Product/3\"}");

		$rows = array();
		$r = $http->client()->runBulkQuery('{ products { edges { node { id } } } }', function ($row) use (&$rows) {
			$rows[] = $row;
		});

		$this->assertTrue($r['ok'], $r['error']);
		$this->assertSame(3, $r['rows']);
		$this->assertSame("Caf\xC3\xA9", $rows[0]['title']);
		$this->assertSame('gid://shopify/Product/1', $rows[1]['__parentId']);
		$this->assertSame('gid://shopify/Product/3', $rows[2]['id'], 'Last line without trailing newline is read');
		$this->assertCount(1, $http->sleeps, 'One poll interval between RUNNING and COMPLETED');
		$last = end($http->requests);
		$this->assertSame('https://storage.example.com/result.jsonl', $last['url']);
		$this->assertSame(array(), $last['headers'], 'No access token is sent to the download host');
	}

	/**
	 * @return void
	 */
	public function testBulkStartUserErrorAndFailedOperationAreReported()
	{
		$http = new FakeShopifyHttp();
		$http->pushJson(200, array('data' => array('bulkOperationRunQuery' => array('bulkOperation' => null, 'userErrors' => array(array('field' => null, 'message' => 'A bulk query operation for this app and shop is already in progress', 'code' => 'OPERATION_IN_PROGRESS'))))));
		$start = $http->client()->startBulkQuery('{ x }');
		$this->assertFalse($start['ok']);
		$this->assertSame('OPERATION_IN_PROGRESS', $start['result']['userErrors'][0]['code']);

		$http->pushJson(200, array('data' => array('bulkOperation' => array('id' => 'gid://shopify/BulkOperation/2', 'status' => 'FAILED', 'errorCode' => 'ACCESS_DENIED', 'url' => null, 'partialDataUrl' => null))));
		$wait = $http->client()->waitForBulkOperation('gid://shopify/BulkOperation/2');
		$this->assertFalse($wait['ok']);
		$this->assertSame('FAILED', $wait['status']);
		$this->assertStringContainsString('ACCESS_DENIED', $wait['error']);
	}

	/**
	 * @return void
	 */
	public function testBulkWaitTimesOut()
	{
		$http = new FakeShopifyHttp();
		for ($i = 0; $i < 20; $i++) {
			$http->pushJson(200, array('data' => array('bulkOperation' => array('id' => 'g', 'status' => 'RUNNING', 'url' => null))));
		}
		$wait = $http->client()->waitForBulkOperation('g', 10, 3.0);

		$this->assertFalse($wait['ok']);
		$this->assertTrue($wait['timedOut']);
	}

	/**
	 * @return void
	 */
	public function testBulkDownloadFailureAndInvalidLine()
	{
		$http = new FakeShopifyHttp();
		$http->streamStatus = 403;
		$r = $http->client()->streamBulkResult('https://storage.example.com/x', function ($row) {
		});
		$this->assertFalse($r['ok']);
		$this->assertStringContainsString('403', $r['error']);

		$http->streamStatus = 200;
		$http->streamChunks = array("{\"a\":1}\nnot json\n{\"a\":2}\n");
		$count = 0;
		$r = $http->client()->streamBulkResult('https://storage.example.com/x', function ($row) use (&$count) {
			$count++;
		});
		$this->assertFalse($r['ok']);
		$this->assertSame(2, $count, 'Good lines are still delivered');

		$this->assertFalse($http->client()->streamBulkResult('http://insecure.example.com/x', function ($row) {
		})['ok']);
	}
}
