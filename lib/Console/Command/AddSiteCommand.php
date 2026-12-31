<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

namespace Cacti\Console\Command;

use Cacti\Console\CactiBootstrap;
use Cacti\Console\Help;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/add_site.php (site:add).
 */
final class AddSiteCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Add Site Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'site:add',
			Text::__('Add or update a Cacti site and optionally map matching devices to it.'),
			'add_site',
			[
				new Setting('name', Text::__('Site name.'), 'NAME', ''),
				new Setting('addr1', Text::__('Address line 1.'), 'ADDR', ''),
				new Setting('addr2', Text::__('Address line 2.'), 'ADDR', ''),
				new Setting('city', Text::__('City.'), 'CITY', ''),
				new Setting('state', Text::__('State or province.'), 'STATE', ''),
				new Setting('postcode', Text::__('Postal code.'), 'ZIP', ''),
				new Setting('country', Text::__('Country.'), 'COUNTRY', ''),
				new Setting('timezone', Text::__('PHP timezone identifier.'), 'TZ', ''),
				new Setting('latitude', Text::__('Site latitude (decimal or DMS).'), 'LAT', ''),
				new Setting('longitude', Text::__('Site longitude (decimal or DMS).'), 'LON', ''),
				new Setting('alt-name', Text::__('Site alternate name.'), 'ALT', ''),
				new Setting('notes', Text::__('Site notes (supports %DATE%, %TIME%, %GOOGLE_MAPS_URL%, %BR%).'), 'NOTES', 'Added by script: %DATE% %TIME%'),
				new Flag('geocode', Text::__('Look up the coordinates of the address with the Google Geocoding API.')),
				new Setting('geocode-api-key', Text::__('API key for --geocode.'), 'KEY', ''),
				new Setting('proxy', Text::__('Proxy server for --geocode.'), 'URL', ''),
				new Setting('device-map-regex', Text::__('Regex to map matching device descriptions.'), 'REGEX', ''),
				new Setting('device-map-wildcard', Text::__('SQL LIKE pattern to map device descriptions.'), 'LIKE', ''),
				new Setting('ip-map-regex', Text::__('Regex to map matching device hostnames/IPs.'), 'REGEX', ''),
				new Setting('ip-map-wildcard', Text::__('SQL LIKE pattern to map device hostnames/IPs.'), 'LIKE', ''),
				new Flag('do-map', Text::__('Execute device-to-site mapping instead of dry-run.')),
				new Flag('list-sites', Text::__('List existing sites.')),
				new Flag('no-replace', Text::__('Create a new site even if a site with the same name exists.')),
				new Flag('quiet', Text::__('Suppress output.'), ['q']),
				new Flag('log', Text::__('Also write output to Cacti log, even with --quiet.')),
				new Flag('verbose', Text::__('Also show the geocoding request.')),
				new Flag('debug', Text::__('Also show the geocoding request and its answer.'), ['d']),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		// add_site.php printed its help when it was given nothing; it did not add a site without a name
		if (InvocationArgv::toArgv($in) === []) {
			$out->result(implode("\n", Help::command('cacti', $this->spec())));

			return 0;
		}

		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/api_automation_tools.php';
		require_once CACTI_PATH_LIBRARY . '/api_tree.php';

		$quiet = $in->flag('quiet');
		$say   = self::messages($out, $quiet, $in->flag('log'));

		if ($in->flag('list-sites')) {
			displaySites(getSites(), $quiet);

			return 0;
		}

		$siteName      = trim((string) $in->setting('name'));
		$siteAddr1     = trim((string) $in->setting('addr1'));
		$siteAddr2     = trim((string) $in->setting('addr2'));
		$siteCity      = trim((string) $in->setting('city'));
		$siteState     = trim((string) $in->setting('state'));
		$siteZip       = trim((string) $in->setting('postcode'));
		$siteCountry   = trim((string) $in->setting('country'));
		$siteTimezone  = trim((string) $in->setting('timezone'));
		$siteLatitude  = trim((string) $in->setting('latitude'));
		$siteLongitude = trim((string) $in->setting('longitude'));
		$siteAltname   = trim((string) $in->setting('alt-name'));
		$siteNotes     = trim((string) $in->setting('notes'));
		$replaceSites  = !$in->flag('no-replace');

		[$siteLatitude, $siteLongitude] = $this->fixCoordinates($siteLatitude, $siteLongitude);

		if ($in->flag('geocode')) {
			$coordinates = $this->geocode($in, $out, $say, $quiet, [$siteAddr1, $siteAddr2, $siteCity, $siteCountry]);

			if ($coordinates === null) {
				return 1;
			}

			[$siteLatitude, $siteLongitude] = $coordinates;
		}

		$googleMapsUrl = sprintf('https://www.google.com/maps?&q=%s,%s', $siteLatitude, $siteLongitude);
		$siteNotes     = str_replace(
			['%DATE%', '%TIME%', '%GOOGLE_MAPS_URL%', '%BR%'],
			[date('Y-m-d'), date('H:i:s'), $googleMapsUrl, "\n"],
			$siteNotes
		);

		$existing = db_fetch_assoc_prepared('SELECT * FROM sites WHERE name = ?', [$siteName]);

		if (is_array($existing) && $existing !== [] && $replaceSites) {
			$siteId = (int) $existing[0]['id'];

			$say("Updating existing site: $siteName");

			db_execute_prepared(
				'UPDATE sites SET name = ?, address1 = ?, address2 = ?,
					city = ?, state = ?, postal_code = ?, country = ?, timezone = ?, latitude = ?,
					longitude = ?, alternate_id = ?, notes = ?
				WHERE sites.id = ?',
				[
					$siteName !== '' ? $siteName : (string) $existing[0]['name'],
					$siteAddr1 !== '' ? $siteAddr1 : (string) $existing[0]['address1'],
					$siteAddr2 !== '' ? $siteAddr2 : (string) $existing[0]['address2'],
					$siteCity !== '' ? $siteCity : (string) $existing[0]['city'],
					$siteState !== '' ? $siteState : (string) $existing[0]['state'],
					$siteZip !== '' ? $siteZip : (string) $existing[0]['postal_code'],
					$siteCountry !== '' ? $siteCountry : (string) $existing[0]['country'],
					$siteTimezone !== '' ? $siteTimezone : (string) $existing[0]['timezone'],
					$siteLatitude !== '' ? $siteLatitude : (string) $existing[0]['latitude'],
					$siteLongitude !== '' ? $siteLongitude : (string) $existing[0]['longitude'],
					$siteAltname !== '' ? $siteAltname : (string) $existing[0]['alternate_id'],
					$siteNotes,
					$siteId,
				]
			);
		} else {
			$say("Adding new site: $siteName");

			db_execute_prepared(
				'INSERT INTO sites (name, address1, address2, city, state, postal_code, country, timezone, latitude, longitude, alternate_id, notes)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
				[
					$siteName,
					$siteAddr1,
					$siteAddr2,
					$siteCity,
					$siteState,
					$siteZip,
					$siteCountry,
					$siteTimezone,
					$siteLatitude,
					$siteLongitude,
					$siteAltname,
					$siteNotes,
				]
			);

			$siteId = (int) db_fetch_insert_id();
		}

		$deviceMapRegex = trim((string) $in->setting('device-map-regex'));
		$deviceMapWild  = trim((string) $in->setting('device-map-wildcard'));
		$ipMapRegex     = trim((string) $in->setting('ip-map-regex'));
		$ipMapWild      = trim((string) $in->setting('ip-map-wildcard'));
		$doMap          = $in->flag('do-map');

		if ($siteId > 0 && ($deviceMapRegex !== '' || $deviceMapWild !== '' || $ipMapRegex !== '' || $ipMapWild !== '')) {
			if (!$quiet) {
				$say(($doMap ? 'Attempting to map' : 'Dry run - checking filters to map') . " devices to site ID: $siteId");
			}

			return $this->mapDevices($siteId, $siteName, $deviceMapRegex, $deviceMapWild, $ipMapRegex, $ipMapWild, $doMap, $quiet, $say, $out);
		}

		return 0;
	}

	/** @param \Closure(string): void $say */
	private function mapDevices(
		int $siteId,
		string $siteName,
		string $deviceMapRegex,
		string $deviceMapWild,
		string $ipMapRegex,
		string $ipMapWild,
		bool $doMap,
		bool $quiet,
		\Closure $say,
		CommandConsole $out,
	): int {
		if ($deviceMapRegex !== '' && !preg_match('/^\/.+\//', $deviceMapRegex)) {
			$deviceMapRegex = '/^' . preg_quote($deviceMapRegex, '/') . '$/';
		} elseif ($deviceMapRegex !== '' && @preg_match($deviceMapRegex, '') === false) {
			$out->fail('ERROR: Invalid device-map-regex pattern');

			return 1;
		}

		if ($ipMapRegex !== '' && !preg_match('/^\/.+\//', $ipMapRegex)) {
			$ipMapRegex = '/^' . preg_quote($ipMapRegex, '/') . '$/';
		} elseif ($ipMapRegex !== '' && @preg_match($ipMapRegex, '') === false) {
			$out->fail('ERROR: Invalid ip-map-regex pattern');

			return 1;
		}

		$devWild = $deviceMapWild !== '' ? '/^' . strtr(preg_quote($deviceMapWild, '/'), ['%' => '.*', '_' => '.']) . '$/iuD' : '';
		$ipWild  = $ipMapWild !== '' ? '/^' . strtr(preg_quote($ipMapWild, '/'), ['%' => '.*', '_' => '.']) . '$/iuD' : '';

		$matched = [];

		foreach (getHosts() as $device) {
			$id   = (int) $device['id'];
			$name = (string) $device['description'];
			$ip   = (string) $device['hostname'];

			$matches = ($deviceMapRegex !== '' && preg_match($deviceMapRegex, $name))
				|| ($ipMapRegex !== '' && preg_match($ipMapRegex, $ip))
				|| ($devWild !== '' && preg_match($devWild, $name))
				|| ($ipWild !== '' && preg_match($ipWild, $ip));

			if (!$matches) {
				continue;
			}

			if ($doMap) {
				db_execute_prepared('UPDATE host SET site_id = ? WHERE id = ?', [$siteId, $id]);

				if (!$quiet) {
					$say("Mapping device $name to site $siteName..." . (db_affected_rows() > 0 ? '[OK]' : '[Failed!]'));
				}
			} else {
				$matched[] = "$name [$id]";
			}
		}

		if ($matched !== []) {
			$say(sprintf('Success: %d devices matched filters for site %s.', count($matched), $siteName));

			foreach ($matched as $i => $entry) {
				$say("  $i. $entry");
			}
		}

		return 0;
	}

	/**
	 * Where the progress messages go: the terminal unless --quiet, and the Cacti log with --log.
	 *
	 * @return \Closure(string): void
	 */
	private static function messages(CommandConsole $out, bool $quiet, bool $log): \Closure {
		return static function (string $text) use ($out, $quiet, $log): void {
			if (!$quiet) {
				$out->line(explode("\n", $text));
			}

			if ($log) {
				cacti_log((string) preg_replace('/^[\n| ]/', '', $text), false, 'ADD_SITE:', 0);
			}
		};
	}

	/**
	 * Look up the coordinates of an address.
	 *
	 * @param \Closure(string): void $say
	 * @param list<string>           $address
	 *
	 * @return null|array{0: string, 1: string} empty coordinates when the service has none, null when it cannot be asked
	 */
	private function geocode(Invocation $in, CommandConsole $out, \Closure $say, bool $quiet, array $address): ?array {
		$key   = trim((string) $in->setting('geocode-api-key'));
		$proxy = trim((string) $in->setting('proxy'));
		$show  = $in->flag('verbose') || $in->flag('debug');

		if ($key === '') {
			$out->fail('ERROR: --geocode-api-key must be given with --geocode');

			return null;
		}

		if (!function_exists('curl_init')) {
			$out->fail('ERROR: cURL must be enabled in PHP if --geocode is specified.');
			$out->hint('See http://php.net/manual/en/curl.setup.php for help.');

			return null;
		}

		$query = 'https://maps.googleapis.com/maps/api/geocode/json?address=%s&key=%s';
		$place = implode(',', array_map('urlencode', $address));
		$url   = sprintf($query, $place, $key);
		// the key is a credential; messages show the request without it
		$shown = sprintf($query, $place, 'REDACTED');

		if ($show) {
			$say("Geocode URL: $shown");
		}

		$answer = $this->fetch($url, $proxy, $show, $say);

		if ($answer === null) {
			return ['', ''];
		}

		if ($in->flag('debug')) {
			$say('Result was: ' . str_replace($key, 'REDACTED', trim(print_r(json_decode($answer), true))));
		}

		$json     = json_decode($answer, true);
		$location = is_array($json) ? ($json['results'][0]['geometry']['location'] ?? null) : null;

		if (!is_array($location) || !is_numeric($location['lat'] ?? null) || !is_numeric($location['lng'] ?? null)) {
			if (!$quiet) {
				$say("Error: Query to URL: $shown failed.");
			}

			return ['', ''];
		}

		[$lat, $lng] = [(string) $location['lat'], (string) $location['lng']];

		if (!$quiet) {
			$say("Geocoded Coordinates: $lat,$lng");
		}

		return [$lat, $lng];
	}

	/**
	 * @param non-empty-string       $url
	 * @param \Closure(string): void $say
	 */
	private function fetch(string $url, string $proxy, bool $show, \Closure $say): ?string {
		$curl = curl_init();

		curl_setopt($curl, CURLOPT_URL, $url);
		curl_setopt($curl, CURLOPT_HTTPHEADER, ['Accept: application/json']);
		curl_setopt($curl, CURLOPT_TIMEOUT, 10);
		curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($curl, CURLOPT_FOLLOWLOCATION, true);
		curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);

		if ($proxy !== '') {
			if ($show) {
				// a proxy URL may carry user:password@; show only where it points
				$say('Using HTTPS proxy: ' . preg_replace('~^([a-z][a-z0-9+.-]*://)?[^/]*@~i', '$1', $proxy));
			}

			curl_setopt($curl, CURLOPT_PROXY, $proxy);
		}

		$answer = curl_exec($curl);

		if (!is_string($answer)) {
			$say('Error: cURL request failed: ' . curl_error($curl));

			return null;
		}

		return $answer;
	}

	/**
	 * @return array{0: string, 1: string}
	 */
	private function fixCoordinates(string $lat, string $lng): array {
		$utfCoord = (string) mb_convert_encoding("$lat $lng", 'ISO-8859-1', 'UTF-8');

		if (preg_match('/(\d+)\xB0(\d+)\'((?:[.]\d+|\d+(?:[.]\d*)?))"?([NS]) +(\d+)\xB0(\d+)\'((?:[.]\d+|\d+(?:[.]\d*)?))"?([EW])/', $utfCoord, $matches)) {
			array_shift($matches);
			[$degN, $minN, $secN, $NS, $degE, $minE, $secE, $EW]  = $matches;
			$lat                                                  = sprintf('%0.6f', ($NS === 'S' ? -1 : 1) * ((float) $degN + ((float) $minN / 60) + ((float) $secN / 3600)));
			$lng                                                  = sprintf('%0.6f', ($EW === 'W' ? -1 : 1) * ((float) $degE + ((float) $minE / 60) + ((float) $secE / 3600)));
		}

		return [$lat, $lng];
	}
}
