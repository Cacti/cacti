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

test('host.php filters bulk selected_items with is_device_allowed()', function () use ($root) {
	$source = file_get_contents($root . '/host.php');
	$pos = strpos($source, 'function form_actions()');
	$body = substr($source, $pos, 1200);

	expect($body)->toContain('is_device_allowed(');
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
	expect($dsvBody)->toContain('cacti_redact_sensitive');
});

test('auth_changepassword.php validates ref host without untrusted gethostbyname() DNS lookup', function () use ($root) {
	$source = file_get_contents($root . '/auth_changepassword.php');

	expect($source)->not->toContain('gethostbyname($ref_parts[\'host\'])');
});
