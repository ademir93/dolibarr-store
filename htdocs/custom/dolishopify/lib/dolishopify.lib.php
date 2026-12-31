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
 * \file    htdocs/custom/dolishopify/lib/dolishopify.lib.php
 * \ingroup dolishopify
 * \brief   Common functions of the Doli-Shopify module
 */

/**
 * Prepare admin pages header
 *
 * @return array<array{string,string,string}>
 */
function dolishopifyAdminPrepareHead()
{
	global $langs, $conf;

	$langs->load("dolishopify@dolishopify");

	$h = 0;
	$head = array();

	$head[$h][0] = dolBuildUrl(dol_buildpath("/dolishopify/admin/setup.php", 1));
	$head[$h][1] = $langs->trans("Settings");
	$head[$h][2] = 'settings';
	$h++;

	$head[$h][0] = dolBuildUrl(dol_buildpath("/dolishopify/admin/about.php", 1));
	$head[$h][1] = $langs->trans("About");
	$head[$h][2] = 'about';
	$h++;

	complete_head_from_modules($conf, $langs, null, $head, $h, 'dolishopify@dolishopify');
	complete_head_from_modules($conf, $langs, null, $head, $h, 'dolishopify@dolishopify', 'remove');

	return $head;
}
