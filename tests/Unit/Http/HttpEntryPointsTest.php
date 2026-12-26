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

declare(strict_types = 1);

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

/*
 * The API routes call global functions of the data layer, the logger and the
 * client address, and the entry point boots Cacti.  Each of those probes
 * declares its own stand-ins, so it runs in a child process that reports its
 * coverage of the production files back.
 */
function http_api_routes_probe() : array {
	static $verdict = null;

	return $verdict ??= cacti_test_isolated_probe(dirname(__DIR__, 2) . '/Fixtures/Http/ApiRoutes.php', [], true);
}

test('every API route answers through its handler', function (string $route, int $status, string $body, array $calls) : void {
	$answer = http_api_routes_probe()['routes'][$route];

	expect($answer['status'])->toBe($status)
		->and($answer['body'])->toBe($body)
		->and($answer['calls'])->toBe($calls);
})->with([
	'welcome'            => ['welcome', 200, 'Welcome to the Cacti API!', []],
	'hosts'              => ['hosts', 200, '["get_hosts"]', [['get_hosts', ['host_id' => '4']]]],
	'host templates'     => ['templates', 200, '["get_host_templates"]', [['get_host_templates', '3']]],
	'graph list'         => ['graphs', 200, '["get_graph_list"]', [['get_graph_list', '5']]],
	'automation nets'    => ['networks', 200, '["get_automation_networks"]', [['get_automation_networks', ['network_id' => '2']]]],
	'poller status'      => ['poller', 200, '["get_poller_status"]', [['get_poller_status', '1']]],
	'cacti status'       => ['cacti', 200, '["get_cacti_status"]', [['get_cacti_status', null]]],
	'database status'    => ['db', 200, '["get_cacti_db_status"]', [['get_cacti_db_status', null]]],
	'boost status'       => ['boost', 200, '["get_boost_status"]', [['get_boost_status', null]]],
	'dsstats status'     => ['dsstats', 200, '["get_dsstats_status"]', [['get_dsstats_status', null]]],
	'automation status'  => ['automation', 200, '["get_automation_status"]', [['get_automation_status', null]]],
	'thresholds'         => ['thresholds', 200, '["get_thresholds"]', [['get_thresholds', ['host_id' => '6']]]],
	'threshold status'   => ['threshold status', 200, '["get_threshold_status"]', [['get_threshold_status', null]]],
	'ping'               => ['ping', 200, '{"status":"Database connection test successful"}', []],
	'ping failed'        => ['ping failed', 500, '{"error":"Database connection failed"}', []],
]);

test('an unknown query parameter is refused and logged with the client address, before any data is read', function (string $route) : void {
	$answer = http_api_routes_probe()['routes'][$route];

	expect($answer['status'])->toBe(400)
		->and($answer['body'])->toBe('"ERROR: Invalid parameter passed: \"bogus\""')
		->and($answer['calls'])->toBe([['log', 'ERROR: Invalid parameter passed: "bogus" By HOST: 198.51.100.7', 'API']]);
})->with(['hosts rejected', 'templates rejected', 'networks rejected', 'thresholds rejected']);

test('the client address comes from Cacti, then from the request, then falls back to loopback', function () : void {
	expect(http_api_routes_probe()['clientIp'])->toBe(['cacti' => '203.0.113.9', 'server' => '192.0.2.1', 'none' => '127.0.0.1']);
});

test('a request is read from the server globals, headers named as the server gives them', function () : void {
	expect(http_api_routes_probe()['fromGlobals'])->toBe([
		'method'  => 'GET',
		'path'    => '/v1/info/hosts',
		'query'   => ['host_id' => '4'],
		'headers' => ['x-api-key' => 'k', 'content-type' => 'application/json', 'content-length' => '0'],
		'body'    => '',
	]);
});

test('run() answers the request from the globals, and send() sets the status and prints the body', function () : void {
	expect(http_api_routes_probe()['run'])->toBe('Welcome to the Cacti API!')
		->and(http_api_routes_probe()['send'])->toBe(['body' => '{"ok":true}', 'status' => 202]);
});

test('the entry point answers a request with the API off by an empty 404 and reads both settings', function () : void {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/Fixtures/Http/ApiEntryPoint.php', [], true);

	expect($verdict)->toBe(['body' => '', 'status' => 404, 'settings' => ['api_enabled', 'api_developer_mode']]);
});
