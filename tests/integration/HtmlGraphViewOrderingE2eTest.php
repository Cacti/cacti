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

/*
 * End-to-end HTTP harness for graph view site, page, and dsstats ordering
 * parameter hardening in lib/html_graph.php.
 *
 * Boots a live PHP built-in HTTP server serving
 * tests/integration/fixtures/html_graph_view_ordering_server.php backed by an
 * in-memory SQLite (FakeMySQLPDO) database, issues real HTTP GET requests
 * against both action=preview and action=list, and verifies rendered graph
 * order, pagination, site filtering, SQLi rejection via die_html_input_error(),
 * and safe fallback/clamping.
 */

/**
 * Allocates an ephemeral local TCP port.
 *
 * @return int
 */
function html_graph_e2e_pick_port() : int {
	$sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

	if ($sock === false) {
		throw new RuntimeException('cannot allocate local port: ' . $errstr);
	}

	$name = stream_socket_get_name($sock, false);
	fclose($sock);

	$parts = explode(':', (string) $name);

	return (int) end($parts);
}

/**
 * Starts a PHP built-in web server for the graph view ordering fixture.
 *
 * @param string $dsstats_enable 'on' or ''
 *
 * @return array{proc: resource, port: int}
 */
function html_graph_e2e_start_server(string $dsstats_enable = 'on') : array {
	$port    = html_graph_e2e_pick_port();
	$fixture = __DIR__ . '/fixtures/html_graph_view_ordering_server.php';
	$null    = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

	$descriptors = [
		0 => ['file', $null, 'r'],
		1 => ['file', $null, 'w'],
		2 => ['file', $null, 'w'],
	];

	$env                           = $_ENV ?: [];
	$env['FIXTURE_DSSTATS_ENABLE'] = $dsstats_enable;
	$env['CACTI_TEST_BOOTSTRAP']   = '1';

	$cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $port, $fixture];

	$proc = proc_open($cmd, $descriptors, $pipes, dirname(__DIR__, 2), $env);

	if (!is_resource($proc)) {
		throw new RuntimeException('failed to start php -S for graph view E2E fixture');
	}

	set_error_handler(static function () : bool {
		return true;
	});

	try {
		for ($i = 0; $i < 60; $i++) {
			$probe = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.2);

			if ($probe !== false) {
				fclose($probe);

				return ['proc' => $proc, 'port' => $port];
			}

			usleep(50_000);
		}
	} finally {
		restore_error_handler();
	}

	html_graph_e2e_stop_server(['proc' => $proc, 'port' => $port]);

	throw new RuntimeException('php -S never accepted connections on port ' . $port);
}

/**
 * Terminates a running PHP built-in server cleanly.
 *
 * @param array{proc: resource, port: int} $server Server handle.
 *
 * @return void
 */
function html_graph_e2e_stop_server(array $server) : void {
	$proc = $server['proc'] ?? null;

	if (!is_resource($proc)) {
		return;
	}

	proc_terminate($proc);

	$deadline = microtime(true) + 1.5;

	do {
		$status = proc_get_status($proc);

		if (!$status['running']) {
			proc_close($proc);

			return;
		}

		usleep(20_000);
	} while (microtime(true) < $deadline);

	proc_terminate($proc, defined('SIGKILL') ? SIGKILL : 9);
	proc_close($proc);
}

/**
 * Performs a raw HTTP/1.1 GET request against the local PHP test server.
 *
 * @param int                   $port  Server port.
 * @param array<string, string> $query Query string parameters.
 *
 * @return array{status: int, body: string}
 */
function html_graph_e2e_get(int $port, array $query) : array {
	$path = '/graph_view.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

	$sock = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 5.0);

	if ($sock === false) {
		throw new RuntimeException('HTTP connect failed: ' . $errstr);
	}

	stream_set_timeout($sock, 5);

	$request = "GET {$path} HTTP/1.1\r\n"
		. "Host: 127.0.0.1:{$port}\r\n"
		. "Connection: close\r\n\r\n";

	fwrite($sock, $request);
	$raw = stream_get_contents($sock);
	fclose($sock);

	if ($raw === false || !str_contains($raw, "\r\n\r\n")) {
		throw new RuntimeException('malformed HTTP response from graph view E2E fixture');
	}

	[$head, $body] = explode("\r\n\r\n", $raw, 2);

	if (preg_match('/^HTTP\/\d+\.\d+\s+(\d{3})/m', $head, $match) !== 1) {
		throw new RuntimeException('missing HTTP status line in response');
	}

	return [
		'status' => (int) $match[1],
		'body'   => $body,
	];
}

/**
 * Extracts rendered preview wrapper graph IDs in DOM order.
 *
 * @param string $html HTTP response body.
 *
 * @return array<int, int>
 */
function html_graph_e2e_preview_ids(string $html) : array {
	preg_match_all("/id='wrapper_(\\d+)'/", $html, $matches);

	return array_map('intval', $matches[1]);
}

/**
 * Extracts rendered list row graph IDs in DOM order.
 *
 * @param string $html HTTP response body.
 *
 * @return array<int, int>
 */
function html_graph_e2e_list_ids(string $html) : array {
	preg_match_all("/id='line(\\d+)'/", $html, $matches);

	return array_map('intval', $matches[1]);
}

test('HTTP E2E preview view applies valid site_id, pagination, and dsstats ordering parameters', function () {
	$server = html_graph_e2e_start_server('on');

	try {
		$p95n_page1 = html_graph_e2e_get($server['port'], [
			'action'       => 'preview',
			'site_id'      => '1',
			'graphs'       => '2',
			'page'         => '1',
			'graph_source' => 'traffic_in',
			'graph_order'  => 'desc',
			'cf'           => 'avg',
			'measure'      => 'p95n',
		]);

		expect($p95n_page1['status'])->toBe(200)
			->and(html_graph_e2e_preview_ids($p95n_page1['body']))->toBe([104, 102])
			->and($p95n_page1['body'])->toContain('<!-- host_count=3 -->');

		$p95n_page2 = html_graph_e2e_get($server['port'], [
			'action'       => 'preview',
			'site_id'      => '1',
			'graphs'       => '2',
			'page'         => '2',
			'graph_source' => 'traffic_in',
			'graph_order'  => 'desc',
			'cf'           => 'avg',
			'measure'      => 'p95n',
		]);

		expect($p95n_page2['status'])->toBe(200)
			->and(html_graph_e2e_preview_ids($p95n_page2['body']))->toBe([105, 101]);

		$max_peak_asc = html_graph_e2e_get($server['port'], [
			'action'       => 'preview',
			'site_id'      => '1',
			'graphs'       => '4',
			'page'         => '1',
			'graph_source' => 'traffic_in',
			'graph_order'  => 'asc',
			'cf'           => 'max',
			'measure'      => 'peak',
		]);

		expect($max_peak_asc['status'])->toBe(200)
			->and(html_graph_e2e_preview_ids($max_peak_asc['body']))->toBe([102, 105, 101, 104]);

		$site2 = html_graph_e2e_get($server['port'], [
			'action'  => 'preview',
			'site_id' => '2',
			'graphs'  => '4',
			'page'    => '1',
		]);

		expect($site2['status'])->toBe(200)
			->and(html_graph_e2e_preview_ids($site2['body']))->toBe([103]);
	} finally {
		html_graph_e2e_stop_server($server);
	}
});

test('HTTP E2E preview view rejects SQLi site_id, graphs, and page inputs and clamps invalid dsstats parameters', function () {
	$server = html_graph_e2e_start_server('on');

	try {
		$sqli_source = html_graph_e2e_get($server['port'], [
			'action'       => 'preview',
			'site_id'      => '1',
			'graphs'       => '4',
			'page'         => '1',
			'graph_source' => "traffic_in' OR 1=1-- ",
			'graph_order'  => 'desc',
			'cf'           => 'avg',
			'measure'      => 'p95n',
		]);

		expect($sqli_source['status'])->toBe(200)
			->and(html_graph_e2e_preview_ids($sqli_source['body']))->toBe([101, 102, 104, 105])
			->and($sqli_source['body'])->toContain('<!-- host_count=3 -->');

		$sqli_order_measure = html_graph_e2e_get($server['port'], [
			'action'       => 'preview',
			'site_id'      => '1',
			'graphs'       => '4',
			'page'         => '-2',
			'graph_source' => 'traffic_in',
			'graph_order'  => 'desc; DROP TABLE host--',
			'cf'           => 'max OR 1=1',
			'measure'      => 'p95n; DROP TABLE host--',
		]);

		expect($sqli_order_measure['status'])->toBe(200)
			->and(html_graph_e2e_preview_ids($sqli_order_measure['body']))->toBe([101, 105, 104, 102])
			->and($sqli_order_measure['body'])->toContain('<!-- host_count=3 -->');

		foreach ([
			['site_id' => '1 OR 1=1', 'graphs' => '2', 'page' => '1', 'var' => 'site_id'],
			['site_id' => '1', 'graphs' => '2; DROP TABLE host', 'page' => '1', 'var' => 'graphs'],
			['site_id' => '1', 'graphs' => '2', 'page' => '1 UNION SELECT 1', 'var' => 'page'],
		] as $case) {
			$response = html_graph_e2e_get($server['port'], [
				'action'  => 'preview',
				'site_id' => $case['site_id'],
				'graphs'  => $case['graphs'],
				'page'    => $case['page'],
			]);

			expect($response['body'])->toContain('Validation error for variable')
				->and($response['body'])->toContain('Variable:' . $case['var'])
				->and(html_graph_e2e_preview_ids($response['body']))->toBe([]);
		}
	} finally {
		html_graph_e2e_stop_server($server);
	}
});

test('HTTP E2E preview view ignores dsstats ordering parameters when dsstats_enable is off', function () {
	$server = html_graph_e2e_start_server('off');

	try {
		$response = html_graph_e2e_get($server['port'], [
			'action'       => 'preview',
			'site_id'      => '1',
			'graphs'       => '4',
			'page'         => '1',
			'graph_source' => 'traffic_in',
			'graph_order'  => 'desc',
			'cf'           => 'avg',
			'measure'      => 'p95n',
		]);

		expect($response['status'])->toBe(200)
			->and(html_graph_e2e_preview_ids($response['body']))->toBe([101, 102, 104, 105]);
	} finally {
		html_graph_e2e_stop_server($server);
	}
});

test('HTTP E2E list view applies site filtering and pagination and rejects SQLi parameters', function () {
	$server = html_graph_e2e_start_server('on');

	try {
		$list_page1 = html_graph_e2e_get($server['port'], [
			'action'  => 'list',
			'site_id' => '1',
			'graphs'  => '2',
			'page'    => '1',
		]);

		expect($list_page1['status'])->toBe(200)
			->and(html_graph_e2e_list_ids($list_page1['body']))->toBe([101, 102])
			->and($list_page1['body'])->toContain('<!-- host_count=3 -->');

		$list_page2 = html_graph_e2e_get($server['port'], [
			'action'  => 'list',
			'site_id' => '1',
			'graphs'  => '2',
			'page'    => '2',
		]);

		expect($list_page2['status'])->toBe(200)
			->and(html_graph_e2e_list_ids($list_page2['body']))->toBe([104, 105]);

		$list_clamped = html_graph_e2e_get($server['port'], [
			'action'  => 'list',
			'site_id' => '1',
			'graphs'  => '2',
			'page'    => '-3',
		]);

		expect($list_clamped['status'])->toBe(200)
			->and(html_graph_e2e_list_ids($list_clamped['body']))->toBe([101, 102]);

		foreach ([
			['site_id' => '1 OR 1=1', 'graphs' => '2', 'page' => '1', 'var' => 'site_id'],
			['site_id' => '1', 'graphs' => '2 UNION SELECT 1', 'page' => '1', 'var' => 'graphs'],
			['site_id' => '1', 'graphs' => '2', 'page' => '1; DROP TABLE host', 'var' => 'page'],
		] as $case) {
			$response = html_graph_e2e_get($server['port'], [
				'action'  => 'list',
				'site_id' => $case['site_id'],
				'graphs'  => $case['graphs'],
				'page'    => $case['page'],
			]);

			expect($response['body'])->toContain('Validation error for variable')
				->and($response['body'])->toContain('Variable:' . $case['var'])
				->and(html_graph_e2e_list_ids($response['body']))->toBe([]);
		}
	} finally {
		html_graph_e2e_stop_server($server);
	}
});
