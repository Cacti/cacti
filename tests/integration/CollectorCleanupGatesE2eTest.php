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
 * Live HTTP + CLI subprocess end-to-end suite for PR #8893.
 *
 * Boots the PHP built-in web server (`php -S`) against the real pollers.php,
 * rrdcleaner.php, user_admin.php, and user_group_admin.php entry points wired
 * to an isolated, file-backed SQLite database (via FakeMySQLPDO), real PHP
 * sessions, and real Symfony CSRF tokens. Also executes the real
 * poller_maintenance.php CLI and Windows escaping in lib/functions.php as
 * child processes against the same SQLite database and a real temporary RRA
 * filesystem tree.
 */

function collector_e2e_find_free_port() : int {
	$sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

	if ($sock === false) {
		throw new RuntimeException("Could not allocate loopback port: $errstr");
	}

	$name = stream_socket_get_name($sock, false);
	fclose($sock);
	$parts = explode(':', (string) $name);

	return (int) end($parts);
}

function collector_e2e_remove_tree(string $dir) : void {
	if (!is_dir($dir)) {
		return;
	}

	$items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ($items as $item) {
		$path = $item->getPathname();

		if ($item->isLink() || $item->isFile()) {
			@unlink($path);
		} elseif ($item->isDir()) {
			@rmdir($path);
		}
	}

	@rmdir($dir);
}

/**
 * Create an isolated workspace (SQLite DB, RRA root, session dir, cookie jars,
 * and log file) seeded with the Cacti tables required by the real endpoints.
 *
 * @return array<string, mixed>
 */
function collector_e2e_create_env() : array {
	$root = dirname(__DIR__, 2);
	$base = realpath(sys_get_temp_dir()) . '/cacti-e2e-gates-' . bin2hex(random_bytes(8));
	$rra  = $base . '/rra';
	$sess = $base . '/sessions';
	$db   = $base . '/cacti.sqlite';
	$log  = $base . '/cacti.log';

	mkdir($rra, 0700, true);
	mkdir($sess, 0700, true);
	touch($log);

	// The develop source timestamp can be zero in a linked worktree.
	$version = is_cacti_develop() ? CACTI_DEV_VERSION : CACTI_VERSION_FULL;

	$pdo = new PDO('sqlite:' . $db);
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

	$schema = [
		'CREATE TABLE version (cacti TEXT PRIMARY KEY)',
		"CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT '')",
		"CREATE TABLE settings_user (user_id INTEGER NOT NULL DEFAULT 0, name TEXT NOT NULL DEFAULT '', value TEXT NOT NULL DEFAULT '', PRIMARY KEY (user_id, name))",
		"CREATE TABLE user_auth (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			username TEXT NOT NULL DEFAULT '',
			password TEXT NOT NULL DEFAULT '',
			realm INTEGER NOT NULL DEFAULT 0,
			full_name TEXT DEFAULT '',
			email_address TEXT DEFAULT '',
			must_change_password TEXT DEFAULT '',
			password_change TEXT DEFAULT 'on',
			show_tree TEXT DEFAULT 'on',
			show_list TEXT DEFAULT 'on',
			show_preview TEXT NOT NULL DEFAULT 'on',
			graph_settings TEXT DEFAULT 'on',
			login_opts INTEGER NOT NULL DEFAULT 1,
			policy_graphs INTEGER NOT NULL DEFAULT 1,
			policy_trees INTEGER NOT NULL DEFAULT 1,
			policy_hosts INTEGER NOT NULL DEFAULT 1,
			policy_graph_templates INTEGER NOT NULL DEFAULT 1,
			enabled TEXT NOT NULL DEFAULT 'on',
			lastchange INTEGER NOT NULL DEFAULT -1,
			lastlogin INTEGER NOT NULL DEFAULT -1,
			password_history TEXT NOT NULL DEFAULT '-1',
			locked TEXT NOT NULL DEFAULT '',
			failed_attempts INTEGER NOT NULL DEFAULT 0,
			lastfail INTEGER NOT NULL DEFAULT 0,
			reset_perms INTEGER NOT NULL DEFAULT 0,
			tfa_enabled TEXT NOT NULL DEFAULT ''
		)",
		'CREATE TABLE user_auth_realm (realm_id INTEGER NOT NULL DEFAULT 0, user_id INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (realm_id, user_id))',
		'CREATE TABLE user_auth_perms (user_id INTEGER NOT NULL DEFAULT 0, item_id INTEGER NOT NULL DEFAULT 0, type INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (user_id, item_id, type))',
		"CREATE TABLE user_auth_group (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			name TEXT NOT NULL DEFAULT '',
			description TEXT NOT NULL DEFAULT '',
			graph_settings TEXT DEFAULT 'on',
			login_opts INTEGER NOT NULL DEFAULT 1,
			show_tree TEXT DEFAULT 'on',
			show_list TEXT DEFAULT 'on',
			show_preview TEXT NOT NULL DEFAULT 'on',
			policy_graphs INTEGER NOT NULL DEFAULT 1,
			policy_trees INTEGER NOT NULL DEFAULT 1,
			policy_hosts INTEGER NOT NULL DEFAULT 1,
			policy_graph_templates INTEGER NOT NULL DEFAULT 1,
			enabled TEXT NOT NULL DEFAULT 'on'
		)",
		'CREATE TABLE user_auth_group_members (group_id INTEGER NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (group_id, user_id))',
		'CREATE TABLE user_auth_group_realm (group_id INTEGER NOT NULL, realm_id INTEGER NOT NULL, PRIMARY KEY (group_id, realm_id))',
		'CREATE TABLE user_auth_group_perms (group_id INTEGER NOT NULL DEFAULT 0, item_id INTEGER NOT NULL DEFAULT 0, type INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (group_id, item_id, type))',
		"CREATE TABLE user_auth_cache (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL DEFAULT 0, hostname TEXT NOT NULL DEFAULT '', last_update TEXT DEFAULT CURRENT_TIMESTAMP, token TEXT NOT NULL DEFAULT '')",
		"CREATE TABLE user_auth_row_cache (user_id INTEGER NOT NULL DEFAULT 0, class TEXT NOT NULL DEFAULT '', hash TEXT NOT NULL DEFAULT '', total_rows INTEGER NOT NULL DEFAULT 0, time TEXT DEFAULT CURRENT_TIMESTAMP)",
		"CREATE TABLE user_auth_reset_hashes (user_id INTEGER NOT NULL DEFAULT 0, hash TEXT NOT NULL DEFAULT '', expiry TEXT NOT NULL DEFAULT '0000-00-00 00:00:00')",
		"CREATE TABLE user_log (username TEXT NOT NULL DEFAULT '', user_id INTEGER NOT NULL DEFAULT 0, time TEXT NOT NULL DEFAULT '', result INTEGER NOT NULL DEFAULT 0, ip TEXT NOT NULL DEFAULT '')",
		"CREATE TABLE user_auth_filter_layouts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL DEFAULT 0, page TEXT NOT NULL DEFAULT '', name TEXT NOT NULL DEFAULT '', filters TEXT NOT NULL DEFAULT '', is_default INTEGER NOT NULL DEFAULT 0, is_shared INTEGER NOT NULL DEFAULT 0)",
		"CREATE TABLE plugin_config (id INTEGER PRIMARY KEY AUTOINCREMENT, directory TEXT NOT NULL DEFAULT '', name TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 0, author TEXT NOT NULL DEFAULT '', webpage TEXT NOT NULL DEFAULT '', version TEXT NOT NULL DEFAULT '', last_updated TEXT DEFAULT CURRENT_TIMESTAMP)",
		"CREATE TABLE plugin_hooks (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', hook TEXT NOT NULL DEFAULT '', file TEXT NOT NULL DEFAULT '', function TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 0)",
		"CREATE TABLE plugin_realms (id INTEGER PRIMARY KEY AUTOINCREMENT, plugin TEXT NOT NULL DEFAULT '', file TEXT NOT NULL DEFAULT '', display TEXT NOT NULL DEFAULT '')",
		"CREATE TABLE poller (
			id int PRIMARY KEY,
			disabled varchar(2) DEFAULT '',
			name varchar(30) DEFAULT '',
			notes varchar(1024) DEFAULT '',
			status int NOT NULL DEFAULT 0,
			log_level int NOT NULL DEFAULT -1,
			timezone varchar(40) DEFAULT '',
			hostname varchar(100) NOT NULL DEFAULT '',
			dbdefault varchar(20) NOT NULL DEFAULT '',
			dbhost varchar(64) NOT NULL DEFAULT '',
			dbuser varchar(20) NOT NULL DEFAULT '',
			dbpass varchar(64) NOT NULL DEFAULT '',
			dbport int DEFAULT 3306,
			dbretries int DEFAULT 2,
			dbssl varchar(3) DEFAULT '',
			dbsslkey varchar(255) DEFAULT '',
			dbsslcert varchar(255) DEFAULT '',
			dbsslca varchar(255) DEFAULT '',
			dbsslcapath varchar(255) DEFAULT '',
			dbsslverifyservercert varchar(3) DEFAULT 'on',
			total_time double DEFAULT 0,
			max_time double DEFAULT 0,
			min_time double DEFAULT 0,
			avg_time double DEFAULT 0,
			total_polls int DEFAULT 0,
			processes int DEFAULT 2,
			threads int DEFAULT 2,
			sync_interval int DEFAULT 7200,
			devices int NOT NULL DEFAULT 0,
			snmp int DEFAULT 0,
			script int DEFAULT 0,
			server int DEFAULT 0,
			last_update varchar(32) NOT NULL DEFAULT '2026-01-01 00:00:00',
			last_status varchar(32) NOT NULL DEFAULT '2026-01-01 00:00:00',
			last_sync varchar(32) NOT NULL DEFAULT '2026-01-01 00:00:00',
			requires_sync varchar(2) DEFAULT ''
		)",
		'CREATE TABLE time_zone_name (Name TEXT PRIMARY KEY)',
		"CREATE TABLE data_source_purge_temp (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			name_cache TEXT NOT NULL DEFAULT '',
			local_data_id INTEGER NOT NULL DEFAULT 0,
			name TEXT NOT NULL DEFAULT '',
			size INTEGER NOT NULL DEFAULT 0,
			last_mod TEXT NOT NULL DEFAULT '2026-01-01 00:00:00',
			in_cacti INTEGER NOT NULL DEFAULT 0,
			data_template_id INTEGER NOT NULL DEFAULT 0
		)",
		"CREATE TABLE data_source_purge_action (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			name TEXT NOT NULL UNIQUE DEFAULT '',
			local_data_id INTEGER NOT NULL DEFAULT 0,
			action INTEGER NOT NULL DEFAULT 0
		)",
		"CREATE TABLE data_template (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT NOT NULL DEFAULT '', name TEXT NOT NULL DEFAULT '', data_sources INTEGER NOT NULL DEFAULT 0, templates INTEGER NOT NULL DEFAULT 0)",
		"CREATE TABLE data_template_data (id INTEGER PRIMARY KEY AUTOINCREMENT, local_data_template_data_id INTEGER NOT NULL DEFAULT 0, local_data_id INTEGER NOT NULL DEFAULT 0, data_template_id INTEGER NOT NULL DEFAULT 0, data_input_id INTEGER NOT NULL DEFAULT 0, name TEXT NOT NULL DEFAULT '', name_cache TEXT NOT NULL DEFAULT '', data_source_path TEXT DEFAULT '', active TEXT DEFAULT 'on')",
		'CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY AUTOINCREMENT, local_data_id INTEGER NOT NULL DEFAULT 0, data_template_id INTEGER NOT NULL DEFAULT 0)',
		'CREATE TABLE data_local (id INTEGER PRIMARY KEY AUTOINCREMENT, data_template_id INTEGER NOT NULL DEFAULT 0, host_id INTEGER NOT NULL DEFAULT 0)',
		'CREATE TABLE graph_local (id INTEGER PRIMARY KEY AUTOINCREMENT, graph_template_id INTEGER NOT NULL DEFAULT 0, host_id INTEGER NOT NULL DEFAULT 0)',
		"CREATE TABLE graph_templates (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT NOT NULL DEFAULT '', name TEXT NOT NULL DEFAULT '', graphs INTEGER NOT NULL DEFAULT 0)",
		'CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY AUTOINCREMENT, local_graph_id INTEGER NOT NULL DEFAULT 0, graph_template_id INTEGER NOT NULL DEFAULT 0, task_item_id INTEGER NOT NULL DEFAULT 0)',
		"CREATE TABLE host (id INTEGER PRIMARY KEY AUTOINCREMENT, poller_id INTEGER NOT NULL DEFAULT 1, site_id INTEGER NOT NULL DEFAULT 1, host_template_id INTEGER NOT NULL DEFAULT 0, description TEXT NOT NULL DEFAULT '', hostname TEXT DEFAULT '', deleted TEXT NOT NULL DEFAULT '', disabled TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 3, status_options_date TEXT NOT NULL DEFAULT '2026-01-01 00:00:00', last_updated TEXT DEFAULT CURRENT_TIMESTAMP, snmp_options INTEGER NOT NULL DEFAULT 0, snmp_version INTEGER NOT NULL DEFAULT 0, availability_method INTEGER NOT NULL DEFAULT 0)",
		"CREATE TABLE host_value_cache (host_id INTEGER NOT NULL DEFAULT 0, dimension TEXT NOT NULL DEFAULT '', value TEXT NOT NULL DEFAULT '', time_to_live INTEGER NOT NULL DEFAULT -1, last_updated TEXT DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (host_id, dimension))",
		"CREATE TABLE host_template (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', devices INTEGER NOT NULL DEFAULT 0)",
		"CREATE TABLE poller_output_realtime (poller_id TEXT NOT NULL DEFAULT '', time TEXT NOT NULL DEFAULT '2026-01-01 00:00:00')",
		"CREATE TABLE poller_reindex (host_id INTEGER NOT NULL DEFAULT 0, data_query_id INTEGER NOT NULL DEFAULT 0, action INTEGER NOT NULL DEFAULT 0, present INTEGER NOT NULL DEFAULT 1, op TEXT NOT NULL DEFAULT '', assert_value TEXT NOT NULL DEFAULT '', arg1 TEXT NOT NULL DEFAULT '')",
		'CREATE TABLE poller_item (local_data_id INTEGER NOT NULL DEFAULT 0, poller_id INTEGER NOT NULL DEFAULT 1, host_id INTEGER NOT NULL DEFAULT 0)',
		"CREATE TABLE processes (id INTEGER PRIMARY KEY AUTOINCREMENT, pid INTEGER NOT NULL DEFAULT 0, tasktype TEXT NOT NULL DEFAULT '', taskname TEXT NOT NULL DEFAULT '', taskid INTEGER NOT NULL DEFAULT 0, timeout INTEGER DEFAULT 300, started TEXT DEFAULT CURRENT_TIMESTAMP, last_update TEXT NOT NULL DEFAULT '2026-01-01 00:00:00')",
		"CREATE TABLE automation_snmp (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT NOT NULL DEFAULT '', name TEXT NOT NULL DEFAULT '')",
		'CREATE TABLE automation_snmp_items (id INTEGER PRIMARY KEY AUTOINCREMENT, snmp_id INTEGER NOT NULL DEFAULT 0, sequence INTEGER NOT NULL DEFAULT 0)',
		"CREATE TABLE sites (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', devices INTEGER NOT NULL DEFAULT 0)",
		"CREATE TABLE snmp_query (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '')",
		"CREATE TABLE data_input (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '')",
		"CREATE TABLE external_links (id INTEGER PRIMARY KEY AUTOINCREMENT, sortorder INTEGER NOT NULL DEFAULT 0, enabled TEXT DEFAULT 'on', contentfile TEXT NOT NULL DEFAULT '', title TEXT NOT NULL DEFAULT '', style TEXT NOT NULL DEFAULT '', extendedstyle TEXT NOT NULL DEFAULT '', refresh INTEGER DEFAULT NULL)",
	];

	foreach ($schema as $ddl) {
		$pdo->exec($ddl);
	}

	$stmt = $pdo->prepare('INSERT INTO version (cacti) VALUES (?)');
	$stmt->execute([$version]);

	$settings = [
		'auth_method'               => '1',
		'path_cactilog'             => $log,
		'num_rows_table'            => '30',
		'default_theme'             => 'modern',
		'storage_location'          => '0',
		'rrd_archive'               => $rra . '/archive',
		'log_verbosity'             => '2',
		'log_destination'           => '1',
		'i18n_auto_detection'       => '0',
		'i18n_default_language'     => 'en-US',
		'date_format'               => 'Y-m-d H:i:s',
		'phpver_last'               => (string) time(),
		'logrotate_enabled'         => '',
		'secpass_expireaccount'     => '0',
		'secpass_expirepass'        => '0',
		'secpass_2fa_enabled'       => '',
		'admin_user'                => '1',
		'guest_user'                => '0',
		'autocomplete_rows'         => '30',
		'force_https'               => '',
		'maintenance_timeout'       => '300',
		'maintenance_totals_update' => (string) time(),
		// Keep daily log purges out of RRD cleanup. SQLite may lack ordered DELETE support.
		'log_retention_lastrun'     => (string) time(),
		'time_last_change_graph'    => '0',
		'poller_type'               => '1',
		'auth_cache_enabled'        => 'on',
		'cacti_db_version'          => $version,
	];

	$sstmt = $pdo->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');

	foreach ($settings as $k => $v) {
		$sstmt->execute([$k, $v]);
	}

	// User 1: administrator with User Admin (1), Data Collectors (3), Settings / RRDCleaner (15).
	// User 2: collector operator with Data Collectors (3) only, without Settings (15).
	$pdo->exec("INSERT INTO user_auth (id, username, full_name, enabled) VALUES (1, 'admin_user', 'Admin User', 'on')");
	$pdo->exec("INSERT INTO user_auth (id, username, full_name, enabled) VALUES (2, 'collector_operator', 'Collector Operator', 'on')");
	$pdo->exec('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (1, 1), (3, 1), (15, 1), (3, 2)');
	$pdo->exec("INSERT INTO user_auth_group (id, name, description, enabled) VALUES (3, 'Operators', 'Operator Group', 'on')");
	$pdo->exec("INSERT INTO time_zone_name (Name) VALUES ('UTC')");

	$pdo->exec("INSERT INTO poller (id, name, hostname, log_level, timezone, processes, threads, sync_interval, status)
		VALUES (1, 'Main Poller', '127.0.0.1', -1, 'UTC', 1, 1, 7200, 2)");
	$pdo->exec("INSERT INTO poller (id, name, hostname, log_level, timezone, processes, threads, sync_interval, dbdefault, dbhost, dbuser, dbpass, dbport, dbretries, dbssl, dbsslverifyservercert, status)
		VALUES (2, 'Remote 2', '127.0.0.2', -1, 'UTC', 1, 1, 7200, 'cacti_orig', '192.0.2.10', 'orig_user', 'orig_sample_val', 3306, 2, '', 'on', 2)");

	return [
		'root'        => $root,
		'base'        => $base,
		'rra'         => $rra,
		'session_dir' => $sess,
		'db'          => $db,
		'log'         => $log,
		'pdo'         => $pdo,
	];
}

/**
 * Start the built-in PHP web server pointing at the live E2E router.
 *
 * @param  array<string, mixed> $env_data
 * @return array<string, mixed>
 */
function collector_e2e_start_server(array $env_data) : array {
	$port    = collector_e2e_find_free_port();
	$root    = $env_data['root'];
	$router  = __DIR__ . '/fixtures/collector_cleanup_gates_server.php';
	$php_bin = defined('PHP_BINARY') ? PHP_BINARY : 'php';
	$null    = defined('PHP_OS_FAMILY') && PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

	$cmd = [$php_bin, '-S', '127.0.0.1:' . $port, '-t', $root, $router];

	$descriptors = [
		0 => ['pipe', 'r'],
		1 => ['file', $null, 'a'],
		2 => ['file', $null, 'a'],
	];

	$env                          = $_ENV;
	$env['CACTI_E2E_DB']          = $env_data['db'];
	$env['CACTI_E2E_RRA']         = $env_data['rra'];
	$env['CACTI_E2E_SESSION_DIR'] = $env_data['session_dir'];

	$proc = proc_open($cmd, $descriptors, $pipes, $root, $env);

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

			usleep(50000);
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

/**
 * @param array<string, mixed>|null $server
 */
function collector_e2e_stop_server(?array $server) : void {
	if (!is_array($server) || empty($server['proc']) || !is_resource($server['proc'])) {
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
 * Issue a real HTTP request against the built-in PHP server using curl with a
 * persistent cookie jar so PHP session cookies and Symfony CSRF tokens travel
 * over the wire.
 *
 * @param  array<string, mixed>|null                                              $post
 * @return array{status: int, headers: array<string, list<string>>, body: string}
 */
function collector_e2e_http(int $port, string $method, string $path, string $cookie_jar, ?array $post = null) : array {
	$ch = curl_init('http://127.0.0.1:' . $port . $path);

	if ($ch === false) {
		throw new RuntimeException('curl_init failed');
	}

	curl_setopt($ch, CURLOPT_HEADER, true);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
	curl_setopt($ch, CURLOPT_TIMEOUT, 15);
	curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie_jar);
	curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie_jar);
	curl_setopt($ch, CURLOPT_USERAGENT, 'CactiE2eTest/1.0');

	if (strtoupper($method) === 'POST') {
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post ?? []));
	}

	$raw = curl_exec($ch);

	if ($raw === false) {
		$err = curl_error($ch);
		unset($ch);

		throw new RuntimeException('curl failed: ' . $err);
	}

	$status      = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$header_size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	unset($ch);

	$body    = substr($raw, $header_size);
	$headers = [];

	foreach (preg_split('/\r?\n/', trim(substr($raw, 0, $header_size))) as $line) {
		if ($line === '' || str_starts_with($line, 'HTTP/')) {
			continue;
		}

		$pos = strpos($line, ':');

		if ($pos === false) {
			continue;
		}

		$name             = strtolower(trim(substr($line, 0, $pos)));
		$headers[$name][] = trim(substr($line, $pos + 1));
	}

	return ['status' => $status, 'headers' => $headers, 'body' => (string) $body];
}

/**
 * Authenticate a cookie jar as the given Cacti user ID and return its live
 * Symfony CSRF token.
 */
function collector_e2e_login(int $port, int $user_id, string $cookie_jar) : string {
	$resp = collector_e2e_http($port, 'GET', '/cacti/__e2e_login?user_id=' . $user_id, $cookie_jar);

	expect($resp['status'])->toBe(200);

	$payload = json_decode($resp['body'], true, 512, JSON_THROW_ON_ERROR);

	expect($payload['user_id'])->toBe($user_id)
		->and($payload['csrf_token'])->toBeString()->not->toBe('');

	return $payload['csrf_token'];
}

/**
 * Run a CLI PHP command with isolated environment variables and return its exit
 * code, stdout, and stderr.
 *
 * @param  list<string>                                          $cmd
 * @param  array<string, string>                                 $extra_env
 * @return array{exit_code: int, stdout: string, stderr: string}
 */
function collector_e2e_run_cli(array $cmd, string $cwd, array $extra_env = []) : array {
	$descriptors = [
		0 => ['pipe', 'r'],
		1 => ['pipe', 'w'],
		2 => ['pipe', 'w'],
	];

	$env = array_merge($_ENV, $extra_env);

	$proc = proc_open($cmd, $descriptors, $pipes, $cwd, $env);

	if (!is_resource($proc)) {
		throw new RuntimeException('proc_open failed for CLI subprocess');
	}

	fclose($pipes[0]);
	$stdout = (string) stream_get_contents($pipes[1]);
	$stderr = (string) stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$exit_code = proc_close($proc);

	return [
		'exit_code' => $exit_code,
		'stdout'    => $stdout,
		'stderr'    => $stderr,
	];
}

test('user_admin.php and user_group_admin.php reject GET and invalid-token POST for perm_remove, and execute valid POST end-to-end', function () {
	$env    = collector_e2e_create_env();
	$server = null;

	try {
		/** @var PDO $pdo */
		$pdo = $env['pdo'];
		$pdo->exec('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (2, 42, 1)');
		$pdo->exec('INSERT INTO user_auth_group_perms (group_id, item_id, type) VALUES (3, 99, 3)');

		$server     = collector_e2e_start_server($env);
		$cookie_jar = $env['base'] . '/admin.cookies';
		$token      = collector_e2e_login($server['port'], 1, $cookie_jar);

		// 1. user_admin.php GET must return 405 Allow: POST and leave the row intact.
		$get_user = collector_e2e_http(
			$server['port'],
			'GET',
			'/cacti/user_admin.php?action=perm_remove&type=graph&id=42&user_id=2',
			$cookie_jar
		);

		expect($get_user['status'])->toBe(405)
			->and($get_user['headers']['allow'][0] ?? '')->toBe('POST')
			->and((int) $pdo->query('SELECT COUNT(*) FROM user_auth_perms WHERE user_id = 2 AND item_id = 42 AND type = 1')->fetchColumn())->toBe(1);

		// 2. user_admin.php POST with invalid CSRF token must not delete the row.
		$bad_post_user = collector_e2e_http(
			$server['port'],
			'POST',
			'/cacti/user_admin.php?action=perm_remove',
			$cookie_jar,
			[
				'type'         => 'graph',
				'id'           => '42',
				'user_id'      => '2',
				'__csrf_magic' => 'invalid-token',
			]
		);

		expect($bad_post_user['status'])->toBeIn([302, 403])
			->and((int) $pdo->query('SELECT COUNT(*) FROM user_auth_perms WHERE user_id = 2 AND item_id = 42 AND type = 1')->fetchColumn())->toBe(1);

		// Re-establish a fresh session token after csrf_error_callback regenerated the session.
		$token = collector_e2e_login($server['port'], 1, $cookie_jar);

		// 3. user_admin.php POST with valid CSRF token removes the permission row and redirects.
		$good_post_user = collector_e2e_http(
			$server['port'],
			'POST',
			'/cacti/user_admin.php?action=perm_remove',
			$cookie_jar,
			[
				'type'         => 'graph',
				'id'           => '42',
				'user_id'      => '2',
				'__csrf_magic' => $token,
			]
		);

		expect($good_post_user['status'])->toBe(302)
			->and($good_post_user['headers']['location'][0] ?? '')->toBe('user_admin.php?action=user_edit&tab=graph_perms_edit&id=2')
			->and((int) $pdo->query('SELECT COUNT(*) FROM user_auth_perms WHERE user_id = 2 AND item_id = 42 AND type = 1')->fetchColumn())->toBe(0);

		// 4. user_group_admin.php GET must return 405 Allow: POST and leave the group row intact.
		$get_group = collector_e2e_http(
			$server['port'],
			'GET',
			'/cacti/user_group_admin.php?action=perm_remove&type=host&id=99&group_id=3',
			$cookie_jar
		);

		expect($get_group['status'])->toBe(405)
			->and($get_group['headers']['allow'][0] ?? '')->toBe('POST')
			->and((int) $pdo->query('SELECT COUNT(*) FROM user_auth_group_perms WHERE group_id = 3 AND item_id = 99 AND type = 3')->fetchColumn())->toBe(1);

		// 5. user_group_admin.php POST with invalid CSRF token must leave the group row intact.
		$bad_post_group = collector_e2e_http(
			$server['port'],
			'POST',
			'/cacti/user_group_admin.php?action=perm_remove',
			$cookie_jar,
			[
				'type'         => 'host',
				'id'           => '99',
				'group_id'     => '3',
				'__csrf_magic' => 'invalid-token',
			]
		);

		expect($bad_post_group['status'])->toBeIn([302, 403])
			->and((int) $pdo->query('SELECT COUNT(*) FROM user_auth_group_perms WHERE group_id = 3 AND item_id = 99 AND type = 3')->fetchColumn())->toBe(1);

		$token = collector_e2e_login($server['port'], 1, $cookie_jar);

		// 6. user_group_admin.php POST with valid CSRF token removes the group row and redirects.
		$good_post_group = collector_e2e_http(
			$server['port'],
			'POST',
			'/cacti/user_group_admin.php?action=perm_remove',
			$cookie_jar,
			[
				'type'         => 'host',
				'id'           => '99',
				'group_id'     => '3',
				'__csrf_magic' => $token,
			]
		);

		expect($good_post_group['status'])->toBe(302)
			->and($good_post_group['headers']['location'][0] ?? '')->toBe('user_group_admin.php?action=edit&tab=gperms&id=3')
			->and((int) $pdo->query('SELECT COUNT(*) FROM user_auth_group_perms WHERE group_id = 3 AND item_id = 99 AND type = 3')->fetchColumn())->toBe(0);
	} finally {
		collector_e2e_stop_server($server);
		collector_e2e_remove_tree($env['base']);
	}
});

test('pollers.php enforces realm 15 on bulk sync actions, edit form fields, connection test, and saving database settings over live HTTP', function () {
	$env    = collector_e2e_create_env();
	$server = null;

	try {
		/** @var PDO $pdo */
		$pdo    = $env['pdo'];
		$server = collector_e2e_start_server($env);

		$operator_jar = $env['base'] . '/operator.cookies';
		$admin_jar    = $env['base'] . '/admin.cookies';

		$operator_token = collector_e2e_login($server['port'], 2, $operator_jar);
		$admin_token    = collector_e2e_login($server['port'], 1, $admin_jar);

		// 1. Bulk actions dropdown: operator (realm 3 only) does not see Full Sync or Auth Sync; admin (realm 3 + 15) does.
		$op_list    = collector_e2e_http($server['port'], 'GET', '/cacti/pollers.php', $operator_jar);
		$admin_list = collector_e2e_http($server['port'], 'GET', '/cacti/pollers.php', $admin_jar);

		expect($op_list['status'])->toBe(200)
			->and($op_list['body'])->toContain('Clear Statistics')
			->and($op_list['body'])->not->toContain('Full Sync')
			->and($op_list['body'])->not->toContain('Auth Sync')
			->and($op_list['body'])->toContain('</html>')
			->and($op_list['body'])->not->toContain('Fatal error')
			->and($op_list['body'])->not->toContain('PDOException')
			->and($admin_list['status'])->toBe(200)
			->and($admin_list['body'])->toContain('Full Sync')
			->and($admin_list['body'])->toContain('Auth Sync')
			->and($admin_list['body'])->toContain('</html>')
			->and($admin_list['body'])->not->toContain('Fatal error')
			->and($admin_list['body'])->not->toContain('PDOException');

		// 2. Edit form for remote collector id=2: operator does not see remote DB fields or connection test spacer; admin does.
		$op_edit    = collector_e2e_http($server['port'], 'GET', '/cacti/pollers.php?action=edit&id=2', $operator_jar);
		$admin_edit = collector_e2e_http($server['port'], 'GET', '/cacti/pollers.php?action=edit&id=2', $admin_jar);

		expect($op_edit['status'])->toBe(200)
			->and($op_edit['body'])->toContain('sync_interval')
			->and($op_edit['body'])->not->toContain("name='dbhost'")
			->and($op_edit['body'])->not->toContain("name='dbpass'")
			->and($op_edit['body'])->not->toContain("id='row_spacertest'")
			->and($op_edit['body'])->toContain('</html>')
			->and($op_edit['body'])->not->toContain('Fatal error')
			->and($op_edit['body'])->not->toContain('PDOException')
			->and($admin_edit['status'])->toBe(200)
			->and($admin_edit['body'])->toContain("name='dbhost'")
			->and($admin_edit['body'])->toContain("name='dbuser'")
			->and($admin_edit['body'])->toContain("id='row_spacertest'")
			->and($admin_edit['body'])->toContain('</html>')
			->and($admin_edit['body'])->not->toContain('Fatal error')
			->and($admin_edit['body'])->not->toContain('PDOException');

		// 3. Connection test (action=ping): ignored without realm 15, executed with realm 15.
		$op_ping    = collector_e2e_http($server['port'], 'GET', '/cacti/pollers.php?action=ping', $operator_jar);
		$admin_ping = collector_e2e_http($server['port'], 'GET', '/cacti/pollers.php?action=ping', $admin_jar);

		expect($op_ping['status'])->toBe(200)
			->and(trim($op_ping['body']))->toBe('')
			->and($admin_ping['status'])->toBe(200)
			->and($admin_ping['body'])->toContain('ERROR: DB Connection Column dbhost Missing');

		// 4. Saving collector id=2 without realm 15 updates general fields but preserves existing DB settings.
		$op_save = collector_e2e_http(
			$server['port'],
			'POST',
			'/cacti/pollers.php?action=save',
			$operator_jar,
			[
				'save_component_poller' => '1',
				'id'                    => '2',
				'name'                  => 'Remote Operator Edit',
				'hostname'              => '127.0.0.3',
				'log_level'             => '-1',
				'timezone'              => 'UTC',
				'notes'                 => 'operator note',
				'processes'             => '2',
				'threads'               => '1',
				'sync_interval'         => '3600',
				'dbdefault'             => 'injected_db',
				'dbhost'                => '198.51.100.99',
				'dbuser'                => 'injected_user',
				'dbpass'                => 'injected_val',
				'dbport'                => '3307',
				'dbretries'             => '5',
				'__csrf_magic'          => $operator_token,
			]
		);

		expect($op_save['status'])->toBe(302)
			->and($op_save['headers']['location'][0] ?? '')->toBe('pollers.php?action=edit&id=2');

		$row_after_op = $pdo->query('SELECT name, hostname, sync_interval, dbdefault, dbhost, dbuser, dbpass, dbport FROM poller WHERE id = 2')->fetch();

		expect($row_after_op['name'])->toBe('Remote Operator Edit')
			->and($row_after_op['hostname'])->toBe('127.0.0.3')
			->and((int) $row_after_op['sync_interval'])->toBe(3600)
			->and($row_after_op['dbdefault'])->toBe('cacti_orig')
			->and($row_after_op['dbhost'])->toBe('192.0.2.10')
			->and($row_after_op['dbuser'])->toBe('orig_user')
			->and($row_after_op['dbpass'])->toBe('orig_sample_val')
			->and((int) $row_after_op['dbport'])->toBe(3306);

		// 5. Saving collector id=2 WITH realm 15 updates the remote database settings.
		$admin_save = collector_e2e_http(
			$server['port'],
			'POST',
			'/cacti/pollers.php?action=save',
			$admin_jar,
			[
				'save_component_poller' => '1',
				'id'                    => '2',
				'name'                  => 'Remote Admin Edit',
				'hostname'              => '127.0.0.4',
				'log_level'             => '-1',
				'timezone'              => 'UTC',
				'notes'                 => 'admin note',
				'processes'             => '2',
				'threads'               => '2',
				'sync_interval'         => '1800',
				'dbdefault'             => 'cacti_new',
				'dbhost'                => '198.51.100.20',
				'dbuser'                => 'admin_db_user',
				'dbpass'                => 'updated_sample_val',
				'dbport'                => '3307',
				'dbretries'             => '3',
				'dbssl'                 => 'on',
				'dbsslkey'              => '',
				'dbsslcert'             => '',
				'dbsslca'               => '',
				'dbsslcapath'           => '',
				'dbsslverifyservercert' => 'on',
				'__csrf_magic'          => $admin_token,
			]
		);

		expect($admin_save['status'])->toBe(302)
			->and($admin_save['headers']['location'][0] ?? '')->toBe('pollers.php?action=edit&id=2');

		$row_after_admin = $pdo->query('SELECT name, hostname, dbdefault, dbhost, dbuser, dbport, dbssl FROM poller WHERE id = 2')->fetch();

		expect($row_after_admin['name'])->toBe('Remote Admin Edit')
			->and($row_after_admin['hostname'])->toBe('127.0.0.4')
			->and($row_after_admin['dbdefault'])->toBe('cacti_new')
			->and($row_after_admin['dbhost'])->toBe('198.51.100.20')
			->and($row_after_admin['dbuser'])->toBe('admin_db_user')
			->and((int) $row_after_admin['dbport'])->toBe(3307)
			->and($row_after_admin['dbssl'])->toBe('on');

		// 6. Full Sync (4) and Auth Sync (6) bulk actions are refused without realm 15 with Permission Denied.
		foreach ([4, 6] as $sync_action) {
			$sync_resp = collector_e2e_http(
				$server['port'],
				'POST',
				'/cacti/pollers.php?action=actions',
				$operator_jar,
				[
					'selected_items' => serialize([2]),
					'drp_action'     => (string) $sync_action,
					'__csrf_magic'   => $operator_token,
				]
			);

			expect($sync_resp['status'])->toBe(302)
				->and($sync_resp['headers']['location'][0] ?? '')->toBe('pollers.php');

			$msg_resp = collector_e2e_http($server['port'], 'GET', '/cacti/__e2e_messages', $operator_jar);
			$messages = json_decode($msg_resp['body'], true, 512, JSON_THROW_ON_ERROR);

			expect($messages)->toHaveKey('poller_sync_permission')
				->and($messages['poller_sync_permission']['message'])->toBe('Permission Denied');
		}
	} finally {
		collector_e2e_stop_server($server);
		collector_e2e_remove_tree($env['base']);
	}
});

test('maintenance keeps a queued file used through a differently named link', function () {
	$env = collector_e2e_create_env();

	try {
		$pdo = $env['pdo'];
		$rra = $env['rra'];
		file_put_contents($rra . '/free.rrd', 'unused');
		file_put_contents($rra . '/keep.rrd', 'live');
		$pdo->exec("INSERT INTO data_source_purge_action (name, local_data_id, action) VALUES ('keep.rrd', 0, 1), ('free.rrd', 0, 1)");

		// A Data Source starts using the file after it has been queued.
		symlink($rra . '/keep.rrd', $rra . '/sensor.rrd');
		$pdo->exec("INSERT INTO data_template_data (local_data_id, data_source_path) VALUES (42, '<path_rra>/sensor.rrd')");
		$cli = collector_e2e_run_cli(
			[PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/fixtures/collector_cleanup_gates_server.php', $env['root'] . '/poller_maintenance.php', '--debug'],
			$env['root'],
			['CACTI_E2E_DB' => $env['db'], 'CACTI_E2E_RRA' => $rra]
		);

		expect($cli['exit_code'])->toBe(0, $cli['stderr'])
			->and(file_exists($rra . '/keep.rrd'))->toBeTrue()
			->and(file_exists($rra . '/free.rrd'))->toBeFalse()
			->and((int) $pdo->query('SELECT COUNT(*) FROM data_source_purge_action')->fetchColumn())->toBe(0);
	} finally {
		collector_e2e_remove_tree($env['base']);
	}
});

test('rrdcleaner.php POST-gates bulk queue actions over HTTP and poller_maintenance.php enforces local RRD path containment end-to-end', function () {
	$env    = collector_e2e_create_env();
	$server = null;

	try {
		/** @var PDO $pdo */
		$pdo  = $env['pdo'];
		$rra  = $env['rra'];
		$base = $env['base'];

		// Create real RRD files inside RRA and decoy files outside RRA, plus a symlink escaping RRA.
		file_put_contents($rra . '/delete_me.rrd', 'inside-delete');
		file_put_contents($rra . '/placeholder_delete.rrd', 'inside-placeholder');
		file_put_contents($rra . '/archive_me.rrd', 'inside-archive');
		file_put_contents($base . '/outside_traversal.rrd', 'outside-traversal');
		file_put_contents($base . '/outside_symlink.rrd', 'outside-symlink');
		symlink($base, $rra . '/escape_link');

		// Seed rrdcleaner temp table with delete_me.rrd (in_cacti=0).
		$pdo->exec("INSERT INTO data_source_purge_temp (name_cache, local_data_id, name, size, last_mod, in_cacti, data_template_id)
			VALUES ('Unused Delete', 0, 'delete_me.rrd', 4096, '2026-01-01 00:00:00', 0, 0)");

		$server     = collector_e2e_start_server($env);
		$cookie_jar = $env['base'] . '/rrd.cookies';
		$token      = collector_e2e_login($server['port'], 1, $cookie_jar);

		// 1. Page buttons must post remall/arcall/rescan with csrfMagicToken instead of GET navigation.
		$page = collector_e2e_http($server['port'], 'GET', '/cacti/rrdcleaner.php', $cookie_jar);

		expect($page['status'])->toBe(200)
			->and($page['body'])->toContain("postUrl({ url: 'rrdcleaner.php?action=remall&raction=1&clear=1'")
			->and($page['body'])->toContain("postUrl({ url: 'rrdcleaner.php?action=arcall&raction=3&clear=1'")
			->and($page['body'])->toContain('__csrf_magic: csrfMagicToken')
			->and($page['body'])->toContain("postUrl({ url: 'rrdcleaner.php?action=rescan' }, { __csrf_magic: csrfMagicToken })")
			->and($page['body'])->not->toContain("loadUrl({ url: 'rrdcleaner.php?action=rescan")
			->and($page['body'])->toContain('</html>')
			->and($page['body'])->not->toContain('Fatal error')
			->and($page['body'])->not->toContain('PDOException');

		// Steps 4 and 5 send the request of each button as the page wrote it, so a button
		// that names the other action shows in what happens to the files in step 7.
		preg_match_all("/postUrl\(\{ url: '(rrdcleaner\.php\?action=(remall|arcall)&[^']*)'/", $page['body'], $sent);
		$button = array_combine($sent[2], $sent[1]);

		expect(array_keys($button))->toEqualCanonicalizing(['remall', 'arcall']);

		// 2. GET remall, arcall, rescan and restart must return 405 Allow: POST and leave queue and inventory untouched.
		foreach (['remall&raction=1', 'arcall&raction=3', 'rescan', 'restart'] as $query) {
			$get_resp = collector_e2e_http($server['port'], 'GET', '/cacti/rrdcleaner.php?action=' . $query . '&clear=1', $cookie_jar);

			expect($get_resp['status'])->toBe(405)
				->and($get_resp['headers']['allow'][0] ?? '')->toBe('POST')
				->and((int) $pdo->query('SELECT COUNT(*) FROM data_source_purge_action')->fetchColumn())->toBe(0)
				->and((int) $pdo->query('SELECT COUNT(*) FROM data_source_purge_temp WHERE in_cacti = 0')->fetchColumn())->toBe(1);
		}

		// 3. POST remall with invalid CSRF token must leave queue untouched.
		$bad_post = collector_e2e_http(
			$server['port'],
			'POST',
			'/cacti/rrdcleaner.php?action=remall&raction=1&clear=1',
			$cookie_jar,
			['__csrf_magic' => 'invalid-token']
		);

		expect($bad_post['status'])->toBeIn([302, 403])
			->and((int) $pdo->query('SELECT COUNT(*) FROM data_source_purge_action')->fetchColumn())->toBe(0);

		$token = collector_e2e_login($server['port'], 1, $cookie_jar);

		// 4. The Delete All request with valid CSRF token queues delete_me.rrd (action=1) and clears purge_temp.
		$post_remall = collector_e2e_http(
			$server['port'],
			'POST',
			'/cacti/' . $button['remall'],
			$cookie_jar,
			['__csrf_magic' => $token]
		);

		expect($post_remall['status'])->toBe(200)
			->and($post_remall['body'])->toContain('</html>')
			->and($post_remall['body'])->not->toContain('Fatal error')
			->and($post_remall['body'])->not->toContain('PDOException')
			->and((int) $pdo->query('SELECT COUNT(*) FROM data_source_purge_temp WHERE in_cacti = 0')->fetchColumn())->toBe(0)
			->and((int) $pdo->query("SELECT action FROM data_source_purge_action WHERE name = 'delete_me.rrd'")->fetchColumn())->toBe(1);

		// 5. Seed archive_me.rrd and queue it with the Archive All request (action=3).
		$pdo->exec("INSERT INTO data_source_purge_temp (name_cache, local_data_id, name, size, last_mod, in_cacti, data_template_id)
			VALUES ('Unused Archive', 0, 'archive_me.rrd', 4096, '2026-01-01 00:00:00', 0, 0)");

		$post_arcall = collector_e2e_http(
			$server['port'],
			'POST',
			'/cacti/' . $button['arcall'],
			$cookie_jar,
			['__csrf_magic' => $token]
		);

		expect($post_arcall['status'])->toBe(200)
			->and($post_arcall['body'])->toContain('</html>')
			->and($post_arcall['body'])->not->toContain('Fatal error')
			->and($post_arcall['body'])->not->toContain('PDOException')
			->and((int) $pdo->query("SELECT action FROM data_source_purge_action WHERE name = 'archive_me.rrd'")->fetchColumn())->toBe(3);

		// 5b. POST rescan with a valid token, sent as the Rescan button sends it, is not refused and draws the page.
		$post_rescan = collector_e2e_http($server['port'], 'POST', '/cacti/rrdcleaner.php', $cookie_jar, ['action' => 'rescan', '__csrf_magic' => $token]);

		expect($post_rescan['status'])->not->toBeIn([403, 405])
			->and($post_rescan['body'])->toContain('</html>')
			->and($post_rescan['body'])->not->toContain('Fatal error');

		// 6. Also queue a <path_rra> entry and three out-of-root attack entries directly in data_source_purge_action.
		$pdo->exec("INSERT INTO data_source_purge_action (name, local_data_id, action) VALUES
			('<path_rra>/placeholder_delete.rrd', 0, 1),
			('../outside_traversal.rrd', 0, 1),
			('escape_link/outside_symlink.rrd', 0, 1),
			('<path_cacti>/README.md', 0, 1)");

		// 7. Run the real poller_maintenance.php CLI subprocess against the same SQLite DB and RRA dir.
		$php_bin = defined('PHP_BINARY') ? PHP_BINARY : 'php';
		$fixture = __DIR__ . '/fixtures/collector_cleanup_gates_server.php';
		$cli     = collector_e2e_run_cli(
			[$php_bin, '-d', 'auto_prepend_file=' . $fixture, $env['root'] . '/poller_maintenance.php', '--debug'],
			$env['root'],
			[
				'CACTI_E2E_DB'  => $env['db'],
				'CACTI_E2E_RRA' => $rra,
			]
		);

		expect($cli['exit_code'])->toBe(0, "poller_maintenance.php failed:\nSTDOUT:\n" . $cli['stdout'] . "\nSTDERR:\n" . $cli['stderr']);

		// In-root files were deleted/archived; out-of-root files survived; queue is fully drained.
		expect(file_exists($rra . '/delete_me.rrd'))->toBeFalse()
			->and(file_exists($rra . '/placeholder_delete.rrd'))->toBeFalse()
			->and(file_exists($rra . '/archive_me.rrd'))->toBeFalse()
			->and(file_exists($rra . '/archive/archive_me.rrd'))->toBeTrue()
			->and(file_exists($rra . '/archive/delete_me.rrd'))->toBeFalse()
			->and(file_exists($base . '/outside_traversal.rrd'))->toBeTrue()
			->and(file_exists($base . '/outside_symlink.rrd'))->toBeTrue()
			->and(file_exists($env['root'] . '/README.md'))->toBeTrue()
			->and((int) $pdo->query('SELECT COUNT(*) FROM data_source_purge_action')->fetchColumn())->toBe(0);

		$log_contents = (string) file_get_contents($env['log']);

		expect($log_contents)->toContain('WARNING: RRDfile Maintenance skipped "..\/outside_traversal.rrd"')
			->and($log_contents)->toContain('WARNING: RRDfile Maintenance skipped "escape_link\/outside_symlink.rrd"')
			->and($log_contents)->toContain('WARNING: RRDfile Maintenance skipped "<path_cacti>\/README.md"');
	} finally {
		collector_e2e_stop_server($server);
		collector_e2e_remove_tree($env['base']);
	}
});

test('poller_maintenance.php proxy mode filters unsafe RRDproxy names and drains the SQLite queue via CLI subprocess', function () {
	$env = collector_e2e_create_env();

	try {
		/** @var PDO $pdo */
		$pdo = $env['pdo'];
		$pdo->exec("UPDATE settings SET value = '1' WHERE name = 'storage_location'");

		$insert = $pdo->prepare('INSERT INTO data_source_purge_action (name, local_data_id, action) VALUES (?, ?, ?)');
		$cases  = [
			['plain.rrd', 1, 1],
			['sub/with space.rrd', 2, 3],
			['../outside/other.rrd', 3, 1],
			['sub/./kept.rrd', 4, 3],
			["plain.rrd\nunlink sub/kept.rrd", 5, 1],
			['', 6, 3],
			['sub\\..\\other.rrd', 7, 1],
		];

		foreach ($cases as $row) {
			$insert->execute($row);
		}

		$php_bin = defined('PHP_BINARY') ? PHP_BINARY : 'php';
		$fixture = __DIR__ . '/fixtures/collector_cleanup_gates_proxy.php';
		$cli     = collector_e2e_run_cli(
			[$php_bin, $fixture],
			$env['root'],
			[
				'CACTI_E2E_DB'  => $env['db'],
				'CACTI_E2E_RRA' => $env['rra'],
			]
		);

		expect($cli['exit_code'])->toBe(0, $cli['stderr']);

		$result = json_decode($cli['stdout'], true, 512, JSON_THROW_ON_ERROR);

		expect($result['commands'])->toBe(["unlink 'plain.rrd'", "archive 'sub/with space.rrd'"])
			->and($result['removed'])->toBe([1, 2])
			->and($result['purged'])->toBe(1)
			->and($result['archived'])->toBe(1)
			->and($result['remaining'])->toBe(0)
			->and(count($result['logs']))->toBe(5);

		foreach ($result['logs'] as $line) {
			expect(preg_match('/[\x00-\x1f]/', $line))->toBe(0);
		}
	} finally {
		collector_e2e_remove_tree($env['base']);
	}
});

test('lib/functions.php Windows argument escaping strips embedded quotes and doubles trailing backslashes in a CLI subprocess', function () {
	$root    = dirname(__DIR__, 2);
	$php_bin = defined('PHP_BINARY') ? PHP_BINARY : 'php';
	$fixture = __DIR__ . '/fixtures/collector_cleanup_gates_server.php';
	$slash   = chr(92);

	$cli = collector_e2e_run_cli([$php_bin, $fixture, 'win32-escape'], $root);

	expect($cli['exit_code'])->toBe(0, $cli['stderr']);

	$result = json_decode($cli['stdout'], true, 512, JSON_THROW_ON_ERROR);

	expect($result['words'])->toBe('"two words"')
		->and($result['quotes'])->toBe('"a&bc"')
		->and($result['percent'])->toBe('"%5.2lf %%"')
		->and($result['empty'])->toBe('""')
		->and($result['trailing'])->toBe('"C:' . $slash . 'data' . $slash . $slash . '"')
		->and($result['trailing_two'])->toBe('"share' . str_repeat($slash, 4) . '"')
		->and($result['inner'])->toBe('"C:' . $slash . 'data' . $slash . 'file"')
		->and($result['unquoted'])->toBe('plain' . $slash)
		->and($result['cmd_quotes'])->toBe('"abc"')
		->and($result['cmd_trailing'])->toBe('"host' . $slash . $slash . '"')
		->and($result['cmd_unquoted'])->toBe('host' . $slash)
		->and($result['cmd_strip'])->toBe('"hostPATH"');
});
