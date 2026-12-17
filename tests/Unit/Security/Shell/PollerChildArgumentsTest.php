<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace PollerChildArgumentsTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
$root = dirname(__DIR__, 4);
cacti_fixture_source_function($root . '/poller_commands.php', 'commands_launch_child', __NAMESPACE__);
cacti_fixture_source_function($root . '/poller.php', 'poller_replicate_check', __NAMESPACE__);
cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_escapeshellarg', __NAMESPACE__);

function read_config_option($name, $force = false) {
	return $name === 'poller_sync_interval' ? $GLOBALS['poller_sync_control'] : '/fixture/php';
}
function db_fetch_assoc_prepared($sql, $params = [], $log = true, $db_conn = false) : array {
	$GLOBALS['poller_sync_query'] = [$sql, $params];
	return [];
}
function commands_debug($message) : void {
}
function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') : bool {
	return true;
}
function exec_background($filename, $args = '', $redirect_args = '') : void {
	$GLOBALS['poller_child_capture'][] = [$filename, $args];
}

test('command children preserve a quoted checkout path and one numeric host argument', function ($host, $expected, $with_debug) {
	global $config, $debug;
	$old_config = $config;
	$old_debug = $debug ?? null;
	try {
		$config = ['base_path' => "/fixture/path with ' quote", 'cacti_server_os' => 'unix'];
		$debug = $with_debug;
		$GLOBALS['poller_child_capture'] = [];
		commands_launch_child($host);
		expect($GLOBALS['poller_child_capture'])->toHaveCount(1);
		[$binary, $arguments] = $GLOBALS['poller_child_capture'][0];

		/* let the shell split the arguments, so any valid quoting of the path passes */
		exec('printf "%s\\n" ' . $arguments, $received, $status);

		expect($binary)->toBe('/fixture/php')
			->and($status)->toBe(0)
			->and($received)->toBe(array_merge([$config['base_path'] . '/poller_commands.php', '--child=' . $expected], $with_debug ? ['--debug'] : []));
	} finally {
		$config = $old_config;
		$debug = $old_debug;
		unset($GLOBALS['poller_child_capture']);
	}
})->with([[7, 7, false], ['7 trailing text', 7, true], ['nonnumeric', 0, false], [-1, -1, true]]);


test('collector synchronization binds one fallback interval and launches no child for no rows', function ($interval, $expected) {
	global $config;
	$old_config = $config;
	try {
		$config['base_path'] = dirname(__DIR__, 4);
		$GLOBALS['poller_sync_control'] = $interval;
		$GLOBALS['poller_child_capture'] = [];
		poller_replicate_check();
		[$sql, $params] = $GLOBALS['poller_sync_query'];
		expect($sql)->toContain('IFNULL(sync_interval, ?)');
		expect($params)->toBe([$expected]);
		expect($GLOBALS['poller_child_capture'])->toBe([]);
	} finally {
		$config = $old_config;
		unset($GLOBALS['poller_sync_control'], $GLOBALS['poller_sync_query'], $GLOBALS['poller_child_capture']);
	}
})->with([['', 7200], [3600, 3600], ['literal interval control', 'literal interval control']]);
