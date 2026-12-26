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

ALTER TABLE llx_dolishopify_link ADD UNIQUE INDEX uk_dolishopify_link_object (entity, object_type, fk_object);
ALTER TABLE llx_dolishopify_link ADD UNIQUE INDEX uk_dolishopify_link_gid (entity, object_type, shopify_gid);
ALTER TABLE llx_dolishopify_link ADD INDEX idx_dolishopify_link_dirty (dirty);
-- Upgrade of installs created before is_smart existed (error "column exists" is ignored on fresh installs)
ALTER TABLE llx_dolishopify_link ADD COLUMN is_smart smallint NOT NULL DEFAULT 0;
