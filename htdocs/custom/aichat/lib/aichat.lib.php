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
 * \file    htdocs/custom/aichat/lib/aichat.lib.php
 * \ingroup aichat
 * \brief   Common functions of the AiChat module
 */

/**
 * Prepare admin pages header
 *
 * @return array<array{string,string,string}>
 */
function aichatAdminPrepareHead()
{
	global $langs, $conf;

	$langs->load("aichat@aichat");

	$h = 0;
	$head = array();

	$head[$h][0] = dolBuildUrl(dol_buildpath("/aichat/admin/setup.php", 1));
	$head[$h][1] = $langs->trans("Settings");
	$head[$h][2] = 'settings';
	$h++;

	complete_head_from_modules($conf, $langs, null, $head, $h, 'aichat@aichat');
	complete_head_from_modules($conf, $langs, null, $head, $h, 'aichat@aichat', 'remove');

	return $head;
}

/**
 * Is this an active administrator? No part of the module opens for anyone else, whatever rights they
 * were given: some data (sales of other shops for example) is hidden from other users by page hooks
 * that the tools do not go through, and the log shows that data too.
 *
 * @param	User	$user	User to check
 * @return	bool
 */
function aichatIsAdmin($user)
{
	return !empty($user->id) && !empty($user->admin) && empty($user->socid) && $user->status == User::STATUS_ENABLED;
}

/**
 * Can this user chat?
 *
 * @param	User	$user	User to check
 * @return	bool
 */
function aichatCanUse($user)
{
	return aichatIsAdmin($user) && $user->hasRight('aichat', 'use');
}

/**
 * Return a setting. An environment variable of the container wins over the value saved on the
 * setup page, so that a deployment can share one secret with the Hermes container.
 *
 * @param	string	$name		Constant name, AICHAT_xxx
 * @param	string	$default	Value when it is set nowhere
 * @return	string
 */
function aichatSetting($name, $default = '')
{
	$value = getenv($name);
	if ($value !== false && $value !== '') {
		return (string) $value;
	}

	return getDolGlobalString($name, $default);
}
