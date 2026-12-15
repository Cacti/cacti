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

require(__DIR__ . '/../include/cli_check.php');
require_once($config['base_path'] . '/lib/api_automation_tools.php');
require_once($config['base_path'] . '/lib/api_data_source.php');
require_once($config['base_path'] . '/lib/api_device.php');
require_once($config['base_path'] . '/lib/api_graph.php');
require_once($config['base_path'] . '/lib/data_query.php');
require_once($config['base_path'] . '/lib/snmp.php');
require_once($config['base_path'] . '/lib/poller.php');
require_once($config['base_path'] . '/lib/utility.php');

/* switch to main database for cli's */
if ($config['poller_id'] > 1) {
	db_switch_remote_to_main();
}

/* process calling arguments */
$parms = $_SERVER['argv'];
array_shift($parms);

if (cacti_sizeof($parms)) {
	/* setup defaults */
	$description = '';
	$ip          = '';
	$id          = '';
	$ids_id      = array();
	$host_id     = '';

	$quietMode   = false;
	$confirm     = false;
	$quiet       = false;
	$debug       = false;
	$regex       = false;

	foreach($parms as $parameter) {
		if (strpos($parameter, '=')) {
			[$arg, $value] = explode('=', $parameter, 2);
		} else {
			$arg = $parameter;
			$value = '';
		}

		switch ($arg) {
		case '-d':
		case '--debug':
			display_version();
			$debug = true;

			break;
		case '--confirm':
			$confirm=true;

			break;
		case '--regex':
			$regex = true;

			break;
		case '--description':
			$description = trim($value);

			break;
		case '--ip':
			$ip = trim($value);

			break;
		case '--id':
			$id = trim($value);

			if (strpos($id, ',') !== false) {
				$ids_id = explode(',', $id);
			} else {
				$ids_id = array($id);
			}

			foreach ($ids_id as $device_id) {
				/* the database would turn an id like 1;2 or 1.5 into another device's id */
				if (!preg_match('/^[0-9]+$/', trim($device_id))) {
					print "ERROR: Invalid device id: ($device_id)" . PHP_EOL;
					exit(1);
				}
			}

			break;
		case '--version':
		case '-V':
		case '-v':
			display_version();
			exit(0);
		case '--help':
		case '-H':
		case '-h':
			display_help();
			exit(0);
		case '--quiet':
			$quietMode = true;

			break;
		default:
			print "ERROR: Invalid Argument: ($arg)" . PHP_EOL;
			display_help();
			exit(1);
		}
	}

	/* descriptions and hostnames are not unique, so keep every device row rather than a label => id map */
	$devices  = db_fetch_assoc('SELECT id, hostname, description FROM host ORDER BY id');
	$ids_host = array();
	$ids_ip   = array();

	if (!is_array($devices)) {
		$devices = array();
	}

	/* process host description */
	if ($description != '') {
		if ($debug) {
			print "Searching hosts by description..." . PHP_EOL;
		}

		$ids_host = match_device_ids($description, $devices, 'description', $regex);
		if (cacti_sizeof($ids_host) == 0) {
			print "ERROR: Unable to find host in the database matching description ($description)" . PHP_EOL;
			exit(1);
		}

		if (!$regex && cacti_sizeof($ids_host) > 1) {
			report_ambiguous_match('description', $description, $devices, $ids_host);
		}
	}

	if ($ip != '') {
		if ($debug) {
			print "Searching hosts by IP..." . PHP_EOL;
		}

		$ids_ip = match_device_ids($ip, $devices, 'hostname', $regex);
		if (cacti_sizeof($ids_ip) == 0) {
			print "ERROR: Unable to find host in the database matching IP ($ip)" . PHP_EOL;
			exit(1);
		}

		if (!$regex && cacti_sizeof($ids_ip) > 1) {
			report_ambiguous_match('IP', $ip, $devices, $ids_ip);
		}
	}

	if (cacti_sizeof($ids_host) == 0 && cacti_sizeof($ids_ip) == 0 && cacti_sizeof($ids_id) == 0) {
		print "ERROR: No matches found, was IP or Description set properly?" . PHP_EOL;
		exit(1);
	}

	$ids = array_merge($ids_host, $ids_ip);
	$ids = array_unique($ids, SORT_NUMERIC);

	if (cacti_sizeof($ids_id)) {
		$ids = array_merge($ids, $ids_id);
		$ids = array_unique($ids, SORT_NUMERIC);
	}

	$ids_sql = implode(',', $ids);
	if ($debug) {
		print "Finding devices with ids $ids_sql" . PHP_EOL;
	}

	$hosts = db_fetch_assoc_prepared('SELECT id, hostname, description
		FROM host
		WHERE id IN (' . implode(',', array_fill(0, cacti_sizeof($ids), '?')) . ')
		ORDER BY description',
		array_values($ids));

	if (!cacti_sizeof($hosts)) {
		print "ERROR: No matching devices found in the database" . PHP_EOL;
		exit(1);
	}

	$ids_found = array();
	if (!$quiet) {
		printf('%8.s | %30.s | %30.s' . PHP_EOL, 'id', 'host', 'description');

		foreach ($hosts as $host) {
			printf('%8.d | %30.s | %30.s' . PHP_EOL,$host['id'],$host['hostname'],$host['description']);
			$ids_found[] = $host['id'];
		}

		print PHP_EOL;
	}

	if ($confirm) {
		$ids_confirm = implode(', ', $ids_found);
		if (!$quiet) {
			print "Removing devices with ids: $ids_confirm" . PHP_EOL;
		}

		$host_id = api_device_remove_multi($ids);

		if (is_error_message()) {
			print "ERROR: Failed to remove devices" . PHP_EOL;
			exit(1);
		} else {
			print "Success - removed device-ids: $ids_confirm" . PHP_EOL;
			foreach ($hosts as $host) {
				cacti_log("Device Removed via remove_device.php - Device ID: " . $host['id'] . ", Hostname: " . $host['hostname'] . ", Description: " . $host['description'], false, 'CLI');
			}

			exit(0);
		}
	} else {
		print "Please use --confirm to remove these devices" . PHP_EOL;
	}
} else {
	display_help();
	exit(0);
}

/**
 * Displays version information. Used as part of Cacti's CLI functionality.
 *
 * @return void No value is returned.
 */
function display_version() {
	$version = get_cacti_cli_version();
	print "Cacti Remove Device Utility, Version $version, " . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * Displays the usage of the function. Used as part of Cacti's CLI functionality.
 *
 * @return void No value is returned.
 */
function display_help() {
	display_version();

	print PHP_EOL;
	print 'usage: remove_device.php --description=\'S\' | --ip=\'S\' | --id=N,N,N,...' . PHP_EOL;
	print '    [--regex] [--confirm] [--quiet]' . PHP_EOL . PHP_EOL;

	print 'Required: (on or more)' . PHP_EOL;
	print "    --description='S' Exact device description." . PHP_EOL;
	print "    --ip='S'          Exact IP or hostname (can also be a FQDN)." . PHP_EOL;
	print '    --id=N,N,...      A column delimited list of device ids.' . PHP_EOL . PHP_EOL;

	print 'Optional:' . PHP_EOL;
	print '    --regex             treat --description and --ip as regular expressions' . PHP_EOL;
	print '                        (escape / as \/ in patterns)' . PHP_EOL;
	print '    --confirm           confirms that you wish to remove matches' . PHP_EOL . PHP_EOL;

	print 'List Options:' . PHP_EOL;
	print '    --quiet             batch mode value return' . PHP_EOL . PHP_EOL;
}

/**
 * Finds devices whose column exactly matches the needle, or matches it as a regular expression.
 *
 * @param string $needle The exact value or regular expression.
 * @param array $devices Device rows with id, hostname and description.
 * @param string $column The device column to compare.
 * @param bool $regex Treat the needle as a regular expression.
 *
 * @return array The id of every matching device.
 */
function match_device_ids($needle, $devices, $column, $regex) {
	global $debug;

	$matches = array();
	$pattern = "/$needle/";

	if ($regex && @preg_match($pattern, '') === false) {
		print "ERROR: Invalid regular expression ($needle)" . PHP_EOL;
		exit(1);
	}

	if ($debug) {
		print "Attempting to match against '$needle' against " . cacti_sizeof($devices) . " entries" . PHP_EOL;
	}

	foreach ($devices as $device) {
		$str   = (string) $device[$column];
		$value = $device['id'];

		if ($debug) {
			print " - Key $str => Value $value" . PHP_EOL;
		}

		if ($regex) {
			$matched = @preg_match($pattern, (string) $str);
			if ($matched === false) {
				print "ERROR: Failed to match regular expression ($needle)" . PHP_EOL;
				exit(1);
			}
		} else {
			$matched = $str === $needle;
		}

		if ($matched) {
			if ($debug) {
				print "   + $str: $value" . PHP_EOL;
			}

			$matches[] = $value;
		}
	}

	return $matches;
}

/**
 * Lists the devices an exact selector matched and stops, so a shared label never picks a device to remove.
 *
 * @param string $selector The selector name shown to the user.
 * @param string $needle The value that was matched.
 * @param array $devices Device rows with id, hostname and description.
 * @param array $ids The ids of the matching devices.
 *
 * @return void Exits without returning.
 */
function report_ambiguous_match($selector, $needle, $devices, $ids) {
	print "ERROR: $selector ($needle) matches " . cacti_sizeof($ids) . " devices, use --id to choose which to remove" . PHP_EOL;

	foreach ($devices as $device) {
		if (in_array($device['id'], $ids)) {
			printf('%8d | %30s | %30s' . PHP_EOL, $device['id'], $device['hostname'], $device['description']);
		}
	}

	exit(1);
}

