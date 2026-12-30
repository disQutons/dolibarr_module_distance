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
 * \file    distance/class/distancemanager.class.php
 * \ingroup distance
 * \brief   Geocoding + routing engine: computes distance/duration between the company
 *          address and a thirdparty address for each enabled transport mode.
 *
 * Geocoding uses the public OpenStreetMap Nominatim API (rate limited to 1 request/second,
 * results are cached in llx_distance_geocache so a given address is only ever geocoded once).
 * Routing for car/bike/foot uses OSRM (Open Source Routing Machine, OpenStreetMap data) on a
 * configurable server (defaults to the free public instances hosted by openstreetmap.de).
 *
 * The origin is the reference address of the module or, when DISTANCE_USE_ESTABLISHMENTS is on, also
 * each open establishment (HRM module). A user sees the distances from their own establishment.
 *
 * There is no public transport/train mode for now: it used to call the Navitia API, whose free
 * tier has been discontinued. See distanceGetModesDefinition() in lib/distance.lib.php.
 */

require_once DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';
require_once __DIR__.'/distance.class.php';
require_once __DIR__.'/../lib/distance.lib.php';

class DistanceManager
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
	 * @var string[] Collected human-readable log lines for the current run
	 */
	protected $log = array();

	/**
	 * @var Distance
	 */
	protected $distancedao;

	/**
	 * Minimum delay (in microseconds) to keep between two requests to the public OSRM servers of
	 * openstreetmap.de during background jobs, per their usage policy (max 1 request/second).
	 */
	const OSRM_MIN_DELAY_US = 1000000;

	/**
	 * @var bool True while a background job is running (nobody is waiting for the result)
	 */
	protected $background = false;

	/**
	 * @var bool True to trust a 'notfound' result of another origin instead of geocoding again. Only
	 *           for chained computations: otherwise the address may have been corrected since then.
	 */
	protected $reuseNotFound = false;

	/**
	 * @var float|null Timestamp (microtime) of the last OSRM call made by this instance
	 */
	protected $lastOsrmCall = null;

	/**
	 * @var string[] Error messages (read by the scheduled jobs)
	 */
	public $errors = array();

	/**
	 * @var string Output of the last scheduled job (shown in the list of scheduled jobs)
	 */
	public $output = '';

	/**
	 * Minimum delay (in microseconds) to keep between two Nominatim requests, per the
	 * OSM Nominatim usage policy (max 1 request/second).
	 */
	const NOMINATIM_MIN_DELAY_US = 1100000;

	/**
	 * @var float|null Timestamp (microtime) of the last Nominatim call made by this instance
	 */
	protected $lastNominatimCall = null;

	/**
	 * @var bool True when the last geocode() call got no answer at all from the server, as opposed
	 *           to an answer saying that the address is unknown
	 */
	protected $geocoderUnreachable = false;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
		$this->distancedao = new Distance($db);
	}

	/**
	 * Add a line to the run log (kept in memory, also sent to the Dolibarr syslog).
	 *
	 * @param	string	$message	Message to log
	 * @param	int		$level		LOG_* level
	 * @return	void
	 */
	public function addLog($message, $level = LOG_INFO)
	{
		$this->log[] = '['.dol_print_date(dol_now(), '%Y-%m-%d %H:%M:%S').'] '.$message;
		dol_syslog('DistanceManager: '.$message, $level);
	}

	/**
	 * @return string[] Log lines collected since the object was created
	 */
	public function getLog()
	{
		return $this->log;
	}

	/**
	 * Build the free text address searched by the geocoder for a set of address parts.
	 *
	 * @param	string	$address	Street address (may hold several lines)
	 * @param	string	$zip		Zip/postal code
	 * @param	string	$town		Town
	 * @param	string	$countrycode	ISO country code (used only to build a readable string)
	 * @return	string
	 */
	protected function buildAddressString($address, $zip, $town, $countrycode = '')
	{
		$address = trim(preg_replace('/[\r\n]+/', ', ', (string) $address));
		$parts = array();
		if ($address !== '') {
			$parts[] = $address;
		}
		$cityline = trim($zip.' '.$town);
		if ($cityline !== '') {
			$parts[] = $cityline;
		}
		if ($countrycode) {
			$parts[] = $countrycode;
		}

		return implode(', ', $parts);
	}

	/**
	 * Build the ordered list of address strings to try for an address, from the most to the least
	 * precise. The first one is always the address as typed; the next ones, only tried when the
	 * geocoder does not know it, work around what makes Nominatim fail on postal addresses:
	 *  - only the street line is kept (no PO box, building, "Cedex 01"...), and "1, rue X" becomes "1 rue X";
	 *  - a Cedex zip code (44033), unknown to OpenStreetMap, is replaced by its first three digits (44000);
	 *  - the zip code is dropped, since the real one may be yet another one (44100).
	 * Without a street there is nothing to simplify: an approximate position (center of the town)
	 * would give a wrong distance without any warning.
	 *
	 * @param	string	$address		Street address (may hold several lines)
	 * @param	string	$zip			Zip/postal code
	 * @param	string	$town			Town
	 * @param	string	$countrycode	ISO country code
	 * @return	string[]
	 */
	protected function buildAddressCandidates($address, $zip, $town, $countrycode = '')
	{
		$zip = trim((string) $zip);
		$candidates = array($this->buildAddressString($address, $zip, $town, $countrycode));

		// The street line is the first one starting with a number, else the first one that is not a PO box.
		$street = '';
		foreach (preg_split('/[\r\n]+/', (string) $address) as $line) {
			$line = trim($line, " \t,;");
			if ($line === '' || preg_match('/^(B\.?\s?P\.?|C\.?\s?S\.?|TSA)\s*\d/i', $line)) {
				continue;
			}
			// A leading number is a street number, unless it is an ordinal ("3e etage", "2nd floor").
			if (preg_match('/^\d++(?!(?:e|er|nd|nde|\s*[eè]me|\s*[eè]re)\b)/iu', $line)) {
				$street = $line;
				break;
			}
			if ($street === '') {
				$street = $line;
			}
		}
		if ($street === '') {
			return $candidates;
		}
		// "1, rue X" => "1 rue X", "1 bis, rue X" => "1 bis rue X"
		$street = preg_replace('/^(\d+\s*(?:bis|ter|quater|[a-z])?)\s*,\s*/i', '$1 ', $street);

		$cleantown = trim(preg_replace('/\bcedex\b.*$/i', '', (string) $town), " \t,-");

		$candidates[] = $this->buildAddressString($street, $zip, $cleantown, $countrycode);
		if ($cleantown !== '') {
			if ($cleantown !== trim((string) $town) && $this->isFrenchZip($zip, $countrycode)) {
				$candidates[] = $this->buildAddressString($street, substr($zip, 0, 3).'00', $cleantown, $countrycode);
			}
			$candidates[] = $this->buildAddressString($street, '', $cleantown, $countrycode);
		}

		return array_values(array_unique($candidates));
	}

	/**
	 * Tell if a zip code follows the French format, whose first two digits are the department.
	 *
	 * @param	string	$zip			Zip/postal code
	 * @param	string	$countrycode	ISO country code (empty = unknown, the format alone decides)
	 * @return	bool
	 */
	protected function isFrenchZip($zip, $countrycode)
	{
		return in_array($countrycode, array('', 'FR', 'GP', 'GF', 'MQ', 'RE', 'YT')) && preg_match('/^\d{5}$/', $zip);
	}

	/**
	 * Geocode an address, falling back on simplified versions of it when it is unknown as typed
	 * (see buildAddressCandidates()).
	 *
	 * @param	string	$address		Street address (may hold several lines)
	 * @param	string	$zip			Zip/postal code
	 * @param	string	$town			Town
	 * @param	string	$countrycode	ISO country code
	 * @return	array{lat:float,lon:float,display_name:string}|null		Coordinates, or null if not found/error
	 */
	public function geocodeAddress($address, $zip, $town, $countrycode = '')
	{
		global $langs;

		$langs->load('distance@distance');

		$zip = trim((string) $zip);

		foreach ($this->buildAddressCandidates($address, $zip, $town, $countrycode) as $i => $candidate) {
			$coords = $this->geocode($candidate);
			if ($this->geocoderUnreachable) {
				return null; // No answer: the other attempts would only pile up timeouts.
			}
			if ($coords === null) {
				continue;
			}
			if ($i == 0) {
				return $coords;
			}
			if ($zip !== '' && !$this->isSameArea($coords['display_name'], $zip, $countrycode)) {
				$this->addLog($langs->transnoentitiesnoconv('DistanceLogResultDiscarded', $candidate, $zip, $coords['display_name']), LOG_WARNING);
				continue;
			}
			$this->addLog($langs->transnoentitiesnoconv('DistanceLogSimplifiedAddress', $candidate));
			return $coords;
		}

		return null;
	}

	/**
	 * Check that an address found from a simplified search is where the zip code says, so that a
	 * street of another town having the same name is not taken for the right one.
	 *
	 * @param	string	$displayname	Address returned by the geocoder
	 * @param	string	$zip			Zip code of the address searched
	 * @param	string	$countrycode	ISO country code of the address searched
	 * @return	bool
	 */
	protected function isSameArea($displayname, $zip, $countrycode)
	{
		if ($this->isFrenchZip($zip, $countrycode)) {
			// Same department. Overseas ones share their first two digits (97): compare three.
			$prefix = substr($zip, 0, substr($zip, 0, 2) === '97' ? 3 : 2);
			return (bool) preg_match('/(^|, )'.$prefix.'\d{'.(5 - strlen($prefix)).'}(,|$)/', $displayname);
		}

		// Other countries: no generic rule to compare zip codes, only the exact one is accepted.
		return stripos($displayname, $zip) !== false;
	}

	/**
	 * Return the reference (origin) address to use: either the address configured in the
	 * module setup (if filled in), or the address of the company ($mysoc), as set in
	 * Home > Setup > Company/Organization. For an establishment, its own address is returned.
	 *
	 * @param	int		$fk_establishment	Origin: 0 = reference address, else id of establishment
	 * @return	array{address:string,zip:string,town:string,country_code:string}
	 */
	public function getOriginAddress($fk_establishment = 0)
	{
		global $mysoc;

		if ($fk_establishment > 0) {
			$establishments = distanceGetEstablishments($this->db);
			if (empty($establishments[$fk_establishment])) {
				return array('address' => '', 'zip' => '', 'town' => '', 'country_code' => '');
			}
			return $establishments[$fk_establishment];
		}

		$address = getDolGlobalString('DISTANCE_ORIGIN_ADDRESS');
		$zip = getDolGlobalString('DISTANCE_ORIGIN_ZIP');
		$town = getDolGlobalString('DISTANCE_ORIGIN_TOWN');
		$countrycode = getDolGlobalString('DISTANCE_ORIGIN_COUNTRY_CODE');
		if (strlen($countrycode) == 3) {
			// The setup page used to store the 3 letters code (FRA) instead of the 2 letters one (FR).
			$resql = $this->db->query("SELECT code FROM ".$this->db->prefix()."c_country WHERE code_iso = '".$this->db->escape($countrycode)."'");
			$obj = $resql ? $this->db->fetch_object($resql) : null;
			if ($obj) {
				$countrycode = $obj->code;
			}
		}

		if ($address === '' && $town === '') {
			// No override configured: fall back to the company address
			$address = $mysoc->address;
			$zip = $mysoc->zip;
			$town = $mysoc->town;
			$countrycode = $mysoc->country_code;
		}

		return array('address' => $address, 'zip' => $zip, 'town' => $town, 'country_code' => $countrycode);
	}

	/**
	 * Geocode a free text address (lat/lon), using and feeding the local cache table so a
	 * given address is only ever sent to Nominatim once.
	 *
	 * @param	string	$addressString	Free text address to geocode
	 * @return	array{lat:float,lon:float,display_name:string}|null		Coordinates, or null if not found/error
	 */
	public function geocode($addressString)
	{
		global $langs;

		$langs->load('distance@distance');

		$this->geocoderUnreachable = false;

		$addressString = trim($addressString);
		if ($addressString === '') {
			return null;
		}

		$cached = $this->distancedao->getCachedGeocode($addressString);
		if ($cached !== null) {
			return $cached;
		}

		// Respect the Nominatim usage policy: max 1 request per second.
		if ($this->lastNominatimCall !== null) {
			$elapsedUs = (microtime(true) - $this->lastNominatimCall) * 1000000;
			if ($elapsedUs < self::NOMINATIM_MIN_DELAY_US) {
				usleep((int) (self::NOMINATIM_MIN_DELAY_US - $elapsedUs));
			}
		}

		$baseurl = rtrim(getDolGlobalString('DISTANCE_NOMINATIM_URL', 'https://nominatim.openstreetmap.org'), '/');
		$email = getDolGlobalString('DISTANCE_NOMINATIM_EMAIL');
		$useragent = getDolGlobalString('DISTANCE_USER_AGENT', 'Dolibarr-DistanceModule/1.2');

		$url = $baseurl.'/search?format=json&limit=1&q='.urlencode($addressString);
		if ($email !== '') {
			$url .= '&email='.urlencode($email);
		}

		$this->lastNominatimCall = microtime(true);
		$resp = $this->callService($url, array('User-Agent: '.$useragent, 'Accept: application/json'));

		if (empty($resp['content'])) {
			$this->geocoderUnreachable = true;
			$this->addLog($langs->transnoentitiesnoconv('DistanceLogGeocodingNoResponse', $addressString), LOG_WARNING);
			$this->distancedao->saveGeocode($addressString, null, null, '');
			return null;
		}

		$data = json_decode($resp['content'], true);
		if (!is_array($data) || isset($data['error'])) {
			// Not a result list: error page of the server (quota exceeded, maintenance...).
			$this->geocoderUnreachable = true;
			$this->addLog($langs->transnoentitiesnoconv('DistanceLogGeocodingInvalid', $addressString), LOG_WARNING);
			$this->distancedao->saveGeocode($addressString, null, null, '');
			return null;
		}
		if (empty($data) || empty($data[0]['lat']) || empty($data[0]['lon'])) {
			$this->addLog($langs->transnoentitiesnoconv('DistanceLogGeocodingNotFound', $addressString), LOG_WARNING);
			$this->distancedao->saveGeocode($addressString, null, null, '');
			return null;
		}

		$lat = (float) $data[0]['lat'];
		$lon = (float) $data[0]['lon'];
		$displayname = empty($data[0]['display_name']) ? '' : $data[0]['display_name'];

		$this->distancedao->saveGeocode($addressString, $lat, $lon, $displayname);

		return array('lat' => $lat, 'lon' => $lon, 'display_name' => $displayname);
	}

	/**
	 * Great-circle distance between two coordinates, in kilometers.
	 *
	 * @param	float	$lat1
	 * @param	float	$lon1
	 * @param	float	$lat2
	 * @param	float	$lon2
	 * @return	float
	 */
	public function haversineKm($lat1, $lon1, $lat2, $lon2)
	{
		$earthRadiusKm = 6371.0;
		$dLat = deg2rad($lat2 - $lat1);
		$dLon = deg2rad($lon2 - $lon1);
		$a = sin($dLat / 2) * sin($dLat / 2)
			+ cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) * sin($dLon / 2);
		$c = 2 * atan2(sqrt($a), sqrt(1 - $a));

		return $earthRadiusKm * $c;
	}

	/**
	 * Call a geocoding or routing server. The reason of a failure is added to the run log.
	 *
	 * @param	string		$url		URL to call
	 * @param	string[]	$headers	HTTP headers
	 * @return	array<string,mixed>		Result of getURLContent(), with an empty 'content' if the call failed
	 */
	protected function callService($url, $headers)
	{
		global $langs;

		$langs->load('distance@distance');

		$resp = getURLContent($url, 'GET', '', 1, $headers, array('http', 'https'), $this->getLocalUrlMode($url), -1, 15, 15);

		// Only the server is logged: the query string may hold the contact email.
		$server = parse_url($url, PHP_URL_HOST);
		if (!empty($resp['curl_error_no'])) {
			// Also set when Dolibarr itself refuses the call, with its message as content.
			$this->addLog($langs->transnoentitiesnoconv('DistanceLogServerUnreachable', $server, $resp['curl_error_msg']), LOG_WARNING);
			$resp['content'] = '';
		} elseif (!empty($resp['http_code']) && $resp['http_code'] >= 400) {
			$this->addLog($langs->transnoentitiesnoconv('DistanceLogServerHttpCode', $server, $resp['http_code']), LOG_WARNING);
		}

		return $resp;
	}

	/**
	 * Return the value of the $localurl parameter of getURLContent() to use for a server. By default
	 * Dolibarr refuses to call local addresses (protection against SSRF): this is only lifted when
	 * the server set up by the administrator is itself local. A public server therefore still
	 * cannot redirect to the internal network.
	 *
	 * @param	string	$url	URL to call
	 * @return	int				0 = external addresses only, 2 = external and local addresses
	 */
	protected function getLocalUrlMode($url)
	{
		$host = str_replace(array('[', ']'), '', (string) parse_url($url, PHP_URL_HOST));
		if (in_array($host, array('localhost', 'localhost.domain', 'ip6-localhost', 'ip6-loopback'))) {
			return 2;
		}

		$ip = gethostbyname($host);
		if (!filter_var($ip, FILTER_VALIDATE_IP)) {
			return 0; // Unknown host
		}
		// Link-local range: no map server there, but the metadata of cloud hosting providers.
		if (strpos($ip, '169.254.') === 0 || preg_match('/^fe[89ab][0-9a-f]:/i', $ip)) {
			return 0;
		}

		// Same test as the one made by getURLContent()
		return isIPAllowed($ip, 0) === '' ? 0 : 2;
	}

	/**
	 * Call an OSRM server to get the road distance/duration between two points.
	 *
	 * @param	string	$baseurl	OSRM route endpoint, ex: https://routing.openstreetmap.de/routed-car/route/v1/driving
	 * @param	float	$lat1
	 * @param	float	$lon1
	 * @param	float	$lat2
	 * @param	float	$lon2
	 * @return	array{distance_m:float,duration_sec:int}|null
	 */
	protected function routeOsrm($baseurl, $lat1, $lon1, $lat2, $lon2)
	{
		// Background jobs can chain a lot of requests: respect the limit of the public servers.
		if ($this->background && strpos($baseurl, 'openstreetmap.de') !== false) {
			if ($this->lastOsrmCall !== null) {
				$elapsedUs = (microtime(true) - $this->lastOsrmCall) * 1000000;
				if ($elapsedUs < self::OSRM_MIN_DELAY_US) {
					usleep((int) (self::OSRM_MIN_DELAY_US - $elapsedUs));
				}
			}
			$this->lastOsrmCall = microtime(true);
		}

		$baseurl = rtrim($baseurl, '/');
		$url = $baseurl.'/'.$lon1.','.$lat1.';'.$lon2.','.$lat2.'?overview=false';

		$resp = $this->callService($url, array('Accept: application/json'));
		if (empty($resp['content'])) {
			return null;
		}

		$data = json_decode($resp['content'], true);
		if (empty($data['routes'][0])) {
			return null;
		}

		return array(
			'distance_m' => (float) $data['routes'][0]['distance'],
			'duration_sec' => (int) round($data['routes'][0]['duration']),
		);
	}

	/**
	 * Compute (or refresh) the distance/duration between the reference address and a
	 * thirdparty, for every transport mode enabled in the module setup.
	 *
	 * By default (force=false) a mode already computed for this thirdparty (whatever its
	 * stored status) is left untouched: this is what makes automatic computation on
	 * thirdparty create/update a one-shot operation. Pass force=true (manual button, mass
	 * computation with "recompute all") to overwrite existing rows.
	 *
	 * @param	Societe	$object		Thirdparty to compute distances for (must have an id)
	 * @param	bool	$force		Recompute even if a result already exists for a mode
	 * @param	int		$fk_establishment	Origin: 0 = reference address, else id of establishment
	 * @return	int		Number of modes actually (re)computed, or -1 on fatal error (bad address)
	 */
	public function computeThirdparty($object, $force = false, $fk_establishment = 0)
	{
		global $langs;

		$langs->load('distance@distance');

		if (empty($object->id)) {
			$this->error = $langs->transnoentitiesnoconv('DistanceThirdpartyWithoutId');
			return -1;
		}

		$destAddress = $this->buildAddressString($object->address, $object->zip, $object->town, $object->country_code);
		if (trim($destAddress) === '') {
			$this->addLog($langs->transnoentitiesnoconv('DistanceLogThirdparty', $object->id, $object->name, $langs->transnoentitiesnoconv('DistanceNoAddress')));
			return 0;
		}

		$modes = distanceGetEnabledModes();
		if (empty($modes)) {
			return 0;
		}

		// Filter out modes already computed, unless force is requested.
		$modesToCompute = array();
		foreach ($modes as $code => $modedef) {
			if (!$force && $this->distancedao->alreadyComputed($object->id, $code, $fk_establishment)) {
				continue;
			}
			$modesToCompute[$code] = $modedef;
		}
		if (empty($modesToCompute)) {
			return 0;
		}

		// The address was not found from another origin: no need to ask the geocoder again.
		if (!$force && $this->reuseNotFound && $this->distancedao->isKnownNotFound($object->id)) {
			foreach ($modesToCompute as $code => $modedef) {
				$this->distancedao->save($object->id, $code, null, null, 'notfound', $langs->transnoentitiesnoconv('DistanceAddressNotFound'), $fk_establishment);
			}
			return count($modesToCompute);
		}

		$origin = $this->getOriginAddress($fk_establishment);
		$originString = $this->buildAddressString($origin['address'], $origin['zip'], $origin['town'], $origin['country_code']);
		$originCoords = $this->geocodeAddress($origin['address'], $origin['zip'], $origin['town'], $origin['country_code']);
		if ($originCoords === null) {
			$this->error = $langs->transnoentitiesnoconv('DistanceOriginNotFound', $originString);
			$this->addLog($this->error, LOG_ERR);
			return -1;
		}

		$destCoords = $this->geocodeAddress($object->address, $object->zip, $object->town, $object->country_code);
		if ($destCoords === null) {
			$this->addLog($langs->transnoentitiesnoconv('DistanceLogThirdparty', $object->id, $object->name, $langs->transnoentitiesnoconv('DistanceLogGeocodingNotFound', $destAddress)), LOG_WARNING);
			foreach ($modesToCompute as $code => $modedef) {
				$this->distancedao->save($object->id, $code, null, null, 'notfound', $langs->transnoentitiesnoconv('DistanceAddressNotFound'), $fk_establishment);
			}
			return count($modesToCompute);
		}

		$straightKm = $this->haversineKm($originCoords['lat'], $originCoords['lon'], $destCoords['lat'], $destCoords['lon']);

		$nbcomputed = 0;
		foreach ($modesToCompute as $code => $modedef) {
			$minkm = (float) $modedef['minkm'];
			$maxkm = (float) $modedef['maxkm'];
			$modelabel = $langs->transnoentitiesnoconv($modedef['label']);

			if ($minkm > 0 && $straightKm < $minkm) {
				$message = $langs->transnoentitiesnoconv('DistanceBelowMinKm', round($straightKm, 1), $minkm);
				$this->distancedao->save($object->id, $code, $straightKm * 1000, null, 'skipped', $message, $fk_establishment);
				$this->addLog($langs->transnoentitiesnoconv('DistanceLogThirdpartyMode', $object->id, $object->name, $modelabel, $message));
				$nbcomputed++;
				continue;
			}
			if ($maxkm > 0 && $straightKm > $maxkm) {
				$message = $langs->transnoentitiesnoconv('DistanceAboveMaxKm', round($straightKm, 1), $maxkm);
				$this->distancedao->save($object->id, $code, $straightKm * 1000, null, 'skipped', $message, $fk_establishment);
				$this->addLog($langs->transnoentitiesnoconv('DistanceLogThirdpartyMode', $object->id, $object->name, $modelabel, $message));
				$nbcomputed++;
				continue;
			}

			$route = null;
			if ($modedef['provider'] === 'osrm') {
				$route = $this->routeOsrm($modedef['url'], $originCoords['lat'], $originCoords['lon'], $destCoords['lat'], $destCoords['lon']);
			}

			if ($route === null) {
				$message = $langs->transnoentitiesnoconv('DistanceRouteFailed');
				$this->distancedao->save($object->id, $code, null, null, 'error', $message, $fk_establishment);
				$this->addLog($langs->transnoentitiesnoconv('DistanceLogThirdpartyMode', $object->id, $object->name, $modelabel, $message), LOG_WARNING);
			} else {
				$this->distancedao->save($object->id, $code, $route['distance_m'], $route['duration_sec'], 'ok', '', $fk_establishment);
				$this->addLog($langs->transnoentitiesnoconv('DistanceLogThirdpartyMode', $object->id, $object->name, $modelabel, distanceFormatKm($route['distance_m']).' / '.distanceFormatDuration($route['duration_sec'])));
			}
			$nbcomputed++;
		}

		return $nbcomputed;
	}

	/**
	 * Compute a thirdparty for the origin of a user first, so that they get their result at once,
	 * then take care of the other origins: they are left to the scheduled job, see
	 * completeEstablishments(). Only a forced computation without the scheduled jobs module handles
	 * them right away, since the results already stored for them would otherwise remain outdated.
	 *
	 * @param	Societe	$object		Thirdparty to compute distances for (must have an id)
	 * @param	User	$user		User whose establishment comes first
	 * @param	bool	$force		Recompute even if results already exist
	 * @return	int		Number of modes (re)computed for the origin of the user, or -1 on fatal error
	 */
	public function computeThirdpartyForUser($object, $user, $force = false)
	{
		$fk_establishment = distanceGetUserEstablishment($this->db, $user);

		$result = $this->computeThirdparty($object, $force, $fk_establishment);
		if ($result < 0 || !$force || !getDolGlobalInt('DISTANCE_USE_ESTABLISHMENTS')) {
			return $result;
		}

		$this->distancedao->deleteOtherOrigins($object->id, $fk_establishment);
		if (!isModEnabled('cron')) {
			$this->reuseNotFound = true;
			foreach (array_keys(distanceGetOrigins($this->db)) as $originid) {
				if ($originid != $fk_establishment) {
					$this->computeThirdparty($object, false, $originid);
				}
			}
			$this->reuseNotFound = false;
		}

		return $result;
	}

	/**
	 * Scheduled job: compute the missing origins of the thirdparties already computed from at least
	 * one origin. Thirdparties never computed are left alone (see the mass computation in the setup).
	 *
	 * @param	int		$maxseconds		Stop after this delay, the next run goes on from there
	 * @return	int						0 if OK, <>0 if KO (convention of the scheduled jobs)
	 */
	public function completeEstablishments($maxseconds = 120)
	{
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

		global $langs;

		$langs->load('distance@distance');

		$this->output = '';
		$this->error = '';

		$modes = distanceGetEnabledModes();
		if (!getDolGlobalInt('DISTANCE_USE_ESTABLISHMENTS') || empty($modes)) {
			$this->output = $langs->transnoentitiesnoconv('DistanceCronNothingToDo');
			return 0;
		}

		$maxseconds = max(1, (int) $maxseconds);
		@set_time_limit($maxseconds + 120);
		$this->background = true;
		$this->reuseNotFound = true;

		$modelist = array();
		foreach (array_keys($modes) as $code) {
			$modelist[] = "'".$this->db->escape($code)."'";
		}
		$entity = (int) getEntity('distance_distance');

		$start = microtime(true);
		$nbcomputed = 0;
		$timeout = false;
		$errors = array();

		foreach (distanceGetOrigins($this->db) as $originid => $label) {
			$sql = "SELECT s.rowid FROM ".$this->db->prefix()."societe as s";
			$sql .= $this->eligibleThirdpartiesWhere();
			$sql .= " AND EXISTS (SELECT d.rowid FROM ".$this->db->prefix()."distance_distance as d WHERE d.fk_soc = s.rowid AND d.entity = ".$entity.")";
			$sql .= " AND (SELECT COUNT(*) FROM ".$this->db->prefix()."distance_distance as e WHERE e.fk_soc = s.rowid AND e.entity = ".$entity;
			$sql .= " AND e.fk_establishment = ".((int) $originid)." AND e.mode IN (".implode(',', $modelist).")) < ".count($modelist);
			$sql .= " ORDER BY s.rowid DESC";
			$sql .= $this->db->plimit(1000, 0);

			$resql = $this->db->query($sql);
			if (!$resql) {
				$this->error = $this->db->lasterror();
				$this->background = false;
				$this->reuseNotFound = false;
				return -1;
			}
			$ids = array();
			while ($obj = $this->db->fetch_object($resql)) {
				$ids[] = (int) $obj->rowid;
			}
			$this->db->free($resql);

			foreach ($ids as $socid) {
				if (microtime(true) - $start >= $maxseconds) {
					$timeout = true;
					break 2;
				}
				$societe = new Societe($this->db);
				if ($societe->fetch($socid) <= 0) {
					continue;
				}
				$result = $this->computeThirdparty($societe, false, $originid);
				if ($result < 0) {
					$errors[] = $label.' : '.$this->error;
					break; // The address of this origin is unknown: same result for every thirdparty.
				}
				$nbcomputed += $result;
			}
		}

		$this->background = false;
		$this->reuseNotFound = false;
		$this->output = $langs->transnoentitiesnoconv($timeout ? 'DistanceCronResultPartial' : 'DistanceCronResult', $nbcomputed);
		if (!empty($errors)) {
			$this->error = implode("\n", $errors);
			$this->output .= "\n".$this->error;
			return -1;
		}

		return 0;
	}

	/**
	 * The SQL WHERE clause shared by countEligibleThirdparties(), massComputeBatch() and completeEstablishments(): a
	 * thirdparty is eligible for mass computation as soon as it has an address and a town.
	 *
	 * @return	string
	 */
	protected function eligibleThirdpartiesWhere()
	{
		$sql = " WHERE entity IN (".getEntity('societe').")";
		$sql .= " AND address IS NOT NULL AND address <> ''";
		$sql .= " AND town IS NOT NULL AND town <> ''";

		return $sql;
	}

	/**
	 * Count thirdparties eligible for the mass computation (used as the progress bar total).
	 *
	 * @return	int
	 */
	public function countEligibleThirdparties()
	{
		$sql = "SELECT COUNT(*) as nb FROM ".$this->db->prefix()."societe";
		$sql .= $this->eligibleThirdpartiesWhere();

		$resql = $this->db->query($sql);
		if (!$resql) {
			return 0;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		return (int) $obj->nb;
	}

	/**
	 * Process one batch of the mass computation, starting after a given thirdparty id (a
	 * "cursor"). Thirdparties are walked in ascending id order so the batches are stable and the
	 * whole run can be resumed later (or after being stopped) simply by starting again from
	 * cursor 0: thirdparties already fully computed are instantly skipped by computeThirdparty()
	 * without any network call, so re-walking them costs only a few indexed SQL lookups.
	 *
	 * @param	int		$cursor		Id of the last thirdparty processed so far (0 to start a run)
	 * @param	int		$batchsize	Number of thirdparties to process in this call
	 * @param	bool	$force		If true, recompute thirdparties that already have results
	 * @param	int		$fk_establishment	Origin: 0 = reference address, else id of establishment
	 * @return	array{cursor:int,done:bool,nb_soc:int,nb_computed:int,nb_error:int,log:string[]}
	 */
	public function massComputeBatch($cursor, $batchsize, $force = false, $fk_establishment = 0)
	{
		global $langs;

		$langs->load('distance@distance');

		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

		$stats = array('cursor' => (int) $cursor, 'done' => false, 'nb_soc' => 0, 'nb_computed' => 0, 'nb_error' => 0, 'log' => array());

		$sql = "SELECT rowid FROM ".$this->db->prefix()."societe";
		$sql .= $this->eligibleThirdpartiesWhere();
		$sql .= " AND rowid > ".((int) $cursor);
		$sql .= " ORDER BY rowid ASC";
		$sql .= $this->db->plimit((int) $batchsize, 0);

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			$this->addLog($langs->transnoentitiesnoconv('DistanceLogSqlError', $this->error), LOG_ERR);
			$stats['log'] = $this->getLog();
			return $stats;
		}

		$ids = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$ids[] = (int) $obj->rowid;
		}
		$this->db->free($resql);

		if (empty($ids)) {
			$stats['done'] = true;
			return $stats;
		}

		foreach ($ids as $socid) {
			$stats['cursor'] = $socid;

			$societe = new Societe($this->db);
			if ($societe->fetch($socid) <= 0) {
				continue;
			}

			$stats['nb_soc']++;
			$result = $this->computeThirdparty($societe, $force, $fk_establishment);
			if ($result < 0) {
				$stats['nb_error']++;
			} else {
				$stats['nb_computed'] += $result;
			}
		}

		$stats['done'] = (count($ids) < $batchsize);
		$stats['log'] = $this->getLog();

		return $stats;
	}
}
