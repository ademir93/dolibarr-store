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

CREATE TABLE llx_aichat_action(
	rowid            integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity           integer DEFAULT 1 NOT NULL,
	fk_conversation  integer NOT NULL,
	fk_user          integer NOT NULL,                   -- user who has to confirm, and whose rights are used
	code             varchar(64) NOT NULL,               -- kind of change, see AiChatActions
	params           mediumtext,                         -- JSON, checked by the module
	summary          mediumtext,                         -- JSON shown to the user, built by the module and not by the AI
	status           varchar(16) DEFAULT 'proposed' NOT NULL, -- proposed, running, done, failed, rejected
	result           text,
	date_creation    datetime NOT NULL,
	date_decision    datetime DEFAULT NULL
) ENGINE=innodb;
