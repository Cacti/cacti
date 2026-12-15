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

namespace LogRotationTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

if (!defined('POLLER_VERBOSITY_HIGH')) {
	define('POLLER_VERBOSITY_HIGH', 4);
	define('POLLER_VERBOSITY_DEBUG', 5);
}

/* the sliced functions run in this namespace */
class DateTime extends \DateTime {
}

function cacti_log($message, $output = false, $facility = '', $level = 0) {
	$GLOBALS['log_rotation_log'][] = $message;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function read_config_option($name) {
	return $GLOBALS['log_rotation_settings'][$name] ?? '';
}

function set_config_option($name, $value) {
	$GLOBALS['log_rotation_settings'][$name] = $value;
}

if (!function_exists(__NAMESPACE__ . '\\logrotate_rotatenow')) {
	foreach (array('logrotate_rotatenow', 'logrotate_file_rotate', 'logrotate_file_clean') as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 3) . '/poller_maintenance.php', $function, __NAMESPACE__);
	}
}

/**
 * Rotate a log directory that holds the Cacti and StdErr logs and two expired
 * copies of each, returning the files that are left and the messages logged.
 *
 * @return array{files: array<int, string>, log: array<int, string>}
 */
function log_rotation_run() {
	$dir = sys_get_temp_dir() . '/cacti-log-rotation-' . bin2hex(random_bytes(4));
	mkdir($dir);

	foreach (array('cacti.log', 'cacti_stderr.log') as $log) {
		foreach (array('', '-20200101', '-20200102') as $suffix) {
			file_put_contents("$dir/$log$suffix", 'x');
		}
	}

	$GLOBALS['log_rotation_log']      = array();
	$GLOBALS['log_rotation_settings'] = array('path_cactilog' => "$dir/cacti.log", 'path_stderrlog' => "$dir/cacti_stderr.log", 'logrotate_retain' => 7);

	try {
		logrotate_rotatenow();

		return array('files' => array_values(array_diff(scandir($dir), array('.', '..'))), 'log' => $GLOBALS['log_rotation_log']);
	} finally {
		array_map('unlink', glob("$dir/*"));
		rmdir($dir);
	}
}

test('expired logs are removed and counted once for each log', function () {
	$run       = log_rotation_run();
	$yesterday = date('Ymd', strtotime('-1 day'));

	expect($run['files'])->toBe(array('cacti.log', "cacti.log-$yesterday", 'cacti_stderr.log', "cacti_stderr.log-$yesterday"));
	expect(array_values(preg_grep('/LOGMAINT STATS/', $run['log']))[0])->toContain('Rotated:2, Removed:4,');
	expect(preg_grep('/Purging all Cacti StdErr logs before/', $run['log']))->toHaveCount(1);
});

test('a dated log is purged and not reported as being in the wrong naming format', function () {
	$run = log_rotation_run();

	expect(preg_grep('/not in expected naming format/', $run['log']))->toBe(array())
		->and(preg_grep('/Purging Cacti Log : cacti\.log-20200101/', $run['log']))->toHaveCount(1);
});
