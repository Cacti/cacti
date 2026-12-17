<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

declare(strict_types=1);

namespace CactiAutomationOsFilterFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

cacti_fixture_source_function(dirname(__DIR__, 4) . '/automation_devices.php', 'get_discovery_results', __NAMESPACE__);

function __(string $text, mixed ...$args) : string {
	return $text;
}

function get_request_var(string $name, mixed $default = '') : mixed {
	return $GLOBALS['os_filter_request'][$name] ?? $default;
}

function get_order_string() : string {
	return 'ORDER BY ip';
}

function db_fetch_cell_prepared(string $sql, array $params = []) : int {
	$GLOBALS['os_filter_queries'][] = [$sql, $params];

	return 0;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$GLOBALS['os_filter_queries'][] = [$sql, $params];

	return [];
}

function os_filter_run(array $request) : array {
	$GLOBALS['os_filter_request'] = $request + ['status' => '-1', 'network' => '-1', 'snmp' => '-1', 'os' => '-1',
		'filter' => '', 'page' => '1'];
	$GLOBALS['os_filter_queries'] = [];
	$total                        = 0;

	get_discovery_results($total, 20);

	return $GLOBALS['os_filter_queries'];
}

beforeEach(function () {
	$GLOBALS['os_arr'] = ['Linux', 'Windows'];
});

test('issue 7456 automation discovery binds the selected operating system', function () {
	foreach (os_filter_run(['os' => 'Linux']) as [$sql, $params]) {
		expect($sql)->toContain('WHERE os = ?')
			->and($sql)->not->toContain('Linux')
			->and($params)->toBe(['Linux']);
	}
});

test('the operating system value follows the other bound filters in order', function () {
	$queries = os_filter_run(['os' => 'Windows', 'network' => '3', 'filter' => 'core']);

	expect($queries)->toHaveCount(2);

	foreach ($queries as [$sql, $params]) {
		expect($sql)->toContain('network_id = ? AND os = ? AND (hostname LIKE ?')
			->and($params)->toBe(['3', 'Windows', '%core%', '%core%', '%core%', '%core%', '%core%', '%core%']);
	}
});

test('no operating system filter is added for Any or an unknown value', function (string $os) {
	foreach (os_filter_run(['os' => $os]) as [$sql, $params]) {
		expect($sql)->not->toContain('os = ?')
			->and($params)->toBe([]);
	}
})->with(['-1', 'Plan9', "Linux' OR '1'='1"]);
