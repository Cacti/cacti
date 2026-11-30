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
 * Integration and end-to-end HTTP tests for schema-driven user textbox setting
 * validation across include/global_settings.php, lib/user_setting_validation.php,
 * and auth_profile.php's update_data handler backed by SQLite PDO.
 */

require_once dirname(__DIR__) . '/Helpers/IsolatedProbe.php';

/**
 * Allocate an unused loopback TCP port.
 *
 * @return int
 */
function user_settings_e2e_free_port() {
	$socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

	if ($socket === false) {
		throw new RuntimeException('Unable to allocate loopback port: ' . $errstr);
	}

	$name = (string) stream_socket_get_name($socket, false);
	fclose($socket);
	$parts = explode(':', $name);

	return (int) end($parts);
}

/**
 * Recursively remove a temporary directory created by the E2E harness.
 *
 * @param string $dir
 *
 * @return void
 */
function user_settings_e2e_rmdir($dir) {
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

		if (is_dir($path)) {
			user_settings_e2e_rmdir($path);
		} else {
			@unlink($path);
		}
	}

	@rmdir($dir);
}

/**
 * Boot a PHP built-in HTTP server backed by an isolated SQLite PDO database
 * and temporary docroot shims so unchanged auth_profile.php executes end-to-end.
 *
 * @return array
 */
function user_settings_e2e_start_server() {
	$root    = dirname(__DIR__, 2);
	$workdir = sys_get_temp_dir() . '/cacti-user-settings-e2e-' . bin2hex(random_bytes(6));
	$docroot = $workdir . '/docroot';
	$db_path = $workdir . '/cacti.sqlite';

	mkdir($docroot . '/include', 0700, true);
	mkdir($docroot . '/lib', 0700, true);

	/* auth_profile.php includes ./include/auth.php and ./lib/user_setting_validation.php */
	file_put_contents($docroot . '/include/auth.php', "<?php\n");
	file_put_contents(
		$docroot . '/lib/user_setting_validation.php',
		"<?php\nrequire_once " . var_export($root . '/lib/user_setting_validation.php', true) . ";\n"
	);

	$pdo = new PDO('sqlite:' . $db_path);
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	$pdo->exec('CREATE TABLE settings_user (
		user_id INTEGER NOT NULL DEFAULT 0,
		name TEXT NOT NULL DEFAULT \'\',
		value TEXT NOT NULL DEFAULT \'\',
		PRIMARY KEY (user_id, name)
	)');
	$pdo->exec('CREATE TABLE user_auth (
		id INTEGER PRIMARY KEY,
		username TEXT NOT NULL DEFAULT \'\',
		full_name TEXT NOT NULL DEFAULT \'\',
		email_address TEXT NOT NULL DEFAULT \'\'
	)');
	$pdo->exec("INSERT INTO user_auth (id, username, full_name, email_address) VALUES (7, 'alice', 'Alice', 'alice@example.test')");

	$port   = user_settings_e2e_free_port();
	$router = __DIR__ . '/fixtures/auth_profile_user_settings_router.php';
	$php    = defined('PHP_BINARY') ? PHP_BINARY : 'php';

	$env = $_ENV;
	$env['CACTI_USER_SETTINGS_E2E_DB']      = $db_path;
	$env['CACTI_USER_SETTINGS_E2E_DOCROOT'] = $docroot;

	$descriptors = array(
		0 => array('pipe', 'r'),
		1 => array('pipe', 'w'),
		2 => array('pipe', 'w'),
	);

	$proc = proc_open(
		array($php, '-d', 'display_errors=stderr', '-S', '127.0.0.1:' . $port, '-t', $docroot, $router),
		$descriptors,
		$pipes,
		$docroot,
		$env
	);

	if (!is_resource($proc)) {
		user_settings_e2e_rmdir($workdir);
		throw new RuntimeException('Failed to spawn php -S for auth_profile E2E test');
	}

	fclose($pipes[0]);
	stream_set_blocking($pipes[1], false);
	stream_set_blocking($pipes[2], false);

	$deadline = microtime(true) + 5.0;
	$ready    = false;

	while (microtime(true) < $deadline) {
		set_error_handler(function () {
			return true;
		});

		try {
			$probe = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.2);
		} finally {
			restore_error_handler();
		}

		if ($probe !== false) {
			fclose($probe);
			$ready = true;

			break;
		}

		usleep(50000);
	}

	if (!$ready) {
		$stderr = (string) stream_get_contents($pipes[2]);
		proc_terminate($proc, 9);
		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($proc);
		user_settings_e2e_rmdir($workdir);

		throw new RuntimeException('php -S did not listen on port ' . $port . ': ' . trim($stderr));
	}

	return array(
		'proc'    => $proc,
		'pipes'   => $pipes,
		'port'    => $port,
		'workdir' => $workdir,
		'db_path' => $db_path,
		'pdo'     => $pdo,
	);
}

/**
 * Stop the built-in PHP server and clean up temporary files.
 *
 * @param array $server
 *
 * @return void
 */
function user_settings_e2e_stop_server($server) {
	if (isset($server['proc']) && is_resource($server['proc'])) {
		proc_terminate($server['proc'], 15);

		if (isset($server['pipes'][1]) && is_resource($server['pipes'][1])) {
			fclose($server['pipes'][1]);
		}

		if (isset($server['pipes'][2]) && is_resource($server['pipes'][2])) {
			fclose($server['pipes'][2]);
		}

		proc_close($server['proc']);
	}

	if (isset($server['workdir'])) {
		user_settings_e2e_rmdir($server['workdir']);
	}
}

/**
 * Send a real HTTP request to the auth_profile.php E2E server.
 *
 * @param int    $port
 * @param string $method
 * @param string $path
 * @param array  $form
 * @param array  $headers
 *
 * @return array
 */
function user_settings_e2e_request($port, $method, $path, $form = array(), $headers = array()) {
	$url          = 'http://127.0.0.1:' . (int) $port . $path;
	$header_lines = array('Connection: close');
	$content      = '';

	if ($method === 'POST') {
		$content        = http_build_query($form);
		$header_lines[] = 'Content-Type: application/x-www-form-urlencoded';
		$header_lines[] = 'Content-Length: ' . strlen($content);
	}

	foreach ($headers as $key => $val) {
		$header_lines[] = $key . ': ' . $val;
	}

	$context = stream_context_create(array(
		'http' => array(
			'method'        => $method,
			'header'        => implode("\r\n", $header_lines) . "\r\n",
			'content'       => $content,
			'ignore_errors' => true,
			'timeout'       => 5,
		),
	));

	$stream = @fopen($url, 'rb', false, $context);

	if ($stream === false) {
		throw new RuntimeException('HTTP request failed for ' . $method . ' ' . $url);
	}

	$body = (string) stream_get_contents($stream);
	$meta = stream_get_meta_data($stream);
	fclose($stream);

	$raw_headers = isset($meta['wrapper_data']) && is_array($meta['wrapper_data']) ? $meta['wrapper_data'] : array();
	$status      = 0;
	$parsed      = array();

	foreach ($raw_headers as $line) {
		if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $m) === 1) {
			$status = (int) $m[1];

			continue;
		}

		$colon = strpos($line, ':');

		if ($colon !== false) {
			$hname            = strtolower(trim(substr($line, 0, $colon)));
			$hval             = trim(substr($line, $colon + 1));
			$parsed[$hname][] = $hval;
		}
	}

	return array(
		'status'  => $status,
		'headers' => $parsed,
		'body'    => $body,
	);
}

/**
 * Read all stored rows from settings_user in SQLite for a given user ID.
 *
 * @param PDO $pdo
 * @param int $user_id
 *
 * @return array
 */
function user_settings_e2e_fetch_rows($pdo, $user_id) {
	$stmt = $pdo->prepare('SELECT name, value FROM settings_user WHERE user_id = ? ORDER BY name');
	$stmt->execute(array((int) $user_id));

	$rows = array();

	foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$rows[$row['name']] = $row['value'];
	}

	return $rows;
}

test('integration probe validates real include/global_settings.php schemas across every value_type', function () {
	$probe   = dirname(__DIR__) . '/fixtures/Core/UserSettingsTypedSchemaProbe.php';
	$verdict = cacti_test_isolated_probe($probe);

	expect($verdict['ok'])->toBeTrue('Probe failures: ' . implode(', ', $verdict['failures']))
		->and($verdict['failures'])->toBe(array())
		->and($verdict['checks'])->toBeGreaterThan(200)
		->and($verdict['textbox_count'])->toBe(10);

	$expected = array(
		'day_shift_start' => array('value_type' => 'time', 'min' => null, 'max' => null),
		'day_shift_end'   => array('value_type' => 'time', 'min' => null, 'max' => null),
		'default_height'  => array('value_type' => 'positive_int', 'min' => 1, 'max' => 10000),
		'default_width'   => array('value_type' => 'positive_int', 'min' => 1, 'max' => 10000),
		'min_tree_width'  => array('value_type' => 'positive_int', 'min' => 1, 'max' => 10000),
		'max_tree_width'  => array('value_type' => 'positive_int', 'min' => 1, 'max' => 10000),
		'title_size'      => array('value_type' => 'positive_int', 'min' => 1, 'max' => 100),
		'legend_size'     => array('value_type' => 'positive_int', 'min' => 1, 'max' => 100),
		'axis_size'       => array('value_type' => 'positive_int', 'min' => 1, 'max' => 100),
		'unit_size'       => array('value_type' => 'positive_int', 'min' => 1, 'max' => 100),
	);

	expect(array_keys($verdict['discovered_textboxes']))->toBe(array_keys($expected));

	foreach ($expected as $name => $spec) {
		$actual = $verdict['discovered_textboxes'][$name];
		expect($actual['value_type'])->toBe($spec['value_type'])
			->and($actual['has_type'])->toBeFalse()
			->and($actual['min'])->toBe($spec['min'])
			->and($actual['max'])->toBe($spec['max']);
	}
});

test('auth_profile.php update_data persists valid typed textbox settings end-to-end via HTTP and SQLite', function () {
	$server = user_settings_e2e_start_server();

	try {
		$headers = array(
			'X-Test-User-Id'              => '7',
			'X-Test-Guest-Account'        => '3',
			'X-Test-Allow-Graph-Settings' => '1',
		);

		$valid_cases = array(
			'day_shift_start' => '08:30',
			'day_shift_end'   => '17:45',
			'default_height'  => '250',
			'default_width'   => '10000',
			'min_tree_width'  => '1',
			'max_tree_width'  => '600',
			'title_size'      => '14',
			'legend_size'     => '100',
			'axis_size'       => '1',
			'unit_size'       => '9',
		);

		foreach ($valid_cases as $name => $value) {
			$resp = user_settings_e2e_request(
				$server['port'],
				'POST',
				'/auth_profile.php',
				array(
					'action' => 'update_data',
					'tab'    => 'general',
					'name'   => $name,
					'value'  => $value,
				),
				$headers
			);

			expect($resp['status'])->toBe(200, 'Expected HTTP 200 for valid ' . $name . '=' . $value);
		}

		$stored = user_settings_e2e_fetch_rows($server['pdo'], 7);
		ksort($valid_cases);
		expect($stored)->toBe($valid_cases);

		/* Updating an existing typed setting overwrites it cleanly */
		$update = user_settings_e2e_request(
			$server['port'],
			'POST',
			'/auth_profile.php',
			array(
				'action' => 'update_data',
				'tab'    => 'general',
				'name'   => 'title_size',
				'value'  => '18',
			),
			$headers
		);

		expect($update['status'])->toBe(200);
		$stored_after = user_settings_e2e_fetch_rows($server['pdo'], 7);
		expect($stored_after['title_size'])->toBe('18');
	} finally {
		user_settings_e2e_stop_server($server);
	}
});

test('auth_profile.php update_data rejects invalid typed textbox settings end-to-end without corrupting stored values', function () {
	$server = user_settings_e2e_start_server();

	try {
		$headers = array(
			'X-Test-User-Id'              => '7',
			'X-Test-Guest-Account'        => '3',
			'X-Test-Allow-Graph-Settings' => '1',
		);

		/* Seed valid baseline settings first */
		$seed = array(
			'day_shift_start' => '07:00',
			'default_height'  => '120',
			'title_size'      => '12',
		);

		foreach ($seed as $name => $value) {
			$resp = user_settings_e2e_request(
				$server['port'],
				'POST',
				'/auth_profile.php',
				array(
					'action' => 'update_data',
					'tab'    => 'general',
					'name'   => $name,
					'value'  => $value,
				),
				$headers
			);
			expect($resp['status'])->toBe(200);
		}

		$invalid_cases = array(
			array('day_shift_start', '24:00'),
			array('day_shift_start', '8:30'),
			array('day_shift_start', "08:30\n"),
			array('day_shift_end', '25:99'),
			array('default_height', '0'),
			array('default_height', '-5'),
			array('default_height', '10001'),
			array('default_width', '300; DROP TABLE settings_user'),
			array('min_tree_width', 'abc'),
			array('max_tree_width', '12.5'),
			array('title_size', '0'),
			array('title_size', '101'),
			array('legend_size', "12\n34"),
			array('axis_size', '999'),
			array('unit_size', ''),
		);

		foreach ($invalid_cases as $case) {
			$name  = $case[0];
			$value = $case[1];
			$resp  = user_settings_e2e_request(
				$server['port'],
				'POST',
				'/auth_profile.php',
				array(
					'action' => 'update_data',
					'tab'    => 'general',
					'name'   => $name,
					'value'  => $value,
				),
				$headers
			);

			expect($resp['status'])->toBe(400, 'Expected HTTP 400 for invalid ' . $name . '=' . $value);
		}

		/* Stored rows must remain strictly equal to the valid seeded baseline */
		$stored = user_settings_e2e_fetch_rows($server['pdo'], 7);
		ksort($seed);
		expect($stored)->toBe($seed);
	} finally {
		user_settings_e2e_stop_server($server);
	}
});

test('auth_profile.php update_data enforces POST, authentication, guest, permission, and allowlist boundaries end-to-end', function () {
	$server = user_settings_e2e_start_server();

	try {
		$auth_headers = array(
			'X-Test-User-Id'              => '7',
			'X-Test-Guest-Account'        => '3',
			'X-Test-Allow-Graph-Settings' => '1',
		);

		/* Non-POST request rejected by csrf_require_post() */
		$get_resp = user_settings_e2e_request(
			$server['port'],
			'GET',
			'/auth_profile.php?action=update_data&tab=general&name=title_size&value=14',
			array(),
			$auth_headers
		);
		expect($get_resp['status'])->toBe(405)
			->and($get_resp['headers'])->toHaveKey('allow')
			->and($get_resp['headers']['allow'])->toContain('POST');

		/* Guest account rejected with HTTP 403 */
		$guest_resp = user_settings_e2e_request(
			$server['port'],
			'POST',
			'/auth_profile.php',
			array(
				'action' => 'update_data',
				'tab'    => 'general',
				'name'   => 'title_size',
				'value'  => '14',
			),
			array(
				'X-Test-User-Id'              => '3',
				'X-Test-Guest-Account'        => '3',
				'X-Test-Allow-Graph-Settings' => '1',
			)
		);
		expect($guest_resp['status'])->toBe(403);

		/* Unauthenticated request rejected with HTTP 403 */
		$anon_resp = user_settings_e2e_request(
			$server['port'],
			'POST',
			'/auth_profile.php',
			array(
				'action' => 'update_data',
				'tab'    => 'general',
				'name'   => 'title_size',
				'value'  => '14',
			),
			array(
				'X-Test-User-Id'              => '0',
				'X-Test-Guest-Account'        => '3',
				'X-Test-Allow-Graph-Settings' => '1',
			)
		);
		expect($anon_resp['status'])->toBe(403);

		/* Authenticated user without graph_settings cannot change typed settings */
		$no_perm_headers = array(
			'X-Test-User-Id'              => '7',
			'X-Test-Guest-Account'        => '3',
			'X-Test-Allow-Graph-Settings' => '0',
		);
		$denied_resp = user_settings_e2e_request(
			$server['port'],
			'POST',
			'/auth_profile.php',
			array(
				'action' => 'update_data',
				'tab'    => 'general',
				'name'   => 'title_size',
				'value'  => '14',
			),
			$no_perm_headers
		);
		expect($denied_resp['status'])->toBe(403);

		/* Unknown setting name rejected with HTTP 403 */
		$unknown_resp = user_settings_e2e_request(
			$server['port'],
			'POST',
			'/auth_profile.php',
			array(
				'action' => 'update_data',
				'tab'    => 'general',
				'name'   => 'unknown_setting_key',
				'value'  => '14',
			),
			$auth_headers
		);
		expect($unknown_resp['status'])->toBe(403);

		/* Nothing should have been persisted for users 3 or 7 yet */
		expect(user_settings_e2e_fetch_rows($server['pdo'], 3))->toBe(array())
			->and(user_settings_e2e_fetch_rows($server['pdo'], 7))->toBe(array());

		/* Exception: enable_hscroll remains permitted without graph_settings realm */
		$hscroll_resp = user_settings_e2e_request(
			$server['port'],
			'POST',
			'/auth_profile.php',
			array(
				'action' => 'update_data',
				'tab'    => 'general',
				'name'   => 'enable_hscroll',
				'value'  => 'on',
			),
			$no_perm_headers
		);
		expect($hscroll_resp['status'])->toBe(200)
			->and(user_settings_e2e_fetch_rows($server['pdo'], 7))->toBe(array('enable_hscroll' => 'on'));
	} finally {
		user_settings_e2e_stop_server($server);
	}
});
