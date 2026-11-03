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

create table llx_distance_geocache
(
  rowid                     integer AUTO_INCREMENT PRIMARY KEY,
  address_hash              varchar(40) NOT NULL,                        -- sha1 of the normalized address searched
  address_search            varchar(255),                                -- address string sent to the geocoder (for debug)
  lat                       double,
  lon                       double,
  display_name              varchar(255),
  date_geocode              datetime,
  tms                       timestamp
) ENGINE=innodb;
