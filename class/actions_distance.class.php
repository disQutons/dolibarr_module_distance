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
 * \file    distance/class/actions_distance.class.php
 * \ingroup distance
 * \brief   Hooks for the Distance module: adds the recalculate button and the distance/duration
 *          line to the thirdparty banner (context 'thirdpartycard'), and the distance/duration
 *          line to the thirdparty tooltip (context 'societedao'). Also adds the establishment to
 *          the user card (context 'usercard'): Dolibarr stores it but has no field to fill it in.
 */

require_once __DIR__.'/distance.class.php';
require_once __DIR__.'/../lib/distance.lib.php';

class ActionsDistance
{
	/**
	 * Must stay in sync with $this->picto in core/modules/modDistance.class.php: the
	 * recalculate button uses the module picto, as requested (no label, icon only).
	 */
	const MODULE_PICTO = 'far fa-map';

	/**
	 * @var DoliDB
	 */
	public $db;

	/**
	 * @var string
	 */
	public $error = '';

	/**
	 * @var string[]
	 */
	public $errors = array();

	/**
	 * @var string HTML result returned to the hook caller
	 */
	public $resprints = '';

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Hook 'formDolBanner': adds the recalculate button next to the vCard link, and the
	 * distance/duration line right after the address, in the thirdparty banner.
	 *
	 * @param	array			$parameters		Hook parameters (morehtmlref passed by reference)
	 * @param	CommonObject	$object			Current object (Societe)
	 * @param	string			$action			Current action code
	 * @return	int
	 */
	public function formDolBanner($parameters, &$object, &$action)
	{
		global $db, $langs, $conf, $user;

		if ($parameters['currentcontext'] != 'thirdpartycard') {
			return 0;
		}
		if (empty($object->id) || $object->element != 'societe') {
			return 0;
		}

		$langs->load('distance@distance');

		// Button (module picto only, no label) inserted right after the vCard link.
		$url = dol_buildpath('/distance/distance_recalc.php', 1).'?id='.((int) $object->id).'&action=recalc&token='.newToken();
		$button = '<a href="'.$url.'" class="refid" title="'.dol_escape_htmltag($langs->trans('DistanceRecalculate')).'">';
		$button .= img_picto($langs->trans('DistanceRecalculate'), self::MODULE_PICTO, 'class="valignmiddle marginleftonly paddingrightonly"');
		$button .= '</a>';

		if (preg_match('/(<a[^>]*vcard\.php[^>]*>.*?<\/a>)/s', $parameters['morehtmlref'], $m)) {
			$parameters['morehtmlref'] = str_replace($m[1], $m[1].$button, $parameters['morehtmlref']);
		} else {
			$parameters['morehtmlref'] .= $button;
		}

		// Distance/duration line, shown right after the address block.
		$distancedao = new Distance($db);
		$originid = distanceGetUserEstablishment($db, $user);
		$rows = $distancedao->fetchByThirdparty($object->id, $originid);
		if (is_array($rows)) {
			$origins = distanceGetOrigins($db);
			$line = distanceRenderSummaryLine($rows, $originid > 0 ? $origins[$originid] : '');
			if ($line !== '') {
				$parameters['morehtmlref'] .= '<div class="refidno refaddress">'.$line.'</div>';
			}
		}

		return 0;
	}

	/**
	 * Hook 'getTooltipContent': adds the distance/duration line to the thirdparty tooltip, right
	 * after the address. Only called when tooltips are loaded through ajax (MAIN_ENABLE_AJAX_TOOLTIP,
	 * the default): Societe::getNomUrl() does not run this hook otherwise.
	 *
	 * @param	array			$parameters		Hook parameters (tooltipcontentarray passed by reference)
	 * @param	CommonObject	$object			Current object
	 * @param	string			$action			Current action code
	 * @return	int
	 */
	public function getTooltipContent($parameters, &$object, &$action)
	{
		global $db, $langs, $user;

		if (empty($object->id) || $object->element != 'societe') {
			return 0;
		}

		// 'address' also holds the country when there is no address. Otherwise fall back on the
		// separator closing that block; neither exists in the text browser tooltip.
		$key = isset($parameters['tooltipcontentarray']['address']) ? 'address' : 'separator';
		if (!isset($parameters['tooltipcontentarray'][$key])) {
			return 0;
		}

		$langs->load('distance@distance');

		$distancedao = new Distance($db);
		$originid = distanceGetUserEstablishment($db, $user);
		$rows = $distancedao->fetchByThirdparty($object->id, $originid);
		if (is_array($rows)) {
			$origins = distanceGetOrigins($db);
			$line = distanceRenderSummaryLine($rows, $originid > 0 ? $origins[$originid] : '');
			if ($line !== '') {
				$parameters['tooltipcontentarray'][$key] .= '<br>'.$line;
			}
		}

		return 0;
	}

	/**
	 * Hook 'formObjectOptions': shows the establishment on the user card, as a list in edit mode.
	 * The value is saved by the USER_MODIFY trigger of the module.
	 *
	 * @param	array			$parameters		Hook parameters
	 * @param	CommonObject	$object			Current object (User)
	 * @param	string			$action			Current action code
	 * @return	int
	 */
	public function formObjectOptions($parameters, &$object, &$action)
	{
		global $db, $langs, $user;

		if (!in_array('usercard', explode(':', $parameters['context'])) || !getDolGlobalInt('DISTANCE_USE_ESTABLISHMENTS')) {
			return 0;
		}
		if (empty($object->id) || $object->element != 'user') {
			return 0;
		}

		$langs->loadLangs(array('hrm', 'distance@distance'));

		$current = distanceGetUserEstablishment($db, $object);
		$origins = distanceGetOrigins($db);
		$origins[0] .= ' ('.$langs->transnoentitiesnoconv('Default').')';

		$this->resprints = '<tr><td>'.$langs->trans('Establishment').'</td><td>';
		if ($action == 'edit' && distanceCanSetUserEstablishment($user, $object->id)) {
			require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
			$this->resprints .= Form::selectarray('distance_fk_establishment', $origins, $current, 0, 0, 0, '', 0, 0, 0, '', 'minwidth200');
		} else {
			$this->resprints .= $current > 0 ? dol_escape_htmltag($origins[$current]) : '';
		}
		$this->resprints .= '</td></tr>';

		return 0;
	}
}
