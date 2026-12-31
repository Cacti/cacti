<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

beforeEach(function (): void {
	rest_api_test_reset();
});

it('routes only the documented monitoring reads and preserves the path id', function () {
	foreach (REST_API_INSIGHTS as $path => $ability) {
		$parts = explode('/', str_replace('{id}', '12', $path));
		$route = rest_api_route($parts);
		expect($route['type'])->toBe('insight');
		expect($route['child'])->toBe($path);
		expect(fn () => rest_api_route($parts, 'POST'))->toThrow(Rest_Api_Error::class);
	}
	expect(rest_api_insights(1, 'devices'))->toBe([]);
	expect(fn () => rest_api_route(['devices:sync']))->toThrow(Rest_Api_Error::class);
	expect(fn () => rest_api_route(['events', 'other']))->toThrow(Rest_Api_Error::class);
});

it('passes typed query arguments without permitting a different graph', function () {
	$route = rest_api_route(['graphs', '12:forecast']);
	$tool = [
		'inputSchema' => ['properties' => ['capacity' => ['type' => 'number'], 'hours' => ['type' => 'integer'], 'endTime' => ['type' => 'string']]],
		'run' => fn (stdClass $args) => ['result' => (array) $args],
	];
	expect(rest_api_insight_run($route, $tool, ['hours' => '4', 'capacity' => '3.5', 'end_time' => 'now']))
		->toBe(['name' => 'graphs/12', 'hours' => 4, 'capacity' => 3.5, 'endTime' => 'now']);
	expect(fn () => rest_api_insight_run($route, $tool, ['name' => 'graphs/11']))->toThrow(Rest_Api_Error::class);
	$tool['run'] = fn () => ['status' => 404, 'reason' => 'GRAPH_NOT_FOUND'];
	expect(fn () => rest_api_insight_run($route, $tool, []))->toThrow(Rest_Api_Error::class);
});

it('compares inventory in bounded pages without treating later rows as deleted', function () {
	$res = rest_api_resource('sites');
	$GLOBALS['rest_api_test_settings']['rest_api_page_size_max'] = '1';
	$GLOBALS['rest_api_test_db']['assoc'] = [['id' => 4, 'display_name' => 'Branch office']];
	$GLOBALS['rest_api_test_db']['cell'] = 2;
	$known = array_fill(1, 100, str_repeat('a', 32));
	$first = rest_api_inventory_sync($res, 1, ['known' => $known]);
	expect($first['next_id'])->toBe(4);
	expect($first['removed'])->toBe(['sites/1', 'sites/2', 'sites/3']);
	$known[4] = $first['changes'][0]['fingerprint'];
	expect(rest_api_inventory_sync($res, 1, ['known' => $known])['changes'])->toBe([]);
	$GLOBALS['rest_api_test_db']['assoc'] = [];
	expect(rest_api_inventory_sync($res, 1, ['afterId' => 4, 'known' => [5 => $known[5]]])['removed'])->toBe(['sites/5']);
	expect(fn () => rest_api_inventory_sync($res, 1, ['afterId' => -1]))->toThrow(Rest_Api_Error::class);
	expect(fn () => rest_api_inventory_sync($res, 1, ['known' => [1 => 'bad']]))->toThrow(Rest_Api_Error::class);
});

it('compares readable settings and keeps stored SNMP values out of previews', function () {
	$res = rest_api_resource('devices');
	$write = rest_api_write_definition($res);
	$GLOBALS['rest_api_test_db']['cell'] = 1;
	$GLOBALS['rest_api_test_db']['row'] = ['snmp_version' => 3, 'snmp_auth_protocol' => 'SHA', 'snmp_password' => 'fixture-only'];
	$current = ['id' => 12, 'description' => 'old'];
	$values = ['description' => 'new', 'snmp_username' => 'private'];
	$preview = rest_api_preview($res, $write, 1, $values, $current);
	expect($preview['changes'])->toBe([
		['field' => 'description', 'before' => 'old', 'after' => 'new'],
		['field' => 'snmpUsername', 'redacted' => true],
	]);
	expect(fn () => rest_api_preview($res, $write, 1, ['snmp_password' => 'small'], $current))->toThrow(Rest_Api_Error::class);
	expect(rest_api_preview($res, $write, 1, ['description' => 'old'], $current)['changes'])->toBe([]);
});

it('reports gauges only for supported columns and distinguishes database failure from zero', function () {
	$GLOBALS['rest_api_test_db']['assoc'] = [['status' => 3, 'devices' => 4, 'errors' => 2]];
	try {
		expect(rest_api_metrics(1))->toContain('cacti_devices{state="up"} 4')->not->toContain('cacti_poll_errors');
		$GLOBALS['rest_api_test_errors'] = true;
		expect(rest_api_metrics(1))->toContain("cacti_poll_errors 2\n");
		$GLOBALS['rest_api_test_db']['assoc'] = false;
		expect(fn () => rest_api_metrics(1))->toThrow(Rest_Api_Error::class);
	} finally {
		unset($GLOBALS['rest_api_test_errors']);
	}
});

it('accepts a read-only sync request and rejects an invalid provider', function () {
	expect(rest_api_route(['devices:sync'], 'POST')['type'])->toBe('sync');
	expect(fn () => rest_api_insight_run(rest_api_route(['events']), [], []))->toThrow(Rest_Api_Error::class);
});
