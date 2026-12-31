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

namespace PollerRuntimeExceededFixture;

require_once dirname(__DIR__) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';

$GLOBALS['settings'] = [];
$GLOBALS['messages'] = [];
$GLOBALS['cycle']    = 0;

function read_config_option(string $name) : mixed {
	return $GLOBALS['settings'][$name] ?? '';
}
function set_config_option(string $name, mixed $value) : void {
	$GLOBALS['settings'][$name] = $value;
}
function debounce_run_notification(string $id, int $frequency) : bool {
	// the notification is due on the last cycle only
	return $GLOBALS['cycle'] === 10;
}
function cacti_log(string $message, mixed ...$args) : void {
}
function admin_email(string $subject, string $message) : void {
	$GLOBALS['messages'][] = $message;
}
function __(string $text, mixed ...$args) : string {
	return $args === [] ? $text : vsprintf($text, $args);
}

$file  = dirname(__DIR__, 2) . '/poller.php';
$range = cacti_fixture_source_range($file, '/^\t\t\$exceeds +=/', '/^\t\t\}$/');
$slice = cacti_fixture_source_lines($file, [$range], __NAMESPACE__);

$poller_id       = 1;
$poller_interval = 300;
$level           = 1;
$loop_start      = 1000.0;
$loop_end        = 1360.0;

for ($GLOBALS['cycle'] = 1; $GLOBALS['cycle'] <= 10; $GLOBALS['cycle']++) {
	require $slice;
}

unlink($slice);

print json_encode(['messages' => $GLOBALS['messages'], 'settings' => $GLOBALS['settings']]);
