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
 * \file        htdocs/custom/dolishopify/class/dolishopifyschema.class.php
 * \ingroup     dolishopify
 * \brief       Creates the product extrafields the module needs.
 */

/**
 * Schema helper of the module.
 */
class DoliShopifySchema
{
	/**
	 * @var array<string,array{label:string,type:string,size:string}> Product extrafields, by name
	 */
	public static $extrafields = array(
		'shopify_vendor'    => array('label' => 'ShopifyVendor', 'type' => 'varchar', 'size' => '255'),
		'shopify_type'      => array('label' => 'ShopifyProductType', 'type' => 'varchar', 'size' => '255'),
		'shopify_tags'      => array('label' => 'ShopifyTags', 'type' => 'varchar', 'size' => '1024'),
		'shopify_handle'    => array('label' => 'ShopifyHandle', 'type' => 'varchar', 'size' => '255'),
		'shopify_seo_title' => array('label' => 'ShopifySeoTitle', 'type' => 'varchar', 'size' => '255'),
		'shopify_seo_desc'  => array('label' => 'ShopifySeoDesc', 'type' => 'text', 'size' => ''),
	);

	/**
	 * @var DoliDB Database handler
	 */
	public $db;

	/**
	 * @var string Error message of the last failed call
	 */
	public $error = '';

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	/**
	 * Create the product extrafields that do not exist yet. Idempotent.
	 *
	 * @return int 1 if all exist, -1 on error (see $this->error)
	 */
	public function ensureExtrafields()
	{
		include_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($this->db);

		$pos = 100;
		foreach (self::$extrafields as $name => $def) {
			$pos++;
			if ($this->extrafieldExists('product', $name)) {
				continue;
			}
			$result = $extrafields->addExtraField(
				$name,
				$def['label'],
				$def['type'],
				$pos,
				$def['size'],
				'product',
				0,
				0,
				'',
				'',
				1,
				'',
				'1',
				'',
				'',
				'',
				'dolishopify@dolishopify',
				'isModEnabled("dolishopify")'
			);
			if ($result < 0) {
				$this->error = $extrafields->error;
				return -1;
			}
		}

		return 1;
	}

	/**
	 * Tell whether an extrafield exists.
	 *
	 * @param  string $elementtype Element type
	 * @param  string $name        Attribute name
	 * @return bool
	 */
	protected function extrafieldExists($elementtype, $name)
	{
		$sql = "SELECT rowid FROM ".$this->db->prefix()."extrafields";
		$sql .= " WHERE elementtype = '".$this->db->escape($elementtype)."' AND name = '".$this->db->escape($name)."'";

		$resql = $this->db->query($sql);

		return $resql && $this->db->num_rows($resql) > 0;
	}
}
