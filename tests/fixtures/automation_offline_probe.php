<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace AutomationOfflineFixture;

require_once dirname(__DIR__) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';

define('POLLER_ID', (int) $argv[1]);
define('CACTI_CONNECTION', $argv[2]);

$GLOBALS['calls'] = ['log' => 0, 'email' => 0, 'remote' => 0];
$GLOBALS['send']  = $argv[3] === 'send';

function debounce_run_notification(string $id) : bool {
	return $GLOBALS['send'];
}
function cacti_log(mixed ...$args) : void {
	$GLOBALS['calls']['log']++;
}
function admin_email(string $subject, string $message) : void {
	$GLOBALS['calls']['email']++;
}
function db_force_remote_cnn() : void {
	$GLOBALS['calls']['remote']++;
}
function __(string $text, mixed ...$args) : string {
	return $text;
}

$GLOBALS['continued'] = false;

register_shutdown_function(static function () : void {
	print json_encode($GLOBALS['calls'] + ['continued' => $GLOBALS['continued']]);
});

$file  = dirname(__DIR__, 2) . '/poller_automation.php';
$range = cacti_fixture_source_range($file, '/^if \(POLLER_ID > 1\)/', '/^\}$/');
$slice = cacti_fixture_source_lines($file, [$range], __NAMESPACE__);

$rdatabase_hostname = 'main.example.invalid';

try {
	require $slice;
} finally {
	unlink($slice);
}

$GLOBALS['continued'] = true;
