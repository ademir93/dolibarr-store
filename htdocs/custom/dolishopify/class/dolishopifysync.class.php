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
 * \file    htdocs/custom/dolishopify/class/dolishopifysync.class.php
 * \ingroup dolishopify
 * \brief   Loop prevention flag shared by all sync classes and the dirty trigger.
 */

/**
 * While the sync writes to Dolibarr, DoliShopifySync::$inSync is true and the dirty trigger
 * ignores the events. Calls can nest: the flag is cleared when the outermost call ends.
 */
class DoliShopifySync
{
	/** Max dirty rows pushed to Shopify per run and per push type */
	const PUSH_LIMIT = 50;

	/** @var bool True while the sync writes to Dolibarr */
	public static $inSync = false;

	/** @var int Nesting depth of run() */
	private static $depth = 0;

	/**
	 * Run a callable with $inSync set. The flag is always restored, even on exception.
	 *
	 * @param  callable $fn Code that writes to Dolibarr
	 * @return mixed        Return value of $fn
	 */
	public static function run(callable $fn)
	{
		self::$depth++;
		self::$inSync = true;
		try {
			return $fn();
		} finally {
			self::$depth--;
			if (self::$depth <= 0) {
				self::$depth = 0;
				self::$inSync = false;
			}
		}
	}
}
