<?php
/* Copyright (C) 2001-2005  Rodolphe Quiedeville    <rodolphe@quiedeville.org>
 * Copyright (C) 2004-2015  Laurent Destailleur     <eldy@users.sourceforge.net>
 * Copyright (C) 2026		François Brichart			<francois@disqutons.fr>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 *	\file       distance/distanceindex.php
 *	\ingroup    distance
 *	\brief      List of thirdparties with their computed distances/durations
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
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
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

require_once __DIR__.'/lib/distance.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array("companies", "distance@distance"));

if (!isModEnabled('distance')) {
	accessforbidden();
}
if (!$user->hasRight('societe', 'lire')) {
	accessforbidden();
}

$sortfield = GETPOST('sortfield', 'aZ09comma');
$sortorder = GETPOST('sortorder', 'aZ09comma');
if (!$sortfield) {
	$sortfield = 's.nom';
}
if (!$sortorder) {
	$sortorder = 'ASC';
}

// Origin of the distances: the establishment of the user, unless another one is asked for.
$origins = distanceGetOrigins($db);
$origin = GETPOSTISSET('origin') ? GETPOSTINT('origin') : distanceGetUserEstablishment($db, $user);
if (!array_key_exists($origin, $origins)) {
	$origin = 0;
}


/*
 * View
 */

llxHeader("", $langs->trans("DistanceArea"), '', '', 0, 0, '', '', '', 'mod-distance page-index');

print load_fiche_titre($langs->trans("DistanceArea"), '', 'far fa-map');

if (count($origins) > 1) {
	print '<form method="GET" action="'.dol_escape_htmltag($_SERVER["PHP_SELF"]).'">';
	print $langs->trans("DistanceOrigin").' : '.Form::selectarray('origin', $origins, $origin, 0, 0, 0, '', 0, 0, 0, '', 'minwidth200');
	print ' <input type="submit" class="button smallpaddingimp" value="'.dol_escape_htmltag($langs->trans("Refresh")).'">';
	print '</form><br>';
}

$modes = distanceGetModesDefinition();

$sql = "SELECT s.rowid, s.nom, s.name_alias, s.address, s.zip, s.town, s.email, s.phone,";
$sql .= " s.client, s.fournisseur, s.code_client, s.code_fournisseur, s.canvas, s.status, s.entity";
$sql .= " FROM ".MAIN_DB_PREFIX."societe as s";
$sql .= " WHERE s.entity IN (".getEntity('societe').")";
$sql .= " AND EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."distance_distance d WHERE d.fk_soc = s.rowid AND d.fk_establishment = ".((int) $origin).")";
$sql .= $db->order($sortfield, $sortorder);

$resql = $db->query($sql);
if (!$resql) {
	dol_print_error($db);
} else {
	$num = $db->num_rows($resql);

	print '<table class="noborder centpercent liste">';
	print '<tr class="liste_titre">';
	print '<th>'.$langs->trans("ThirdParty").'</th>';
	print '<th>'.$langs->trans("Address").'</th>';
	foreach ($modes as $code => $modedef) {
		print '<th class="center">'.img_picto($langs->trans($modedef['label']), $modedef['picto']).' '.$langs->trans($modedef['label']).'</th>';
	}
	print '</tr>';

	if ($num > 0) {
		require_once __DIR__.'/class/distance.class.php';
		$distancedao = new Distance($db);
		$thirdpartystatic = new Societe($db);

		while ($obj = $db->fetch_object($resql)) {
			$thirdpartystatic->id = (int) $obj->rowid;
			$thirdpartystatic->name = $obj->nom;
			$thirdpartystatic->name_alias = $obj->name_alias;
			$thirdpartystatic->address = $obj->address;
			$thirdpartystatic->zip = $obj->zip;
			$thirdpartystatic->town = $obj->town;
			$thirdpartystatic->email = $obj->email;
			$thirdpartystatic->phone = $obj->phone;
			$thirdpartystatic->client = $obj->client;
			$thirdpartystatic->fournisseur = $obj->fournisseur;
			$thirdpartystatic->code_client = $obj->code_client;
			$thirdpartystatic->code_fournisseur = $obj->code_fournisseur;
			$thirdpartystatic->canvas = $obj->canvas;
			$thirdpartystatic->status = $obj->status;
			$thirdpartystatic->entity = $obj->entity;

			print '<tr class="oddeven">';
			print '<td class="tdoverflowmax300">'.$thirdpartystatic->getNomUrl(1).'</td>';
			print '<td>'.dol_escape_htmltag(trim($obj->zip.' '.$obj->town)).'</td>';

			$rows = $distancedao->fetchByThirdparty($obj->rowid, $origin);
			foreach ($modes as $code => $modedef) {
				print '<td class="center">';
				if (is_array($rows) && !empty($rows[$code]) && $rows[$code]['status'] == 'ok' && !empty($rows[$code]['duration_sec'])) {
					print distanceFormatDuration($rows[$code]['duration_sec']);
					print '<br><span class="opacitymedium">'.distanceFormatKm($rows[$code]['distance_m']).'</span>';
				} else {
					print '<span class="opacitymedium">-</span>';
				}
				print '</td>';
			}
			print '</tr>';
		}
	} else {
		print '<tr class="oddeven"><td colspan="'.(2 + count($modes)).'" class="opacitymedium">'.$langs->trans("None").'</td></tr>';
	}
	print '</table>';
	$db->free($resql);
}

if ($user->admin) {
	print '<br><a href="'.dol_buildpath('/distance/admin/setup.php', 1).'">'.$langs->trans("DistanceSetup").'</a>';
}

// End of page
llxFooter();
$db->close();
