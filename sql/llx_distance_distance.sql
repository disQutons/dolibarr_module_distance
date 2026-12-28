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

create table llx_distance_distance
(
  rowid                     integer AUTO_INCREMENT PRIMARY KEY,
  entity                    integer DEFAULT 1 NOT NULL,
  fk_soc                    integer NOT NULL,
  fk_establishment          integer DEFAULT 0 NOT NULL,                  -- origin of the computation: 0 = reference address, else id into llx_establishment
  mode                      varchar(10) NOT NULL,                        -- car, bike, foot, train, pt
  distance_m                double,                                      -- computed distance in meters
  duration_sec              integer,                                     -- computed duration in seconds
  status                    varchar(20) DEFAULT 'ok' NOT NULL,           -- ok, skipped, notfound, error
  error_msg                 varchar(255),
  date_calcul               datetime,
  tms                       timestamp
) ENGINE=innodb;
