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
 * \file    htdocs/custom/dolishopify/class/dolishopifydirty.class.php
 * \ingroup dolishopify
 * \brief   Sets the dirty flags of the link rows when Dolibarr data changes (Dolibarr -> Shopify).
 */

require_once dirname(__FILE__).'/shopifylink.class.php';
require_once dirname(__FILE__).'/dolishopifysync.class.php';

/**
 * Event to dirty-bit rules. The trigger class only forwards events here.
 *
 *  - PRODUCT_MODIFY, PRODUCT_PRICE_MODIFY: data bit
 *  - STOCK_MOVEMENT in the Shopify warehouse: stock bit (variant link)
 *  - CATEGORY_LINK, CATEGORY_UNLINK, CATEGORY_MODIFY: category bit (product link)
 *  - PRODUCT_CREATE, CATEGORY_LINK of an unlinked product: when the product is in a category
 *    linked to a custom collection, create a link row with a "new:" gid, dirty (decision 2)
 *
 * A variant child product flags its own variant link and the link of its parent product. The
 * category bit is set on the product link only: Shopify collections hold products, not variants.
 * Nothing is flagged while DoliShopifySync::$inSync is true.
 */
class DoliShopifyDirty
{
	/** @var DoliDB|null */
	protected $db;
	/** @var ShopifyLink */
	protected $links;

	/**
	 * @param DoliDB|null $db    Database
	 * @param ShopifyLink $links Link store
	 */
	public function __construct($db, ShopifyLink $links)
	{
		$this->db = $db;
		$this->links = $links;
	}

	/**
	 * Handle one Dolibarr event.
	 *
	 * @param  string       $action Event code
	 * @param  object|null  $object Object of the event
	 * @return int                   Number of link rows flagged or created
	 */
	public function handle($action, $object)
	{
		if (DoliShopifySync::$inSync || !is_object($object)) {
			return 0;
		}
		switch ($action) {
			case 'PRODUCT_CREATE':
				return $this->onProductCreate((int) $object->id);
			case 'PRODUCT_MODIFY':
			case 'PRODUCT_PRICE_MODIFY':
				return $this->flagProduct((int) $object->id, ShopifyLink::DIRTY_DATA);
			case 'STOCK_MOVEMENT':
				return $this->onStockMovement((int) $object->product_id, (int) $object->warehouse_id);
			case 'CATEGORY_LINK':
			case 'CATEGORY_UNLINK':
			case 'CATEGORY_MODIFY':
				$ctx = is_array($object->context ?? null) ? $object->context : array();
				$other = $ctx['linkto'] ?? ($ctx['unlinkoff'] ?? null);
				if (is_object($other)) {
					// Dolibarr reports link and unlink as CATEGORY_MODIFY with the linked object in the context
					$isLink = isset($ctx['linkto']) || $action === 'CATEGORY_LINK';
					return $this->onProductCategoryChange($other, $isLink);
				}
				return $action === 'CATEGORY_MODIFY' ? $this->onCategoryModify((int) $object->id) : 0;
		}
		return 0;
	}

	/**
	 * @param  int $productId Product
	 * @return int
	 */
	protected function onProductCreate($productId)
	{
		return $this->createNewLinkIfNeeded($productId) ? 1 : 0;
	}

	/**
	 * @param  int $productId   Product
	 * @param  int $warehouseId Warehouse of the movement
	 * @return int
	 */
	protected function onStockMovement($productId, $warehouseId)
	{
		$shopifyWarehouse = $this->getWarehouseId();
		if ($productId <= 0 || $shopifyWarehouse <= 0 || $warehouseId !== $shopifyWarehouse) {
			return 0;
		}
		return $this->links->setDirty(ShopifyLink::TYPE_VARIANT, $productId, ShopifyLink::DIRTY_STOCK) ? 1 : 0;
	}

	/**
	 * A product was added to or removed from a category.
	 *
	 * @param  object $product Linked object
	 * @param  bool   $isLink  True for link, false for unlink
	 * @return int
	 */
	protected function onProductCategoryChange($product, $isLink)
	{
		if (($product->element ?? '') !== 'product' || (int) $product->id <= 0) {
			return 0;
		}
		$id = (int) $product->id;
		$parent = $this->getCombinationParentId($id);
		$target = $parent > 0 ? $parent : $id;
		if ($this->links->setDirty(ShopifyLink::TYPE_PRODUCT, $target, ShopifyLink::DIRTY_CATEGORY)) {
			return 1;
		}
		return ($isLink && $this->createNewLinkIfNeeded($id)) ? 1 : 0;
	}

	/**
	 * A category changed: its products must be checked against their collections again.
	 *
	 * @param  int $categoryId Category
	 * @return int
	 */
	protected function onCategoryModify($categoryId)
	{
		if ($categoryId <= 0 || !$this->links->fetchByObject(ShopifyLink::TYPE_CATEGORY, $categoryId)) {
			return 0;
		}
		$n = 0;
		foreach ($this->getCategoryProductIds($categoryId) as $productId) {
			$n += $this->links->setDirty(ShopifyLink::TYPE_PRODUCT, $productId, ShopifyLink::DIRTY_CATEGORY) ? 1 : 0;
		}
		return $n;
	}

	/**
	 * Flag the link rows of a product. A variant child flags itself and its parent.
	 *
	 * @param  int $productId Product
	 * @param  int $mask      DIRTY_* bits
	 * @return int
	 */
	protected function flagProduct($productId, $mask)
	{
		if ($productId <= 0) {
			return 0;
		}
		$n = 0;
		$parent = $this->getCombinationParentId($productId);
		if ($parent > 0) {
			$n += $this->links->setDirty(ShopifyLink::TYPE_VARIANT, $productId, $mask) ? 1 : 0;
			$n += $this->links->setDirty(ShopifyLink::TYPE_PRODUCT, $parent, $mask) ? 1 : 0;
			return $n;
		}
		$n += $this->links->setDirty(ShopifyLink::TYPE_PRODUCT, $productId, $mask) ? 1 : 0;
		$n += $this->links->setDirty(ShopifyLink::TYPE_VARIANT, $productId, $mask) ? 1 : 0;
		return $n;
	}

	/**
	 * Create a "new" dirty link when the product is unlinked and sits in a category linked to a custom collection.
	 *
	 * @param  int $productId Product
	 * @return bool           True if a row was created
	 */
	protected function createNewLinkIfNeeded($productId)
	{
		if ($productId <= 0) {
			return false;
		}
		$parent = $this->getCombinationParentId($productId);
		if ($parent > 0) {
			$productId = $parent; // the product is pushed with all its variants
		}
		if ($this->links->fetchByObject(ShopifyLink::TYPE_PRODUCT, $productId) || $this->links->fetchByObject(ShopifyLink::TYPE_VARIANT, $productId)) {
			return false;
		}
		if (!$this->inLinkedCustomCategory($productId)) {
			return false;
		}
		return $this->links->create(array(
			'object_type' => ShopifyLink::TYPE_PRODUCT,
			'fk_object' => $productId,
			'shopify_gid' => ShopifyLink::newGid(ShopifyLink::TYPE_PRODUCT, $productId),
			'dirty' => 1,
			'dirty_fields' => ShopifyLink::DIRTY_DATA,
		)) > 0;
	}

	/**
	 * @param  int $productId Product
	 * @return bool           True if one of its categories is linked to a custom (non smart) collection
	 */
	public function inLinkedCustomCategory($productId)
	{
		$custom = array();
		foreach ($this->links->listByType(ShopifyLink::TYPE_CATEGORY) as $l) {
			if (empty($l['is_smart']) && !ShopifyLink::isNewGid($l['shopify_gid'])) {
				$custom[(int) $l['fk_object']] = true;
			}
		}
		foreach ($this->getProductCategoryIds($productId) as $catId) {
			if (isset($custom[(int) $catId])) {
				return true;
			}
		}
		return false;
	}

	// ---- Dolibarr adapters (overridden in tests) ----------------------------------------------

	/**
	 * @return int
	 */
	protected function getWarehouseId()
	{
		return (int) getDolGlobalString('DOLISHOPIFY_WAREHOUSE_ID');
	}

	/**
	 * @param  int $childId Product id
	 * @return int          Parent id when the product is a variant, else 0
	 */
	protected function getCombinationParentId($childId)
	{
		return (int) $this->fetchScalar("SELECT fk_product_parent FROM ".MAIN_DB_PREFIX."product_attribute_combination WHERE fk_product_child = ".((int) $childId));
	}

	/**
	 * @param  int $productId Product
	 * @return int[]
	 */
	protected function getProductCategoryIds($productId)
	{
		return $this->fetchColumn("SELECT fk_categorie FROM ".MAIN_DB_PREFIX."categorie_product WHERE fk_product = ".((int) $productId));
	}

	/**
	 * @param  int $categoryId Category
	 * @return int[]
	 */
	protected function getCategoryProductIds($categoryId)
	{
		return $this->fetchColumn("SELECT fk_product FROM ".MAIN_DB_PREFIX."categorie_product WHERE fk_categorie = ".((int) $categoryId));
	}

	/**
	 * @param  string $sql Query returning one column
	 * @return int[]
	 */
	protected function fetchColumn($sql)
	{
		$out = array();
		$resql = $this->db->query($sql);
		if ($resql) {
			while ($row = $this->db->fetch_row($resql)) {
				$out[] = (int) $row[0];
			}
			$this->db->free($resql);
		}
		return $out;
	}

	/**
	 * @param  string $sql Query
	 * @return string      First column of the first row, '' if none
	 */
	protected function fetchScalar($sql)
	{
		$resql = $this->db->query($sql);
		$v = '';
		if ($resql) {
			$row = $this->db->fetch_row($resql);
			$v = $row ? $row[0] : '';
			$this->db->free($resql);
		}
		return $v;
	}
}
