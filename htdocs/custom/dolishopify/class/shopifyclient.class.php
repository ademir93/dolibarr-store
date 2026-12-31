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
 * \file    htdocs/custom/dolishopify/class/shopifyclient.class.php
 * \ingroup dolishopify
 * \brief   Shopify Admin GraphQL client: HTTP, auth, token refresh, throttle, bulk operations.
 *
 * No Dolibarr business logic and no Dolibarr function is used here, so the class runs (and is
 * tested) without a Dolibarr environment. Network, clock and sleep are injectable.
 *
 * A GraphQL call never throws and never dies. It returns a result array:
 *   ok          bool    true only if HTTP, GraphQL errors and userErrors are all clean
 *   data        ?array  the GraphQL "data" member (may be partial when ok is false)
 *   errors      array   GraphQL top level errors, plus transport/auth errors as {message, extensions}
 *   userErrors  array   every non-empty "userErrors" list found in data, flattened, with a "path"
 *   cost        ?array  extensions.cost of the last response
 *   status      int     HTTP status of the last response (0 on transport failure)
 *   error       string  one-line summary of the first problem, '' when ok
 *   retries     int     number of THROTTLED / 429 retries done
 */
class ShopifyClient
{
	const AUTH_TOKEN = 'token';
	const AUTH_CLIENT_CREDENTIALS = 'client_credentials';

	/** Max retries on THROTTLED or HTTP 429 */
	const MAX_THROTTLE_RETRIES = 3;
	/** Refresh the token this many seconds before it expires */
	const TOKEN_REFRESH_MARGIN = 300;

	/** @var string Shop domain, always "<name>.myshopify.com" */
	private $shop;
	/** @var string */
	private $apiVersion;
	/** @var string */
	private $authMode;
	/** @var string */
	private $accessToken = '';
	/** @var string */
	private $clientId = '';
	/** @var string */
	private $clientSecret = '';
	/** @var int Expiry (unix time) of the cached client-credentials token, 0 = unknown */
	private $tokenExpiresAt = 0;

	/** @var callable(string,string,array<string>,?string,int):array{status:int,headers:array<string,string>,body:string,error:string} */
	private $transport;
	/** @var callable(string,callable):array{status:int,error:string} */
	private $streamer;
	/** @var callable():float */
	private $clock;
	/** @var callable(float):void */
	private $sleeper;
	/** @var callable(string,int):void|null Called with (token, expiresAt) when a new token is fetched */
	private $tokenSaver = null;

	/** @var int When currentlyAvailable falls below this, sleep until it is restored */
	private $lowWatermark = 100;
	/** @var int HTTP timeout in seconds */
	private $timeout = 30;
	/** @var string */
	public $lastError = '';

	/**
	 * Constructor
	 *
	 * @param string $shop       Shop domain ("mystore" or "mystore.myshopify.com")
	 * @param string $apiVersion API version, for example 2026-07
	 * @param string $authMode   self::AUTH_TOKEN or self::AUTH_CLIENT_CREDENTIALS
	 * @param array<string,mixed> $options accessToken, clientId, clientSecret, cachedToken, cachedTokenExpiresAt,
	 *                             tokenSaver, transport, streamer, clock, sleeper, lowWatermark, timeout
	 */
	public function __construct($shop, $apiVersion, $authMode, array $options = array())
	{
		$this->shop = self::normalizeShopDomain($shop);
		$this->apiVersion = trim($apiVersion);
		$this->authMode = ($authMode === self::AUTH_CLIENT_CREDENTIALS) ? self::AUTH_CLIENT_CREDENTIALS : self::AUTH_TOKEN;
		$this->accessToken = (string) ($options['accessToken'] ?? '');
		$this->clientId = (string) ($options['clientId'] ?? '');
		$this->clientSecret = (string) ($options['clientSecret'] ?? '');
		if ($this->authMode === self::AUTH_CLIENT_CREDENTIALS) {
			$this->accessToken = (string) ($options['cachedToken'] ?? '');
			$this->tokenExpiresAt = (int) ($options['cachedTokenExpiresAt'] ?? 0);
		}
		$this->tokenSaver = $options['tokenSaver'] ?? null;
		$this->transport = $options['transport'] ?? array(__CLASS__, 'curlTransport');
		$this->streamer = $options['streamer'] ?? array(__CLASS__, 'curlStream');
		$this->clock = $options['clock'] ?? function () {
			return microtime(true);
		};
		$this->sleeper = $options['sleeper'] ?? function ($seconds) {
			if ($seconds > 0) {
				usleep((int) round($seconds * 1000000));
			}
		};
		if (isset($options['lowWatermark'])) {
			$this->lowWatermark = (int) $options['lowWatermark'];
		}
		if (isset($options['timeout'])) {
			$this->timeout = (int) $options['timeout'];
		}
	}

	/**
	 * Normalize a shop domain. Only <name>.myshopify.com is accepted (the token is sent there).
	 *
	 * @param  string $shop Raw input
	 * @return string       Normalized domain, or '' if invalid
	 */
	public static function normalizeShopDomain($shop)
	{
		$shop = strtolower(trim((string) $shop));
		$shop = preg_replace('#^https?://#', '', $shop);
		$shop = rtrim((string) $shop, '/');
		if ($shop !== '' && strpos($shop, '.') === false) {
			$shop .= '.myshopify.com';
		}
		if (!preg_match('/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/', $shop)) {
			return '';
		}
		return $shop;
	}

	/**
	 * Return the shop domain in use
	 *
	 * @return string
	 */
	public function getShop()
	{
		return $this->shop;
	}

	/**
	 * Return the GraphQL endpoint URL
	 *
	 * @return string
	 */
	public function getEndpoint()
	{
		return 'https://'.$this->shop.'/admin/api/'.$this->apiVersion.'/graphql.json';
	}

	/**
	 * Return the cached access token (client credentials mode) and its expiry
	 *
	 * @return array{token:string,expiresAt:int}
	 */
	public function getTokenState()
	{
		return array('token' => $this->accessToken, 'expiresAt' => $this->tokenExpiresAt);
	}

	/**
	 * Run a GraphQL query or mutation.
	 *
	 * @param  string                $query     GraphQL document
	 * @param  array<string,mixed>   $variables Variables
	 * @return array{ok:bool,data:?array<string,mixed>,errors:array<mixed>,userErrors:array<mixed>,cost:?array<string,mixed>,status:int,error:string,retries:int}
	 */
	public function graphql($query, array $variables = array())
	{
		$result = $this->emptyResult();

		if ($this->shop === '') {
			return $this->fail($result, 'Invalid shop domain, expected <name>.myshopify.com');
		}
		if ($this->apiVersion === '') {
			return $this->fail($result, 'API version is empty');
		}

		$attempt = 0;
		$authRetried = false;
		while (true) {
			$token = $this->getToken($result);
			if ($token === '') {
				return $this->finalize($result);
			}

			$payload = array('query' => $query);
			if (!empty($variables)) {
				$payload['variables'] = $variables;
			}
			$response = call_user_func(
				$this->transport,
				'POST',
				$this->getEndpoint(),
				array(
					'Content-Type: application/json',
					'Accept: application/json',
					'X-Shopify-Access-Token: '.$token,
				),
				json_encode($payload),
				$this->timeout
			);
			$result['status'] = (int) ($response['status'] ?? 0);

			if (!empty($response['error']) && $result['status'] === 0) {
				return $this->fail($result, 'HTTP transport error: '.$response['error']);
			}

			// HTTP 429: wait Retry-After then retry
			if ($result['status'] === 429) {
				if ($attempt >= self::MAX_THROTTLE_RETRIES) {
					return $this->fail($result, 'Shopify rate limit (HTTP 429) after '.$attempt.' retries');
				}
				$attempt++;
				$result['retries'] = $attempt;
				$wait = (float) ($response['headers']['retry-after'] ?? 2);
				call_user_func($this->sleeper, max(0.5, $wait));
				continue;
			}

			// Token rejected: in client credentials mode drop the cached token and retry once
			if ($result['status'] === 401 && $this->authMode === self::AUTH_CLIENT_CREDENTIALS && !$authRetried) {
				$authRetried = true;
				$this->accessToken = '';
				$this->tokenExpiresAt = 0;
				continue;
			}

			$body = json_decode((string) ($response['body'] ?? ''), true);
			if (!is_array($body)) {
				if ($result['status'] >= 400 || $result['status'] === 0) {
					return $this->fail($result, 'HTTP '.$result['status'].' from Shopify: '.substr(trim((string) ($response['body'] ?? '')), 0, 200));
				}
				return $this->fail($result, 'Response is not valid JSON');
			}

			$result['errors'] = array();
			if (isset($body['errors'])) {
				$result['errors'] = $this->normalizeErrors($body['errors']);
			}
			$result['data'] = (isset($body['data']) && is_array($body['data'])) ? $body['data'] : null;
			$result['cost'] = $body['extensions']['cost'] ?? null;

			// THROTTLED: sleep long enough for the bucket to refill, then retry
			if ($this->hasErrorCode($result['errors'], 'THROTTLED')) {
				if ($attempt >= self::MAX_THROTTLE_RETRIES) {
					$result['error'] = '';
					return $this->fail($result, 'Shopify query throttled after '.$attempt.' retries');
				}
				$attempt++;
				$result['retries'] = $attempt;
				call_user_func($this->sleeper, $this->throttleWait($result['cost'], true));
				continue;
			}

			// Bucket nearly empty: sleep before the next call so it does not get throttled
			if (is_array($result['cost'])) {
				$wait = $this->throttleWait($result['cost'], false);
				if ($wait > 0) {
					call_user_func($this->sleeper, $wait);
				}
			}

			if ($result['status'] >= 400 && empty($result['errors'])) {
				$result['errors'][] = array('message' => 'HTTP '.$result['status'].' from Shopify', 'extensions' => array());
			}

			$result['userErrors'] = $this->collectUserErrors($result['data']);
			return $this->finalize($result);
		}
	}

	/**
	 * Seconds to sleep given a cost block.
	 *
	 * @param  array<string,mixed>|null $cost    extensions.cost
	 * @param  bool                     $throttled True when the call was just refused
	 * @return float
	 */
	private function throttleWait($cost, $throttled)
	{
		$status = is_array($cost) ? ($cost['throttleStatus'] ?? array()) : array();
		$rate = (float) ($status['restoreRate'] ?? 50);
		if ($rate <= 0) {
			$rate = 50;
		}
		$available = (float) ($status['currentlyAvailable'] ?? 0);
		if ($throttled) {
			$need = (float) ($cost['requestedQueryCost'] ?? 0);
			$need = max($need, (float) $this->lowWatermark);
			return max(1.0, ($need - $available) / $rate);
		}
		if (!isset($status['currentlyAvailable'])) {
			return 0.0;
		}
		$max = (float) ($status['maximumAvailable'] ?? 0);
		$target = ($max > 0) ? min((float) $this->lowWatermark, $max) : (float) $this->lowWatermark;
		if ($available >= $target) {
			return 0.0;
		}
		return ($target - $available) / $rate;
	}

	/**
	 * Return a usable access token, fetching or refreshing it when needed.
	 *
	 * @param  array<string,mixed> $result Result being built (receives errors)
	 * @return string                      Token, '' on failure (error set in $result)
	 */
	private function getToken(array &$result)
	{
		if ($this->authMode === self::AUTH_TOKEN) {
			if ($this->accessToken === '') {
				$result = $this->fail($result, 'Admin API access token is empty');
			}
			return $this->accessToken;
		}

		$now = (int) call_user_func($this->clock);
		if ($this->accessToken !== '' && $this->tokenExpiresAt > $now + self::TOKEN_REFRESH_MARGIN) {
			return $this->accessToken;
		}
		if ($this->clientId === '' || $this->clientSecret === '') {
			$result = $this->fail($result, 'Client ID or client secret is empty');
			return '';
		}

		$response = call_user_func(
			$this->transport,
			'POST',
			'https://'.$this->shop.'/admin/oauth/access_token',
			array('Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'),
			http_build_query(array(
				'grant_type' => 'client_credentials',
				'client_id' => $this->clientId,
				'client_secret' => $this->clientSecret,
			)),
			$this->timeout
		);
		$status = (int) ($response['status'] ?? 0);
		$result['status'] = $status;
		$body = json_decode((string) ($response['body'] ?? ''), true);
		if ($status !== 200 || !is_array($body) || empty($body['access_token'])) {
			$detail = !empty($response['error']) ? $response['error'] : '';
			if (is_array($body)) {
				$detail = (string) ($body['error_description'] ?? $body['error'] ?? $detail);
			}
			$result = $this->fail($result, 'Token request failed (HTTP '.$status.')'.($detail !== '' ? ': '.$detail : ''));
			return '';
		}

		$this->accessToken = (string) $body['access_token'];
		$this->tokenExpiresAt = $now + (int) ($body['expires_in'] ?? 86399);
		if (is_callable($this->tokenSaver)) {
			call_user_func($this->tokenSaver, $this->accessToken, $this->tokenExpiresAt);
		}
		return $this->accessToken;
	}

	/**
	 * Start a bulk query operation.
	 *
	 * @param  string $innerQuery The GraphQL query run by the bulk operation (connection fields, no pagination args)
	 * @return array{ok:bool,id:string,status:string,result:array<string,mixed>}
	 */
	public function startBulkQuery($innerQuery)
	{
		$result = $this->graphql(
			'mutation DoliShopifyBulkRun($query: String!) { bulkOperationRunQuery(query: $query) { bulkOperation { id status } userErrors { field message code } } }',
			array('query' => $innerQuery)
		);
		$op = $result['data']['bulkOperationRunQuery']['bulkOperation'] ?? null;
		$ok = $result['ok'] && is_array($op) && !empty($op['id']);
		return array(
			'ok' => $ok,
			'id' => $ok ? (string) $op['id'] : '',
			'status' => $ok ? (string) $op['status'] : '',
			'result' => $result,
		);
	}

	/**
	 * Read the state of a bulk operation.
	 *
	 * @param  string $id Bulk operation GID
	 * @return array{ok:bool,operation:?array<string,mixed>,result:array<string,mixed>}
	 */
	public function getBulkOperation($id)
	{
		$result = $this->graphql(
			'query DoliShopifyBulkStatus($id: ID!) { bulkOperation(id: $id) { id status errorCode createdAt completedAt objectCount rootObjectCount fileSize url partialDataUrl } }',
			array('id' => $id)
		);
		$op = $result['data']['bulkOperation'] ?? null;
		return array('ok' => $result['ok'] && is_array($op), 'operation' => is_array($op) ? $op : null, 'result' => $result);
	}

	/**
	 * Poll a bulk operation until it leaves CREATED/RUNNING (or the timeout is reached).
	 *
	 * @param  string $id             Bulk operation GID
	 * @param  int    $timeoutSeconds Give up after this time (operation keeps running at Shopify)
	 * @param  float  $intervalSecs   Seconds between polls
	 * @return array{ok:bool,status:string,url:string,operation:?array<string,mixed>,error:string,timedOut:bool}
	 */
	public function waitForBulkOperation($id, $timeoutSeconds = 600, $intervalSecs = 3.0)
	{
		$start = (float) call_user_func($this->clock);
		while (true) {
			$state = $this->getBulkOperation($id);
			if (!$state['ok']) {
				return array('ok' => false, 'status' => '', 'url' => '', 'operation' => null, 'error' => $state['result']['error'] ?: 'Bulk operation not found', 'timedOut' => false);
			}
			$op = $state['operation'];
			$status = (string) $op['status'];
			if ($status === 'COMPLETED') {
				return array('ok' => true, 'status' => $status, 'url' => (string) ($op['url'] ?? ''), 'operation' => $op, 'error' => '', 'timedOut' => false);
			}
			if (!in_array($status, array('CREATED', 'RUNNING'), true)) {
				return array('ok' => false, 'status' => $status, 'url' => (string) ($op['partialDataUrl'] ?? ''), 'operation' => $op, 'error' => 'Bulk operation '.$status.(empty($op['errorCode']) ? '' : ' ('.$op['errorCode'].')'), 'timedOut' => false);
			}
			if ((float) call_user_func($this->clock) - $start >= $timeoutSeconds) {
				return array('ok' => false, 'status' => $status, 'url' => '', 'operation' => $op, 'error' => 'Bulk operation still '.$status.' after '.$timeoutSeconds.'s', 'timedOut' => true);
			}
			call_user_func($this->sleeper, $intervalSecs);
		}
	}

	/**
	 * Download a bulk result file and stream-parse it line by line (JSONL). Memory stays flat.
	 * Each decoded line is passed to $onRow. Child rows carry "__parentId".
	 *
	 * @param  string                    $url   Result URL (signed, no auth header is sent)
	 * @param  callable(array<mixed>):void $onRow Called once per JSON line
	 * @return array{ok:bool,rows:int,error:string}
	 */
	public function streamBulkResult($url, callable $onRow)
	{
		if (!preg_match('#^https://#i', (string) $url)) {
			return array('ok' => false, 'rows' => 0, 'error' => 'Bulk result URL is missing or not https');
		}
		$rows = 0;
		$bad = 0;
		$buffer = '';
		$handleLine = function ($line) use (&$rows, &$bad, $onRow) {
			$line = trim($line);
			if ($line === '') {
				return;
			}
			$row = json_decode($line, true);
			if (!is_array($row)) {
				$bad++;
				return;
			}
			$rows++;
			$onRow($row);
		};
		$onChunk = function ($chunk) use (&$buffer, $handleLine) {
			$buffer .= $chunk;
			while (($pos = strpos($buffer, "\n")) !== false) {
				$line = substr($buffer, 0, $pos);
				$buffer = (string) substr($buffer, $pos + 1);
				$handleLine($line);
			}
		};

		$response = call_user_func($this->streamer, $url, $onChunk);
		$handleLine($buffer);

		if ((int) $response['status'] !== 200) {
			return array('ok' => false, 'rows' => $rows, 'error' => 'Download failed (HTTP '.(int) $response['status'].')'.(empty($response['error']) ? '' : ': '.$response['error']));
		}
		if ($bad > 0) {
			return array('ok' => false, 'rows' => $rows, 'error' => $bad.' invalid JSONL line(s) skipped');
		}
		return array('ok' => true, 'rows' => $rows, 'error' => '');
	}

	/**
	 * Convenience: start, wait and stream a bulk query.
	 *
	 * @param  string                    $innerQuery     Bulk query
	 * @param  callable(array<mixed>):void $onRow        Row callback
	 * @param  int                       $timeoutSeconds Wait limit
	 * @return array{ok:bool,rows:int,error:string,operationId:string}
	 */
	public function runBulkQuery($innerQuery, callable $onRow, $timeoutSeconds = 600)
	{
		$start = $this->startBulkQuery($innerQuery);
		if (!$start['ok']) {
			return array('ok' => false, 'rows' => 0, 'error' => $start['result']['error'] ?: 'Bulk operation not started', 'operationId' => '');
		}
		$done = $this->waitForBulkOperation($start['id'], $timeoutSeconds);
		if (!$done['ok']) {
			return array('ok' => false, 'rows' => 0, 'error' => $done['error'], 'operationId' => $start['id']);
		}
		if ($done['url'] === '') {
			// COMPLETED with no url = the query matched no object
			return array('ok' => true, 'rows' => 0, 'error' => '', 'operationId' => $start['id']);
		}
		$stream = $this->streamBulkResult($done['url'], $onRow);
		$stream['operationId'] = $start['id'];
		return $stream;
	}

	/**
	 * Flatten every non-empty "userErrors" list found in $data.
	 *
	 * @param  mixed  $data Data member
	 * @param  string $path Current path
	 * @return array<int,array<string,mixed>>
	 */
	private function collectUserErrors($data, $path = '')
	{
		$found = array();
		if (!is_array($data)) {
			return $found;
		}
		foreach ($data as $key => $value) {
			if ($key === 'userErrors' && is_array($value)) {
				foreach ($value as $err) {
					$err = is_array($err) ? $err : array('message' => (string) $err);
					$err['path'] = $path;
					$found[] = $err;
				}
			} elseif (is_array($value)) {
				$found = array_merge($found, $this->collectUserErrors($value, $path === '' ? (string) $key : $path.'.'.$key));
			}
		}
		return $found;
	}

	/**
	 * @param  mixed $errors Raw "errors" member (list of objects, or a string for some HTTP errors)
	 * @return array<int,array<string,mixed>>
	 */
	private function normalizeErrors($errors)
	{
		if (is_string($errors)) {
			return array(array('message' => $errors, 'extensions' => array()));
		}
		$out = array();
		foreach ((array) $errors as $err) {
			$out[] = is_array($err) ? $err : array('message' => (string) $err, 'extensions' => array());
		}
		return $out;
	}

	/**
	 * @param  array<int,array<string,mixed>> $errors Errors
	 * @param  string                         $code   Code to look for in extensions.code
	 * @return bool
	 */
	private function hasErrorCode(array $errors, $code)
	{
		foreach ($errors as $err) {
			if (($err['extensions']['code'] ?? '') === $code) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function emptyResult()
	{
		return array('ok' => false, 'data' => null, 'errors' => array(), 'userErrors' => array(), 'cost' => null, 'status' => 0, 'error' => '', 'retries' => 0);
	}

	/**
	 * @param  array<string,mixed> $result  Result
	 * @param  string              $message Message
	 * @return array<string,mixed>
	 */
	private function fail(array $result, $message)
	{
		$result['errors'][] = array('message' => $message, 'extensions' => array());
		$result['error'] = $message;
		$this->lastError = $message;
		return $result;
	}

	/**
	 * Set ok and the summary error from what the result holds.
	 *
	 * @param  array<string,mixed> $result Result
	 * @return array<string,mixed>
	 */
	private function finalize(array $result)
	{
		$result['ok'] = empty($result['errors']) && empty($result['userErrors']) && is_array($result['data']);
		if (!$result['ok'] && $result['error'] === '') {
			if (!empty($result['errors'])) {
				$result['error'] = (string) ($result['errors'][0]['message'] ?? 'GraphQL error');
			} elseif (!empty($result['userErrors'])) {
				$first = $result['userErrors'][0];
				$result['error'] = (string) ($first['message'] ?? 'userError').(empty($first['path']) ? '' : ' ('.$first['path'].')');
			} else {
				$result['error'] = 'Response holds no data';
			}
		}
		$this->lastError = $result['error'];
		return $result;
	}

	/**
	 * Default HTTP transport (curl).
	 *
	 * @param  string        $method  HTTP method
	 * @param  string        $url     URL
	 * @param  array<string> $headers Header lines
	 * @param  string|null   $body    Body
	 * @param  int           $timeout Timeout in seconds
	 * @return array{status:int,headers:array<string,string>,body:string,error:string}
	 */
	public static function curlTransport($method, $url, array $headers, $body, $timeout)
	{
		$respHeaders = array();
		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_POSTFIELDS => $body,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => $timeout,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
				$parts = explode(':', $line, 2);
				if (count($parts) === 2) {
					$respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
				}
				return strlen($line);
			},
		));
		$response = curl_exec($ch);
		$error = ($response === false) ? curl_error($ch) : '';
		$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		curl_close($ch);
		return array('status' => $status, 'headers' => $respHeaders, 'body' => ($response === false) ? '' : (string) $response, 'error' => $error);
	}

	/**
	 * Default streaming download (curl). Chunks go to $onChunk as they arrive; nothing is buffered here.
	 *
	 * @param  string   $url     URL
	 * @param  callable $onChunk Receives each chunk of body bytes
	 * @return array{status:int,error:string}
	 */
	public static function curlStream($url, callable $onChunk)
	{
		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_RETURNTRANSFER => false,
			CURLOPT_TIMEOUT => 1800,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_MAXREDIRS => 3,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_WRITEFUNCTION => function ($ch, $data) use ($onChunk) {
				// Only feed a successful response to the parser
				if ((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200) {
					$onChunk($data);
				}
				return strlen($data);
			},
		));
		$ok = curl_exec($ch);
		$error = ($ok === false) ? curl_error($ch) : '';
		$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		curl_close($ch);
		return array('status' => $status, 'error' => $error);
	}
}
