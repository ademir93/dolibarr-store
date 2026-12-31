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
 * \defgroup   dolishopify     Module DoliShopify
 * \brief      Doli-Shopify module descriptor.
 *
 * \file        htdocs/custom/dolishopify/core/modules/modDoliShopify.class.php
 * \ingroup     dolishopify
 * \brief       Description and activation file for module DoliShopify
 */
include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 * Description and activation class for module DoliShopify
 */
class modDoliShopify extends DolibarrModules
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

		// Id for module (must be unique). MyStore 500100, nopCommerce 500200, FastProduct 500300.
		$this->numero = 500400;

		// Key text used to identify module (for permissions, menus, etc...)
		$this->rights_class = 'dolishopify';

		$this->family = "interface";
		$this->module_position = '91';

		// Module label (no space allowed)
		$this->name = preg_replace('/^mod/i', '', get_class($this));

		$this->description = "DoliShopifyDescription";
		$this->descriptionlong = "DoliShopifyDescriptionLong";

		$this->editor_name = 'Demir Agovic';
		$this->editor_url = '';

		$this->version = '0.1';

		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);

		$this->picto = 'stock';

		$this->module_parts = array(
			'triggers' => 1,
			'hooks'    => array(),
		);

		// Data directories to create when module is enabled
		$this->dirs = array();

		// Config pages
		$this->config_page_url = array("setup.php@dolishopify");

		// Dependencies
		$this->hidden = getDolGlobalInt('MODULE_DOLISHOPIFY_DISABLED');
		$this->depends = array('modProduct', 'modStock', 'modCategorie', 'modVariants');
		$this->requiredby = array();
		$this->conflictwith = array();

		// Language file
		$this->langfiles = array("dolishopify@dolishopify");

		// Prerequisites
		$this->phpmin = array(7, 4);
		$this->need_dolibarr_version = array(19, -3);
		$this->need_javascript_ajax = 0;

		$this->warnings_activation = array();
		$this->warnings_activation_ext = array();

		// Constants
		$this->const = array();

		if (!isModEnabled("dolishopify")) {
			$conf->dolishopify = new stdClass();
			$conf->dolishopify->enabled = 0;
		}

		$this->tabs = array();
		$this->dictionaries = array();
		$this->boxes = array();

		// Cronjobs: the two-way delta sync, every minute
		$this->cronjobs = array(
			0 => array(
				'label'         => 'DoliShopifyCronSync',
				'jobtype'       => 'method',
				'class'         => '/dolishopify/class/dolishopifycron.class.php',
				'objectname'    => 'DoliShopifyCron',
				'method'        => 'runSync',
				'parameters'    => '',
				'comment'       => 'DoliShopifyCronSyncComment',
				'frequency'     => 1,
				'unitfrequency' => 60,
				'status'        => 1,
				'test'          => 'isModEnabled("dolishopify") && isModEnabled("stock") && isModEnabled("categorie")',
				'priority'      => 50,
			),
		);

		// Permissions
		$this->rights = array();
		$r = 0;

		$r++;
		$this->rights[$r][0] = 500401;
		$this->rights[$r][1] = 'Read the Shopify sync log';
		$this->rights[$r][2] = 'r';
		$this->rights[$r][3] = 0;
		$this->rights[$r][4] = 'log';
		$this->rights[$r][5] = 'read';

		$r++;
		$this->rights[$r][0] = 500402;
		$this->rights[$r][1] = 'Configure Shopify sync and run manual sync';
		$this->rights[$r][2] = 'w';
		$this->rights[$r][3] = 0;
		$this->rights[$r][4] = 'config';
		$this->rights[$r][5] = 'write';

		// Menus
		$this->menu = array();
		$r = 0;

		$this->menu[$r++] = array(
			'fk_menu'  => 'fk_mainmenu=products',
			'type'     => 'left',
			'titre'    => 'DoliShopifySyncLog',
			'prefix'   => img_picto('', $this->picto, 'class="pictofixedwidth valignmiddle"'),
			'mainmenu' => 'products',
			'leftmenu' => 'dolishopify',
			'url'      => '/dolishopify/synclog_list.php',
			'langs'    => 'dolishopify@dolishopify',
			'position' => 1000 + $r,
			'enabled'  => "isModEnabled('dolishopify')",
			'perms'    => '$user->hasRight("dolishopify", "log", "read")',
			'target'   => '',
			'user'     => 2,
		);
	}

	/**
	 * Function called when module is enabled.
	 *
	 * @param  string $options Options when enabling module ('', 'noboxes')
	 * @return int<-1,1>       1 if OK, <=0 if KO
	 */
	public function init($options = '')
	{
		$result = $this->_load_tables('/dolishopify/sql/');
		if ($result < 0) {
			return -1;
		}

		$this->remove($options);

		dol_include_once('/dolishopify/class/dolishopifyschema.class.php');
		$schema = new DoliShopifySchema($this->db);
		if ($schema->ensureExtrafields() < 0) {
			$this->error = $schema->error;
			return -1;
		}

		$sql = array();

		return $this->_init($sql, $options);
	}

	/**
	 * Function called when module is disabled. Tables and extrafields are kept on purpose.
	 *
	 * @param  string $options Options when disabling module ('', 'noboxes')
	 * @return int<-1,1>       1 if OK, <=0 if KO
	 */
	public function remove($options = '')
	{
		$sql = array();
		return $this->_remove($sql, $options);
	}
}
