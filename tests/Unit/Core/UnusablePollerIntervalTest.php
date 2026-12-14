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

/*
 * Data Collectors are compared with twice the polling interval, and the form
 * definitions every page loads derive the default heartbeat from it. An empty
 * or non-numeric poller_interval must not end the request; the 300 second
 * default then applies.
 */

require_once dirname(__DIR__, 2) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/database.php';
require_once dirname(__DIR__, 3) . '/lib/functions.php';
require_once dirname(__DIR__, 3) . '/lib/plugins.php';

beforeEach(function () : void {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$this->saved = [$config, $database_sessions, $database_hostname, $database_port, $database_default, $_SESSION ?? null];

	$conn = new FakeMySQLPDO();
	$conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$conn->exec('CREATE TABLE poller (id INTEGER, last_status TEXT, disabled TEXT, dbhost TEXT)');
	// a collector on localhost is refused before any connection, which reports a failed save rather than a skipped one
	$conn->exec("INSERT INTO poller VALUES (2, datetime('now', '-100 seconds'), '', 'localhost'), (3, datetime('now', '-1 hour'), '', 'localhost')");

	$database_hostname = 'remote-interval';
	$database_port     = '0';
	$database_default  = 'unit_test_db';

	$database_sessions["$database_hostname:$database_port:$database_default"] = $conn;

	$_SESSION = [];
});

afterEach(function () : void {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	[$config, $database_sessions, $database_hostname, $database_port, $database_default, $session] = $this->saved;

	if ($session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $session;
	}
});

test('an option is saved for collectors whatever the poller interval holds', function (string $interval, int $recent) : void {
	global $config;

	$config[OPTIONS_CLI]['poller_interval'] = $interval;

	set_config_option('selective_device_debug', '12', true);

	expect(db_fetch_cell("SELECT value FROM settings WHERE name = 'selective_device_debug'"))->toBe('12')
		->and($_SESSION[SESS_MESSAGES]['poller_2']['level'])->toBe($recent)
		->and($_SESSION[SESS_MESSAGES]['poller_3']['level'])->toBe(MESSAGE_LEVEL_WARN);
})->with([
	'empty'   => ['', MESSAGE_LEVEL_ERROR],
	'text'    => ['five minutes', MESSAGE_LEVEL_ERROR],
	'default' => ['300', MESSAGE_LEVEL_ERROR],
	'short'   => ['10', MESSAGE_LEVEL_WARN],
]);

test('the form definitions load whatever the poller interval holds', function (string $interval, int $heartbeat) : void {
	global $config;

	$config[OPTIONS_CLI]['poller_interval'] = $interval;

	require dirname(__DIR__, 3) . '/include/global_arrays.php';
	require dirname(__DIR__, 3) . '/include/global_form.php';

	expect($fields_profile_edit['heartbeat']['default'])->toBe($heartbeat);
})->with([
	'empty' => ['', 600],
	'text'  => ['five minutes', 600],
	'short' => ['60', 120],
]);

test('plugin changes are sent to collectors without an error whatever the poller interval holds', function (string $interval) : void {
	global $config;

	$config[OPTIONS_CLI]['poller_interval'] = $interval;

	// only the collector last seen an hour ago is left, so nothing is replicated
	db_execute('DELETE FROM poller WHERE id = 2');

	expect(fn () => api_plugin_replicate_config())->not->toThrow(TypeError::class)
		->and(fn () => api_plugin_drop_remote_table('plugin_example'))->not->toThrow(TypeError::class);
})->with(['', 'five minutes']);
