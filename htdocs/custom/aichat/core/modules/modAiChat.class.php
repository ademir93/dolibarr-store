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
 * \defgroup   aichat     Module AiChat
 * \brief      Chat with an AI agent (Hermes) that can read and change Dolibarr data.
 *
 * \file        htdocs/custom/aichat/core/modules/modAiChat.class.php
 * \ingroup     aichat
 * \brief       Description and activation file for module AiChat
 */
include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';


/**
 * Description and activation class for module AiChat.
 *
 * The browser talks to this module, the module talks to Hermes, and Hermes reads Dolibarr back
 * through the tools of mcp.php. Hermes never holds a Dolibarr API key: a tool runs with the rights
 * of the user who is chatting, and a change is only proposed until that user confirms it.
 */
class modAiChat extends DolibarrModules
{
	/**
	 * Constructor. Define names, constants, directories, boxes, permissions
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $conf;

		$this->db = $db;

		// 500100 to 500400 are used by the other custom modules of this repository.
		$this->numero = 500500;
		$this->rights_class = 'aichat';
		$this->family = "interface";
		$this->module_position = '90';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = "AiChatDescription";
		$this->descriptionlong = "AiChatDescriptionLong";
		$this->editor_name = 'Demir Agovic';
		$this->editor_url = '';
		$this->version = '1.0';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'fa-comments';

		$this->module_parts = array();
		$this->dirs = array();
		$this->config_page_url = array("setup.php@aichat");

		$this->hidden = getDolGlobalInt('MODULE_AICHAT_DISABLED');
		$this->depends = array('modProduct', 'modStock');
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array("aichat@aichat");
		$this->phpmin = array(7, 4);
		$this->need_dolibarr_version = array(23, -3);
		$this->need_javascript_ajax = 1;

		$this->const = array();

		if (!isModEnabled("aichat")) {
			$conf->aichat = new stdClass();
			$conf->aichat->enabled = 0;
		}

		$this->tabs = array();
		$this->dictionaries = array();
		$this->boxes = array();
		$this->cronjobs = array();

		// Permissions
		$this->rights = array();
		$r = 0;

		$r++;
		$this->rights[$r][0] = 500501;
		$this->rights[$r][1] = 'Use the AI chat (administrators only)';
		$this->rights[$r][2] = 'w';
		$this->rights[$r][3] = 0;
		$this->rights[$r][4] = 'use';

		$r++;
		$this->rights[$r][0] = 500502;
		$this->rights[$r][1] = 'Read the log of what the AI read and changed (administrators only)';
		$this->rights[$r][2] = 'r';
		$this->rights[$r][3] = 0;
		$this->rights[$r][4] = 'log';

		// Main menu entries
		$this->menu = array();
		$r = 0;

		$this->menu[$r++] = array(
			'fk_menu'  => '',
			'type'     => 'top',
			'titre'    => 'AiChat',
			'prefix'   => img_picto('', $this->picto, 'class="pictofixedwidth valignmiddle"'),
			'mainmenu' => 'aichat',
			'leftmenu' => '',
			'url'      => '/aichat/index.php',
			'langs'    => 'aichat@aichat',
			'position' => 1000 + $r,
			'enabled'  => "isModEnabled('aichat')",
			'perms'    => '$user->admin && $user->hasRight("aichat", "use")',
			'target'   => '',
			'user'     => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu'  => 'fk_mainmenu=aichat',
			'type'     => 'left',
			'titre'    => 'AiChat',
			'prefix'   => img_picto('', $this->picto, 'class="pictofixedwidth valignmiddle"'),
			'mainmenu' => 'aichat',
			'leftmenu' => 'aichat_chat',
			'url'      => '/aichat/index.php',
			'langs'    => 'aichat@aichat',
			'position' => 1000 + $r,
			'enabled'  => "isModEnabled('aichat')",
			'perms'    => '$user->admin && $user->hasRight("aichat", "use")',
			'target'   => '',
			'user'     => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu'  => 'fk_mainmenu=aichat',
			'type'     => 'left',
			'titre'    => 'AiChatLog',
			'prefix'   => img_picto('', 'list', 'class="pictofixedwidth valignmiddle"'),
			'mainmenu' => 'aichat',
			'leftmenu' => 'aichat_log',
			'url'      => '/aichat/log.php',
			'langs'    => 'aichat@aichat',
			'position' => 1000 + $r,
			'enabled'  => "isModEnabled('aichat')",
			'perms'    => '$user->admin && $user->hasRight("aichat", "log")',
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
		$result = $this->_load_tables('/aichat/sql/');
		if ($result < 0) {
			return -1;
		}

		$this->remove($options);

		return $this->_init(array(), $options);
	}

	/**
	 * Function called when module is disabled. Tables are kept on purpose, so that the log
	 * survives a disable/enable cycle.
	 *
	 * @param  string   $options    Options when disabling module ('', 'noboxes')
	 * @return int<-1,1>            1 if OK, <=0 if KO
	 */
	public function remove($options = '')
	{
		return $this->_remove(array(), $options);
	}
}
