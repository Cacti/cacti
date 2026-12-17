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
 * An Uptime Goes Backwards reindex check reads the Device uptime on every poll,
 * so cmd.php records it on the Device between the system MIB refreshes, and on
 * the main server when running on an online Remote Data Collector.
 * ping_and_reindex_check() and cmd_update_device_uptime() are loaded unchanged
 * into a fixture namespace; only logging, the database, ping and SNMP are replaced.
 */

namespace CactiCmdUptimeBackwardsFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$GLOBALS['cmd_uptime_reindex'] = array();
$GLOBALS['cmd_uptime_writes']  = array();
$GLOBALS['cmd_uptime_reply']   = null;

function cacti_log(...$arguments) {
}

function read_config_option($name, $force = false) {
	return '';
}

function debug_level($host_id, $level) {
	return $level;
}

function poller_redact_snmp_secrets($command, $item) {
	return $command;
}

function script_server_redact_command($command) {
	return $command;
}

function db_fetch_row_prepared($sql, $params = array()) {
	return array('hostname' => 'host1', 'ping_port' => 0, 'ping_method' => 0, 'ping_retries' => 1, 'ping_timeout' => 400, 'availability_method' => 2);
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return $GLOBALS['cmd_uptime_reindex'];
}

function db_execute_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	if (strpos($sql, 'UPDATE host SET snmp_sysUpTimeInstance') !== false) {
		$GLOBALS['cmd_uptime_writes'][] = array($params, $db_conn);
	}

	return true;
}

function update_host_status(...$arguments) {
}

function update_system_mibs($host_id) {
}

function open_snmp_session($host_id, &$item) {
	return 'session';
}

function cacti_snmp_session_get($session, $oid, $strip_alpha = false) {
	if ($GLOBALS['cmd_uptime_reply'] !== null) {
		return $GLOBALS['cmd_uptime_reply'];
	}

	return $oid == '.1.3.6.1.6.3.10.2.1.3.0' ? '1234' : '99999';
}

function cacti_snmp_select_uptime($system_uptime, $engine_time, $now = null, $prefer_engine_time = false) {
	return is_numeric($engine_time) ? $engine_time * 100 : false;
}

class Net_Ping {
	public $host = array();

	public $port = 0;

	public function ping($avail_method, $ping_type, $timeout, $retries) {
		return true;
	}
}

if (!function_exists(__NAMESPACE__ . '\\ping_and_reindex_check')) {
	$root = dirname(__DIR__, 4);

	\cacti_fixture_source_function($root . '/cmd.php', 'cmd_update_device_uptime', __NAMESPACE__);
	\cacti_fixture_source_function($root . '/cmd.php', 'ping_and_reindex_check', __NAMESPACE__);
}

function run_uptime_check($reindex, $poller_id, $connection, $remote, $reply = null) {
	$GLOBALS['cmd_uptime_reindex']   = $reindex;
	$GLOBALS['cmd_uptime_reply']     = $reply;
	$GLOBALS['cmd_uptime_writes']    = array();
	$GLOBALS['poller_id']            = $poller_id;
	$GLOBALS['print_data_to_stdout'] = false;
	$GLOBALS['set_spike_kill']       = false;
	$GLOBALS['remote_db_cnn_id']     = $remote;

	$saved = array($GLOBALS['config']['poller_id'] ?? null, $GLOBALS['config']['connection'] ?? null);

	$GLOBALS['config']['poller_id']  = $poller_id;
	$GLOBALS['config']['connection'] = $connection;

	$item = array('host_id' => 7, 'hostname' => 'host1', 'snmp_community' => 'public', 'snmp_password' => '', 'snmp_priv_passphrase' => '');

	$down = ping_and_reindex_check($item, false, 10);

	$GLOBALS['config']['poller_id']  = $saved[0];
	$GLOBALS['config']['connection'] = $saved[1];
	$GLOBALS['cmd_uptime_reply']     = null;

	expect($down)->toBeFalse();

	return $GLOBALS['cmd_uptime_writes'];
}

function uptime_backwards_item() {
	return array('data_query_id' => 1, 'action' => POLLER_ACTION_SNMP, 'op' => '<', 'assert_value' => '100', 'arg1' => '.1.3.6.1.2.1.1.3.0');
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('cmd_uptime_reindex', 'cmd_uptime_reply', 'cmd_uptime_writes', 'poller_id', 'print_data_to_stdout', 'remote_db_cnn_id', 'set_spike_kill');
});

test('cmd.php records the uptime read by an Uptime Goes Backwards check on the Device', function () {
	$writes = run_uptime_check(array(uptime_backwards_item()), 1, 'online', false);

	expect($writes)->toHaveCount(1);
	expect($writes[0][0])->toEqual(array(123400, 7));
	expect($writes[0][1])->toBeFalse();
});

test('cmd.php also records the uptime on the main server from an online Remote Data Collector', function () {
	$remote = new \stdClass();
	$writes = run_uptime_check(array(uptime_backwards_item()), 2, 'online', $remote);

	expect($writes)->toHaveCount(2);
	expect($writes[0][1])->toBeFalse();
	expect($writes[1][0])->toEqual(array(123400, 7));
	expect($writes[1][1])->toBe($remote);

	expect(run_uptime_check(array(uptime_backwards_item()), 2, 'offline', $remote))->toHaveCount(1);
});

test('cmd.php records the system uptime read by an Uptime Goes Backwards check on hrSystemUptime', function () {
	$item = array('data_query_id' => 1, 'action' => POLLER_ACTION_SNMP, 'op' => '<', 'assert_value' => '100', 'arg1' => '.1.3.6.1.2.1.25.1.1.0');

	$writes = run_uptime_check(array($item), 1, 'online', false);

	expect($writes)->toHaveCount(1);
	expect($writes[0][0])->toEqual(array('99999', 7));
});

test('cmd.php prefers the agent uptime when a Device checks both uptimes', function () {
	$system = array('data_query_id' => 2, 'action' => POLLER_ACTION_SNMP, 'op' => '<', 'assert_value' => '100', 'arg1' => '.1.3.6.1.2.1.25.1.1.0');

	$writes = run_uptime_check(array($system, uptime_backwards_item()), 1, 'online', false);

	expect($writes)->toHaveCount(1);
	expect($writes[0][0])->toEqual(array(123400, 7));
});

test('cmd.php leaves the Device uptime alone without an uptime reindex check', function () {
	$item = array('data_query_id' => 1, 'action' => POLLER_ACTION_SNMP, 'op' => '=', 'assert_value' => '99999', 'arg1' => '.1.3.6.1.2.1.2.1.0');

	expect(run_uptime_check(array($item), 1, 'online', false))->toHaveCount(0);
});

test('cmd.php leaves the Device uptime alone when the uptime reads fail', function (string $reply) {
	$system = array('data_query_id' => 2, 'action' => POLLER_ACTION_SNMP, 'op' => '<', 'assert_value' => '100', 'arg1' => '.1.3.6.1.2.1.25.1.1.0');

	// A binary SNMP session returns a string rather than false for a failed read
	expect(run_uptime_check(array(uptime_backwards_item()), 2, 'online', new \stdClass(), $reply))->toHaveCount(0);
	expect(run_uptime_check(array($system, uptime_backwards_item()), 2, 'online', new \stdClass(), $reply))->toHaveCount(0);
})->with(['', 'U']);

afterEach(function () : void {
	$this->restoreGlobals();
});
