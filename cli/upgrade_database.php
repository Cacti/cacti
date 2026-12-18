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
require_once($config['base_path'] . '/lib/data_query.php');
require_once($config['base_path'] . '/lib/poller.php');
require_once($config['base_path'] . '/lib/utility.php');
require_once($config['base_path'] . '/install/functions.php');

ini_set('max_execution_time', '0');

/* make sure installer knows we are installing */
define('IN_CACTI_INSTALL', 1);

/* process calling arguments */
$parms = $_SERVER['argv'];
array_shift($parms);

global $debug, $cli_upgrade, $database_upgrade_status, $cacti_upgrade_version;

$debug       = false;
$cli_upgrade = true;
$local       = false;
$session     = array();
$forcever    = '';
$clear_registration = false;

if (cacti_sizeof($parms)) {
	foreach($parms as $parameter) {
		if (strpos($parameter, '=')) {
			[$arg, $value] = explode('=', $parameter, 2);
		} else {
			$arg = $parameter;
			$value = '';
		}

		switch ($arg) {
			case '--local':
				$local = true;
				break;
			case '--forcever':
				$forcever = $value;
				break;
			case '--clear-registration':
				$clear_registration = true;
				break;
			case '-d':
			case '--debug':
				$debug = true;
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
			default:
				print 'ERROR: Invalid Parameter ' . $parameter . PHP_EOL . PHP_EOL;
				display_help();
				exit(1);
		}
	}
}

if (!$local && $config['poller_id'] > 1) {
	db_switch_remote_to_main();

	print 'NOTE: Repairing Tables for Main Database' . PHP_EOL;
} else {
	print 'NOTE: Repairing Tables for Local Database' . PHP_EOL;
}

/* a registration left under another host name, such as this host's name before
   it was changed, is kept until its timeout unless --clear-registration clears it */
if ($clear_registration) {
	cacti_process_registry_clear_stale('install', 'master', 0);
}

/* an installer that is running is changing the version this check reads, so it is
   reported before the version is judged */
if (!register_process_start('install', 'master', 0, 86400)) {
	print 'An installation or upgrade is already in progress.' . PHP_EOL;

	if ($clear_registration) {
		print 'Its process is still running on this host, or another process registered first.' . PHP_EOL;
	} else {
		print 'If no installation or upgrade is running on any host, rerun with --clear-registration to clear its registration.' . PHP_EOL;
	}

	exit(1);
}

register_shutdown_function('unregister_process', 'install', 'master', 0);

/* the database must be one this Cacti can upgrade, or already at this release
   for a rerun, whatever version a --forcever rerun starts from */
$old_cacti_version = get_cacti_version();
$problem           = upgrade_database_version_problem($old_cacti_version, $cacti_version_codes);

/* we need to rerun the upgrade, force the current version */
if ($forcever != '' && ($problem === false || $old_cacti_version == CACTI_VERSION)) {
	$old_cacti_version = $forcever;
	$problem           = upgrade_database_version_problem($old_cacti_version, $cacti_version_codes);
}

/* do a version check */
if ($problem !== false) {
	print $problem['message'] . PHP_EOL;
	exit($problem['code']);
}

print 'Upgrading from v' . $old_cacti_version . PHP_EOL;

$prev_cacti_version = $old_cacti_version;
$orig_cacti_version = get_cacti_version();
$failed_version     = '';

// loop through versions from old version to the current, performing updates for each version in the chain
foreach ($cacti_version_codes as $cacti_upgrade_version => $hash_code)  {
	// skip versions old than the database version
	if (cacti_version_compare($old_cacti_version, $cacti_upgrade_version, '>=')) {
		continue;
	}

	// construct version upgrade include path
	$upgrade_file = $config['base_path'] . '/install/upgrades/' . str_replace('.', '_', $cacti_upgrade_version) . '.php';
	$upgrade_function = 'upgrade_to_' . str_replace('.', '_', $cacti_upgrade_version);

	// check for upgrade version file, then include, check for function and execute
	if (file_exists($upgrade_file)) {
		print 'Upgrading from v' . $prev_cacti_version .' (DB ' . $orig_cacti_version . ') to v' . $cacti_upgrade_version . PHP_EOL;

		include($upgrade_file);

		if (function_exists($upgrade_function)) {
			call_user_func($upgrade_function);
			$status = db_install_errors($cacti_upgrade_version);
		} else {
			$status = DB_STATUS_ERROR;
			print 'Error: upgrade function (' . $upgrade_function . ') not found' . PHP_EOL;
		}

		if ($status == DB_STATUS_ERROR) {
			$failed_version = $cacti_upgrade_version;
			break;
		}

		if (cacti_version_compare($orig_cacti_version, $cacti_upgrade_version, '<')) {
			db_execute_prepared("UPDATE version SET cacti = ?", array($cacti_upgrade_version));

			$orig_cacti_version = $cacti_upgrade_version;
		}

		$prev_cacti_version = $cacti_upgrade_version;
	}

	/* a --forcever rerun must not move the recorded version backwards */
	if (cacti_version_compare($orig_cacti_version, $cacti_upgrade_version, '<')) {
		db_execute_prepared("UPDATE version SET cacti = ?", array($cacti_upgrade_version));

		$orig_cacti_version = $cacti_upgrade_version;
	}

	if (CACTI_VERSION == $cacti_upgrade_version) {
		break;
	}
}

print PHP_EOL;

if ($failed_version != '') {
	print 'ERROR: The upgrade to v' . $failed_version . ' failed, the database remains at v' . $orig_cacti_version . '.  Correct the errors above and run the upgrade again.' . PHP_EOL;
	exit(1);
}

/**
 * Describes why this Cacti cannot upgrade a database at the given version.
 *
 * @param string $old_version   The version recorded in the database.
 * @param array  $version_codes The versions this Cacti knows, keyed by version.
 *
 * @return array|false The 'message' to print and the exit 'code', or false when the upgrade can proceed.
 */
function upgrade_database_version_problem($old_version, $version_codes) {
	if ($old_version == CACTI_VERSION) {
		return array('code' => 0, 'message' => 'Your Cacti is already up to date (v' . CACTI_VERSION . ' vs v' . $old_version . ')');
	}

	if (empty($old_version)) {
		return array('code' => 1, 'message' => "You have created a new database, but have not yet imported the 'cacti.sql' file.");
	}

	if ($old_version == 'new_install') {
		return array('code' => 1, 'message' => 'This database has not been installed yet.  Use cli/install_cacti.php or the web installer to install it.');
	}

	if (array_key_exists($old_version, $version_codes)) {
		return false;
	}

	if (preg_match('/^[0-9]+(\.[0-9]+)+[a-z]?$/', $old_version)) {
		if (cacti_version_compare($old_version, '0.7', '<')) {
			return array('code' => 1, 'message' => 'You are attempting to install cacti ' . CACTI_VERSION . ' onto a 0.6.x database.' . PHP_EOL . "To continue, you must create a new database, import 'cacti.sql' into it," . PHP_EOL . "and\tupdate 'include/config.php' to point to the new database.");
		}

		if (cacti_version_compare($old_version, CACTI_VERSION, '>')) {
			return array('code' => 1, 'message' => 'The database is at v' . $old_version . ', which is newer than this Cacti v' . CACTI_VERSION . '.  A database cannot be downgraded, install Cacti v' . $old_version . ' or later.');
		}
	}

	return array('code' => 1, 'message' => 'Invalid Cacti version ' . $old_version . ', cannot upgrade to ' . CACTI_VERSION);
}

/**
 * Handles the DB install errors. Used as part of Cacti's CLI functionality.
 *
 * @param string $cacti_version The cacti version.
 *
 * @return int The most severe DB_STATUS_* constant encountered for the given Cacti version.
 */
function db_install_errors($cacti_version) {
	global $database_upgrade_status, $debug, $database_statuses;

	$error_status = DB_STATUS_SKIPPED;

	if (!isset($database_upgrade_status)) {
		$database_upgrade_status = array();
	}

	if (cacti_sizeof($database_upgrade_status)) {
		if (isset($database_upgrade_status[$cacti_version])) {
			foreach ($database_upgrade_status[$cacti_version] as $cache_item) {
				$status = $cache_item['status'];
				$error  = empty($cache_item['error']) ? '<no error>' : $cache_item['error'];
				$sql    = $cache_item['sql'];

				if ($error_status > $status) {
					$error_status = $status;
				}

				if ($debug || $status < DB_STATUS_SUCCESS) {
					$db_status = "[Unknown]";
					if (isset($database_statuses[$status])) {
						$db_status = $database_statuses[$status];
					}

					$sep1 = '################################';
					$sep2 = '+------------------------------+';
					printf("%s%s%s%-10s   -   %s%s%s%s%s%s%s%s", PHP_EOL, $sep1, PHP_EOL, $db_status, $error, PHP_EOL, $sep2, PHP_EOL, clean_up_lines($sql), PHP_EOL, $sep1, PHP_EOL);
				}
			}
		}
	}

	return $error_status;
}

/**
 * Displays version information. Used as part of Cacti's CLI functionality.
 *
 * @return void No value is returned.
 */
function display_version() {
	$version = get_cacti_cli_version();
	print "Cacti Database Upgrade Utility, Version $version, " . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * Displays the usage of the function. Used as part of Cacti's CLI functionality.
 *
 * @return void No value is returned.
 */
function display_help () {
	display_version();

	print PHP_EOL . 'usage: upgrade_database.php [--debug] [--clear-registration] [--forcever=VERSION]' . PHP_EOL . PHP_EOL;
	print 'A command line version of the Cacti database upgrade tool.  You must execute' . PHP_EOL;
	print 'this command as a super user, or someone who can write a PHP session file.' . PHP_EOL;
	print 'Typically, this user account will be apache, www-run, or root.' . PHP_EOL . PHP_EOL;
	print 'If you are running a beta or alpha version of Cacti and need to rerun' . PHP_EOL;
	print 'the upgrade script, simply set the forcever to the previous release.' . PHP_EOL . PHP_EOL;
	print '--forcever - Force the starting version, say ' . CACTI_VERSION . PHP_EOL;
	print '--clear-registration' . PHP_EOL;
	print '           - Clear the registration of an installation or upgrade that is' . PHP_EOL;
	print '             not running on this host. Use it only when no other host runs one' . PHP_EOL;
	print '--local    - Perform the action on the Remote Data Collector if run from there' . PHP_EOL;
	print '--debug    - Display verbose output during execution' . PHP_EOL . PHP_EOL;
}
