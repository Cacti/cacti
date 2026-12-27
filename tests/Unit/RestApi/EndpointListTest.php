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

describe('the Endpoints page', function () {
	it('lists every operation of the OpenAPI document once', function () {
		$GLOBALS['rest_api_test_settings']['rest_api_writes_enabled'] = 'on';

		$spec   = rest_api_openapi_spec(9100);
		$listed = [];
		$known  = [];

		foreach (rest_api_docs_endpoints($spec) as $endpoints) {
			foreach ($endpoints as $endpoint) {
				$listed[] = $endpoint['method'] . ' ' . $endpoint['path'];

				expect($endpoint['summary'])->not->toBe('');
			}
		}

		foreach ($spec['paths'] as $path => $operations) {
			foreach (array_keys($operations) as $method) {
				$known[] = strtoupper($method) . ' ' . $path;
			}
		}

		sort($listed);
		sort($known);

		expect($listed)->toBe($known)->and(count($listed))->toBeGreaterThan(50);
	});

	it('marks what a request must send and leaves path parameters to the path', function () {
		$groups = rest_api_docs_endpoints([
			'components' => ['parameters' => ['PageSize' => ['name' => 'pageSize', 'in' => 'query']]],
			'paths'      => ['/devices/{id}' => ['post' => [
				'tags'        => ['Devices'],
				'summary'     => 'Change',
				'parameters'  => [['name' => 'id', 'in' => 'path', 'required' => true], ['$ref' => '#/components/parameters/PageSize'], ['name' => 'filter', 'in' => 'query', 'required' => true]],
				'requestBody' => ['content' => ['application/json' => ['schema' => ['required' => ['hostname'], 'properties' => ['hostname' => [], 'notes' => []]]]]],
			]]],
		]);

		expect($groups)->toBe(['Devices' => [[
			'method'     => 'POST',
			'path'       => '/devices/{id}',
			'summary'    => 'Change',
			'parameters' => ['pageSize', 'filter*', 'hostname*', 'notes'],
		]]]);
	});
});
