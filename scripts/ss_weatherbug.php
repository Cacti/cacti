#!/usr/bin/env php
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

error_reporting(0);

// @codeCoverageIgnoreStart
if (!isset($called_by_script_server)) {
	include_once(__DIR__ . '/../include/cli_check.php');
	include_once(__DIR__ . '/../lib/poller_script.php');

	[$output, $status] = ss_weatherbug_collect();

	print $output;

	exit($status);
} else {
	include_once(__DIR__ . '/../lib/poller_script.php');
}
/** @codeCoverageIgnoreEnd */

/**
 * Returns current weather readings from the WeatherBug data API, as
 * weatherbug.pl does, for the fixed station the Perl script queried.
 *
 * @return string current_temp:N wind_speed:N ... wind_chill_temp:N
 */
function ss_weatherbug() : string {
	return ss_weatherbug_collect()[0];
}

/**
 * Fetches the readings and returns them with the exit status the command
 * line entry point uses.
 *
 * @return array{0: string, 1: int}
 */
function ss_weatherbug_collect() : array {
	$url = 'http://wisapidata.weatherbug.com/WxDataISAPI/WxDataISAPI.dll?Magic=10991&RegNum=3647055&ZipCode=17241&StationID=NWVLL&Units=0&Version=2.7&Fore=1&t=1015084854/';

	$response = poller_script_http_get($url);

	if ($response === null) {
		return [ss_weatherbug_format(array_fill(0, 16, 'U')), 1];
	}

	return [ss_weatherbug_format(ss_weatherbug_parse($response)), 0];
}

/**
 * Splits a WeatherBug response into its '|' separated fields.
 *
 * Preserve field contents until formatting validates the selected readings.
 * Stripping arbitrary characters can turn a malformed field into a number.
 *
 * @param string $response The response body.
 *
 * @return array<int,string>
 */
function ss_weatherbug_parse(string $response) : array {
	$fields = explode('|', $response);

	while (count($fields) && end($fields) === '') {
		array_pop($fields);
	}

	return $fields;
}

/**
 * Formats the fields the data input method reads. Missing or malformed
 * readings remain unknown, while the API's optional unit suffix is removed.
 *
 * @param array<int,string> $fields The response fields.
 */
function ss_weatherbug_format(array $fields) : string {
	$names = [
		'current_temp'    => 3,
		'wind_speed'      => 5,
		'barometer'       => 10,
		'humidity'        => 11,
		'high_temp'       => 12,
		'low_temp'        => 13,
		'dew_point_temp'  => 14,
		'wind_chill_temp' => 15
	];

	$output = [];

	foreach ($names as $name => $index) {
		$value = trim($fields[$index] ?? '');

		// Any unit may follow a reading, but text with digits after it must
		// not become part of the number.
		$value    = preg_replace('/\s*[^\d\s.+-][^\d]*$/D', '', $value);
		$output[] = $name . ':' . poller_script_numeric_value($value);
	}

	return implode(' ', $output);
}
