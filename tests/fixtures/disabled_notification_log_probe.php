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

namespace DisabledNotificationLogFixture;

require_once dirname(__DIR__) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';

$GLOBALS['send']   = $argv[2] === 'send';
$GLOBALS['logs']   = [];
$GLOBALS['emails'] = 0;

function debounce_run_notification(string $id, int $frequency = 7200) : bool {
	return $GLOBALS['send'];
}
function cacti_log(string $message, mixed ...$args) : void {
	// the default log verbosity, Low, drops an entry of a higher level
	if (($args[2] ?? 0) <= 2) {
		$GLOBALS['logs'][] = $message;
	}
}
function admin_email(string $subject, string $message) : void {
	$GLOBALS['emails']++;
}
function __(string $text, mixed ...$args) : string {
	return $text;
}
function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}
function db_execute_prepared(string $sql, array $params = []) : bool {
	return true;
}
function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return [['id' => 2, 'name' => 'remote']];
}
function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return 'collector.example.invalid';
}
function read_config_option(string $name) : mixed {
	return '';
}
function set_config_option(string $name, mixed $value) : void {
}
function read_poller_interval() : int {
	return 300;
}
function is_ipaddress(string $value) : bool {
	return filter_var($value, FILTER_VALIDATE_IP) !== false;
}
function gethostbyname(string $name) : string {
	// an unresolved name is returned unchanged
	return $GLOBALS['resolves'] ? '192.0.2.20' : $name;
}
function get_url_type() : string {
	return 'http';
}
function get_default_contextoption(mixed ...$args) : array {
	return [];
}
function file_get_contents(mixed ...$args) : string {
	throw new \RuntimeException('connection refused');
}

define('REMOTE_AGENT_MAX_RESPONSE_BYTES', 1024);

$root  = dirname(__DIR__, 2);
$range = null;
$slice = null;

switch ($argv[1]) {
	case 'output':
		$range = ['/^\t\t\$issue_list = \'DS\[/', '/^\t\tdb_execute_prepared\(\'DELETE po /'];

		$poller_id    = 1;
		$count        = 1;
		$issues_limit = 20;
		$issues_list  = [5];
		$issues_sql   = '';
		$issues_param = [];

		break;
	case 'exceeded':
		$range = ['/^\t\t\$exceeds +=/', '/^\t\t\}$/'];

		$poller_id       = 1;
		$poller_interval = 300;
		$level           = 3;
		$loop_start      = 1000.0;
		$loop_end        = 1360.0;

		break;
	case 'heartbeat':
		cacti_fixture_source_function($root . '/poller.php', 'poller_heartbeat_check', __NAMESPACE__);
		poller_heartbeat_check();

		break;
	case 'resolve':
	case 'connect':
		$GLOBALS['resolves'] = $argv[1] === 'connect';
		cacti_fixture_source_function($root . '/lib/functions.php', 'call_remote_data_collector', __NAMESPACE__);
		call_remote_data_collector(2, '/remote_agent.php', 'POLLER');

		break;
}

if ($range !== null) {
	$lines = cacti_fixture_source_range($root . '/poller.php', $range[0], $range[1]);
	$slice = cacti_fixture_source_lines($root . '/poller.php', [$lines], __NAMESPACE__);

	require $slice;
	unlink($slice);
}

print json_encode(['logs' => $GLOBALS['logs'], 'emails' => $GLOBALS['emails']]);
