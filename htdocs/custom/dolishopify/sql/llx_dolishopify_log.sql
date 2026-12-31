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

CREATE TABLE llx_dolishopify_log(
	rowid          integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity         integer DEFAULT 1 NOT NULL,
	date_start     datetime NOT NULL,
	date_end       datetime DEFAULT NULL,
	direction      varchar(8) NOT NULL,                  -- pull, push, full
	nb_created     integer NOT NULL DEFAULT 0,
	nb_updated     integer NOT NULL DEFAULT 0,
	nb_errors      integer NOT NULL DEFAULT 0,
	status         varchar(16) NOT NULL DEFAULT 'running', -- running, ok, error
	message        text,
	tms            timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
