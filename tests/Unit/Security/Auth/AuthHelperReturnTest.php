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
 * Helpers of lib/auth.php return what their callers expect also when there is
 * nothing to return: an empty list, or an empty JSON list for the autocomplete
 * calls. With no enabled domain the realm list still offers Local. auth_augment_roles() files a page of Cacti under the realm it has.
 */

namespace AuthHelperReturnTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

foreach (['get_host_array', 'get_auth_realms', 'auth_augment_roles', 'get_allowed_ajax_hosts', 'get_allowed_ajax_graph_templates',
	'get_allowed_ajax_graph_items', 'get_allowed_ajax_graphs'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $function, __NAMESPACE__);
}

function get_allowed_devices(string $sql_where = '', string $sql_order = 'description', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0) : array {
	return $GLOBALS['helper_devices'];
}

function strip_domain(string $name) : string {
	return $name;
}

function read_config_option(string $name) : string {
	return $name == 'auth_method' ? '4' : '';
}

function db_fetch_assoc(string $sql) : array {
	return [];
}

function db_fetch_cell(string $sql) : mixed {
	return false;
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	$GLOBALS['helper_queries'][] = $params[0];

	return $GLOBALS['helper_plugin_realm'];
}

function auth_valid_user(mixed $user_id) : bool {
	return false;
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function __(string $text) : string {
	return $text;
}

function helper_warnings(callable $call) : array {
	$warnings = [];

	set_error_handler(function (int $severity, string $message) use (&$warnings) : bool {
		$warnings[] = $message;

		return true;
	});

	try {
		$result = $call();
	} finally {
		restore_error_handler();
	}

	return [$result, $warnings];
}

beforeEach(function () : void {
	$GLOBALS['helper_devices']      = [];
	$GLOBALS['helper_queries']      = [];
	$GLOBALS['helper_plugin_realm'] = false;
	$GLOBALS['user_auth_roles']     = ['Normal User' => [7]];

	$GLOBALS['user_auth_realm_filenames'] = ['graph_view.php' => 7, 'cdef.php' => 14];
});

test('the device list is empty when the user may view no device', function () : void {
	expect(helper_warnings(fn () => get_host_array()))->toBe([[], []]);

	$GLOBALS['helper_devices'] = [['description' => 'web', 'hostname' => '192.0.2.1']];

	expect(helper_warnings(fn () => get_host_array()))->toBe([['web (192.0.2.1)'], []]);
});

test('the realm list offers Local when no domain is enabled', function () : void {
	expect(get_auth_realms())->toBe(['0' => 'Local'])
		->and(get_auth_realms(true))->toBe(['0' => ['name' => 'Local', 'selected' => true]]);
});

test('an autocomplete call for an unknown user answers with an empty JSON list', function (string $function, array $args) : void {
	$_SESSION = ['sess_user_id' => 99];

	ob_start();
	$function(...$args);

	expect(ob_get_clean())->toBe('[]');
})->with([
	'devices'         => [__NAMESPACE__ . '\get_allowed_ajax_hosts', []],
	'graph templates' => [__NAMESPACE__ . '\get_allowed_ajax_graph_templates', []],
	'graph items'     => [__NAMESPACE__ . '\get_allowed_ajax_graph_items', []],
	'graphs'          => [__NAMESPACE__ . '\get_allowed_ajax_graphs', []],
]);

test('a page of Cacti is filed under its own realm', function () : void {
	$result = helper_warnings(function () : array {
		auth_augment_roles('Reporting', ['cdef.php']);
		auth_augment_roles('Normal User', ['graph_view.php', 'cdef.php']);

		return $GLOBALS['user_auth_roles'];
	});

	expect($result)->toBe([['Normal User' => [7, 14], 'Reporting' => [14]], []])
		->and($GLOBALS['helper_queries'])->toBe([]);
});

test('a plugin page is filed under the realm the plugin registered', function () : void {
	$_SESSION                       = [];
	$GLOBALS['helper_plugin_realm'] = 105;

	auth_augment_roles('Reporting', ['report.php']);

	expect($GLOBALS['user_auth_roles']['Reporting'])->toBe([105])
		->and($GLOBALS['helper_queries'])->toBe(['report.php']);
});
