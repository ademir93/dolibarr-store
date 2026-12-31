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
 * \file    htdocs/custom/dolishopify/core/triggers/interface_96_modDoliShopify_DoliShopifyDirty.class.php
 * \ingroup dolishopify
 * \brief   Sets the dirty flags of the Shopify links when products, stock or categories change.
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';
dol_include_once('/dolishopify/class/dolishopifydirty.class.php');

/**
 * Trigger forwarding product, stock and category events to DoliShopifyDirty.
 *
 * The class name is derived from the file name by the loader: "Interface".ucfirst(third segment).
 */
class InterfaceDoliShopifyDirty extends DolibarrTriggers
{
	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;

		$this->name = preg_replace('/^Interface/i', '', get_class($this));
		$this->family = "interface";
		$this->description = "Flags Dolibarr changes to push to Shopify.";
		$this->version = self::VERSIONS['prod'];
		$this->picto = 'stock';
	}

	/**
	 * @param  string       $action Event code
	 * @param  CommonObject $object Object of the event
	 * @param  User         $user   User
	 * @param  Translate    $langs  Translation handler
	 * @param  Conf         $conf   Configuration
	 * @return int<-1,1>            0 if no action, >0 if OK
	 */
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
		if (!isModEnabled('dolishopify') || DoliShopifySync::$inSync) {
			return 0;
		}
		$dirty = new DoliShopifyDirty($this->db, new ShopifyLink($this->db));
		return $dirty->handle($action, $object) > 0 ? 1 : 0;
	}
}
