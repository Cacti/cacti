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
 * Live HTTP E2E and SQLite integration tests for typed user settings
 * validation. Spins up `php -S` against tests/Fixtures/Integration/
 * auth_profile_typed_settings_router.php so every request executes the real
 * auth_profile.php, real include/auth.php, real include/global.php, real
 * include/global_settings.php, and real lib/user_setting_validation.php
 * backed by a SQLite (FakeMySQLPDO) database.
 */

function typed_settings_reserve_port() : int {
	$sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

	if ($sock === false) {
		throw new RuntimeException("Could not allocate free port: $errstr ($errno)");
	}

	$name = stream_socket_get_name($sock, false);
	fclose($sock);

	if ($name === false || !preg_match('/:(\d+)$/', $name, $matches)) {
		throw new RuntimeException('Could not determine allocated port');
	}

	return (int) $matches[1];
}

function typed_settings_seed_database(string $dbPath, string $logPath, int $guestUserId = 3) : PDO {
	// The develop source timestamp can be zero in a linked worktree.
	$version = is_cacti_develop() ? CACTI_DEV_VERSION : CACTI_VERSION_FULL;

	$pdo = new PDO('sqlite:' . $dbPath);
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

	$pdo->exec('CREATE TABLE version (cacti TEXT PRIMARY KEY)');
	$pdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT "")');
	$pdo->exec('CREATE TABLE settings_user (user_id INTEGER NOT NULL DEFAULT 0, name TEXT NOT NULL DEFAULT "", value TEXT NOT NULL DEFAULT "", PRIMARY KEY (user_id, name))');
	$pdo->exec('CREATE TABLE user_auth (
		id INTEGER PRIMARY KEY,
		username TEXT NOT NULL DEFAULT "",
		password TEXT NOT NULL DEFAULT "",
		realm INTEGER NOT NULL DEFAULT 0,
		full_name TEXT DEFAULT "",
		email_address TEXT DEFAULT "",
		must_change_password TEXT DEFAULT "",
		password_change TEXT DEFAULT "on",
		show_tree TEXT DEFAULT "on",
		show_list TEXT DEFAULT "on",
		show_preview TEXT DEFAULT "on",
		graph_settings TEXT DEFAULT "",
		login_opts INTEGER NOT NULL DEFAULT 1,
		policy_graphs INTEGER NOT NULL DEFAULT 1,
		policy_trees INTEGER NOT NULL DEFAULT 1,
		policy_hosts INTEGER NOT NULL DEFAULT 1,
		policy_graph_templates INTEGER NOT NULL DEFAULT 1,
		enabled TEXT NOT NULL DEFAULT "on",
		lastchange INTEGER NOT NULL DEFAULT -1,
		lastlogin INTEGER NOT NULL DEFAULT -1,
		password_history TEXT NOT NULL DEFAULT "-1",
		locked TEXT NOT NULL DEFAULT "",
		failed_attempts INTEGER NOT NULL DEFAULT 0,
		lastfail INTEGER NOT NULL DEFAULT 0,
		reset_perms INTEGER NOT NULL DEFAULT 0,
		tfa_enabled TEXT NOT NULL DEFAULT "",
		tfa_secret TEXT NOT NULL DEFAULT ""
	)');
	$pdo->exec('CREATE TABLE user_auth_realm (realm_id INTEGER NOT NULL DEFAULT 0, user_id INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (realm_id, user_id))');
	$pdo->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT "", graph_settings TEXT DEFAULT "", show_tree TEXT DEFAULT "on", show_list TEXT DEFAULT "on", show_preview TEXT DEFAULT "on", enabled TEXT NOT NULL DEFAULT "on")');
	$pdo->exec('CREATE TABLE user_auth_group_members (group_id INTEGER NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (group_id, user_id))');
	$pdo->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER NOT NULL, realm_id INTEGER NOT NULL, PRIMARY KEY (group_id, realm_id))');
	$pdo->exec('CREATE TABLE user_auth_cache (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL DEFAULT 0, hostname TEXT NOT NULL DEFAULT "", last_update TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, token TEXT NOT NULL DEFAULT "")');
	$pdo->exec('CREATE TABLE plugin_config (id INTEGER PRIMARY KEY, directory TEXT NOT NULL DEFAULT "", name TEXT NOT NULL DEFAULT "", status INTEGER NOT NULL DEFAULT 0, author TEXT NOT NULL DEFAULT "", webpage TEXT NOT NULL DEFAULT "", version TEXT NOT NULL DEFAULT "")');
	$pdo->exec('CREATE TABLE plugin_hooks (id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT "", hook TEXT NOT NULL DEFAULT "", file TEXT NOT NULL DEFAULT "", function TEXT NOT NULL DEFAULT "", status INTEGER NOT NULL DEFAULT 0)');
	$pdo->exec('CREATE TABLE plugin_realms (id INTEGER PRIMARY KEY, plugin TEXT NOT NULL DEFAULT "", file TEXT NOT NULL DEFAULT "", display TEXT NOT NULL DEFAULT "")');
	$pdo->exec('CREATE TABLE user_domains (domain_id INTEGER PRIMARY KEY, domain_name TEXT NOT NULL DEFAULT "", type INTEGER NOT NULL DEFAULT 0, enabled TEXT NOT NULL DEFAULT "on", defdomain INTEGER NOT NULL DEFAULT 0)');

	$stmt = $pdo->prepare('INSERT INTO version (cacti) VALUES (?)');
	$stmt->execute([$version]);

	$settings = [
		'auth_method'            => '1',
		'selected_theme'         => 'modern',
		'auth_cache_enabled'     => '',
		'guest_user'             => (string) $guestUserId,
		'admin_user'             => '1',
		'path_cactilog'          => $logPath,
		'i18n_language_support'  => '0',
		'i18n_default_language'  => 'en-US',
		'min_tree_width'         => '150',
		'max_tree_width'         => '300',
		'secpass_2fa_enabled'    => '',
		'force_https'            => '',
		'cacti_lockout_status'   => '',
		'client_timezone_support'=> '0',
		'log_verbosity'          => '1',
		'log_destination'        => '1',
	];

	$settingStmt = $pdo->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');

	foreach ($settings as $k => $v) {
		$settingStmt->execute([$k, $v]);
	}

	// User 1: regular user with graph_settings='on' and realm 20 (auth_profile.php)
	// User 2: regular user without graph_settings permission (graph_settings='')
	// User 3: guest account with graph_settings='on' and realm 20 (must still be rejected)
	$userStmt = $pdo->prepare('INSERT INTO user_auth (id, username, full_name, email_address, graph_settings, enabled) VALUES (?, ?, ?, ?, ?, ?)');
	$userStmt->execute([1, 'alice', 'Alice User', 'alice@example.test', 'on', 'on']);
	$userStmt->execute([2, 'bob_nogs', 'Bob NoSettings', 'bob@example.test', '', 'on']);
	$userStmt->execute([3, 'guest', 'Guest User', 'guest@example.test', 'on', 'on']);

	$realmStmt = $pdo->prepare('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (?, ?)');
	$realmStmt->execute([20, 1]);
	$realmStmt->execute([20, 2]);
	$realmStmt->execute([20, 3]);

	// Register the test-only config_insert hook; it is a no-op unless
	// CACTI_TYPED_SETTINGS_EXTRA_SCHEMA=1 is passed to the server environment.
	$pdo->exec("INSERT INTO plugin_config (id, directory, name, status) VALUES (1, 'typedsettings_fixture', 'Typed Settings Fixture', 1)");
	$pdo->exec("INSERT INTO plugin_hooks (id, name, hook, file, function, status) VALUES (1, 'typedsettings_fixture', 'config_insert', 'setup.php', 'cacti_test_typed_settings_config_insert', 1)");

	return $pdo;
}

function typed_settings_start_server(string $root, string $dbPath, string $sessionDir, string $stderrPath, bool $extraSchema = false) : array {
	$port   = typed_settings_reserve_port();
	$router = $root . '/tests/Fixtures/Integration/auth_profile_typed_settings_router.php';
	$phpBin = defined('PHP_BINARY') ? PHP_BINARY : 'php';

	$cmd = [
		$phpBin,
		'-d',
		'session.save_path=' . $sessionDir,
		'-d',
		'display_errors=0',
		'-d',
		'log_errors=1',
		'-S',
		'127.0.0.1:' . $port,
		'-t',
		$root,
		$router,
	];

	$descriptors = [
		0 => ['pipe', 'r'],
		1 => ['file', $stderrPath, 'a'],
		2 => ['file', $stderrPath, 'a'],
	];

	$env                                      = $_ENV;
	$env['CACTI_TYPED_SETTINGS_DB']           = $dbPath;
	$env['CACTI_TYPED_SETTINGS_EXTRA_SCHEMA'] = $extraSchema ? '1' : '0';

	// Ensure PATH and system environment remain available to the child process.
	foreach (getenv() as $key => $value) {
		if (!array_key_exists($key, $env)) {
			$env[$key] = $value;
		}
	}

	$proc = proc_open($cmd, $descriptors, $pipes, $root, $env);

	if (!is_resource($proc)) {
		throw new RuntimeException('Failed to spawn php -S for typed settings E2E test');
	}

	fclose($pipes[0]);

	$deadline = microtime(true) + 5.0;
	$ready    = false;

	set_error_handler(static function () {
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

			$status = proc_get_status($proc);

			if (!$status['running']) {
				break;
			}

			usleep(25000);
		}
	} finally {
		restore_error_handler();
	}

	if (!$ready) {
		$stderr = is_file($stderrPath) ? trim((string) file_get_contents($stderrPath)) : '';
		typed_settings_stop_server(['proc' => $proc]);

		throw new RuntimeException('php -S did not accept connections on port ' . $port . ': ' . $stderr);
	}

	return [
		'proc'   => $proc,
		'port'   => $port,
		'stderr' => $stderrPath,
	];
}

function typed_settings_stop_server(?array $server) : void {
	if (!is_array($server) || empty($server['proc']) || !is_resource($server['proc'])) {
		return;
	}

	$status = proc_get_status($server['proc']);

	if ($status['running']) {
		proc_terminate($server['proc'], 15);
		$deadline = microtime(true) + 2.0;

		do {
			usleep(25000);
			$status = proc_get_status($server['proc']);
		} while ($status['running'] && microtime(true) < $deadline);

		if ($status['running']) {
			proc_terminate($server['proc'], 9);
		}
	}

	proc_close($server['proc']);
}

function typed_settings_http_request(int $port, string $method, string $pathAndQuery, array $postData = [], string $cookie = '') : array {
	$url     = 'http://127.0.0.1:' . $port . $pathAndQuery;
	$headers = [
		'User-Agent: CactiE2eTest',
		'X-Requested-With: XMLHttpRequest',
	];

	if ($cookie !== '') {
		$headers[] = 'Cookie: ' . $cookie;
	}

	$http = [
		'method'          => strtoupper($method),
		'ignore_errors'   => true,
		'follow_location' => 0,
		'timeout'         => 5,
	];

	if (strtoupper($method) === 'POST') {
		$headers[]       = 'Content-Type: application/x-www-form-urlencoded';
		$http['content'] = http_build_query($postData);
	}

	$http['header'] = implode("\r\n", $headers);

	$context         = stream_context_create(['http' => $http]);
	$body            = file_get_contents($url, false, $context);
	$responseHeaders = $http_response_header ?? [];

	if ($body === false || $responseHeaders === []) {
		throw new RuntimeException("HTTP $method request to $url failed");
	}

	if (!preg_match('/\s(\d{3})(?:\s|$)/', $responseHeaders[0], $statusMatch)) {
		throw new RuntimeException('Unable to parse HTTP response status: ' . $responseHeaders[0]);
	}

	$parsedHeaders = [];

	foreach (array_slice($responseHeaders, 1) as $headerLine) {
		$sep = strpos($headerLine, ':');

		if ($sep === false) {
			continue;
		}

		$name                   = strtolower(trim(substr($headerLine, 0, $sep)));
		$parsedHeaders[$name][] = trim(substr($headerLine, $sep + 1));
	}

	return [
		'status'  => (int) $statusMatch[1],
		'headers' => $parsedHeaders,
		'body'    => $body,
	];
}

function typed_settings_start_session(int $port, int $userId) : array {
	$resp = typed_settings_http_request($port, 'GET', '/__test/session?user_id=' . $userId);

	if ($resp['status'] !== 200) {
		throw new RuntimeException('Failed to initialize test session: HTTP ' . $resp['status'] . ' ' . $resp['body']);
	}

	$cookies = [];

	foreach ($resp['headers']['set-cookie'] ?? [] as $setCookie) {
		$cookies[] = explode(';', $setCookie, 2)[0];
	}

	$payload = json_decode($resp['body'], true, 512, JSON_THROW_ON_ERROR);

	return [
		'cookie' => implode('; ', $cookies),
		'csrf'   => (string) ($payload['csrf'] ?? ''),
	];
}

function typed_settings_read_db_value(PDO $pdo, int $userId, string $name) : mixed {
	$stmt = $pdo->prepare('SELECT value FROM settings_user WHERE user_id = ? AND name = ?');
	$stmt->execute([$userId, $name]);

	return $stmt->fetchColumn();
}

function typed_settings_row_count(PDO $pdo, int $userId) : int {
	$stmt = $pdo->prepare('SELECT COUNT(*) FROM settings_user WHERE user_id = ?');
	$stmt->execute([$userId]);

	return (int) $stmt->fetchColumn();
}

function typed_settings_with_env(bool $extraSchema, int $guestUserId, callable $callback) : void {
	$root    = dirname(__DIR__, 2);
	$workDir = sys_get_temp_dir() . '/cacti-typed-settings-e2e-' . bin2hex(random_bytes(8));

	if (!mkdir($workDir, 0700, true) && !is_dir($workDir)) {
		throw new RuntimeException('Unable to create temporary E2E work directory');
	}

	$dbPath     = $workDir . '/cacti.sqlite';
	$sessionDir = $workDir . '/sessions';
	$logPath    = $workDir . '/cacti.log';
	$stderrPath = $workDir . '/server.log';

	if (!mkdir($sessionDir, 0700, true) && !is_dir($sessionDir)) {
		throw new RuntimeException('Unable to create temporary E2E session directory');
	}

	touch($logPath);

	$pdo    = typed_settings_seed_database($dbPath, $logPath, $guestUserId);
	$server = null;

	try {
		$server = typed_settings_start_server($root, $dbPath, $sessionDir, $stderrPath, $extraSchema);
		$callback($server['port'], $pdo);
	} finally {
		typed_settings_stop_server($server);
		$pdo = null;

		foreach ([$sessionDir, $workDir] as $dir) {
			if (!is_dir($dir)) {
				continue;
			}

			foreach (glob($dir . '/*') ?: [] as $entry) {
				if (is_file($entry)) {
					unlink($entry);
				}
			}

			if ($dir !== $workDir) {
				rmdir($dir);
			}
		}

		if (is_dir($workDir)) {
			rmdir($workDir);
		}
	}
}

test('live HTTP update_data persists valid values for every declared $settings_user textbox schema and core method', function () {
	typed_settings_with_env(false, 3, static function (int $port, PDO $pdo) : void {
		$session = typed_settings_start_session($port, 1);

		expect($session['cookie'])->not->toBe('')
			->and($session['csrf'])->not->toBe('');

		// Every textbox entry in $settings_user (include/global_settings.php)
		$validTextboxCases = [
			['day_shift_start', '08:30', '08:30'],
			['day_shift_start', '00:00', '00:00'],
			['day_shift_start', '23:59', '23:59'],
			['day_shift_end', '17:45', '17:45'],
			['default_height', '1', '1'],
			['default_height', '10000', '10000'],
			['default_height', '180', '180'],
			['default_width', '1', '1'],
			['default_width', '10000', '10000'],
			['default_width', '420', '420'],
			['min_tree_width', '1', '1'],
			['min_tree_width', '10000', '10000'],
			['min_tree_width', '175', '175'],
			['max_tree_width', '1', '1'],
			['max_tree_width', '10000', '10000'],
			['max_tree_width', '350', '350'],
			['title_size', '1', '1'],
			['title_size', '100', '100'],
			['title_size', '14', '14'],
			['legend_size', '1', '1'],
			['legend_size', '100', '100'],
			['legend_size', '11', '11'],
			['axis_size', '1', '1'],
			['axis_size', '100', '100'],
			['axis_size', '9', '9'],
			['unit_size', '1', '1'],
			['unit_size', '100', '100'],
			['unit_size', '8', '8'],
		];

		foreach ($validTextboxCases as [$name, $submitted, $expectedStored]) {
			$resp = typed_settings_http_request(
				$port,
				'POST',
				'/auth_profile.php?action=update_data&tab=general',
				[
					'__csrf_magic' => $session['csrf'],
					'name'         => $name,
					'value'        => $submitted,
				],
				$session['cookie']
			);

			expect($resp['status'])->toBe(200, "Expected 200 for $name=$submitted")
				->and(typed_settings_read_db_value($pdo, 1, $name))->toBe($expectedStored);
		}

		// Non-textbox core $settings_user methods (checkbox, drop_array, drop_sql, font)
		$validOtherCases = [
			['allow_graph_dates_in_future', 'true', 'on'],
			['allow_graph_dates_in_future', 'false', ''],
			['preview_graphs_per_page', '020', '20'],
			['default_tree_id', '4', '4'],
			['title_font', 'DejaVuSans', 'DejaVuSans'],
		];

		foreach ($validOtherCases as [$name, $submitted, $expectedStored]) {
			$resp = typed_settings_http_request(
				$port,
				'POST',
				'/auth_profile.php?action=update_data&tab=general',
				[
					'__csrf_magic' => $session['csrf'],
					'name'         => $name,
					'value'        => $submitted,
				],
				$session['cookie']
			);

			expect($resp['status'])->toBe(200, "Expected 200 for $name=$submitted")
				->and(typed_settings_read_db_value($pdo, 1, $name))->toBe($expectedStored);
		}
	});
});

test('live HTTP update_data rejects invalid values with HTTP 400 without corrupting existing settings_user rows', function () {
	typed_settings_with_env(false, 3, static function (int $port, PDO $pdo) : void {
		$session = typed_settings_start_session($port, 1);

		$baseline = [
			'day_shift_start'             => '08:15',
			'day_shift_end'               => '17:30',
			'default_height'              => '150',
			'default_width'               => '350',
			'min_tree_width'              => '160',
			'max_tree_width'              => '360',
			'title_size'                  => '14',
			'legend_size'                 => '12',
			'axis_size'                   => '9',
			'unit_size'                   => '9',
			'allow_graph_dates_in_future' => 'on',
			'preview_graphs_per_page'     => '20',
			'default_tree_id'             => '2',
			'title_font'                  => 'DejaVuSans',
		];

		foreach ($baseline as $name => $value) {
			$resp = typed_settings_http_request(
				$port,
				'POST',
				'/auth_profile.php?action=update_data&tab=general',
				[
					'__csrf_magic' => $session['csrf'],
					'name'         => $name,
					'value'        => $value,
				],
				$session['cookie']
			);

			expect($resp['status'])->toBe(200)
				->and(typed_settings_read_db_value($pdo, 1, $name))->toBe($value);
		}

		$invalidCases = [
			'day_shift_start'             => ['24:00', '25:99', '7:00', "08:00\n09:00"],
			'day_shift_end'               => ['18:60', 'not-a-time', '99:99'],
			'default_height'              => ['0', '-1', '10001', 'abc', '100; extra'],
			'default_width'               => ['0', '-50', '10001', '300.5'],
			'min_tree_width'              => ['0', '-5', '10001', '200; extra'],
			'max_tree_width'              => ['0', '-1', '10001', 'NaN'],
			'title_size'                  => ['0', '-1', '101', '12.5'],
			'legend_size'                 => ['0', '-1', '101', 'large'],
			'axis_size'                   => ['0', '-1', '101', '8px'],
			'unit_size'                   => ['0', '-1', '101', "8\r\n9"],
			'allow_graph_dates_in_future' => ['yes', 'invalid'],
			'preview_graphs_per_page'     => ['999', '20, 10', 'not-a-number'],
			'default_tree_id'             => ['-1', '4 extra'],
			'title_font'                  => ['DejaVu;bad', "DejaVu\nLine2"],
		];

		foreach ($invalidCases as $name => $badValues) {
			foreach ($badValues as $badValue) {
				$resp = typed_settings_http_request(
					$port,
					'POST',
					'/auth_profile.php?action=update_data&tab=general',
					[
						'__csrf_magic' => $session['csrf'],
						'name'         => $name,
						'value'        => $badValue,
					],
					$session['cookie']
				);

				expect($resp['status'])->toBe(400, "Expected 400 for $name=" . json_encode($badValue))
					->and(typed_settings_read_db_value($pdo, 1, $name))->toBe($baseline[$name]);
			}
		}
	});
});

test('live HTTP update_data enforces every value_type variant and plugin fallback registered in $settings_user', function () {
	typed_settings_with_env(true, 3, static function (int $port, PDO $pdo) : void {
		$session = typed_settings_start_session($port, 1);

		$validPluginCases = [
			['plugin_string_setting', 'hello', 'hello'],
			['plugin_int_setting', '-42', '-42'],
			['plugin_non_neg_setting', '0', '0'],
			['plugin_double_setting', '3.14', '3.14'],
			['plugin_float_setting', '-1.25', '-1.25'],
			['plugin_fallback_int', '200', '200'],
			['plugin_fallback_double', '2.75', '2.75'],
			['plugin_fallback_string', 'label', 'label'],
		];

		$baseline = [];

		foreach ($validPluginCases as [$name, $submitted, $expected]) {
			$resp = typed_settings_http_request(
				$port,
				'POST',
				'/auth_profile.php?action=update_data&tab=general',
				[
					'__csrf_magic' => $session['csrf'],
					'name'         => $name,
					'value'        => $submitted,
				],
				$session['cookie']
			);

			expect($resp['status'])->toBe(200, "Expected 200 for $name=$submitted")
				->and(typed_settings_read_db_value($pdo, 1, $name))->toBe($expected);
			$baseline[$name] = $expected;
		}

		$invalidPluginCases = [
			'plugin_string_setting'     => ['123456789', "bad\nline"],
			'plugin_int_setting'        => ['-51', '51', '12.5', 'bad'],
			'plugin_non_neg_setting'    => ['-1', '501', 'bad'],
			'plugin_double_setting'     => ['0.4', '10.6', 'INF', '1e309', 'NAN', 'bad'],
			'plugin_float_setting'      => ['-2.6', '2.6', '-INF', 'not-a-float'],
			'plugin_unknown_vt_setting' => ['1', 'anything'],
			'plugin_fallback_int'       => ['-1', 'bad'],
			'plugin_fallback_double'    => ['bad', '1e309'],
			'plugin_fallback_string'    => ['toolong'],
		];

		foreach ($invalidPluginCases as $name => $badValues) {
			foreach ($badValues as $badValue) {
				$resp = typed_settings_http_request(
					$port,
					'POST',
					'/auth_profile.php?action=update_data&tab=general',
					[
						'__csrf_magic' => $session['csrf'],
						'name'         => $name,
						'value'        => $badValue,
					],
					$session['cookie']
				);

				$expectedAfter = $baseline[$name] ?? false;

				expect($resp['status'])->toBe(400, "Expected 400 for $name=" . json_encode($badValue))
					->and(typed_settings_read_db_value($pdo, 1, $name))->toBe($expectedAfter);
			}
		}
	});
});

test('live HTTP action=save persists valid typed settings and falls back to defaults for invalid values', function () {
	typed_settings_with_env(false, 3, static function (int $port, PDO $pdo) : void {
		$session = typed_settings_start_session($port, 1);

		$resp = typed_settings_http_request(
			$port,
			'POST',
			'/auth_profile.php?action=save&tab=general',
			[
				'__csrf_magic'    => $session['csrf'],
				'day_shift_start' => '08:15',
				'day_shift_end'   => '99:99',
				'min_tree_width'  => '220',
				'title_size'      => '999',
			],
			$session['cookie']
		);

		expect($resp['status'])->toBe(302)
			->and($resp['headers']['location'][0] ?? '')->toBe('auth_profile.php?tab=general')
			->and(typed_settings_read_db_value($pdo, 1, 'day_shift_start'))->toBe('08:15')
			->and(typed_settings_read_db_value($pdo, 1, 'day_shift_end'))->toBe('18:00')
			->and(typed_settings_read_db_value($pdo, 1, 'min_tree_width'))->toBe('220')
			->and(typed_settings_read_db_value($pdo, 1, 'title_size'))->toBe('12');
	});
});

test('live HTTP auth_profile rejects GET, missing CSRF, guest, missing graph_settings, and unknown keys', function () {
	typed_settings_with_env(false, 3, static function (int $port, PDO $pdo) : void {
		// Seed a valid row for user 1 so we can prove rejected requests never mutate it.
		$userSession = typed_settings_start_session($port, 1);
		$seedResp    = typed_settings_http_request(
			$port,
			'POST',
			'/auth_profile.php?action=update_data&tab=general',
			[
				'__csrf_magic' => $userSession['csrf'],
				'name'         => 'min_tree_width',
				'value'        => '180',
			],
			$userSession['cookie']
		);
		expect($seedResp['status'])->toBe(200)
			->and(typed_settings_read_db_value($pdo, 1, 'min_tree_width'))->toBe('180');

		// 1. GET requests to state-changing actions must be rejected with HTTP 405
		$getUpdate = typed_settings_http_request(
			$port,
			'GET',
			'/auth_profile.php?action=update_data&tab=general&name=min_tree_width&value=250',
			[],
			$userSession['cookie']
		);
		expect($getUpdate['status'])->toBe(405)
			->and($getUpdate['headers']['allow'][0] ?? '')->toBe('POST')
			->and(typed_settings_read_db_value($pdo, 1, 'min_tree_width'))->toBe('180');

		$getSave = typed_settings_http_request(
			$port,
			'GET',
			'/auth_profile.php?action=save&tab=general&min_tree_width=250',
			[],
			$userSession['cookie']
		);
		expect($getSave['status'])->toBe(405)
			->and($getSave['headers']['allow'][0] ?? '')->toBe('POST')
			->and(typed_settings_read_db_value($pdo, 1, 'min_tree_width'))->toBe('180');

		// 2. POST without CSRF token must be rejected by csrf_error_callback() without mutating DB
		// Use a separate session because csrf_error_callback() rotates and invalidates the session id.
		$noCsrfSession = typed_settings_start_session($port, 1);
		$noCsrf        = typed_settings_http_request(
			$port,
			'POST',
			'/auth_profile.php?action=update_data&tab=general',
			[
				'name'  => 'min_tree_width',
				'value' => '250',
			],
			$noCsrfSession['cookie']
		);
		expect($noCsrf['status'])->toBe(302)
			->and($noCsrf['headers']['location'][0] ?? '')->toContain('auth_profile.php')
			->and(typed_settings_read_db_value($pdo, 1, 'min_tree_width'))->toBe('180');

		// 3. Unknown setting key must not persist any row or corrupt existing rows
		$unknownKey = typed_settings_http_request(
			$port,
			'POST',
			'/auth_profile.php?action=update_data&tab=general',
			[
				'__csrf_magic' => $userSession['csrf'],
				'name'         => 'not_a_real_user_setting',
				'value'        => '123',
			],
			$userSession['cookie']
		);
		expect($unknownKey['status'])->toBe(200)
			->and(typed_settings_read_db_value($pdo, 1, 'not_a_real_user_setting'))->toBeFalse()
			->and(typed_settings_read_db_value($pdo, 1, 'min_tree_width'))->toBe('180')
			->and(typed_settings_row_count($pdo, 1))->toBe(1);

		// 4. Guest account (user_id=3 == guest_user) must be rejected with HTTP 403
		$guestSession = typed_settings_start_session($port, 3);
		$guestUpdate  = typed_settings_http_request(
			$port,
			'POST',
			'/auth_profile.php?action=update_data&tab=general',
			[
				'__csrf_magic' => $guestSession['csrf'],
				'name'         => 'min_tree_width',
				'value'        => '250',
			],
			$guestSession['cookie']
		);
		expect($guestUpdate['status'])->toBe(403)
			->and(typed_settings_row_count($pdo, 3))->toBe(0);

		$guestSave = typed_settings_http_request(
			$port,
			'POST',
			'/auth_profile.php?action=save&tab=general',
			[
				'__csrf_magic'   => $guestSession['csrf'],
				'min_tree_width' => '250',
			],
			$guestSession['cookie']
		);
		expect($guestSave['status'])->toBe(403)
			->and($guestSave['body'])->toContain('Permission Denied')
			->and(typed_settings_row_count($pdo, 3))->toBe(0);

		// 5. Authenticated user missing graph_settings permission (user_id=2) must be rejected with HTTP 403
		$noPermSession = typed_settings_start_session($port, 2);
		$noPermUpdate  = typed_settings_http_request(
			$port,
			'POST',
			'/auth_profile.php?action=update_data&tab=general',
			[
				'__csrf_magic' => $noPermSession['csrf'],
				'name'         => 'min_tree_width',
				'value'        => '250',
			],
			$noPermSession['cookie']
		);
		expect($noPermUpdate['status'])->toBe(403)
			->and(typed_settings_row_count($pdo, 2))->toBe(0);
	});
});

test('live HTTP unauthenticated requests are rejected end-to-end when guest access is disabled', function () {
	typed_settings_with_env(false, 0, static function (int $port, PDO $pdo) : void {
		// Obtain an anonymous session cookie + CSRF token (sess_user_id unset)
		$anonSession = typed_settings_start_session($port, 0);

		$unauthResp = typed_settings_http_request(
			$port,
			'POST',
			'/auth_profile.php?action=update_data&tab=general',
			[
				'__csrf_magic' => $anonSession['csrf'],
				'name'         => 'min_tree_width',
				'value'        => '250',
			],
			$anonSession['cookie']
		);

		$totalRows = (int) $pdo->query('SELECT COUNT(*) FROM settings_user')->fetchColumn();

		// include/auth.php stops unauthenticated requests by rendering auth_login.php
		// before auth_profile.php runs, so no row can ever be written.
		expect($totalRows)->toBe(0)
			->and($unauthResp['body'])->toContain('login_username');
	});
});
