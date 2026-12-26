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
-- /

CREATE TABLE llx_aichat_conversation(
	rowid           integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity          integer DEFAULT 1 NOT NULL,
	fk_user         integer NOT NULL,                    -- owner, the only user who can read it
	title           varchar(255),
	model           varchar(200) DEFAULT NULL,          -- provider/model chosen by the user, null for the default of Hermes
	run_id          varchar(128) DEFAULT NULL,           -- Hermes run that is being answered
	run_status      varchar(16) DEFAULT 'idle' NOT NULL, -- idle, starting, running
	run_token_hash  varchar(64) DEFAULT NULL,            -- sha256 of the token the tools need, only set during a run
	date_run        datetime DEFAULT NULL,               -- start of the run
	date_creation   datetime NOT NULL,
	tms             timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
