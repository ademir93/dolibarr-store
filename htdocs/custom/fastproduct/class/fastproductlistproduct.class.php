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
 * \file    htdocs/custom/fastproduct/class/fastproductlistproduct.class.php
 * \ingroup fastproduct
 * \brief   Product used for the rows of the product list.
 */

require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';

/**
 * Class FastProductListProduct
 *
 * The list of core reads the physical stock with load_stock(). A product with variants has no stock of its own,
 * so the list shows 0. Here the physical stock is the one of the product and all its variants.
 */
class FastProductListProduct extends Product
{
	/**
	 * @var float|null Stock of the product and all its variants, read by the query of the list
	 */
	public $totalstock;

	// phpcs:disable PEAR.NamingConventions.ValidFunctionName.ScopeNotCamelCaps
	/**
	 * Load the stock like core, then set the physical stock to the total.
	 *
	 * @param  string     $option                     Option of core
	 * @param  ?int       $includedraftpoforvirtual   Option of core
	 * @param  ?int       $dateofvirtualstock         Option of core
	 * @return int                                    Return integer < 0 if KO, > 0 if OK
	 */
	public function load_stock($option = '', $includedraftpoforvirtual = null, $dateofvirtualstock = null)
	{
		// phpcs:enable
		$result = parent::load_stock($option, $includedraftpoforvirtual, $dateofvirtualstock);
		if ($result > 0 && $this->totalstock !== null) {
			$this->stock_reel = $this->totalstock;
		}
		return $result;
	}
}
