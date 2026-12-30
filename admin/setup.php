<?php
/* Copyright (C) 2004-2017  Laurent Destailleur     <eldy@users.sourceforge.net>
 * Copyright (C) 2024       Frédéric France         <frederic.france@free.fr>
 * Copyright (C) 2026		François Brichart			<francois@disqutons.fr>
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
 * \file    distance/admin/setup.php
 * \ingroup distance
 * \brief   Distance setup page.
 */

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
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

// Libraries
require_once DOL_DOCUMENT_ROOT."/core/lib/admin.lib.php";
require_once DOL_DOCUMENT_ROOT."/core/lib/files.lib.php";
require_once '../lib/distance.lib.php';
require_once '../class/distancemanager.class.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var HookManager $hookmanager
 * @var Translate $langs
 * @var User $user
 */

// Translations
$langs->loadLangs(array("admin", "companies", "hrm", "distance@distance"));

$hookmanager->initHooks(array('distancesetup', 'globalsetup'));

// Parameters
$action = GETPOST('action', 'aZ09');
$backtopage = GETPOST('backtopage', 'alpha');

$error = 0;

// Access control
if (!$user->admin) {
	accessforbidden();
}

$logfile = DOL_DATA_ROOT.'/distance/temp/masscalc.log';


/*
 * Actions
 */

if ($action == 'update' && !empty($user->admin)) {
	dolibarr_set_const($db, 'DISTANCE_ORIGIN_ADDRESS', GETPOST('DISTANCE_ORIGIN_ADDRESS', 'alphanohtml'), 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'DISTANCE_ORIGIN_ZIP', GETPOST('DISTANCE_ORIGIN_ZIP', 'alphanohtml'), 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'DISTANCE_ORIGIN_TOWN', GETPOST('DISTANCE_ORIGIN_TOWN', 'alphanohtml'), 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'DISTANCE_ORIGIN_COUNTRY_CODE', GETPOST('DISTANCE_ORIGIN_COUNTRY_CODE', 'aZ09'), 'chaine', 0, '', $conf->entity);

	dolibarr_set_const($db, 'DISTANCE_USE_ESTABLISHMENTS', GETPOST('DISTANCE_USE_ESTABLISHMENTS', 'aZ09') ? '1' : '0', 'chaine', 0, '', $conf->entity);

	foreach (distanceGetModesDefinition() as $code => $modedef) {
		$constprefix = 'DISTANCE_MODE_'.strtoupper($code);
		dolibarr_set_const($db, $constprefix.'_ENABLED', GETPOST($constprefix.'_ENABLED', 'aZ09') ? '1' : '0', 'chaine', 0, '', $conf->entity);
		dolibarr_set_const($db, $constprefix.'_MINKM', price2num(GETPOST($constprefix.'_MINKM', 'alphanohtml')), 'chaine', 0, '', $conf->entity);
		dolibarr_set_const($db, $constprefix.'_MAXKM', price2num(GETPOST($constprefix.'_MAXKM', 'alphanohtml')), 'chaine', 0, '', $conf->entity);
		dolibarr_set_const($db, $modedef['url_const'], GETPOST($modedef['url_const'], 'alphanohtml'), 'chaine', 0, '', $conf->entity);
	}

	dolibarr_set_const($db, 'DISTANCE_NOMINATIM_URL', GETPOST('DISTANCE_NOMINATIM_URL', 'alphanohtml'), 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'DISTANCE_NOMINATIM_EMAIL', GETPOST('DISTANCE_NOMINATIM_EMAIL', 'alphanohtml'), 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'DISTANCE_USER_AGENT', GETPOST('DISTANCE_USER_AGENT', 'alphanohtml'), 'chaine', 0, '', $conf->entity);

	setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
	header('Location: '.$_SERVER["PHP_SELF"]);
	exit;
}

// The mass computation itself runs client-side as a series of AJAX calls to
// distance_masscalc_ajax.php (see the JS below): this gives a progress bar and lets the user
// stop the run and resume it later, which a single long PHP request cannot offer.
$manager = new DistanceManager($db);
$nbeligible = $manager->countEligibleThirdparties();
$origins = distanceGetOrigins($db);


/*
 * View
 */

$form = new Form($db);

$help_url = '';
$title = "DistanceSetup";

llxHeader('', $langs->trans($title), $help_url, '', 0, 0, '', '', '', 'mod-distance page-admin');

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre($langs->trans($title), $linkback, 'title_setup');

$head = distanceAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $langs->trans($title), -1, "distance@distance");

echo '<span class="opacitymedium">'.$langs->trans("DistanceSetupPage").'</span><br><br>';

print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="update">';

// Reference (origin) address
print load_fiche_titre($langs->trans("DistanceOriginTitle"), '', '');
print '<span class="opacitymedium">'.$langs->trans("DistanceOriginDesc").'</span><br><br>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans("Parameter").'</td><td>'.$langs->trans("Value").'</td></tr>';

print '<tr class="oddeven"><td class="titlefieldcreate">'.$langs->trans("CompanyAddress").'</td><td>';
print '<textarea name="DISTANCE_ORIGIN_ADDRESS" class="quatrevingtpercent" rows="2" placeholder="'.dol_escape_htmltag($langs->trans("DistanceOriginAddressPlaceholder")).'">'.dol_escape_htmltag(getDolGlobalString('DISTANCE_ORIGIN_ADDRESS')).'</textarea>';
print '</td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans("CompanyZip").'</td><td>';
print '<input type="text" name="DISTANCE_ORIGIN_ZIP" class="width100" value="'.dol_escape_htmltag(getDolGlobalString('DISTANCE_ORIGIN_ZIP')).'">';
print '</td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans("CompanyTown").'</td><td>';
print '<input type="text" name="DISTANCE_ORIGIN_TOWN" class="minwidth200" value="'.dol_escape_htmltag(getDolGlobalString('DISTANCE_ORIGIN_TOWN')).'">';
print '</td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans("Country").'</td><td>';
print $form->select_country(getDolGlobalString('DISTANCE_ORIGIN_COUNTRY_CODE'), 'DISTANCE_ORIGIN_COUNTRY_CODE', '', 0, 'minwidth200', 'code2');
print '</td></tr>';
print '</table><br>';

// Establishments
$nbestablishments = count(distanceGetEstablishments($db));
print load_fiche_titre($langs->trans("Establishments"), '', '');
print '<span class="opacitymedium">'.$langs->trans("DistanceEstablishmentsDesc").'</span><br><br>';
print '<table class="noborder centpercent">';
print '<tr class="oddeven"><td class="titlefieldcreate">'.$langs->trans("DistanceUseEstablishments").'</td><td>';
print '<input type="checkbox" name="DISTANCE_USE_ESTABLISHMENTS" value="1"'.(getDolGlobalInt('DISTANCE_USE_ESTABLISHMENTS') ? ' checked' : '').'>';
print ' <a href="'.DOL_URL_ROOT.'/hrm/admin/admin_establishment.php">'.$langs->trans("DistanceEstablishmentsUsable", $nbestablishments).'</a>';
if (getDolGlobalInt('DISTANCE_USE_ESTABLISHMENTS') && !isModEnabled('cron')) {
	print '<br>'.img_warning().' '.$langs->trans("DistanceEstablishmentsNoCron");
}
print '</td></tr>';
print '</table><br>';

// Transport modes
print load_fiche_titre($langs->trans("DistanceModesTitle"), '', '');
print '<span class="opacitymedium">'.$langs->trans("DistanceModesDesc").'</span><br><br>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans("DistanceMode").'</td>';
print '<td class="center">'.$langs->trans("Enabled").'</td>';
print '<td>'.$langs->trans("DistanceMinKm").'</td>';
print '<td>'.$langs->trans("DistanceMaxKm").'</td>';
print '<td>'.$langs->trans("DistanceRoutingUrl").'</td>';
print '</tr>';

foreach (distanceGetModesDefinition() as $code => $modedef) {
	$constprefix = 'DISTANCE_MODE_'.strtoupper($code);

	print '<tr class="oddeven">';
	print '<td>'.img_picto('', $modedef['picto'], 'class="paddingrightonly"').$langs->trans($modedef['label']).'</td>';
	print '<td class="center"><input type="checkbox" name="'.$constprefix.'_ENABLED" value="1"'.(getDolGlobalInt($constprefix.'_ENABLED', 1) ? ' checked' : '').'></td>';
	print '<td><input type="text" name="'.$constprefix.'_MINKM" class="width75" value="'.dol_escape_htmltag(getDolGlobalString($constprefix.'_MINKM', '0')).'"> km ('.$langs->trans("DistanceMinKmHint").')</td>';
	print '<td><input type="text" name="'.$constprefix.'_MAXKM" class="width75" value="'.dol_escape_htmltag(getDolGlobalString($constprefix.'_MAXKM', '0')).'"> km ('.$langs->trans("DistanceMaxKmHint").')</td>';
	print '<td><input type="text" name="'.$modedef['url_const'].'" class="minwidth400" value="'.dol_escape_htmltag(getDolGlobalString($modedef['url_const'], $modedef['url_default'])).'"></td>';
	print '</tr>';
}
print '</table><br>';

// Nominatim (geocoding)
print load_fiche_titre($langs->trans("DistanceNominatimTitle"), '', '');
print '<span class="opacitymedium">'.$langs->trans("DistanceNominatimDesc").'</span><br><br>';
print '<table class="noborder centpercent">';
print '<tr class="oddeven"><td class="titlefieldcreate">'.$langs->trans("DistanceNominatimUrl").'</td><td>';
print '<input type="text" name="DISTANCE_NOMINATIM_URL" class="minwidth400" value="'.dol_escape_htmltag(getDolGlobalString('DISTANCE_NOMINATIM_URL', 'https://nominatim.openstreetmap.org')).'">';
print '</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("DistanceNominatimEmail").'</td><td>';
print '<input type="text" name="DISTANCE_NOMINATIM_EMAIL" class="minwidth300" value="'.dol_escape_htmltag(getDolGlobalString('DISTANCE_NOMINATIM_EMAIL')).'"> <span class="opacitymedium">('.$langs->trans("DistanceNominatimEmailHint").')</span>';
print '</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("DistanceUserAgent").'</td><td>';
print '<input type="text" name="DISTANCE_USER_AGENT" class="minwidth300" value="'.dol_escape_htmltag(getDolGlobalString('DISTANCE_USER_AGENT', 'Dolibarr-DistanceModule/1.2')).'">';
print '</td></tr>';
print '</table><br>';

print '<div class="center">';
print '<input type="submit" class="button" name="save" value="'.$langs->trans('Save').'">';
print '</div>';

print '</form>';

print '<br>';

// Mass computation
print load_fiche_titre($langs->trans("DistanceMassCalcTitle"), '', '');
print '<span class="opacitymedium">'.$langs->trans("DistanceMassCalcDesc").'</span><br><br>';

print '<div id="distance-masscalc">';
if (count($origins) > 1) {
	print $langs->trans("DistanceOrigin").' : ';
	print Form::selectarray('distance-masscalc-origin', array(-1 => $langs->transnoentitiesnoconv("DistanceAllOrigins")) + $origins, -1, 0, 0, 0, '', 0, 0, 0, '', 'minwidth200');
	print '<br><br>';
}
print '<label><input type="checkbox" id="distance-masscalc-force"> '.$langs->trans("DistanceMassCalcForce").'</label><br><br>';
print '<input type="button" class="button" id="distance-masscalc-start" value="'.dol_escape_htmltag($langs->trans("DistanceMassCalcLaunch")).'">';
print ' <input type="button" class="button butActionDelete" id="distance-masscalc-stop" value="'.dol_escape_htmltag($langs->trans("DistanceMassCalcStop")).'" style="display: none;">';

print '<div id="distance-masscalc-progresswrap" style="display: none; margin-top: 15px; max-width: 600px;">';
print '<div style="border: 1px solid #ccc; border-radius: 4px; background: #f0f0f0; height: 22px;">';
print '<div id="distance-masscalc-progressbar" style="height: 100%; width: 0%; background: #6c6; border-radius: 4px; transition: width 0.3s;"></div>';
print '</div>';
print '<div id="distance-masscalc-progresstext" class="opacitymedium" style="margin-top: 5px;"></div>';
print '</div>';

print '<br><b>'.$langs->trans("DistanceMassCalcLog").'</b> <span class="opacitymedium">('.$langs->trans("DistanceMassCalcLogHint").')</span>';
print '<textarea readonly id="distance-masscalc-log" class="centpercent" rows="15" style="font-family: monospace;">';
if (file_exists($logfile)) {
	print dol_escape_htmltag(file_get_contents($logfile));
}
print '</textarea>';
print '</div>';

?>
<script>
jQuery(document).ready(function () {
	var ajaxUrl = <?php echo json_encode(dol_buildpath('/distance/distance_masscalc_ajax.php', 1)); ?>;
	var token = <?php echo json_encode(newToken()); ?>;
	var nbeligible = <?php echo (int) $nbeligible; ?>;
	var total = nbeligible;
	var allorigins = <?php echo json_encode(array_keys($origins)); ?>;
	var origins = [];	// Origins of the current run, processed one after the other
	var originindex = 0;
	var newrun = 0;
	var batchsize = 5;
	var running = false;
	var cursor = 0;
	var stats = {nb_soc: 0, nb_computed: 0, nb_error: 0};
	var lbl = {
		computations: <?php echo json_encode($langs->transnoentitiesnoconv("DistanceMassCalcComputations")); ?>,
		errors: <?php echo json_encode($langs->transnoentitiesnoconv("DistanceMassCalcErrors")); ?>,
		finished: <?php echo json_encode($langs->transnoentitiesnoconv("DistanceMassCalcFinished")); ?>,
		stopped: <?php echo json_encode($langs->transnoentitiesnoconv("DistanceMassCalcStopped")); ?>,
		serverError: <?php echo json_encode($langs->transnoentitiesnoconv("DistanceMassCalcServerError", "%s")); ?>,
		invalidResponse: <?php echo json_encode($langs->transnoentitiesnoconv("DistanceMassCalcInvalidResponse")); ?>,
		networkError: <?php echo json_encode($langs->transnoentitiesnoconv("DistanceMassCalcNetworkError")); ?>
	};

	var $start = $('#distance-masscalc-start');
	var $stop = $('#distance-masscalc-stop');
	var $wrap = $('#distance-masscalc-progresswrap');
	var $bar = $('#distance-masscalc-progressbar');
	var $text = $('#distance-masscalc-progresstext');
	var $log = $('#distance-masscalc-log');

	function appendLog(lines) {
		if (!lines || !lines.length) {
			return;
		}
		$log.val($log.val() + lines.join("\n") + "\n");
		$log.scrollTop($log[0].scrollHeight);
	}

	function updateProgress() {
		var pct = total > 0 ? Math.min(100, Math.round((stats.nb_soc / total) * 100)) : 100;
		$bar.css('width', pct + '%');
		$text.text(stats.nb_soc + ' / ' + total + ' - ' + stats.nb_computed + ' ' + lbl.computations + ', ' + stats.nb_error + ' ' + lbl.errors);
	}

	function runBatch() {
		if (!running) {
			return;
		}
		$.post(ajaxUrl, {
			token: token,
			action: 'batch',
			cursor: cursor,
			origin: origins[originindex],
			newrun: newrun,
			batchsize: batchsize,
			force: $('#distance-masscalc-force').is(':checked') ? 1 : 0
		}, null, 'json').done(function (data) {
			if (!data || data.error) {
				appendLog([lbl.serverError.replace('%s', data ? data.error : lbl.invalidResponse)]);
				stopRun();
				return;
			}
			newrun = 0;
			cursor = data.cursor;
			stats.nb_soc += data.nb_soc;
			stats.nb_computed += data.nb_computed;
			stats.nb_error += data.nb_error;
			appendLog(data.log);
			updateProgress();

			if (data.done && originindex < origins.length - 1) {
				originindex++;
				cursor = 0;
			} else if (data.done) {
				appendLog([lbl.finished]);
				stopRun();
				return;
			}

			setTimeout(runBatch, 200);
		}).fail(function () {
			appendLog([lbl.networkError]);
			stopRun();
		});
	}

	function stopRun() {
		running = false;
		$start.prop('disabled', false).show();
		$stop.hide();
	}

	$start.on('click', function () {
		if (!confirm(<?php echo json_encode($langs->transnoentitiesnoconv("DistanceMassCalcConfirm")); ?>)) {
			return;
		}
		var chosen = parseInt($('#distance-masscalc-origin').val(), 10);
		origins = chosen >= 0 ? [chosen] : allorigins;
		originindex = 0;
		total = nbeligible * origins.length;
		newrun = 1;
		running = true;
		cursor = 0;
		stats = {nb_soc: 0, nb_computed: 0, nb_error: 0};
		$log.val('');
		$wrap.show();
		$start.prop('disabled', true).hide();
		$stop.show();
		updateProgress();
		runBatch();
	});

	$stop.on('click', function () {
		appendLog([lbl.stopped]);
		stopRun();
	});
});
</script>
<?php

print dol_get_fiche_end();

llxFooter();
$db->close();
