<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once __DIR__ . '/../../../../lib/api_graph.php';

$root = dirname(__DIR__, 4);

if (!function_exists('is_realm_allowed')) {
	function is_realm_allowed($realm) {
		return $GLOBALS['__test_realm_allowed'][$realm] ?? false;
	}
}

if (!function_exists('api_plugin_hook_function')) {
	function api_plugin_hook_function($hook, $data = null) {
		return $data;
	}
}

if (!function_exists('api_graph_remove_aggregate_items')) {
	function api_graph_remove_aggregate_items($ids) {
		$GLOBALS['__test_agg_removed'][] = $ids;
	}
}

if (!function_exists('db_execute')) {
	function db_execute($sql) {
		return true;
	}
}

if (!function_exists('db_fetch_assoc_prepared')) {
	function db_fetch_assoc_prepared($sql, $params = array()) {
		return array();
	}
}

if (!function_exists('db_execute_prepared')) {
	function db_execute_prepared($sql, $params = array()) {
		$GLOBALS['__test_db_execs'][] = array('sql' => $sql, 'params' => $params);
		return true;
	}
}

/**
 * Run host.php form_actions() in a child process, as it ends with exit, with
 * device 5 and 6 viewable and every other device ID gone or not viewable.
 */
function release12xRunHostAction(string $root, string $action, array $items) : array {
	$probe = tempnam(sys_get_temp_dir(), 'cacti-host-action-');
	$code  = '<?php
		require ' . var_export($root . '/tests/Helpers/SourceSlice.php', true) . ';

		define("MESSAGE_LEVEL_INFO", 1);
		define("MESSAGE_LEVEL_WARN", 2);
		define("MESSAGE_LEVEL_ERROR", 3);

		$_SESSION = array("sess_user_id" => 1);
		$GLOBALS["request"] = array(
			"selected_items" => serialize(' . var_export($items, true) . '),
			"drp_action" => ' . var_export($action, true) . ',
			"report_id" => "3", "timespan" => "1", "align" => "1",
		);
		$GLOBALS["calls"] = array();
		$GLOBALS["messages"] = array();

		function cacti_sizeof($v) { return is_array($v) ? count($v) : 0; }
		function csrf_require_post() {}
		function sanitize_unserialize_selected_items($v) { return unserialize($v, array("allowed_classes" => false)); }
		function isset_request_var($n) { return isset($GLOBALS["request"][$n]); }
		function set_request_var($n, $v) { $GLOBALS["request"][$n] = $v; }
		function get_request_var($n, $d = "") { return isset($GLOBALS["request"][$n]) ? $GLOBALS["request"][$n] : $d; }
		function get_nfilter_request_var($n, $d = "") { return get_request_var($n, $d); }
		function get_filter_request_var($n, $f = 0, $o = array()) { return get_request_var($n); }
		function is_device_allowed($id, $user_id = 0) { return in_array($id, array(5, 6), true); }
		function cacti_authorize_resource($user_id, $id, $type) { return true; }
		function reports_add_devices($report_id, $ids, $timespan, $align) { $GLOBALS["calls"][] = array("report", $ids); return true; }
		function api_device_enable_devices($ids) { $GLOBALS["calls"][] = array("enable", $ids); }
		function api_device_remove_multi($ids, $type = 2) { $GLOBALS["calls"][] = array("remove", $ids); }
		function raise_message($key, $message = "", $level = 0) { $GLOBALS["messages"][$key] = $message; }
		function db_fetch_cell_prepared($sql, $params = array()) { return "Weekly"; }
		function __($text, ...$args) { return vsprintf($text, $args); }
		function snmpagent_device_action_bottom($args) {}
		function api_plugin_hook_function($hook, $args = null) { return $args; }

		register_shutdown_function(function () {
			print json_encode(array("calls" => $GLOBALS["calls"], "messages" => $GLOBALS["messages"]));
		});

		cacti_fixture_source_function(' . var_export($root . '/host.php', true) . ', "form_actions", "");
		form_actions();';

	file_put_contents($probe, $code);

	try {
		$output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe) . ' 2>&1');
	} finally {
		unlink($probe);
	}

	$result = json_decode((string) $output, true);
	expect($result)->toBeArray((string) $output);

	return $result;
}

test('host.php bulk actions only act on viewable devices', function () use ($root) {
	expect(release12xRunHostAction($root, '2', array(5, 7, 6))['calls'])->toBe(array(array('enable', array(5, 6))))
		->and(release12xRunHostAction($root, '1', array(7))['calls'])->toBe(array());
});

test('host.php still warns that a missing or hidden device was not added to a report, without naming it', function () use ($root) {
	$mixed = release12xRunHostAction($root, '8', array(5, 2147483647));

	expect($mixed['calls'])->toBe(array(array('report', array(5))))
		->and($mixed['messages'])->toBe(array(
			'reports_device_not_found' => 'Device not found! Unable to add to Report',
			'reports_add_error'        => "Unable to add some Devices to Report 'Weekly'",
		));

	$missing = release12xRunHostAction($root, '8', array(2147483647));

	expect($missing['calls'])->toBe(array(array('report', array())))
		->and(array_keys($missing['messages']))->toBe(array('reports_device_not_found', 'reports_add_error'));

	expect(release12xRunHostAction($root, '8', array(5))['messages'])->toBe(array());
});

test('api_graph_remove_multi() executes prepared DELETE statements with intval-normalized IDs', function () use ($root) {
	$origBasePath = $GLOBALS['config']['base_path'] ?? null;
	$GLOBALS['config']['base_path'] = $root;

	try {
		$GLOBALS['__test_db_execs'] = array();

		api_graph_remove_multi(array('10', 'bad', '-5', '0'));

		$graphDeletes = array_values(array_filter($GLOBALS['__test_db_execs'], function ($call) {
			return strpos($call['sql'], 'DELETE FROM graph_') === 0 || strpos($call['sql'], 'DELETE FROM reports_items') === 0;
		}));

		expect(count($graphDeletes))->toBe(5);

		foreach ($graphDeletes as $call) {
			expect($call['sql'])->toContain('IN (?)')
				->and($call['params'])->toBe(array(10));
		}
	} finally {
		if ($origBasePath === null) {
			unset($GLOBALS['config']['base_path']);
		} else {
			$GLOBALS['config']['base_path'] = $origBasePath;
		}
	}
});

test('clog_admin() and clog_authorized() recompute realm permissions instead of trusting stale session cache', function () {
	$origSession = $_SESSION ?? array();
	$origRealms = $GLOBALS['__test_realm_allowed'] ?? null;

	try {
		$_SESSION = array('sess_user_id' => 10, 'sess_clog_level' => CLOG_PERM_ADMIN);
		$GLOBALS['__test_realm_allowed'] = array(18 => false, 19 => false);

		expect(clog_admin())->toBeFalse()
			->and(clog_authorized())->toBeFalse();

		$GLOBALS['__test_realm_allowed'] = array(18 => true, 19 => false);
		expect(clog_admin())->toBeTrue()
			->and(clog_authorized())->toBeTrue();
	} finally {
		$_SESSION = $origSession;
		if ($origRealms === null) {
			unset($GLOBALS['__test_realm_allowed']);
		} else {
			$GLOBALS['__test_realm_allowed'] = $origRealms;
		}
	}
});

test('lib/functions.php escapes email_test() HTML output and redacts dsv_log() data', function () use ($root) {
	$redacted = cacti_redact_sensitive(array('dbpass' => 'secret123', 'host' => '10.0.0.1'));
	expect($redacted['dbpass'])->not->toBe('secret123');

	$source = file_get_contents($root . '/lib/functions.php');

	$emailPos = strpos($source, 'function email_test(');
	$emailBody = substr($source, $emailPos, 3500);
	expect($emailBody)->toContain('html_escape($errors)')
		->and($emailBody)->toContain('html_escape($ping_results)');

	$dsvPos = strpos($source, 'function dsv_log(');
	$dsvBody = substr($source, $dsvPos, 400);
	expect($dsvBody)->toContain('dsv_log_redact(');

	$traced = dsv_log_redact(array('dbpass' => 'db-secret-1', 'snmp_community' => 'community-1', 'hostname' => 'router1'));
	expect($traced)->toBe(array('dbpass' => '********', 'snmp_community' => '********', 'hostname' => 'router1'));
});

test('auth_changepassword.php validates ref host without untrusted gethostbyname() DNS lookup', function () use ($root) {
	$source = file_get_contents($root . '/auth_changepassword.php');

	expect($source)->not->toContain('gethostbyname($ref_parts[\'host\'])');
});
