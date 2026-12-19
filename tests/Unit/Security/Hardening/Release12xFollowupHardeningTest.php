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

if (!function_exists('db_execute')) {
	function db_execute($sql) {
		return true;
	}
}

if (!function_exists('db_fetch_assoc_prepared')) {
	function db_fetch_assoc_prepared($sql, $params = array()) {
		$GLOBALS['__test_db_queries'][] = array('sql' => $sql, 'params' => $params);
		return array();
	}
}

if (!function_exists('db_execute_prepared')) {
	function db_execute_prepared($sql, $params = array()) {
		$GLOBALS['__test_db_queries'][] = array('sql' => $sql, 'params' => $params);
		return true;
	}
}

$origSession = array();
$origBasePath = null;
$origRealms = null;

beforeEach(function () use ($root, &$origSession, &$origBasePath, &$origRealms) {
	$origSession = $_SESSION ?? array();
	$origBasePath = $GLOBALS['config']['base_path'] ?? null;
	$origRealms = $GLOBALS['__test_realm_allowed'] ?? null;
	$GLOBALS['config']['base_path'] = $root;
	$GLOBALS['__test_db_queries'] = array();
});

afterEach(function () use (&$origSession, &$origBasePath, &$origRealms) {
	$_SESSION = $origSession;
	if ($origBasePath === null) {
		unset($GLOBALS['config']['base_path']);
	} else {
		$GLOBALS['config']['base_path'] = $origBasePath;
	}
	if ($origRealms === null) {
		unset($GLOBALS['__test_realm_allowed']);
	} else {
		$GLOBALS['__test_realm_allowed'] = $origRealms;
	}
	unset($GLOBALS['__test_db_queries']);
});

test('host.php filters bulk selected_items with is_device_allowed()', function () use ($root) {
	$source = file_get_contents($root . '/host.php');
	$pos = strpos($source, 'function form_actions()');
	expect($pos)->not->toBeFalse();
	$body = substr($source, $pos, 1200);

	expect($body)->toContain('is_device_allowed(');
});

test('api_graph_remove_multi() executes prepared DELETE statements with intval-normalized IDs', function () {
	api_graph_remove_multi(array('10', 'bad', '-5', '0'));

	$graphDeletes = array_values(array_filter($GLOBALS['__test_db_queries'], function ($call) {
		return strpos($call['sql'], 'DELETE FROM graph_') === 0 || strpos($call['sql'], 'DELETE FROM reports_items') === 0;
	}));

	expect($graphDeletes)->toHaveCount(5);

	foreach ($graphDeletes as $call) {
		expect($call['sql'])->toContain('IN (?)')
			->and($call['params'])->toBe(array(10));
	}
});

test('clog_admin() and clog_authorized() recompute realm permissions instead of trusting stale session cache', function ($realms, $expectedAdmin, $expectedAuth) {
	$_SESSION = array('sess_user_id' => 10, 'sess_clog_level' => CLOG_PERM_ADMIN);
	$GLOBALS['__test_realm_allowed'] = $realms;

	expect(clog_admin())->toBe($expectedAdmin)
		->and(clog_authorized())->toBe($expectedAuth);
})->with(array(
	'revoked both realms' => array(array(18 => false, 19 => false), false, false),
	'user realm only' => array(array(18 => false, 19 => true), false, true),
	'admin realm' => array(array(18 => true, 19 => false), true, true),
));

test('cacti_redact_sensitive() redacts secret fields before logging', function ($key) {
	$redacted = cacti_redact_sensitive(array($key => 'secret123', 'host' => '10.0.0.1'));

	expect($redacted[$key])->not->toBe('secret123')
		->and($redacted['host'])->toBe('10.0.0.1');
})->with(array(
	'dbpass' => array('dbpass'),
	'password' => array('password'),
	'settings_smtp_password' => array('settings_smtp_password'),
));

test('lib/functions.php escapes email_test() HTML output and redacts dsv_log() data', function () use ($root) {
	$source = file_get_contents($root . '/lib/functions.php');

	$emailPos = strpos($source, 'function email_test(');
	expect($emailPos)->not->toBeFalse();
	$emailBody = substr($source, $emailPos, 3500);
	expect($emailBody)->toContain('html_escape($errors)')
		->and($emailBody)->toContain('html_escape($ping_results)');

	$dsvPos = strpos($source, 'function dsv_log(');
	expect($dsvPos)->not->toBeFalse();
	$dsvBody = substr($source, $dsvPos, 600);
	expect($dsvBody)->toContain('dsv_log_redact(');
});

test('auth_changepassword.php validates ref host without untrusted gethostbyname() DNS lookup', function () use ($root) {
	$source = file_get_contents($root . '/auth_changepassword.php');

	expect($source)->not->toContain('gethostbyname($ref_parts[\'host\'])');
});
