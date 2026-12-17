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

declare(strict_types = 1);

/*
 * Live HTTP/DOM end-to-end tests for the output encoding, SQL quoting, CSRF
 * confirmation, log path validation, and RRA path containment fixes in PR #8890.
 *
 * Each request hits a real `php -S` worker serving the modified production code
 * paths, and HTML responses are parsed with DOMDocument/DOMXPath to verify that
 * XSS payloads stay text nodes rather than executable markup.
 */

/**
 * Allocate an available ephemeral localhost TCP port.
 */
function output_encoding_e2e_pick_port() : int {
	$sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

	if ($sock === false) {
		throw new RuntimeException('Cannot allocate local port: ' . $errstr);
	}

	$name = (string) stream_socket_get_name($sock, false);
	fclose($sock);

	return (int) substr($name, (int) strrpos($name, ':') + 1);
}

/**
 * Create a temporary RRA sandbox with an outside file, an in-RRA file, and an
 * escaping symlink, then boot `php -S` against the E2E router script.
 *
 * @return array{proc: resource, port: int, base_dir: string, rra_dir: string, outside_file: string, existing_rrd: string}
 */
function output_encoding_e2e_start_server() : array {
	$base_dir = sys_get_temp_dir() . '/cacti-e2e-encoding-' . bin2hex(random_bytes(6));
	$rra_dir  = $base_dir . '/rra';

	if (!mkdir($rra_dir, 0700, true)) {
		throw new RuntimeException('Failed to create temporary RRA sandbox');
	}

	$base_real    = (string) realpath($base_dir);
	$rra_real     = (string) realpath($rra_dir);
	$outside_file = $base_real . '/outside-secret.rrd';
	$existing_rrd = $rra_real . '/valid_existing.rrd';

	file_put_contents($outside_file, 'outside');
	file_put_contents($existing_rrd, 'inside');
	symlink($base_real, $rra_real . '/escape_link');

	$port    = output_encoding_e2e_pick_port();
	$fixture = dirname(__DIR__) . '/Fixtures/Integration/output_encoding_paths_server.php';
	$null    = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

	$descriptors = [
		0 => ['file', $null, 'r'],
		1 => ['file', $null, 'w'],
		2 => ['file', $null, 'w'],
	];

	$env                         = getenv();
	$env['CACTI_E2E_RRA_DIR']    = $rra_real;
	$env['CACTI_E2E_CSRF_TOKEN'] = 'e2e-valid-token';
	$env['XDEBUG_MODE']          = 'off';

	$cmd  = [PHP_BINARY, '-S', '127.0.0.1:' . $port, $fixture];
	$proc = proc_open($cmd, $descriptors, $pipes, dirname(__DIR__, 2), $env);

	if (!is_resource($proc)) {
		output_encoding_e2e_cleanup_dir($base_real);

		throw new RuntimeException('proc_open failed for php -S');
	}

	$deadline = microtime(true) + 5.0;
	$ready    = false;

	set_error_handler(static fn () : bool => true);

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
		output_encoding_e2e_cleanup_dir($base_real);

		throw new RuntimeException('php -S never accepted connections on port ' . $port);
	}

	return [
		'proc'         => $proc,
		'port'         => $port,
		'base_dir'     => $base_real,
		'rra_dir'      => $rra_real,
		'outside_file' => $outside_file,
		'existing_rrd' => $existing_rrd,
	];
}

/**
 * Remove a temporary sandbox directory including symlinks.
 */
function output_encoding_e2e_cleanup_dir(string $dir) : void {
	if (!is_dir($dir)) {
		return;
	}

	$entries = scandir($dir);

	if (!is_array($entries)) {
		return;
	}

	foreach ($entries as $entry) {
		if ($entry === '.' || $entry === '..') {
			continue;
		}

		$path = $dir . '/' . $entry;

		if (is_link($path) || is_file($path)) {
			unlink($path);
		} elseif (is_dir($path)) {
			output_encoding_e2e_cleanup_dir($path);
		}
	}

	rmdir($dir);
}

/**
 * Stop the `php -S` worker process and remove its temporary sandbox.
 *
 * @param array<string, mixed>|null $server
 */
function output_encoding_e2e_stop_server(?array $server) : void {
	if (!is_array($server)) {
		return;
	}

	if (isset($server['proc']) && is_resource($server['proc'])) {
		proc_terminate($server['proc'], 15);

		$deadline = microtime(true) + 1.0;

		do {
			$status = proc_get_status($server['proc']);

			if (!$status['running']) {
				break;
			}

			usleep(20_000);
		} while (microtime(true) < $deadline);

		if (proc_get_status($server['proc'])['running']) {
			proc_terminate($server['proc'], 9);
		}

		proc_close($server['proc']);
	}

	if (isset($server['base_dir']) && is_string($server['base_dir'])) {
		output_encoding_e2e_cleanup_dir($server['base_dir']);
	}
}

/**
 * Issue a real HTTP request to the running E2E server without following redirects.
 *
 * @param array<string, string> $post
 *
 * @return array{status: int, headers: array<string, array<int, string>>, body: string}
 */
function output_encoding_e2e_request(int $port, string $method, string $path, array $post = []) : array {
	$ch = curl_init('http://127.0.0.1:' . $port . $path);

	if ($ch === false) {
		throw new RuntimeException('curl_init failed');
	}

	$options = [
		CURLOPT_HEADER         => true,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_TIMEOUT        => 5,
		CURLOPT_CUSTOMREQUEST  => strtoupper($method),
	];

	if (strtoupper($method) === 'POST') {
		$options[CURLOPT_POST]       = true;
		$options[CURLOPT_POSTFIELDS] = http_build_query($post);
	}

	curl_setopt_array($ch, $options);

	$raw = curl_exec($ch);

	if (!is_string($raw)) {
		throw new RuntimeException('curl_exec failed: ' . curl_error($ch));
	}

	$status      = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	$header_size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);

	$raw_headers = trim(substr($raw, 0, $header_size));
	$body        = substr($raw, $header_size);
	$headers     = [];

	foreach (preg_split('/\r?\n/', $raw_headers) ?: [] as $line) {
		if ($line === '' || str_starts_with($line, 'HTTP/')) {
			continue;
		}

		$colon = strpos($line, ':');

		if ($colon === false) {
			continue;
		}

		$name             = strtolower(trim(substr($line, 0, $colon)));
		$headers[$name][] = trim(substr($line, $colon + 1));
	}

	return [
		'status'  => $status,
		'headers' => $headers,
		'body'    => $body,
	];
}

/**
 * Parse an HTML response body into a DOMXPath handle with UTF-8 decoding.
 */
function output_encoding_e2e_xpath(string $html) : DOMXPath {
	$dom  = new DOMDocument();
	$prev = libxml_use_internal_errors(true);

	try {
		$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET);
		libxml_clear_errors();
	} finally {
		libxml_use_internal_errors($prev);
	}

	return new DOMXPath($dom);
}

/**
 * Run a callback with a live server instance and always clean up afterwards.
 *
 * @param callable(array{proc: resource, port: int, base_dir: string, rra_dir: string, outside_file: string, existing_rrd: string}): void $callback
 */
function output_encoding_e2e_with_server(callable $callback) : void {
	$server = output_encoding_e2e_start_server();

	try {
		$callback($server);
	} finally {
		output_encoding_e2e_stop_server($server);
	}
}

beforeEach(function () : void {
	if (!function_exists('curl_init')) {
		test()->markTestSkipped('ext-curl not available');
	}

	if (!class_exists(DOMDocument::class)) {
		test()->markTestSkipped('ext-dom not available');
	}
});

test('clog confirmation refuses GET and invalid CSRF over HTTP, and redirects with encoded filename on valid POST', function () : void {
	output_encoding_e2e_with_server(function (array $server) : void {
		$port = $server['port'];

		// GET confirmation attempts must fail with 405 Allow: POST and never touch the log.
		foreach (['purge_continue', 'rotate_continue'] as $field) {
			$resp = output_encoding_e2e_request($port, 'GET', '/clog?' . $field . '=1&filename=cacti.log');

			expect($resp['status'])->toBe(405)
				->and($resp['headers']['allow'][0] ?? '')->toBe('POST')
				->and($resp['headers'])->not->toHaveKey('x-cacti-e2e-log-action')
				->and($resp['headers'])->not->toHaveKey('location');
		}

		// POST without a valid CSRF token must fail with 403 and never touch the log.
		foreach (['purge_continue', 'rotate_continue'] as $field) {
			$resp = output_encoding_e2e_request($port, 'POST', '/clog', [
				$field         => '1',
				'filename'     => 'cacti.log',
				'__csrf_magic' => 'forged-token',
			]);

			expect($resp['status'])->toBe(403)
				->and($resp['headers'])->not->toHaveKey('x-cacti-e2e-log-action')
				->and($resp['headers'])->not->toHaveKey('location');
		}

		// Valid CSRF-protected POST executes the action and redirects with rawurlencoded filename.
		foreach (['purge_continue' => 'purge', 'rotate_continue' => 'rotate'] as $field => $action) {
			$resp = output_encoding_e2e_request($port, 'POST', '/clog', [
				$field           => '1',
				'filename'       => 'cacti.log',
				'__csrf_magic'   => 'e2e-valid-token',
				'configured_log' => "/var/log/cacti/cacti & core's.log",
			]);

			expect($resp['status'])->toBe(302)
				->and($resp['headers']['x-cacti-e2e-log-action'][0] ?? '')->toBe($action)
				->and($resp['headers']['location'][0] ?? '')->toBe('clog.php?filename=cacti%20%26%20core%27s.log');
		}
	});
});

test('clog confirmation page and filter buttons escape XSS payloads and encode URL components in DOM', function () : void {
	output_encoding_e2e_with_server(function (array $server) : void {
		$port    = $server['port'];
		$payload = "cacti & core's\"<img src=x onerror=alert(1)>.log";
		$encoded = rawurlencode($payload);

		foreach (['purge' => 'purge_continue', 'rotate' => 'rotate_continue'] as $action => $field) {
			$resp = output_encoding_e2e_request($port, 'GET', '/clog?action=' . $action . '&filename=' . $encoded);

			expect($resp['status'])->toBe(200)
				->and($resp['headers'])->not->toHaveKey('x-cacti-e2e-log-action');

			$xpath = output_encoding_e2e_xpath($resp['body']);

			expect($xpath->query('//img')->length)->toBe(0)
				->and($xpath->query('//*[@onerror]')->length)->toBe(0)
				->and($xpath->query('//script')->length)->toBe(1);

			$paragraph = $xpath->query('//p')->item(0);
			$script    = $xpath->query('//script')->item(0);

			expect($paragraph?->textContent ?? '')->toContain($payload)
				->and($script?->textContent ?? '')->toContain(
					'postUrl({url: location.pathname+"?' . $field . '=1&filename=' . $encoded . '"}, {__csrf_magic: csrfMagicToken});'
				)
				->and($script?->textContent ?? '')->not->toContain("strURL = location.pathname+'?");
		}

		// Filter buttons must rawurlencode the full log path so '&' cannot inject extra query parameters.
		$full_log = '/var/log/cacti/' . $payload;

		foreach (['purge', 'rotate'] as $mode) {
			$resp = output_encoding_e2e_request($port, 'GET', '/clog-filter?log_action=' . $mode . '&filename=' . rawurlencode($full_log));

			expect($resp['status'])->toBe(200);

			$xpath = output_encoding_e2e_xpath($resp['body']);
			$link  = $xpath->query("//a[@id='btn-" . $mode . "']")->item(0);

			expect($xpath->query('//img')->length)->toBe(0)
				->and($link)->not->toBeNull()
				->and($link->attributes->getNamedItem('href')->nodeValue)->toBe(
					'clog.php?action=' . $mode . '&filename=' . rawurlencode($full_log)
				);
		}
	});
});

test('CactiTableFilter serves JavaScript encoding non-rfilter and raw rfilter fields as URL components', function () : void {
	output_encoding_e2e_with_server(function (array $server) : void {
		$resp = output_encoding_e2e_request($server['port'], 'GET', '/html-filter?action=' . rawurlencode('clog.php?page=1'));

		expect($resp['status'])->toBe(200);

		$xpath   = output_encoding_e2e_xpath($resp['body']);
		$scripts = $xpath->query('//script');

		expect($scripts->length)->toBeGreaterThanOrEqual(1);

		$apply_filter_script = '';

		foreach ($scripts as $node) {
			if (str_contains($node->textContent, 'function applyFilter()')) {
				$apply_filter_script = $node->textContent;

				break;
			}
		}

		expect($apply_filter_script)->toContain(
			"strURL = \"clog.php?page=1\\u0026\" + \"filename=\" + encodeURIComponent($('#filename').val()) + \"\\u0026rfilter=\" + encodeURIComponent($('#rfilter').val()) + \"\\u0026filter=\" + encodeURIComponent($('#filter').val()) + \"\\u0026rfilter=\" + base64_encode($('#rfilter').val());"
		)->and($apply_filter_script)->not->toContain("\"filename=\" + $('#filename').val()");
	});
});

test('graphs_new quotes cached data query field names in SQL and escapes XML field headers in DOM', function () : void {
	output_encoding_e2e_with_server(function (array $server) : void {
		$sql_payload = "if' OR 1=1--";
		$xss_label   = 'Description <script>alert(1)</script><img src=x onerror=alert(2)> & "Alias"';

		$resp = output_encoding_e2e_request($server['port'], 'POST', '/graphs-new', [
			'field_name'  => $sql_payload,
			'field_label' => $xss_label,
		]);

		expect($resp['status'])->toBe(200);

		$xpath = output_encoding_e2e_xpath($resp['body']);

		expect($xpath->query('//script')->length)->toBe(0)
			->and($xpath->query('//img')->length)->toBe(0)
			->and($xpath->query('//*[@onerror]')->length)->toBe(0);

		$headers = $xpath->query("//th[@class='tableSubHeaderColumn']");
		$sql_pre = $xpath->query("//pre[@id='sql-query']")->item(0);

		expect($headers->length)->toBe(1)
			->and($headers->item(0)?->textContent)->toBe($xss_label)
			->and($sql_pre?->textContent)->toBe(
				"SELECT snmp_index, MAX(CASE WHEN field_name = 'ifDescr' THEN field_value ELSE NULL END) AS 'ifDescr'"
				. ", MAX(CASE WHEN field_name = 'if\\' OR 1=1--' THEN field_value ELSE NULL END) AS 'if\\' OR 1=1--'"
			);
	});
});

test('templates_import and package_import previews escape orphan XSS once without double-escaping differences', function () : void {
	output_encoding_e2e_with_server(function (array $server) : void {
		$orphan_xss = 'Found Orphaned Graph Items, Type: LINE1, Text Format: <script>alert("xss")</script><img src=x onerror=alert(1)> & <b>In</b>, Value: ';
		$difference = 'New Graph Template: Traffic &amp; Load';

		foreach (['/templates-import', '/package-import'] as $route) {
			$resp = output_encoding_e2e_request($server['port'], 'POST', $route, [
				'orphan'     => $orphan_xss,
				'difference' => $difference,
			]);

			expect($resp['status'])->toBe(200);

			$xpath = output_encoding_e2e_xpath($resp['body']);

			expect($xpath->query('//script')->length)->toBe(0)
				->and($xpath->query('//img')->length)->toBe(0)
				->and($xpath->query('//b')->length)->toBe(0)
				->and($xpath->query('//*[@onerror]')->length)->toBe(0);

			$cell = $xpath->query("//td[@id='diff-cell']")->item(0);

			expect($cell)->not->toBeNull()
				->and($cell->textContent)->toContain('New Graph Template: Traffic & Load')
				->and($cell->textContent)->not->toContain('Traffic &amp; Load')
				->and($cell->textContent)->toContain($orphan_xss);
		}
	});
});

test('poller_automation discovery HTML email escapes network and device fields while keeping plain-text subject raw', function () : void {
	output_encoding_e2e_with_server(function (array $server) : void {
		$network_xss = 'Lab <script>alert(1)</script> & "Office"';
		$subnet_xss  = '192.0.2.0/24"><svg onload=alert(2)>';
		$host_xss    = 'edge<img src=x onerror=alert(3)>';
		$ip_xss      = '192.0.2.10<script>alert(4)</script>';
		$sys_xss     = 'core "A" & <svg onload=alert(5)>';

		$resp = output_encoding_e2e_request($server['port'], 'POST', '/automation-report', [
			'network_name' => $network_xss,
			'subnet_range' => $subnet_xss,
			'hostname'     => $host_xss,
			'ip'           => $ip_xss,
			'sys_name'     => $sys_xss,
		]);

		expect($resp['status'])->toBe(200);

		$xpath = output_encoding_e2e_xpath($resp['body']);

		expect($xpath->query('//script')->length)->toBe(0)
			->and($xpath->query('//img')->length)->toBe(0)
			->and($xpath->query('//svg')->length)->toBe(0)
			->and($xpath->query('//*[@onerror or @onload]')->length)->toBe(0);

		$heading = $xpath->query('//h1')->item(0);
		$body    = $xpath->query('//body')->item(0);
		$none    = $xpath->query('//td/i/u')->item(0);

		expect($heading?->textContent)->toBe('Discovery of ' . $network_xss)
			->and($body?->textContent ?? '')->toContain($subnet_xss)
			->and($body?->textContent ?? '')->toContain($host_xss)
			->and($body?->textContent ?? '')->toContain($ip_xss)
			->and($body?->textContent ?? '')->toContain($sys_xss)
			->and($none?->textContent)->toBe('None')
			->and($resp['headers']['x-cacti-e2e-subject'][0] ?? '')->toBe(
				'Discovery of ' . $network_xss . ' (' . $subnet_xss . ') - 2 devices discovered, 1 new!'
			);
	});
});

test('settings log path validation accepts clean .log paths and rejects markup, quotes, control chars, and bad extensions over HTTP', function () : void {
	output_encoding_e2e_with_server(function (array $server) : void {
		$port = $server['port'];

		$valid = output_encoding_e2e_request($port, 'POST', '/settings-save', [
			'field_name' => 'path_cactilog',
			'value'      => '/var/log/cacti/cacti.log',
		]);

		expect($valid['status'])->toBe(200);
		$valid_data = json_decode($valid['body'], true, 512, JSON_THROW_ON_ERROR);
		expect($valid_data['errors'])->toBe([])
			->and($valid_data['continue'])->toBeTrue();

		$bad_ext = output_encoding_e2e_request($port, 'POST', '/settings-save', [
			'field_name' => 'path_cactilog',
			'value'      => '/var/log/cacti/cacti.txt',
		]);

		expect($bad_ext['status'])->toBe(422);
		$bad_ext_data = json_decode($bad_ext['body'], true, 512, JSON_THROW_ON_ERROR);
		expect($bad_ext_data['errors'])->toBe([9 => 9])
			->and($bad_ext_data['continue'])->toBeFalse();

		$rejected_cases = [
			['path_cactilog', '/var/log/cacti/<script>alert(1)</script>.log'],
			['path_stderrlog', '/var/log/cacti/error"onload=1.log'],
			['path_stderrlog', "/var/log/cacti/error'test.log"],
			['path_boost_log', '/var/log/cacti/boost`id`.log'],
			['path_boost_log', "/var/log/cacti/boost\n.log"],
			['path_cactilog', "/var/log/cacti/cacti\x7f.log"],
		];

		foreach ($rejected_cases as [$field_name, $payload]) {
			$resp = output_encoding_e2e_request($port, 'POST', '/settings-save', [
				'field_name' => $field_name,
				'value'      => $payload,
			]);

			expect($resp['status'])->toBe(422);
			$data = json_decode($resp['body'], true, 512, JSON_THROW_ON_ERROR);

			expect($data['errors'])->toBe([35 => 35])
				->and($data['continue'])->toBeFalse()
				->and($data['error_fields'])->toHaveKey($field_name)
				->and($data['messages'][0]['id'] ?? '')->toBe('cacti_settings_' . $field_name)
				->and($data['messages'][0]['message'] ?? '')->toBe(
					"Setting '$field_name': The log file path must not contain control characters, quotes or angle brackets."
				);
		}
	});
});

test('dsdebug contains RRA path traversal, absolute escape, symlink escape, and dirty paths end-to-end', function () : void {
	output_encoding_e2e_with_server(function (array $server) : void {
		$port         = $server['port'];
		$rra_dir      = $server['rra_dir'];
		$outside_file = $server['outside_file'];
		$existing_rrd = $server['existing_rrd'];

		// Traversal, absolute outside path, symlink escape, and quote/space injection must fall back inside CACTI_PATH_RRA.
		$escape_cases = [
			[101, '<path_rra>/../outside-secret.rrd'],
			[102, $outside_file],
			[103, '<path_rra>/escape_link/outside-secret.rrd'],
			[104, "<path_rra>/bad 'quote.rrd"],
		];

		foreach ($escape_cases as [$id, $stored_path]) {
			$resp = output_encoding_e2e_request($port, 'POST', '/dsdebug', [
				'datasource_id'    => (string) $id,
				'data_source_path' => $stored_path,
			]);

			expect($resp['status'])->toBe(200);
			$data = json_decode($resp['body'], true, 512, JSON_THROW_ON_ERROR);

			expect($data['real_path'])->toBe($rra_dir . '/fallback_' . $id . '.rrd')
				->and($data['info']['rrd_exists'])->toBe(0)
				->and($data['info']['owner'])->toBe('')
				->and($data['security_logs'])->not->toBeEmpty()
				->and($data['security_logs'][0]['message'])->toContain('SECURITY: Data source ' . $id);
		}

		// Valid existing RRD inside CACTI_PATH_RRA resolves directly and reports POSIX owner.
		$owner_info     = posix_getpwuid((int) fileowner($existing_rrd));
		$group_info     = posix_getgrgid((int) filegroup($existing_rrd));
		$expected_owner = ($owner_info['name'] ?? '') . ':' . ($group_info['name'] ?? '');

		$present = output_encoding_e2e_request($port, 'POST', '/dsdebug', [
			'datasource_id'    => '201',
			'data_source_path' => '<path_rra>/valid_existing.rrd',
		]);

		expect($present['status'])->toBe(200);
		$present_data = json_decode($present['body'], true, 512, JSON_THROW_ON_ERROR);

		expect($present_data['real_path'])->toBe($existing_rrd)
			->and($present_data['info']['rrd_exists'])->toBe(1)
			->and($present_data['info']['owner'])->toBe($expected_owner)
			->and($present_data['security_logs'])->toBe([]);

		// Valid missing RRD inside CACTI_PATH_RRA resolves directly with empty owner and no warnings.
		$missing = output_encoding_e2e_request($port, 'POST', '/dsdebug', [
			'datasource_id'    => '202',
			'data_source_path' => '<path_rra>/valid_missing.rrd',
		]);

		expect($missing['status'])->toBe(200);
		$missing_data = json_decode($missing['body'], true, 512, JSON_THROW_ON_ERROR);

		expect($missing_data['real_path'])->toBe($rra_dir . '/valid_missing.rrd')
			->and($missing_data['info']['rrd_exists'])->toBe(0)
			->and($missing_data['info']['owner'])->toBe('')
			->and($missing_data['security_logs'])->toBe([]);
	});
});
