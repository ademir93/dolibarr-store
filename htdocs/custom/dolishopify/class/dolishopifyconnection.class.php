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
 * \file    htdocs/custom/dolishopify/class/dolishopifyconnection.class.php
 * \ingroup dolishopify
 * \brief   Settings access (encrypted secrets), client factory and the "Test connection" logic.
 *
 * The persistence and warehouse methods are protected so tests can replace them with
 * in-memory versions.
 */

require_once __DIR__.'/shopifyclient.class.php';

/**
 * Class DoliShopifyConnection
 */
class DoliShopifyConnection
{
	const DEFAULT_API_VERSION = '2026-07';

	const QUERY_CONNECTION = 'query DoliShopifyConnection { shop { name currencyCode taxesIncluded myshopifyDomain } locations(first: 50) { nodes { id name isActive } } }';

	/** Constants holding a secret. Stored with dolEncrypt, never printed back. */
	const SECRET_CONSTANTS = array('DOLISHOPIFY_ACCESS_TOKEN', 'DOLISHOPIFY_CLIENT_SECRET', 'DOLISHOPIFY_CC_TOKEN');

	/** @var DoliDB */
	protected $db;
	/** @var array<string,mixed> Options passed to ShopifyClient (transport, clock... for tests) */
	protected $clientOptions;
	/** @var string */
	public $error = '';

	/**
	 * Constructor
	 *
	 * @param DoliDB              $db            Database handler
	 * @param array<string,mixed> $clientOptions Extra ShopifyClient options (tests inject transport/sleeper/clock)
	 */
	public function __construct($db, array $clientOptions = array())
	{
		$this->db = $db;
		$this->clientOptions = $clientOptions;
	}

	/**
	 * Build a client from the stored settings.
	 *
	 * @return ShopifyClient
	 */
	public function buildClient()
	{
		$mode = $this->getSetting('DOLISHOPIFY_AUTH_MODE', ShopifyClient::AUTH_TOKEN);
		$options = $this->clientOptions;
		$options['accessToken'] = $this->getSecret('DOLISHOPIFY_ACCESS_TOKEN');
		$options['clientId'] = $this->getSetting('DOLISHOPIFY_CLIENT_ID', '');
		$options['clientSecret'] = $this->getSecret('DOLISHOPIFY_CLIENT_SECRET');
		$options['cachedToken'] = $this->getSecret('DOLISHOPIFY_CC_TOKEN');
		$options['cachedTokenExpiresAt'] = (int) $this->getSetting('DOLISHOPIFY_CC_TOKEN_EXPIRES', '0');
		$options['tokenSaver'] = function ($token, $expiresAt) {
			$this->setSecret('DOLISHOPIFY_CC_TOKEN', $token);
			$this->setSetting('DOLISHOPIFY_CC_TOKEN_EXPIRES', (string) $expiresAt);
		};
		return new ShopifyClient(
			$this->getSetting('DOLISHOPIFY_SHOP_DOMAIN', ''),
			$this->getSetting('DOLISHOPIFY_API_VERSION', self::DEFAULT_API_VERSION),
			$mode,
			$options
		);
	}

	/**
	 * Test the connection, store the shop name, and create the warehouse once.
	 *
	 * @param  ShopifyClient|null $client Client to use (default: built from settings)
	 * @return array{ok:bool,error:string,shopName:string,currency:string,taxesIncluded:bool,locations:array<int,array{id:string,name:string}>,warehouseId:int,warehouseCreated:bool,warnings:array<int,string>}
	 */
	public function testConnection($client = null)
	{
		$out = array(
			'ok' => false, 'error' => '', 'shopName' => '', 'currency' => '', 'taxesIncluded' => false,
			'locations' => array(), 'warehouseId' => 0, 'warehouseCreated' => false, 'warnings' => array(),
		);

		$client = $client ?: $this->buildClient();
		$result = $client->graphql(self::QUERY_CONNECTION);
		if (!$result['ok']) {
			$out['error'] = $result['error'];
			return $out;
		}

		$shop = $result['data']['shop'] ?? array();
		$out['shopName'] = (string) ($shop['name'] ?? '');
		$out['currency'] = (string) ($shop['currencyCode'] ?? '');
		$out['taxesIncluded'] = !empty($shop['taxesIncluded']);
		if ($out['shopName'] === '') {
			$out['error'] = 'Shop name missing in response';
			return $out;
		}
		foreach (($result['data']['locations']['nodes'] ?? array()) as $loc) {
			if (!empty($loc['isActive'])) {
				$out['locations'][] = array('id' => (string) $loc['id'], 'name' => (string) $loc['name']);
			}
		}

		$this->setSetting('DOLISHOPIFY_SHOP_NAME', $out['shopName']);
		$this->setSetting('DOLISHOPIFY_SHOP_CURRENCY', $out['currency']);
		$this->setSetting('DOLISHOPIFY_TAXES_INCLUDED', $out['taxesIncluded'] ? '1' : '0');
		$this->setSetting('DOLISHOPIFY_LOCATIONS', json_encode($out['locations']));

		// Only one location and none chosen: choose it. With several, the user picks.
		$chosen = $this->getSetting('DOLISHOPIFY_LOCATION_ID', '');
		$ids = array_column($out['locations'], 'id');
		if (count($out['locations']) === 1 && $chosen === '') {
			$this->setSetting('DOLISHOPIFY_LOCATION_ID', $out['locations'][0]['id']);
		} elseif ($chosen !== '' && !in_array($chosen, $ids, true)) {
			$out['warnings'][] = 'LocationNoLongerExists';
		}

		// Warehouse: created once. A stored id is trusted as long as the warehouse still exists.
		$warehouseId = (int) $this->getSetting('DOLISHOPIFY_WAREHOUSE_ID', '0');
		if ($warehouseId > 0) {
			if (!$this->warehouseExists($warehouseId)) {
				$out['warnings'][] = 'WarehouseMissing';
			}
		} else {
			$label = 'Shopify ('.$out['shopName'].')';
			$existing = $this->findWarehouseByLabel($label);
			if ($existing > 0) {
				$warehouseId = $existing;
			} else {
				$warehouseId = $this->createWarehouse($label);
				if ($warehouseId > 0) {
					$out['warehouseCreated'] = true;
				}
			}
			if ($warehouseId > 0) {
				$this->setSetting('DOLISHOPIFY_WAREHOUSE_ID', (string) $warehouseId);
			} else {
				$out['error'] = 'Warehouse creation failed: '.$this->error;
				return $out;
			}
		}
		$out['warehouseId'] = $warehouseId;

		if ($out['taxesIncluded']) {
			$out['warnings'][] = 'TaxesIncluded';
		}
		$mainCurrency = $this->getMainCurrency();
		if ($mainCurrency !== '' && $out['currency'] !== '' && strcasecmp($mainCurrency, $out['currency']) !== 0) {
			$out['warnings'][] = 'CurrencyMismatch';
		}

		$out['ok'] = true;
		return $out;
	}

	/**
	 * Read a setting.
	 *
	 * @param  string $name    Constant name
	 * @param  string $default Default value
	 * @return string
	 */
	protected function getSetting($name, $default = '')
	{
		return (string) getDolGlobalString($name, $default);
	}

	/**
	 * Write a setting.
	 *
	 * @param  string $name  Constant name
	 * @param  string $value Value
	 * @return bool
	 */
	protected function setSetting($name, $value)
	{
		global $conf;
		return dolibarr_set_const($this->db, $name, $value, 'chaine', 0, '', $conf->entity) > 0;
	}

	/**
	 * Read and decrypt a secret.
	 *
	 * @param  string $name Constant name
	 * @return string
	 */
	protected function getSecret($name)
	{
		$raw = $this->getSetting($name, '');
		return $raw === '' ? '' : (string) dolDecrypt($raw);
	}

	/**
	 * Encrypt and write a secret. An empty value removes it.
	 *
	 * @param  string $name  Constant name
	 * @param  string $value Clear value
	 * @return bool
	 */
	protected function setSecret($name, $value)
	{
		return $this->setSetting($name, $value === '' ? '' : dolEncrypt($value));
	}

	/**
	 * Public wrapper to save a secret from the setup page.
	 *
	 * @param  string $name  Constant name (must be in SECRET_CONSTANTS)
	 * @param  string $value Clear value
	 * @return bool
	 */
	public function saveSecret($name, $value)
	{
		if (!in_array($name, self::SECRET_CONSTANTS, true)) {
			return false;
		}
		return $this->setSecret($name, $value);
	}

	/**
	 * @return string Dolibarr main currency code
	 */
	protected function getMainCurrency()
	{
		return (string) getDolGlobalString('MAIN_MONNAIE');
	}

	/**
	 * @param  int $id Warehouse id
	 * @return bool
	 */
	protected function warehouseExists($id)
	{
		$sql = "SELECT rowid FROM ".$this->db->prefix()."entrepot WHERE rowid = ".((int) $id);
		$resql = $this->db->query($sql);
		return $resql && $this->db->num_rows($resql) > 0;
	}

	/**
	 * @param  string $label Warehouse label (stored in column ref)
	 * @return int           Id, 0 if none
	 */
	protected function findWarehouseByLabel($label)
	{
		global $conf;
		$sql = "SELECT rowid FROM ".$this->db->prefix()."entrepot";
		$sql .= " WHERE ref = '".$this->db->escape($label)."' AND entity = ".((int) $conf->entity);
		$resql = $this->db->query($sql);
		if ($resql && ($obj = $this->db->fetch_object($resql))) {
			return (int) $obj->rowid;
		}
		return 0;
	}

	/**
	 * @param  string $label Warehouse label
	 * @return int           New id, <= 0 on error ($this->error set)
	 */
	protected function createWarehouse($label)
	{
		global $user;
		require_once DOL_DOCUMENT_ROOT.'/product/stock/class/entrepot.class.php';
		$warehouse = new Entrepot($this->db);
		$warehouse->label = $label;
		$warehouse->statut = Entrepot::STATUS_OPEN_ALL;
		$id = $warehouse->create($user);
		if ($id <= 0) {
			$this->error = $warehouse->error ?: implode(', ', $warehouse->errors);
		}
		return (int) $id;
	}
}
