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
