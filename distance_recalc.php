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
 * \file    distance/distance_recalc.php
 * \ingroup distance
 * \brief   Manual (forced) recalculation of the distances of one thirdparty, triggered by the
 *          button added to the thirdparty banner. Always redirects back to the thirdparty card.
 */

// This page performs a write action from a GET link (the banner button): force the built-in
// CSRF token check of main.inc.php (see main.inc.php, constant CSRFCHECK_WITH_TOKEN).
if (!defined('CSRFCHECK_WITH_TOKEN')) {
	define('CSRFCHECK_WITH_TOKEN', '1');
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

require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once __DIR__.'/class/distancemanager.class.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array('errors', 'companies', 'distance@distance'));

$id = GETPOSTINT('id');
$action = GETPOST('action', 'aZ09');

if (!isModEnabled('distance')) {
	accessforbidden();
}
if (!$user->hasRight('societe', 'creer')) {
	accessforbidden();
}
if ($action !== 'recalc' || !$id) {
	// Either the token was missing/invalid (main.inc.php strips 'action' from $_GET in that
	// case) or the page was reached without going through the banner button.
	accessforbidden($langs->trans('DistanceBadRequest'));
}

$object = new Societe($db);
$result = $object->fetch($id);
if ($result <= 0) {
	accessforbidden($langs->trans('ErrorRecordNotFound'));
}

$manager = new DistanceManager($db);
$result = $manager->computeThirdpartyForUser($object, $user, true); // force = manual recalculation always overwrites

if ($result < 0) {
	setEventMessages($manager->error, $manager->getLog(), 'errors');
} else {
	setEventMessages($langs->trans('DistanceRecalculated'), null);
	if (isModEnabled('cron') && count(distanceGetOrigins($db)) > 1) {
		setEventMessages($langs->trans('DistanceOthersInBackground'), null);
	}
}

header('Location: '.DOL_URL_ROOT.'/societe/card.php?socid='.((int) $object->id));
exit;
