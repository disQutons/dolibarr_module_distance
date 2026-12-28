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
 * \file    distance/lib/distance.lib.php
 * \ingroup distance
 * \brief   Library files with common functions for Distance
 */

/**
 * Static definition of every transport mode supported by the module: label, icon,
 * provider (only osrm for now) and the config constant holding its routing URL.
 *
 * There is currently no public transport/train mode: it relied on the Navitia API, whose free
 * tier has been discontinued. It can come back once a viable free alternative is wired in (for
 * example a self-hosted OpenTripPlanner instance fed with the open GTFS feeds published on
 * transport.data.gov.fr), but for now the module only covers car/bike/foot.
 *
 * @return array<string,array{label:string,picto:string,provider:string,url_const:string,url_default:string}>
 */
function distanceGetModesDefinition()
{
	return array(
		'car' => array(
			'label' => 'DistanceModeCar',
			'picto' => 'fa-car',
			'provider' => 'osrm',
			'url_const' => 'DISTANCE_MODE_CAR_URL',
			'url_default' => 'https://routing.openstreetmap.de/routed-car/route/v1/driving',
		),
		'bike' => array(
			'label' => 'DistanceModeBike',
			'picto' => 'fa-bicycle',
			'provider' => 'osrm',
			'url_const' => 'DISTANCE_MODE_BIKE_URL',
			'url_default' => 'https://routing.openstreetmap.de/routed-bike/route/v1/bike',
		),
		'foot' => array(
			'label' => 'DistanceModeFoot',
			'picto' => 'fa-walking',
			'provider' => 'osrm',
			'url_const' => 'DISTANCE_MODE_FOOT_URL',
			'url_default' => 'https://routing.openstreetmap.de/routed-foot/route/v1/foot',
		),
	);
}

/**
 * Return the modes enabled in the module setup, with their resolved min/max distance (km, 0 =
 * no limit) and, for OSRM based modes, their resolved routing URL.
 *
 * @return array<string,array{label:string,picto:string,provider:string,minkm:float,maxkm:float,url:string}>
 */
function distanceGetEnabledModes()
{
	$modes = array();
	foreach (distanceGetModesDefinition() as $code => $modedef) {
		$constprefix = 'DISTANCE_MODE_'.strtoupper($code);
		if (!getDolGlobalInt($constprefix.'_ENABLED', 1)) {
			continue;
		}

		$modes[$code] = array(
			'label' => $modedef['label'],
			'picto' => $modedef['picto'],
			'provider' => $modedef['provider'],
			'minkm' => (float) getDolGlobalString($constprefix.'_MINKM', '0'),
			'maxkm' => (float) getDolGlobalString($constprefix.'_MAXKM', '0'),
			'url' => $modedef['url_const'] ? getDolGlobalString($modedef['url_const'], $modedef['url_default']) : '',
		);
	}

	return $modes;
}

/**
 * Return the establishments (HRM module) distances can be computed from: the open ones of the
 * current entity having at least a town.
 *
 * @param	DoliDB	$db		Database handler
 * @return	array<int,array{label:string,address:string,zip:string,town:string,country_code:string}>	Indexed by id
 */
function distanceGetEstablishments($db)
{
	global $conf;
	static $cache = array();	// By entity: the scheduled jobs may switch from one to another

	if (isset($cache[$conf->entity])) {
		return $cache[$conf->entity];
	}

	$sql = "SELECT e.rowid, e.label, e.address, e.zip, e.town, c.code as country_code";
	$sql .= " FROM ".$db->prefix()."establishment as e";
	$sql .= " LEFT JOIN ".$db->prefix()."c_country as c ON c.rowid = e.fk_country";
	$sql .= " WHERE e.entity IN (".getEntity('establishment').")";
	$sql .= " AND e.status = 1";
	$sql .= " AND e.town IS NOT NULL AND e.town <> ''";
	$sql .= " ORDER BY e.label ASC, e.rowid ASC";

	$resql = $db->query($sql);
	if (!$resql) {
		dol_syslog('distanceGetEstablishments: '.$db->lasterror(), LOG_ERR);
		return array();
	}

	$cache[$conf->entity] = array();
	while ($obj = $db->fetch_object($resql)) {
		$cache[$conf->entity][(int) $obj->rowid] = array(
			'label' => (string) $obj->label,
			'address' => (string) $obj->address,
			'zip' => (string) $obj->zip,
			'town' => (string) $obj->town,
			'country_code' => (string) $obj->country_code,
		);
	}
	$db->free($resql);

	return $cache[$conf->entity];
}

/**
 * Return every origin distances are computed from: the reference address (0) then, if the option
 * is on, the establishments.
 *
 * @param	DoliDB	$db		Database handler
 * @return	array<int,string>	Labels indexed by origin id
 */
function distanceGetOrigins($db)
{
	global $langs;

	$langs->load('distance@distance');

	$origins = array(0 => $langs->transnoentitiesnoconv('DistanceOriginTitle'));
	if (getDolGlobalInt('DISTANCE_USE_ESTABLISHMENTS')) {
		foreach (distanceGetEstablishments($db) as $id => $establishment) {
			$origins[$id] = $establishment['label'];
		}
	}

	return $origins;
}

/**
 * Return the origin to use for a user: their establishment, or the reference address (0) when the
 * option is off, or when they have no establishment or one that cannot be used (closed, no town).
 *
 * The native column llx_user.fk_establishment is read directly: the User class only handles it
 * since Dolibarr 20.
 *
 * @param	DoliDB	$db		Database handler
 * @param	User	$user	User
 * @return	int
 */
function distanceGetUserEstablishment($db, $user)
{
	if (!getDolGlobalInt('DISTANCE_USE_ESTABLISHMENTS') || empty($user->id)) {
		return 0;
	}

	$id = 0;
	$resql = $db->query("SELECT fk_establishment FROM ".$db->prefix()."user WHERE rowid = ".((int) $user->id));
	if ($resql) {
		$obj = $db->fetch_object($resql);
		$id = $obj ? (int) $obj->fk_establishment : 0;
		$db->free($resql);
	}

	return array_key_exists($id, distanceGetOrigins($db)) ? $id : 0;
}

/**
 * Tell if a user may change the establishment of a user (same rule as the native user card).
 *
 * @param	User	$user		User making the change
 * @param	int		$userid		Id of the user modified
 * @return	bool
 */
function distanceCanSetUserEstablishment($user, $userid)
{
	return !empty($user->admin) || $user->hasRight('user', $user->id == $userid ? 'self' : 'user', 'write');
}

/**
 * Format a duration in seconds into a short human readable string (ex: "45 min", "1h55").
 *
 * @param	int	$sec	Duration in seconds
 * @return	string
 */
function distanceFormatDuration($sec)
{
	$sec = (int) $sec;
	if ($sec <= 0) {
		return '0 min';
	}

	$minutes = (int) round($sec / 60);
	if ($minutes < 60) {
		return $minutes.' min';
	}

	$hours = (int) floor($minutes / 60);
	$rest = $minutes % 60;

	return $hours.'h'.sprintf('%02d', $rest);
}

/**
 * Format a distance in meters into a short human readable string (ex: "12.3 km").
 *
 * @param	float	$meters	Distance in meters
 * @return	string
 */
function distanceFormatKm($meters)
{
	return round(((float) $meters) / 1000, 1).' km';
}

/**
 * Build the one-line summary of the usable results of a thirdparty, ex:
 * "<picto> 9 min / 12 km | <picto> 15 min | <picto> 48 min".
 * Modes without a usable result are left out.
 *
 * @param	array<string,array<string,mixed>>	$rows	Rows indexed by mode, as returned by Distance::fetchByThirdparty()
 * @param	string								$originlabel	Name of the establishment distances are computed from, if any
 * @return	string									HTML, empty if there is nothing to show
 */
function distanceRenderSummaryLine($rows, $originlabel = '')
{
	global $langs;

	$items = array();
	foreach (distanceGetModesDefinition() as $code => $modedef) {
		if (empty($rows[$code]) || $rows[$code]['status'] != 'ok' || empty($rows[$code]['duration_sec'])) {
			continue; // No usable result for this mode: nothing is shown, as requested.
		}

		$text = distanceFormatDuration($rows[$code]['duration_sec']);
		if ($code == 'car') {
			// Rounded to the kilometer: the exact value stays available in the title below.
			$km = ((float) $rows[$code]['distance_m']) / 1000;
			$text .= ' / '.round($km, $km < 10 ? 1 : 0).' km';
		}

		$title = $langs->trans($modedef['label']).' : '.distanceFormatKm($rows[$code]['distance_m']);
		$items[] = '<span class="nowraponall" title="'.dol_escape_htmltag($title).'">'
			.img_picto('', $modedef['picto'], 'class="paddingrightonly"')
			.$text
			.'</span>';
	}

	$line = implode(' &nbsp;|&nbsp; ', $items);
	if ($line !== '' && $originlabel !== '') {
		$line .= ' <span class="opacitymedium">('.dol_escape_htmltag($langs->trans('DistanceFrom', $originlabel)).')</span>';
	}

	return $line;
}

/**
 * Prepare admin pages header
 *
 * @return array<array{string,string,string}>
 */
function distanceAdminPrepareHead()
{
	global $langs, $conf;

	// global $db;
	// $extrafields = new ExtraFields($db);
	// $extrafields->fetch_name_optionals_label('myobject');

	$langs->load("distance@distance");

	$h = 0;
	$head = array();

	$head[$h][0] = dol_buildpath("/distance/admin/setup.php", 1);
	$head[$h][1] = $langs->trans("Settings");
	$head[$h][2] = 'settings';
	$h++;

	/*
	$head[$h][0] = dol_buildpath("/distance/admin/myobject_extrafields.php", 1);
	$head[$h][1] = $langs->trans("ExtraFields");
	$nbExtrafields = (isset($extrafields->attributes['myobject']['label']) && is_countable($extrafields->attributes['myobject']['label'])) ? count($extrafields->attributes['myobject']['label']) : 0;
	if ($nbExtrafields > 0) {
		$head[$h][1] .= '<span class="badge marginleftonlyshort">' . $nbExtrafields . '</span>';
	}
	$head[$h][2] = 'myobject_extrafields';
	$h++;

	$head[$h][0] = dol_buildpath("/distance/admin/myobjectline_extrafields.php", 1);
	$head[$h][1] = $langs->trans("ExtraFieldsLines");
	$nbExtrafields = (isset($extrafields->attributes['myobjectline']['label']) && is_countable($extrafields->attributes['myobjectline']['label'])) ? count($extrafields->attributes['myobject']['label']) : 0;
	if ($nbExtrafields > 0) {
		$head[$h][1] .= '<span class="badge marginleftonlyshort">' . $nbExtrafields . '</span>';
	}
	$head[$h][2] = 'myobject_extrafieldsline';
	$h++;
	*/

	$head[$h][0] = dol_buildpath("/distance/admin/about.php", 1);
	$head[$h][1] = $langs->trans("About");
	$head[$h][2] = 'about';
	$h++;

	// Show more tabs from modules
	// Entries must be declared in modules descriptor with line
	//$this->tabs = array(
	//	'entity:+tabname:Title:@distance:/distance/mypage.php?id=__ID__'
	//); // to add new tab
	//$this->tabs = array(
	//	'entity:-tabname:Title:@distance:/distance/mypage.php?id=__ID__'
	//); // to remove a tab
	complete_head_from_modules($conf, $langs, null, $head, $h, 'distance@distance');

	complete_head_from_modules($conf, $langs, null, $head, $h, 'distance@distance', 'remove');

	return $head;
}
