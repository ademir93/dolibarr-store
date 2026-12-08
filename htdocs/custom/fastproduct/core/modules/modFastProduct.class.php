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
 * \defgroup   fastproduct     Module FastProduct
 * \brief      Fast Product module descriptor.
 *
 * \file        htdocs/custom/fastproduct/core/modules/modFastProduct.class.php
 * \ingroup     fastproduct
 * \brief       Description and activation file for module FastProduct
 */
include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';


/**
 * Description and activation class for module FastProduct
 */
class modFastProduct extends DolibarrModules
{
	/**
	 * Constructor. Define names, constants, directories, boxes, permissions
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $conf, $langs;

		$this->db = $db;

		// Id for module (must be unique). MyStore uses 500100, nopCommerce uses 500200.
		$this->numero = 500300;

		// Key text used to identify module (for permissions, menus, etc...)
		$this->rights_class = 'fastproduct';

		// Family: 'base', 'crm', 'financial', 'hr', 'projects', 'products', 'ecm', 'technic', 'interface', 'other'
		$this->family = "products";

		// Module position in the family on 2 digits ('01', '10', '20', ...)
		$this->module_position = '90';

		// Module label (no space allowed), used if translation string 'ModuleFastProductName' not found
		$this->name = preg_replace('/^mod/i', '', get_class($this));

		// Module description, used if translation string 'ModuleFastProductDesc' not found
		$this->description = "ModuleFastProductDesc";
		$this->descriptionlong = "ModuleFastProductDesc";

		// Author
		$this->editor_name = 'Demir Agovic';
		$this->editor_url = '';

		// Possible values: 'development', 'experimental', 'dolibarr', or a version string like 'x.y.z'
		$this->version = '1.0';

		// Key used in llx_const table to save module status enabled/disabled
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);

		$this->picto = 'product';

		// Define features supported by module
		// The 'leftblock' hook keeps the Quick Create menu entry right after Statistics.
		// The 'productservicelist' hook adds the Quick Edit column to the product list.
		$this->module_parts = array(
			'hooks' => array('leftblock', 'productservicelist'),
		);

		// Data directories to create when module is enabled
		$this->dirs = array();

		// Config pages
		$this->config_page_url = array();

		// Dependencies. Barcode, stock and variants are optional and checked at runtime.
		$this->hidden = getDolGlobalInt('MODULE_FASTPRODUCT_DISABLED');
		$this->depends = array('modProduct');
		$this->requiredby = array();
		$this->conflictwith = array();

		// Language file
		$this->langfiles = array("fastproduct@fastproduct");

		// Prerequisites
		$this->phpmin = array(7, 2);
		$this->need_dolibarr_version = array(19, -3);
		$this->need_javascript_ajax = 0;

		// Messages at activation
		$this->warnings_activation = array();
		$this->warnings_activation_ext = array();

		// Constants
		$this->const = array();

		if (!isModEnabled("fastproduct")) {
			$conf->fastproduct = new stdClass();
			$conf->fastproduct->enabled = 0;
		}

		// Tabs
		$this->tabs = array();

		// Dictionaries
		$this->dictionaries = array();

		// Boxes/Widgets
		$this->boxes = array();

		// Cronjobs
		$this->cronjobs = array();

		// Permissions. None of its own: the module relies on product->creer.
		$this->rights = array();

		// Main menu entries
		$this->menu = array();
		$r = 0;

		$this->menu[$r++] = array(
			'fk_menu'  => 'fk_mainmenu=products,fk_leftmenu=product',
			'type'     => 'left',
			'titre'    => 'QuickCreate',
			'mainmenu' => 'products',
			'leftmenu' => 'fastproduct',
			'url'      => '/fastproduct/quickcreate.php',
			'langs'    => 'fastproduct@fastproduct',
			'position' => 1000 + $r,
			// The right is also tested here: with 'perms' alone the entry is greyed out, not hidden.
			'enabled'  => "isModEnabled('fastproduct') && isModEnabled('product') && \$user->hasRight('product', 'creer')",
			'perms'    => '$user->hasRight("product", "creer")',
			'target'   => '',
			'user'     => 0,
		);
	}

	/**
	 * Function called when module is enabled.
	 *
	 * @param  string       $options    Options when enabling module ('', 'noboxes')
	 * @return int<-1,1>                1 if OK, <=0 if KO
	 */
	public function init($options = '')
	{
		$this->remove($options);

		$sql = array();

		return $this->_init($sql, $options);
	}

	/**
	 * Function called when module is disabled.
	 *
	 * @param  string   $options    Options when disabling module ('', 'noboxes')
	 * @return int<-1,1>            1 if OK, <=0 if KO
	 */
	public function remove($options = '')
	{
		$sql = array();
		return $this->_remove($sql, $options);
	}
}
