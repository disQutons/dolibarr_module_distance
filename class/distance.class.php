<?php
/* Copyright (C) 2026		François Brichart			<francois@disqutons.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    distance/class/distance.class.php
 * \ingroup distance
 * \brief   Storage layer for computed distances between the company and third parties.
 */

/**
 * Simple data access object for table llx_distance_distance.
 * One row = one triplet (thirdparty, transport mode, origin). The origin is either the reference
 * address of the module (0) or a Dolibarr establishment (its id).
 */
class Distance
{
	/**
	 * @var DoliDB
	 */
	public $db;

	/**
	 * @var string Last error message
	 */
	public $error = '';

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Return all computed rows (indexed by mode) for a given thirdparty.
	 *
	 * @param	int		$fk_soc				Id of thirdparty
	 * @param	int		$fk_establishment	Origin: 0 = reference address, else id of establishment
	 * @return	array<string,array<string,mixed>>|int		Array indexed by mode, or -1 if error
	 */
	public function fetchByThirdparty($fk_soc, $fk_establishment = 0)
	{
		$result = array();

		$sql = "SELECT rowid, mode, distance_m, duration_sec, status, error_msg, date_calcul";
		$sql .= " FROM ".$this->db->prefix()."distance_distance";
		$sql .= " WHERE fk_soc = ".((int) $fk_soc);
		$sql .= " AND fk_establishment = ".((int) $fk_establishment);
		$sql .= " AND entity = ".((int) getEntity('distance_distance'));

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		while ($obj = $this->db->fetch_object($resql)) {
			$result[$obj->mode] = array(
				'rowid' => (int) $obj->rowid,
				'mode' => $obj->mode,
				'distance_m' => is_null($obj->distance_m) ? null : (float) $obj->distance_m,
				'duration_sec' => is_null($obj->duration_sec) ? null : (int) $obj->duration_sec,
				'status' => $obj->status,
				'error_msg' => $obj->error_msg,
				'date_calcul' => $obj->date_calcul,
			);
		}
		$this->db->free($resql);

		return $result;
	}

	/**
	 * Return true if at least one row already exists for this thirdparty and mode
	 * (whatever its status), meaning it must not be recomputed automatically.
	 *
	 * @param	int		$fk_soc		Id of thirdparty
	 * @param	string	$mode		Transport mode code
	 * @param	int		$fk_establishment	Origin: 0 = reference address, else id of establishment
	 * @return	bool
	 */
	public function alreadyComputed($fk_soc, $mode, $fk_establishment = 0)
	{
		$sql = "SELECT rowid FROM ".$this->db->prefix()."distance_distance";
		$sql .= " WHERE fk_soc = ".((int) $fk_soc);
		$sql .= " AND mode = '".$this->db->escape($mode)."'";
		$sql .= " AND fk_establishment = ".((int) $fk_establishment);
		$sql .= " AND entity = ".((int) getEntity('distance_distance'));

		$resql = $this->db->query($sql);
		if (!$resql) {
			return false;
		}
		$found = ($this->db->num_rows($resql) > 0);
		$this->db->free($resql);

		return $found;
	}

	/**
	 * Insert or update (upsert) the result of a computation for a couple (thirdparty, mode).
	 *
	 * @param	int			$fk_soc			Id of thirdparty
	 * @param	string		$mode			Transport mode code
	 * @param	float|null	$distance_m		Distance in meters, or null
	 * @param	int|null	$duration_sec	Duration in seconds, or null
	 * @param	string		$status			ok, skipped, notfound, error
	 * @param	string		$error_msg		Optional error message
	 * @param	int			$fk_establishment	Origin: 0 = reference address, else id of establishment
	 * @return	int			1 if OK, -1 if error
	 */
	public function save($fk_soc, $mode, $distance_m, $duration_sec, $status, $error_msg = '', $fk_establishment = 0)
	{
		$now = dol_now();
		$entity = (int) getEntity('distance_distance');

		$sql = "SELECT rowid FROM ".$this->db->prefix()."distance_distance";
		$sql .= " WHERE fk_soc = ".((int) $fk_soc);
		$sql .= " AND mode = '".$this->db->escape($mode)."'";
		$sql .= " AND fk_establishment = ".((int) $fk_establishment);
		$sql .= " AND entity = ".$entity;

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		if ($obj) {
			$sqlup = "UPDATE ".$this->db->prefix()."distance_distance SET";
			$sqlup .= " distance_m = ".(is_null($distance_m) ? "NULL" : (float) $distance_m).",";
			$sqlup .= " duration_sec = ".(is_null($duration_sec) ? "NULL" : (int) $duration_sec).",";
			$sqlup .= " status = '".$this->db->escape($status)."',";
			$sqlup .= " error_msg = ".($error_msg !== '' ? "'".$this->db->escape($error_msg)."'" : "NULL").",";
			$sqlup .= " date_calcul = '".$this->db->idate($now)."'";
			$sqlup .= " WHERE rowid = ".((int) $obj->rowid);

			$res = $this->db->query($sqlup);
		} else {
			$sqlin = "INSERT INTO ".$this->db->prefix()."distance_distance";
			$sqlin .= " (entity, fk_soc, fk_establishment, mode, distance_m, duration_sec, status, error_msg, date_calcul)";
			$sqlin .= " VALUES (";
			$sqlin .= $entity.",";
			$sqlin .= ((int) $fk_soc).",";
			$sqlin .= ((int) $fk_establishment).",";
			$sqlin .= "'".$this->db->escape($mode)."',";
			$sqlin .= (is_null($distance_m) ? "NULL" : (float) $distance_m).",";
			$sqlin .= (is_null($duration_sec) ? "NULL" : (int) $duration_sec).",";
			$sqlin .= "'".$this->db->escape($status)."',";
			$sqlin .= ($error_msg !== '' ? "'".$this->db->escape($error_msg)."'" : "NULL").",";
			$sqlin .= "'".$this->db->idate($now)."'";
			$sqlin .= ")";

			$res = $this->db->query($sqlin);
		}

		if (!$res) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		return 1;
	}

	/**
	 * Delete all computed rows for a thirdparty (used before a forced recomputation).
	 *
	 * @param	int		$fk_soc		Id of thirdparty
	 * @return	int		1 if OK, -1 if error
	 */
	public function deleteByThirdparty($fk_soc)
	{
		$sql = "DELETE FROM ".$this->db->prefix()."distance_distance";
		$sql .= " WHERE fk_soc = ".((int) $fk_soc);
		$sql .= " AND entity = ".((int) getEntity('distance_distance'));

		$res = $this->db->query($sql);
		if (!$res) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		return 1;
	}

	/**
	 * Delete the rows of a thirdparty computed from every origin but one, because they are outdated.
	 *
	 * @param	int		$fk_soc				Id of thirdparty
	 * @param	int		$fk_establishment	Origin to keep: 0 = reference address, else id of establishment
	 * @return	int		1 if OK, -1 if error
	 */
	public function deleteOtherOrigins($fk_soc, $fk_establishment)
	{
		$sql = "DELETE FROM ".$this->db->prefix()."distance_distance";
		$sql .= " WHERE fk_soc = ".((int) $fk_soc);
		$sql .= " AND fk_establishment <> ".((int) $fk_establishment);
		$sql .= " AND entity = ".((int) getEntity('distance_distance'));

		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		return 1;
	}

	/**
	 * Tell if the address of a thirdparty is already known to be unknown to the geocoder, from a
	 * computation made for another origin.
	 *
	 * @param	int		$fk_soc		Id of thirdparty
	 * @return	bool
	 */
	public function isKnownNotFound($fk_soc)
	{
		$sql = "SELECT rowid FROM ".$this->db->prefix()."distance_distance";
		$sql .= " WHERE fk_soc = ".((int) $fk_soc);
		$sql .= " AND status = 'notfound'";
		$sql .= " AND entity = ".((int) getEntity('distance_distance'));

		$resql = $this->db->query($sql);
		if (!$resql) {
			return false;
		}
		$found = ($this->db->num_rows($resql) > 0);
		$this->db->free($resql);

		return $found;
	}

	/**
	 * Look up (and cache) the geocoding of a normalized address string.
	 *
	 * @param	string	$addressKey		Normalized address string used as cache key
	 * @return	array{lat:float,lon:float,display_name:string}|null	Cached coordinates or null if not cached
	 */
	public function getCachedGeocode($addressKey)
	{
		$hash = sha1(mb_strtolower(trim($addressKey)));

		$sql = "SELECT lat, lon, display_name FROM ".$this->db->prefix()."distance_geocache";
		$sql .= " WHERE address_hash = '".$this->db->escape($hash)."'";

		$resql = $this->db->query($sql);
		if (!$resql) {
			return null;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		if (!$obj || is_null($obj->lat) || is_null($obj->lon)) {
			return null;
		}

		return array('lat' => (float) $obj->lat, 'lon' => (float) $obj->lon, 'display_name' => (string) $obj->display_name);
	}

	/**
	 * Save a geocoding result into the cache table (upsert).
	 *
	 * @param	string		$addressKey		Normalized address string used as cache key
	 * @param	float|null	$lat			Latitude, or null if not found
	 * @param	float|null	$lon			Longitude, or null if not found
	 * @param	string		$displayName	Human readable address returned by the geocoder
	 * @return	void
	 */
	public function saveGeocode($addressKey, $lat, $lon, $displayName = '')
	{
		$hash = sha1(mb_strtolower(trim($addressKey)));
		$now = dol_now();

		$sql = "SELECT rowid FROM ".$this->db->prefix()."distance_geocache";
		$sql .= " WHERE address_hash = '".$this->db->escape($hash)."'";
		$resql = $this->db->query($sql);
		$obj = $resql ? $this->db->fetch_object($resql) : null;
		if ($resql) {
			$this->db->free($resql);
		}

		if ($obj) {
			$sqlup = "UPDATE ".$this->db->prefix()."distance_geocache SET";
			$sqlup .= " lat = ".(is_null($lat) ? "NULL" : (float) $lat).",";
			$sqlup .= " lon = ".(is_null($lon) ? "NULL" : (float) $lon).",";
			$sqlup .= " display_name = '".$this->db->escape($displayName)."',";
			$sqlup .= " date_geocode = '".$this->db->idate($now)."'";
			$sqlup .= " WHERE rowid = ".((int) $obj->rowid);
			$this->db->query($sqlup);
		} else {
			$sqlin = "INSERT INTO ".$this->db->prefix()."distance_geocache";
			$sqlin .= " (address_hash, address_search, lat, lon, display_name, date_geocode)";
			$sqlin .= " VALUES (";
			$sqlin .= "'".$this->db->escape($hash)."',";
			$sqlin .= "'".$this->db->escape(substr($addressKey, 0, 250))."',";
			$sqlin .= (is_null($lat) ? "NULL" : (float) $lat).",";
			$sqlin .= (is_null($lon) ? "NULL" : (float) $lon).",";
			$sqlin .= "'".$this->db->escape($displayName)."',";
			$sqlin .= "'".$this->db->idate($now)."'";
			$sqlin .= ")";
			$this->db->query($sqlin);
		}
	}
}
