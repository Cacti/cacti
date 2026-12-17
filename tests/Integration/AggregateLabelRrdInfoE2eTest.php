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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Live HTTP/DOM end-to-end tests for escaping GPRINT/CDEF/VDEF definition
 * names in aggregate and graph item lists (lib/api_aggregate.php, lib/html.php)
 * and rrdtool info values (lib/rrd.php). Each test starts a dedicated `php -S`
 * instance, issues real HTTP GET requests, parses the returned HTML with
 * DOMDocument, and verifies both the absence of injected markup/event handlers
 * and exact literal text preservation.
 */

function _agg_rrd_e2e_find_free_port() : int {
	$sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

	if ($sock === false) {
		throw new RuntimeException('Could not allocate free port: ' . $errstr);
	}

	$name = stream_socket_get_name($sock, false);
	fclose($sock);

	$parts = explode(':', (string) $name);

	return (int) end($parts);
}

/**
 * Starts the built-in PHP HTTP server against the E2E fixture.
 *
 * @return array{proc: resource, port: int, pipes: array<int, resource>}
 */
function _agg_rrd_e2e_start_server() : array {
	$port    = _agg_rrd_e2e_find_free_port();
	$docroot = realpath(dirname(__DIR__) . '/Fixtures/Integration');
	$php_bin = defined('PHP_BINARY') ? PHP_BINARY : 'php';

	if ($docroot === false) {
		throw new RuntimeException('Could not resolve integration fixtures directory');
	}

	$cmd  = [$php_bin, '-S', '127.0.0.1:' . $port, '-t', $docroot, 'aggregate_label_rrd_info_server.php'];
	$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

	$descriptors = [
		0 => ['pipe', 'r'],
		1 => ['file', $null, 'a'],
		2 => ['file', $null, 'a'],
	];

	$proc = proc_open($cmd, $descriptors, $pipes, $docroot, $_ENV ?: null);

	if (!is_resource($proc)) {
		throw new RuntimeException('proc_open failed for php -S');
	}

	$deadline = microtime(true) + 5.0;
	$ready    = false;

	set_error_handler(static function () : bool {
		return true;
	});

	try {
		while (microtime(true) < $deadline) {
			$probe = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.2);

			if ($probe !== false) {
				fclose($probe);
				$ready = true;

				break;
			}

			usleep(50_000);
		}
	} finally {
		restore_error_handler();
	}

	if (!$ready) {
		proc_terminate($proc, 9);
		proc_close($proc);

		throw new RuntimeException('php -S failed to start on port ' . $port);
	}

	return ['proc' => $proc, 'port' => $port, 'pipes' => $pipes];
}

function _agg_rrd_e2e_stop_server(array $server) : void {
	if (empty($server['proc']) || !is_resource($server['proc'])) {
		return;
	}

	proc_terminate($server['proc'], 15);

	foreach ($server['pipes'] as $pipe) {
		if (is_resource($pipe)) {
			fclose($pipe);
		}
	}

	proc_close($server['proc']);
}

/**
 * Issues an HTTP GET request to the running fixture server.
 *
 * @return array{status: int, content_type: string, body: string}
 */
function _agg_rrd_e2e_http_get(int $port, string $path) : array {
	$ch = curl_init('http://127.0.0.1:' . $port . $path);

	if ($ch === false) {
		throw new RuntimeException('curl_init failed');
	}

	curl_setopt_array($ch, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT        => 5,
	]);

	$body         = curl_exec($ch);
	$err          = curl_error($ch);
	$status       = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	$content_type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
	unset($ch);

	if ($body === false) {
		throw new RuntimeException('curl failed: ' . $err);
	}

	return [
		'status'       => $status,
		'content_type' => $content_type,
		'body'         => (string) $body,
	];
}

/**
 * Parses an HTML document with DOMDocument without emitting libxml warnings.
 *
 * @return array{0: DOMDocument, 1: DOMXPath}
 */
function _agg_rrd_e2e_parse_dom(string $html) : array {
	$prev = libxml_use_internal_errors(true);

	try {
		$dom = new DOMDocument();
		$dom->loadHTML($html);
		libxml_clear_errors();
	} finally {
		libxml_use_internal_errors($prev);
	}

	return [$dom, new DOMXPath($dom)];
}

/**
 * Collects cell textContent for every data row in a DOM table element.
 *
 * @return array<int, array<int, string>>
 */
function _agg_rrd_e2e_table_rows(DOMXPath $xpath, DOMNode $table) : array {
	$rows = [];

	foreach ($xpath->query('.//tr[td]', $table) as $tr) {
		$cells = [];

		foreach ($xpath->query('./td', $tr) as $td) {
			$cells[] = $td->textContent;
		}

		$rows[] = $cells;
	}

	return $rows;
}

beforeEach(function () {
	if (!function_exists('curl_init')) {
		test()->markTestSkipped('ext-curl not available');
	}

	if (!class_exists('DOMDocument')) {
		test()->markTestSkipped('ext-dom not available');
	}
});

test('HTTP E2E: aggregate graph item list escapes GPRINT, CDEF and VDEF names in DOM', function () {
	$server = _agg_rrd_e2e_start_server();

	try {
		$resp = _agg_rrd_e2e_http_get($server['port'], '/aggregate');

		expect($resp['status'])->toBe(200)
			->and($resp['content_type'])->toContain('text/html')
			->and($resp['body'])->not->toContain('<script>')
			->and($resp['body'])->not->toContain('<img src=x onerror=')
			->and($resp['body'])->not->toContain('<svg onload=')
			->and($resp['body'])->not->toContain('<iframe ')
			->and($resp['body'])->toContain('&lt;script&gt;alert(&quot;agg-gp&quot;)&lt;/script&gt;')
			->and($resp['body'])->toContain('&lt;img src=x onerror=alert(2)&gt;');

		[, $xpath] = _agg_rrd_e2e_parse_dom($resp['body']);

		expect($xpath->query('//script')->length)->toBe(0)
			->and($xpath->query('//img | //svg | //iframe')->length)->toBe(0)
			->and($xpath->query('//@*[starts-with(name(), "on")]')->length)->toBe(0)
			->and($xpath->query('//td//em')->length)->toBe(0);

		$tables = $xpath->query('//table');
		expect($tables->length)->toBe(1);

		$rows = _agg_rrd_e2e_table_rows($xpath, $tables->item(0));
		expect($rows)->toHaveCount(3);

		// Columns 4, 5, 6 are GPrint, CDEF, VDEF in draw_aggregate_graph_items_list().
		expect([$rows[0][4], $rows[0][5], $rows[0][6]])->toBe([
			'GPRINT <script>alert("agg-gp")</script> & <img src=x onerror=alert(1)>',
			'CDEF <script>alert("agg-cd")</script> & <img src=x onerror=alert(2)>',
			'VDEF <script>alert("agg-vd")</script> & <img src=x onerror=alert(3)>',
		]);

		expect([$rows[1][4], $rows[1][5], $rows[1][6]])->toBe(['', '', '']);

		expect([$rows[2][4], $rows[2][5], $rows[2][6]])->toBe([
			'Quoted "GPRINT" & \'single\' <em>tag</em>',
			'Quoted "CDEF" & \'single\' <svg onload=alert(4)>',
			'Quoted "VDEF" & \'single\' <iframe src=javascript:alert(5)>',
		]);
	} finally {
		_agg_rrd_e2e_stop_server($server);
	}
});

test('HTTP E2E: graph items list escapes GPRINT, CDEF and VDEF names in DOM', function () {
	$server = _agg_rrd_e2e_start_server();

	try {
		$resp = _agg_rrd_e2e_http_get($server['port'], '/graph-items');

		expect($resp['status'])->toBe(200)
			->and($resp['content_type'])->toContain('text/html')
			->and($resp['body'])->not->toContain('<script>')
			->and($resp['body'])->not->toContain('<img src=x onerror=')
			->and($resp['body'])->toContain('&lt;script&gt;alert(&quot;gr-cd&quot;)&lt;/script&gt;')
			->and($resp['body'])->toContain('&lt;script&gt;alert(&quot;line-vd&quot;)&lt;/script&gt;');

		[, $xpath] = _agg_rrd_e2e_parse_dom($resp['body']);

		expect($xpath->query('//script')->length)->toBe(0)
			->and($xpath->query('//img | //svg | //iframe')->length)->toBe(0)
			->and($xpath->query('//@*[starts-with(name(), "on")]')->length)->toBe(0);

		$tables = $xpath->query('//table');
		expect($tables->length)->toBe(1);

		$rows = _agg_rrd_e2e_table_rows($xpath, $tables->item(0));
		expect($rows)->toHaveCount(3);

		// Columns 5, 6, 7 are GPrint, CDEF, VDEF in draw_graph_items_list().
		expect([$rows[0][5], $rows[0][6], $rows[0][7]])->toBe([
			'GPRINT <script>alert("gr-gp")</script> & <img src=x onerror=alert(1)>',
			'CDEF <script>alert("gr-cd")</script> & <img src=x onerror=alert(2)>',
			'VDEF <script>alert("gr-vd")</script> & <img src=x onerror=alert(3)>',
		]);

		expect([$rows[1][5], $rows[1][6], $rows[1][7]])->toBe(['-', '-', '-']);

		expect([$rows[2][5], $rows[2][6], $rows[2][7]])->toBe([
			'-',
			'LINE CDEF <img src=x onerror=alert(4)> & "quotes"',
			'LINE VDEF <script>alert("line-vd")</script> & \'single\'',
		]);
	} finally {
		_agg_rrd_e2e_stop_server($server);
	}
});

test('HTTP E2E: rrdtool_info2html escapes header, data source and RRA values in DOM', function () {
	$server = _agg_rrd_e2e_start_server();

	try {
		$resp = _agg_rrd_e2e_http_get($server['port'], '/rrd-info');

		expect($resp['status'])->toBe(200)
			->and($resp['content_type'])->toContain('text/html')
			->and($resp['body'])->not->toContain('<script>')
			->and($resp['body'])->not->toContain('<img src=x onerror=')
			->and($resp['body'])->toContain('600&lt;script&gt;alert(&quot;rrd&quot;)&lt;/script&gt;')
			->and($resp['body'])->toContain('600&lt;img src=x onerror=alert(1)&gt;');

		[, $xpath] = _agg_rrd_e2e_parse_dom($resp['body']);

		expect($xpath->query('//script')->length)->toBe(0)
			->and($xpath->query('//img | //svg | //iframe')->length)->toBe(0)
			->and($xpath->query('//@*[starts-with(name(), "on")]')->length)->toBe(0);

		$tables = $xpath->query('//table');
		expect($tables->length)->toBe(3);

		$script_xss = '<script>alert("rrd")</script>';
		$img_xss    = '<img src=x onerror=alert(1)>';

		// Table 0: RRD File Information header table
		$header_rows = _agg_rrd_e2e_table_rows($xpath, $tables->item(0));
		expect($header_rows)->toHaveCount(4)
			->and($header_rows[0])->toBe(['filename', "host_$script_xss.rrd"])
			->and($header_rows[1])->toBe(['rrd_version', "0003$img_xss"])
			->and($header_rows[2])->toBe(['step', "300$script_xss"])
			->and($header_rows[3][0])->toBe('last_update')
			->and($header_rows[3][1])->toContain('1700000000 [');

		// Table 1: Data Source Items table
		$ds_rows = _agg_rrd_e2e_table_rows($xpath, $tables->item(1));
		expect($ds_rows)->toHaveCount(4)
			->and($ds_rows[0])->toBe([
				'ds_xss',
				"GAUGE$img_xss",
				"600$script_xss",
				"min$img_xss",
				'U',
				"last$script_xss",
				"val$img_xss",
				"unk$script_xss",
			])
			->and($ds_rows[1])->toBe([
				'ds_numeric',
				'COUNTER',
				'600',
				'U',
				'100',
				'42',
				'12.5',
				'0',
			])
			->and($ds_rows[2])->toBe([
				'ds_max_xss',
				'COUNTER',
				'600',
				'5',
				"max$script_xss",
				'U',
				'NaN',
				'0',
			])
			->and($ds_rows[3])->toBe([
				'ds_unknown',
				'GAUGE',
				'',
				'Unknown',
				'Unknown',
				'',
				'',
				'',
			]);

		// Table 2: Round Robin Archive table
		$rra_rows = _agg_rrd_e2e_table_rows($xpath, $tables->item(2));
		expect($rra_rows)->toHaveCount(2)
			->and($rra_rows[0])->toBe([
				'0',
				"AVERAGE$script_xss",
				"600$img_xss",
				"12$script_xss",
				"1$img_xss",
				'0.5',
				'NaN',
				"0$script_xss",
			])
			->and($rra_rows[1])->toBe([
				'1',
				'MAX',
				'700',
				'5',
				'6',
				'0.5',
				'3.25',
				"2$img_xss",
			]);
	} finally {
		_agg_rrd_e2e_stop_server($server);
	}
});

test('HTTP E2E: unknown route returns 404', function () {
	$server = _agg_rrd_e2e_start_server();

	try {
		$resp = _agg_rrd_e2e_http_get($server['port'], '/unknown');

		expect($resp['status'])->toBe(404);
	} finally {
		_agg_rrd_e2e_stop_server($server);
	}
});
