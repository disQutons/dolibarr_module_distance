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
 * @return	string									HTML, empty if there is nothing to show
 */
function distanceRenderSummaryLine($rows)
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

	return implode(' &nbsp;|&nbsp; ', $items);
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
