-- Copyright (C) 2026 Demir Agovic
--
-- This program is free software; you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation; either version 3 of the License, or
-- (at your option) any later version.
--
-- This program is distributed in the hope that it will be useful,
-- but WITHOUT ANY WARRANTY; without even the implied warranty of
-- MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
-- GNU General Public License for more details.
--
-- You should have received a copy of the GNU General Public License
-- along with this program. If not, see <https://www.gnu.org/licenses/>.

CREATE TABLE llx_dolishopify_link(
	rowid                      integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity                     integer DEFAULT 1 NOT NULL,
	object_type                varchar(16) NOT NULL,              -- product, variant, category, attribute, attrvalue
	fk_object                  integer NOT NULL,                  -- Dolibarr id
	shopify_gid                varchar(255) NOT NULL,             -- e.g. gid://shopify/ProductVariant/123
	shopify_inventory_item_gid varchar(255) DEFAULT NULL,         -- variants only
	shopify_updated_at         datetime DEFAULT NULL,             -- last seen Shopify updatedAt
	dirty                      smallint NOT NULL DEFAULT 0,       -- 1 = changed in Dolibarr, must be pushed
	dirty_fields               integer NOT NULL DEFAULT 0,        -- bitmask: 1=data, 2=stock, 4=category
	last_pushed_at             datetime DEFAULT NULL,
	last_pulled_at             datetime DEFAULT NULL,
	last_error                 text,
	last_stock_qty             double DEFAULT NULL,               -- last stock value known on both sides
	is_smart                   smallint NOT NULL DEFAULT 0,       -- category links: 1 = Shopify smart (rule based) collection
	tms                        timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
