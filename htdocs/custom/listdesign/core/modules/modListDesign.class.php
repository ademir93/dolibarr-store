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
 * \defgroup   listdesign     Module ListDesign
 * \brief      List Design module descriptor.
 *
 * \file        htdocs/custom/listdesign/core/modules/modListDesign.class.php
 * \ingroup     listdesign
 * \brief       Description and activation file for module ListDesign
 */
include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';


/**
 * Description and activation class for module ListDesign
 */
class modListDesign extends DolibarrModules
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

		// Id for module (must be unique). MyStore uses 500100, nopCommerce 500200, FastProduct 500300.
		$this->numero = 500400;

		// Key text used to identify module (for permissions, menus, etc...)
		$this->rights_class = 'listdesign';

		// Family: 'base', 'crm', 'financial', 'hr', 'projects', 'products', 'ecm', 'technic', 'interface', 'other'
		$this->family = "interface";

		// Module position in the family on 2 digits ('01', '10', '20', ...)
		$this->module_position = '90';

		// Module label (no space allowed), used if translation string 'ModuleListDesignName' not found
		$this->name = preg_replace('/^mod/i', '', get_class($this));

		// Module description, used if translation string 'ModuleListDesignDesc' not found
		$this->description = "ModuleListDesignDesc";
		$this->descriptionlong = "ModuleListDesignDesc";

		// Author
		$this->editor_name = 'Demir Agovic';
		$this->editor_url = '';

		// Possible values: 'development', 'experimental', 'dolibarr', or a version string like 'x.y.z'
		$this->version = '1.0';

		// Key used in llx_const table to save module status enabled/disabled
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);

		$this->picto = 'list';

		// Define features supported by module
		// Visual only. listdesign.*: list tables, inactive outside the pages listed in listdesign.js.
		// sidebar.*: top header and left sidebar, inactive on pages without header.
		// pos.*, pospay.*: sale screen and payment window of TakePOS, inactive on all other pages.
		$this->module_parts = array(
			'css' => array('/listdesign/css/listdesign.css', '/listdesign/css/sidebar.css', '/listdesign/css/pos.css'),
			'js' => array('/listdesign/js/listdesign.js', '/listdesign/js/sidebar.js.php', '/listdesign/js/pos.js.php', '/listdesign/js/pospay.js.php'),
			'hooks' => array('takeposinvoice', 'takepospay'),
		);

		// Data directories to create when module is enabled
		$this->dirs = array();

		// Config pages
		$this->config_page_url = array();

		// Dependencies
		$this->hidden = getDolGlobalInt('MODULE_LISTDESIGN_DISABLED');
		$this->depends = array();
		$this->requiredby = array();
		$this->conflictwith = array();

		// Language file
		$this->langfiles = array("listdesign@listdesign");

		// Prerequisites
		$this->phpmin = array(7, 2);
		$this->need_dolibarr_version = array(19, -3);
		$this->need_javascript_ajax = 1;

		// Messages at activation
		$this->warnings_activation = array();
		$this->warnings_activation_ext = array();

		// Constants
		$this->const = array();

		if (!isModEnabled("listdesign")) {
			$conf->listdesign = new stdClass();
			$conf->listdesign->enabled = 0;
		}

		// Tabs
		$this->tabs = array();

		// Dictionaries
		$this->dictionaries = array();

		// Boxes/Widgets
		$this->boxes = array();

		// Cronjobs
		$this->cronjobs = array();

		// No permissions and no menus
		$this->rights = array();
		$this->menu = array();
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
