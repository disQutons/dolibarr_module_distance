-- Copyright (C) 2026		François Brichart			<francois@disqutons.fr>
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
-- along with this program. If not, see https://www.gnu.org/licenses/.


-- BEGIN MODULEBUILDER INDEXES
-- Tables created before fk_establishment was added (errors are ignored when already done)
ALTER TABLE llx_distance_distance ADD COLUMN fk_establishment integer DEFAULT 0 NOT NULL;

ALTER TABLE llx_distance_distance ADD INDEX idx_distance_distance_fk_soc(fk_soc);
ALTER TABLE llx_distance_distance ADD UNIQUE INDEX uk_distance_distance_soc_mode_est(fk_soc, mode, entity, fk_establishment);
ALTER TABLE llx_distance_distance DROP INDEX uk_distance_distance_soc_mode;
ALTER TABLE llx_distance_distance ADD CONSTRAINT fk_distance_distance_fk_soc FOREIGN KEY (fk_soc) REFERENCES llx_societe (rowid);
-- END MODULEBUILDER INDEXES
