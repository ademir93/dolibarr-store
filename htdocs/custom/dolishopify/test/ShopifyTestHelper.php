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
 * \file    htdocs/custom/dolishopify/test/ShopifyTestHelper.php
 * \ingroup dolishopify
 * \brief   Fake HTTP layer for the Doli-Shopify tests. No network, no real sleep, a manual clock.
 */

require_once dirname(__FILE__).'/../class/shopifyclient.class.php';
require_once dirname(__FILE__).'/../class/dolishopifyconnection.class.php';
require_once dirname(__FILE__).'/../class/shopifylink.class.php';

/**
 * Scripted HTTP transport. Responses are consumed in order; every request is recorded.
 */
class FakeShopifyHttp
{
	/** @var array<int,array<string,mixed>> */
	public $queue = array();
	/** @var array<int,array<string,mixed>> */
	public $requests = array();
	/** @var array<int,string> Chunks served by the stream transport */
	public $streamChunks = array();
	/** @var int */
	public $streamStatus = 200;
	/** @var float[] Seconds slept */
	public $sleeps = array();
	/** @var float Manual clock */
	public $now = 1000000.0;

	/**
	 * @param  array<string,mixed> $response status/body/headers/error
	 * @return self
	 */
	public function push(array $response)
	{
		$this->queue[] = $response;
		return $this;
	}

	/**
	 * @param  int                 $status HTTP status
	 * @param  array<string,mixed> $body   JSON body
	 * @return self
	 */
	public function pushJson($status, array $body)
	{
		return $this->push(array('status' => $status, 'body' => json_encode($body)));
	}

	/**
	 * @return array<string,mixed>
	 */
	public function transport()
	{
		return array($this, 'handle');
	}

	/**
	 * Transport callable.
	 *
	 * @param  string        $method  Method
	 * @param  string        $url     URL
	 * @param  array<string> $headers Headers
	 * @param  string|null   $body    Body
	 * @param  int           $timeout Timeout
	 * @return array<string,mixed>
	 */
	public function handle($method, $url, array $headers, $body, $timeout)
	{
		$this->requests[] = array('method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body);
		if (empty($this->queue)) {
			throw new RuntimeException('Fake HTTP queue is empty for '.$url);
		}
		$r = array_shift($this->queue);
		return array('status' => $r['status'], 'headers' => $r['headers'] ?? array(), 'body' => $r['body'] ?? '', 'error' => $r['error'] ?? '');
	}

	/**
	 * Stream callable.
	 *
	 * @param  string   $url     URL
	 * @param  callable $onChunk Chunk callback
	 * @return array<string,mixed>
	 */
	public function stream($url, callable $onChunk)
	{
		$this->requests[] = array('method' => 'GET', 'url' => $url, 'headers' => array(), 'body' => null);
		if ($this->streamStatus === 200) {
			foreach ($this->streamChunks as $chunk) {
				$onChunk($chunk);
			}
		}
		return array('status' => $this->streamStatus, 'error' => '');
	}

	/**
	 * Build a client wired to this fake.
	 *
	 * @param  string              $mode    Auth mode
	 * @param  array<string,mixed> $options Extra options
	 * @return ShopifyClient
	 */
	public function client($mode = ShopifyClient::AUTH_TOKEN, array $options = array())
	{
		$self = $this;
		return new ShopifyClient('demo-shop', '2026-07', $mode, array_merge(array(
			'accessToken' => 'shpat_test',
			'clientId' => 'cid',
			'clientSecret' => 'csecret',
			'transport' => $this->transport(),
			'streamer' => array($this, 'stream'),
			'clock' => function () use ($self) {
				return $self->now;
			},
			'sleeper' => function ($seconds) use ($self) {
				$self->sleeps[] = $seconds;
				$self->now += $seconds;
			},
		), $options));
	}
}

/**
 * Connection service with in-memory settings and warehouses instead of the database.
 */
class InMemoryShopifyConnection extends DoliShopifyConnection
{
	/** @var array<string,string> */
	public $settings = array();
	/** @var array<int,string> id => label */
	public $warehouses = array();
	/** @var int */
	public $createCalls = 0;
	/** @var string */
	public $mainCurrency = 'EUR';

	public function __construct()
	{
		parent::__construct(null);
	}

	protected function getSetting($name, $default = '')
	{
		return isset($this->settings[$name]) ? $this->settings[$name] : $default;
	}

	protected function setSetting($name, $value)
	{
		$this->settings[$name] = $value;
		return true;
	}

	protected function getSecret($name)
	{
		return $this->getSetting($name, '');
	}

	protected function setSecret($name, $value)
	{
		return $this->setSetting($name, $value);
	}

	protected function getMainCurrency()
	{
		return $this->mainCurrency;
	}

	protected function warehouseExists($id)
	{
		return isset($this->warehouses[$id]);
	}

	protected function findWarehouseByLabel($label)
	{
		$id = array_search($label, $this->warehouses, true);
		return $id === false ? 0 : (int) $id;
	}

	protected function createWarehouse($label)
	{
		$this->createCalls++;
		$id = count($this->warehouses) + 1;
		$this->warehouses[$id] = $label;
		return $id;
	}
}

/**
 * In-memory link store.
 */
class InMemoryShopifyLink extends ShopifyLink
{
	/** @var array<int,array<string,mixed>> */
	public $rows = array();
	/** @var int */
	private $seq = 0;

	public function __construct()
	{
	}

	public function fetchByObject($type, $fkObject)
	{
		foreach ($this->rows as $r) {
			if ($r['object_type'] === $type && (int) $r['fk_object'] === (int) $fkObject) {
				return $r;
			}
		}
		return null;
	}

	public function fetchByGid($type, $gid)
	{
		foreach ($this->rows as $r) {
			if ($r['object_type'] === $type && $r['shopify_gid'] === $gid) {
				return $r;
			}
		}
		return null;
	}

	public function listByType($type)
	{
		return array_values(array_filter($this->rows, function ($r) use ($type) {
			return $r['object_type'] === $type;
		}));
	}

	public function create(array $data)
	{
		$data += array('dirty' => 0, 'dirty_fields' => 0, 'is_smart' => 0);
		$data['rowid'] = ++$this->seq;
		$this->rows[$data['rowid']] = $data;
		return $data['rowid'];
	}

	public function update($rowid, array $data)
	{
		$this->rows[$rowid] = $data + $this->rows[$rowid];
		return true;
	}

	public function delete($rowid)
	{
		unset($this->rows[$rowid]);
		return true;
	}

	public function setDirty($type, $fkObject, $mask)
	{
		$r = $this->fetchByObject($type, $fkObject);
		if (!$r) {
			return false;
		}
		$this->rows[$r['rowid']]['dirty'] = 1;
		$this->rows[$r['rowid']]['dirty_fields'] |= $mask;
		return true;
	}

	public function clearDirty($rowid, $mask = 7)
	{
		$this->rows[$rowid]['dirty_fields'] &= ~$mask;
		$this->rows[$rowid]['dirty'] = $this->rows[$rowid]['dirty_fields'] ? 1 : 0;
		return true;
	}

	public function listDirty($type = null, $mask = 0, $limit = 50)
	{
		$out = array();
		foreach ($this->rows as $r) {
			if ($r['dirty'] && ($type === null || $r['object_type'] === $type) && ($mask == 0 || ($r['dirty_fields'] & $mask))) {
				$out[] = $r;
			}
		}
		return array_slice($out, 0, $limit);
	}
}
