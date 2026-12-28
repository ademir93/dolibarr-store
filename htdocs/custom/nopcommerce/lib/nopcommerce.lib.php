<?php
/* Copyright (C) 2026 Demir Agovic
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    htdocs/custom/nopcommerce/lib/nopcommerce.lib.php
 * \ingroup nopcommerce
 * \brief   Common functions for the nopCommerce integration module
 */

/**
 * Prepare admin pages header
 *
 * @return array<array{string,string,string}>
 */
function nopcommerceAdminPrepareHead()
{
	global $langs, $conf;

	$langs->load("nopcommerce@nopcommerce");

	$h = 0;
	$head = array();

	$head[$h][0] = dolBuildUrl(dol_buildpath("/nopcommerce/admin/setup.php", 1));
	$head[$h][1] = $langs->trans("Settings");
	$head[$h][2] = 'settings';
	$h++;

	$head[$h][0] = dolBuildUrl(dol_buildpath("/nopcommerce/admin/about.php", 1));
	$head[$h][1] = $langs->trans("About");
	$head[$h][2] = 'about';
	$h++;

	complete_head_from_modules($conf, $langs, null, $head, $h, 'nopcommerce@nopcommerce');
	complete_head_from_modules($conf, $langs, null, $head, $h, 'nopcommerce@nopcommerce', 'remove');

	return $head;
}

/**
 * Return the base URL of the REST endpoints this module exposes, for display in the setup page.
 *
 * @return string	Absolute URL, without a trailing slash
 */
function nopcommerceApiBaseUrl()
{
	global $dolibarr_main_url_root;

	// DOL_MAIN_URL_ROOT is the Dolibarr root URL as the browser sees it. Fall back to the
	// value in conf.php when it is not defined, for instance in a CLI context.
	$root = defined('DOL_MAIN_URL_ROOT') ? constant('DOL_MAIN_URL_ROOT') : '';
	if (empty($root)) {
		$root = !empty($dolibarr_main_url_root) ? $dolibarr_main_url_root : '';
	}

	return rtrim($root, '/').'/api/index.php/nopcommerce';
}

/**
 * Format a timestamp the way the nopCommerce contract wants every date: ISO-8601, in UTC, with
 * a numeric offset rather than a Z suffix.
 *
 * Built from the UTC clock on purpose: Dolibarr's own RFC 3339 format prints the user's local
 * time and labels it Z.
 *
 * @param	int|string|null	$timestamp	Unix timestamp
 * @return	string|null					Date such as 2026-09-13T10:04:00+00:00, null when there is no timestamp
 */
function nopcommerceIsoDate($timestamp)
{
	if (empty($timestamp)) {
		return null;
	}

	return gmdate('Y-m-d\TH:i:s', (int) $timestamp).'+00:00';
}

/**
 * Read a date of a filter form as the webshop wants it.
 *
 * @param	string	$prefix	Name given to Form::selectDate()
 * @return	string			Date such as 2026-12-28, empty when no valid date was sent
 */
function nopcommerceShopDate($prefix)
{
	$year = GETPOSTINT($prefix.'year');
	$month = GETPOSTINT($prefix.'month');
	$day = GETPOSTINT($prefix.'day');

	return $year > 0 && checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : '';
}

/**
 * Parameters of the address that keep a date of a filter form.
 *
 * @param	string	$prefix	Name given to Form::selectDate()
 * @param	string	$date	Date such as 2026-12-28, or empty
 * @return	string
 */
function nopcommerceShopDateParam($prefix, $date)
{
	if ($date === '') {
		return '';
	}
	list($year, $month, $day) = array_map('intval', explode('-', $date));

	return '&'.$prefix.'year='.$year.'&'.$prefix.'month='.$month.'&'.$prefix.'day='.$day;
}

/**
 * Input of a date of a filter form.
 *
 * @param	Form	$form			Form
 * @param	string	$prefix			Name of the fields
 * @param	string	$date			Date such as 2026-12-28, or empty
 * @param	string	$placeholder	Text shown in the empty field
 * @return	string
 */
function nopcommerceShopDateInput($form, $prefix, $date, $placeholder)
{
	return $form->selectDate($date !== '' ? dol_stringtotime($date, 0) : -1, $prefix, 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', $placeholder, 'tzserver');
}

/**
 * Show a day or a time of the webshop in the format of the user. It stays in the time zone of the webshop.
 *
 * @param	string|null	$text	Such as 2026-12-28 12:39, 2026-12-28 or 2026-12
 * @return	string
 */
function nopcommerceShopShowDate($text)
{
	if (preg_match('/^(\d{4})-(\d\d)$/', (string) $text, $reg)) {
		return $reg[2].'/'.$reg[1];
	}
	if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)(?: (\d\d):(\d\d))?/', (string) $text, $reg)) {
		return '';
	}
	$hastime = isset($reg[4]);
	$time = dol_mktime($hastime ? (int) $reg[4] : 0, $hastime ? (int) $reg[5] : 0, 0, (int) $reg[2], (int) $reg[3], (int) $reg[1], 'gmt');

	return dol_print_date($time, $hastime ? 'dayhour' : 'day', 'gmt');
}

/**
 * Name of a status of the webshop in the language of the user.
 *
 * @param	string	$kind	Order, Payment or Shipping
 * @param	string	$status	Status sent by the webshop
 * @return	string			The status itself when it has no translation
 */
function nopcommerceShopStatus($kind, $status)
{
	global $langs;

	$key = 'NopCommerceShop'.$kind.$status;
	$label = $langs->trans($key);

	return $label === $key ? $status : $label;
}

/**
 * Message shown instead of the table when the webshop could not be read.
 *
 * @param	NopCommerceShop	$shop	Shop after a failed call
 * @return	string					HTML
 */
function nopcommerceShopError($shop)
{
	global $langs, $user;

	$html = $langs->trans('NopCommerceShopNotRead').'<br>'.dol_escape_htmltag($shop->error);
	if ($user->admin) {
		$html .= '<br><a href="'.dol_buildpath('/nopcommerce/admin/setup.php', 1).'">'.$langs->trans('NopCommerceSetup').'</a>';
	}

	return '<div class="error">'.$html.'</div>';
}
