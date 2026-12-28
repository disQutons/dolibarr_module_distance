<?php
/* Copyright (C) 2026		François Brichart			<francois@disqutons.fr>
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
 *	\file       htdocs/custom/distance/core/triggers/interface_50_modDistance_DistanceTriggers.class.php
 *  \ingroup    distance
 *  \brief      Trigger file for the Distance module: computes distances on thirdparty creation/update, saves the
 *              establishment chosen on the user card
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';

/**
 * Class of triggered functions for the Distance module
 */
class InterfaceDistanceTriggers extends DolibarrTriggers
{
	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;

		$this->name = preg_replace('/^Interface/i', '', get_class($this));
		$this->family = "distance";
		$this->description = "Triggers of the Distance module: compute the distance/duration from the company to a thirdparty when it is created or modified";
		$this->version = self::VERSIONS['dev'];
		$this->picto = 'far fa-map';
	}

	/**
	 * Function called when a Dolibarr business event is triggered.
	 *
	 * @param	string			$action		Event action code
	 * @param	CommonObject	$object		Object
	 * @param	User			$user		Object user
	 * @param	Translate		$langs		Object langs
	 * @param	Conf			$conf		Object conf
	 * @return	int							Return integer <0 if KO, 0 if no triggered ran, >0 if OK
	 */
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
		if (!isModEnabled('distance')) {
			return 0; // Module not active, we do nothing
		}

		if ($action == 'USER_MODIFY') {
			return $this->saveUserEstablishment($object, $user);
		}

		if (!in_array($action, array('COMPANY_CREATE', 'COMPANY_MODIFY'))) {
			return 0;
		}

		require_once __DIR__.'/../../class/distancemanager.class.php';

		$manager = new DistanceManager($this->db);
		// force=false: a thirdparty whose distances were already computed is left untouched here,
		// only the manual recalculation button or the mass computation can overwrite it.
		$result = $manager->computeThirdpartyForUser($object, $user, false);

		if ($result < 0) {
			dol_syslog('InterfaceDistanceTriggers::runTrigger error: '.$manager->error, LOG_ERR);
		}

		return 0;
	}

	/**
	 * Save the establishment chosen on the user card (see ActionsDistance::formObjectOptions()).
	 *
	 * @param	User	$object		User modified
	 * @param	User	$user		User making the change
	 * @return	int					Return integer <0 if KO, 0 if nothing done, >0 if OK
	 */
	private function saveUserEstablishment($object, $user)
	{
		// USER_MODIFY is also called outside of the user card, where the field is not present.
		if (!GETPOSTISSET('distance_fk_establishment') || GETPOST('action', 'aZ09') != 'update' || GETPOSTINT('id') != $object->id) {
			return 0;
		}

		require_once __DIR__.'/../../lib/distance.lib.php';

		$fk_establishment = GETPOSTINT('distance_fk_establishment');
		if (!getDolGlobalInt('DISTANCE_USE_ESTABLISHMENTS') || !distanceCanSetUserEstablishment($user, $object->id) || !array_key_exists($fk_establishment, distanceGetOrigins($this->db))) {
			return 0;
		}

		$sql = "UPDATE ".$this->db->prefix()."user SET fk_establishment = ".($fk_establishment > 0 ? $fk_establishment : "NULL");
		$sql .= " WHERE rowid = ".((int) $object->id);
		if (!$this->db->query($sql)) {
			$this->errors[] = $this->db->lasterror();
			return -1;
		}
		$object->fk_establishment = $fk_establishment;

		return 1;
	}
}
