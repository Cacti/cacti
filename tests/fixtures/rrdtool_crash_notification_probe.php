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

namespace RrdtoolCrashNotificationFixture;

require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';

define('RRDTOOL_MAX_RESTARTS', 3);

$GLOBALS['send']   = $argv[1] === 'send';
$GLOBALS['emails'] = [];
$GLOBALS['ids']    = [];

function rrdtool_is_process(mixed $process) : bool {
	return is_object($process);
}
function __rrd_init(bool $output_to_term) : object {
	return (object) ['process' => null, 'stdin' => null, 'stdout' => null, 'stderr' => null];
}
function cacti_log(mixed ...$args) : void {
}
function debounce_run_notification(string $id) : bool {
	$GLOBALS['ids'][] = $id;

	return $GLOBALS['send'];
}
function admin_email(string $subject, string $message) : void {
	$GLOBALS['emails'][] = [$subject, $message];
}
function __(string $text, mixed ...$args) : string {
	return $text;
}

// lib/rrd.php asks for the global function before it calls it
eval('function debounce_run_notification() {}');

cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/rrd.php', 'rrdtool_process_restart', __NAMESPACE__);

$restarted = rrdtool_process_restart((object) []);

print json_encode(['restarted' => $restarted, 'ids' => $GLOBALS['ids'], 'emails' => $GLOBALS['emails']]);
