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
 * \file    distance/distance_masscalc_ajax.php
 * \ingroup distance
 * \brief   AJAX endpoint used by the mass computation progress bar (admin/setup.php): processes
 *          one batch of thirdparties per call, so the browser can show live progress and offer
 *          a "Stop" button that simply stops requesting further batches. The run can always be
 *          resumed later by starting again from cursor 0: already computed thirdparties are
 *          skipped instantly (no network call), see DistanceManager::massComputeBatch().
 */

if (!defined('CSRFCHECK_WITH_TOKEN')) {
	define('CSRFCHECK_WITH_TOKEN', '1');
}
if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
}

// Load Dolibarr environment
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

require_once __DIR__.'/class/distancemanager.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var User $user
 */

top_httphead('application/json');

$logfile = DOL_DATA_ROOT.'/distance/temp/masscalc.log';

if (!isModEnabled('distance') || empty($user->admin)) {
	http_response_code(403);
	echo json_encode(array('error' => 'Forbidden'));
	exit;
}

$action = GETPOST('action', 'aZ09');
if ($action !== 'batch') {
	// Either the request did not go through the expected form (missing action), or the CSRF
	// token was invalid and main.inc.php already stripped it from the request.
	http_response_code(403);
	echo json_encode(array('error' => 'InvalidTokenOrRequest'));
	exit;
}

$cursor = GETPOSTINT('cursor');
$batchsize = GETPOSTINT('batchsize');
if ($batchsize < 1 || $batchsize > 50) {
	$batchsize = 5;
}
$force = (bool) GETPOSTINT('force');
$origin = GETPOSTINT('origin');
if (!array_key_exists($origin, distanceGetOrigins($db))) {
	http_response_code(400);
	echo json_encode(array('error' => 'BadOrigin'));
	exit;
}

// (Re)start the rolling log file when a new run starts: it is never kept longer than the last run
// on purpose. The cursor alone is not enough: it goes back to 0 for each origin.
if (GETPOSTINT('newrun')) {
	dol_mkdir(dirname($logfile));
	file_put_contents($logfile, '');
}

$manager = new DistanceManager($db);
set_time_limit(120);
$result = $manager->massComputeBatch($cursor, $batchsize, $force, $origin);

if (!empty($result['log'])) {
	file_put_contents($logfile, implode("\n", $result['log'])."\n", FILE_APPEND);
}

echo json_encode($result);
