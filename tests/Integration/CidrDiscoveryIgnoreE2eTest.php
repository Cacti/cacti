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
 * Live HTTP + file-backed SQLite + CLI subprocess E2E tests for CIDR discovery
 * ignore lists and client-address proxy matching.
 *
 * Each test provisions an isolated temporary directory holding a file-backed
 * SQLite database, a Cacti log file, and a PHP session directory, starts
 * `php -S` with tests/Fixtures/Integration/cidr_discovery_ignore_server.php
 * serving the unmodified automation_networks.php entry point, submits real
 * HTTP requests with CSRF tokens and cookies, and then executes a separate
 * PHP subprocess against the same persisted SQLite file to run the real
 * lib/api_automation.php and lib/client_address.php matchers.
 */

function cidr_e2e_pick_port() : int {
	$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

	if ($socket === false) {
		throw new RuntimeException('Unable to allocate a local port: ' . $errstr);
	}

	$name = stream_socket_get_name($socket, false);
	fclose($socket);

	if ($name === false || !preg_match('/:(\d+)$/', $name, $matches)) {
		throw new RuntimeException('Unable to parse allocated port');
	}

	return (int) $matches[1];
}

/**
 * Create an isolated temporary workspace with a seeded SQLite database.
 *
 * @return array{dir: string, db: string, log: string, sessions: string, cookies: string, stderr: string}
 */
function cidr_e2e_setup_workspace() : array {
	$root = dirname(__DIR__, 2);
	$dir  = sys_get_temp_dir() . '/cacti-cidr-e2e-' . bin2hex(random_bytes(8));

	if (!mkdir($dir, 0700, true) || !mkdir($dir . '/sessions', 0700, true)) {
		throw new RuntimeException('Unable to create temporary E2E workspace');
	}

	$dbPath      = $dir . '/cacti.sqlite';
	$logPath     = $dir . '/cacti.log';
	$cookiePath  = $dir . '/cookies.txt';
	$stderrPath  = $dir . '/server-stderr.log';
	$versionFile = $root . '/include/cacti_version';
	$version     = trim((string) file_get_contents($versionFile));

	touch($logPath);

	$pdo = new PDO('sqlite:' . $dbPath);
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

	$pdo->exec('CREATE TABLE version (cacti TEXT NOT NULL)');
	$stmt = $pdo->prepare('INSERT INTO version (cacti) VALUES (?)');
	$stmt->execute([$version]);

	$pdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT "")');
	$settingsStmt = $pdo->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');

	foreach ([
		['auth_method', '2'],
		['path_cactilog', $logPath],
		['log_verbosity', '3'],
		['selective_debug', ''],
		['default_theme', 'modern'],
		['default_poller', '1'],
		['default_site', '0'],
		['ping_method', '1'],
		['ping_port', '23'],
		['ping_timeout', '400'],
		['ping_retries', '1'],
		['force_https', ''],
		['secpass_2fa_enabled', ''],
		['cacti_lockout_status', ''],
		['guest_user', '0'],
		['user_template', '0'],
		['auth_cache_enabled', ''],
		['i18n_auto_detection', '0'],
		['i18n_default_language', 'en-US'],
		['proxy_alert', date('Y-m-d')],
		['num_rows_table', '30'],
		['hide_form_description', ''],
	] as [$name, $value]) {
		$settingsStmt->execute([$name, $value]);
	}

	$pdo->exec('CREATE TABLE settings_user (user_id INTEGER NOT NULL, name TEXT NOT NULL, value TEXT NOT NULL DEFAULT "", PRIMARY KEY (user_id, name))');
	$pdo->exec('CREATE TABLE plugin_config (id INTEGER PRIMARY KEY AUTOINCREMENT, directory TEXT NOT NULL DEFAULT "", name TEXT NOT NULL DEFAULT "", status INTEGER NOT NULL DEFAULT 0, author TEXT NOT NULL DEFAULT "", webpage TEXT NOT NULL DEFAULT "", version TEXT NOT NULL DEFAULT "")');
	$pdo->exec('CREATE TABLE plugin_hooks (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT "", hook TEXT NOT NULL DEFAULT "", file TEXT NOT NULL DEFAULT "", function TEXT NOT NULL DEFAULT "", status INTEGER NOT NULL DEFAULT 0)');
	$pdo->exec('CREATE TABLE plugin_realms (id INTEGER PRIMARY KEY AUTOINCREMENT, plugin TEXT NOT NULL DEFAULT "", file TEXT NOT NULL DEFAULT "", display TEXT NOT NULL DEFAULT "")');

	$pdo->exec('CREATE TABLE user_auth (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		username TEXT NOT NULL DEFAULT "",
		password TEXT NOT NULL DEFAULT "",
		realm INTEGER NOT NULL DEFAULT 0,
		full_name TEXT DEFAULT "",
		email_address TEXT DEFAULT "",
		must_change_password TEXT DEFAULT "",
		password_change TEXT DEFAULT "on",
		show_tree TEXT DEFAULT "on",
		show_list TEXT DEFAULT "on",
		show_preview TEXT NOT NULL DEFAULT "on",
		graph_settings TEXT DEFAULT "on",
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
	$pdo->exec("INSERT INTO user_auth (id, username, realm, full_name, enabled, locked) VALUES (1, 'admin', 2, 'Administrator', 'on', '')");

	$pdo->exec('CREATE TABLE user_auth_realm (realm_id INTEGER NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (realm_id, user_id))');
	$pdo->exec('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (23, 1)');
	$pdo->exec('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (8, 1)');

	$pdo->exec('CREATE TABLE user_auth_group (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		name TEXT NOT NULL DEFAULT "",
		description TEXT NOT NULL DEFAULT "",
		graph_settings TEXT DEFAULT NULL,
		login_opts INTEGER NOT NULL DEFAULT 1,
		show_tree TEXT DEFAULT "on",
		show_list TEXT DEFAULT "on",
		show_preview TEXT NOT NULL DEFAULT "on",
		policy_graphs INTEGER NOT NULL DEFAULT 1,
		policy_trees INTEGER NOT NULL DEFAULT 1,
		policy_hosts INTEGER NOT NULL DEFAULT 1,
		policy_graph_templates INTEGER NOT NULL DEFAULT 1,
		enabled TEXT NOT NULL DEFAULT "on",
		auto_assignments TEXT DEFAULT NULL
	)');
	$pdo->exec('CREATE TABLE user_auth_group_members (group_id INTEGER NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (group_id, user_id))');
	$pdo->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER NOT NULL, realm_id INTEGER NOT NULL, PRIMARY KEY (group_id, realm_id))');
	$pdo->exec('CREATE TABLE user_log (username TEXT NOT NULL DEFAULT "", user_id INTEGER NOT NULL DEFAULT 0, time TEXT NOT NULL DEFAULT "", result INTEGER NOT NULL DEFAULT 0, ip TEXT NOT NULL DEFAULT "")');

	$pdo->exec('CREATE TABLE poller (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT "", disabled TEXT NOT NULL DEFAULT "", timezone TEXT NOT NULL DEFAULT "")');
	$pdo->exec("INSERT INTO poller (id, name, disabled, timezone) VALUES (1, 'Main Poller', '', '')");

	$pdo->exec('CREATE TABLE sites (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT "")');
	$pdo->exec("INSERT INTO sites (id, name) VALUES (1, 'Primary Site')");

	$pdo->exec('CREATE TABLE automation_snmp (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT "")');
	$pdo->exec("INSERT INTO automation_snmp (id, name) VALUES (1, 'Default SNMP')");

	$pdo->exec('CREATE TABLE external_links (
		id integer PRIMARY KEY AUTOINCREMENT,
		sortorder integer NOT NULL DEFAULT 0,
		enabled text DEFAULT "on",
		contentfile text NOT NULL DEFAULT "",
		title text NOT NULL DEFAULT "",
		style text NOT NULL DEFAULT "",
		extendedstyle text NOT NULL DEFAULT "",
		refresh integer DEFAULT NULL
	)');

	$pdo->exec('CREATE TABLE automation_networks (
		id integer PRIMARY KEY AUTOINCREMENT,
		hash text NOT NULL DEFAULT "",
		poller_id integer DEFAULT 1,
		site_id integer DEFAULT 1,
		name text NOT NULL DEFAULT "",
		subnet_range text NOT NULL DEFAULT "",
		ignore_ips text NOT NULL DEFAULT "",
		dns_servers text NOT NULL DEFAULT "",
		enabled text DEFAULT "",
		notification_enabled text DEFAULT "",
		notification_email text DEFAULT "",
		notification_fromname text DEFAULT "",
		notification_fromemail text DEFAULT "",
		snmp_id integer DEFAULT NULL,
		enable_netbios text DEFAULT "",
		add_to_cacti text DEFAULT "",
		same_sysname text DEFAULT "",
		total_ips integer DEFAULT 0,
		up_hosts integer NOT NULL DEFAULT 0,
		snmp_hosts integer NOT NULL DEFAULT 0,
		ping_method integer NOT NULL DEFAULT 0,
		ping_port integer NOT NULL DEFAULT 0,
		ping_timeout integer NOT NULL DEFAULT 0,
		ping_retries integer DEFAULT 0,
		sched_type integer NOT NULL DEFAULT 0,
		threads integer DEFAULT 2,
		run_limit integer DEFAULT 0,
		start_at text DEFAULT NULL,
		next_start text NOT NULL DEFAULT "0000-00-00 00:00:00",
		recur_every integer DEFAULT 1,
		day_of_week text DEFAULT NULL,
		month text DEFAULT NULL,
		day_of_month text DEFAULT NULL,
		monthly_week text DEFAULT NULL,
		monthly_day text DEFAULT NULL,
		last_runtime double NOT NULL DEFAULT 0,
		last_started text NOT NULL DEFAULT "0000-00-00 00:00:00",
		last_status text NOT NULL DEFAULT "",
		rerun_data_queries text DEFAULT NULL
	)');

	$pdo->exec('CREATE TABLE automation_ips (
		ip_address TEXT PRIMARY KEY,
		hostname TEXT DEFAULT NULL,
		network_id INTEGER DEFAULT NULL,
		pid INTEGER DEFAULT NULL,
		status INTEGER DEFAULT NULL,
		thread INTEGER DEFAULT NULL
	)');

	$pdo->exec('CREATE TABLE automation_processes (
		pid INTEGER NOT NULL DEFAULT 0,
		poller_id INTEGER NOT NULL DEFAULT 1,
		network_id INTEGER NOT NULL DEFAULT 0,
		task TEXT NOT NULL DEFAULT "",
		status TEXT NOT NULL DEFAULT "",
		command TEXT NOT NULL DEFAULT "",
		up_hosts INTEGER NOT NULL DEFAULT 0,
		snmp_hosts INTEGER NOT NULL DEFAULT 0
	)');

	$pdo->exec('CREATE TABLE automation_devices (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		network_id INTEGER NOT NULL DEFAULT 0,
		hostname TEXT NOT NULL DEFAULT "",
		ip TEXT NOT NULL DEFAULT ""
	)');

	return [
		'dir'      => $dir,
		'db'       => $dbPath,
		'log'      => $logPath,
		'sessions' => $dir . '/sessions',
		'cookies'  => $cookiePath,
		'stderr'   => $stderrPath,
	];
}

function cidr_e2e_cleanup_workspace(string $dir) : void {
	if (!is_dir($dir)) {
		return;
	}

	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ($iterator as $item) {
		if ($item->isDir()) {
			@rmdir($item->getPathname());
		} else {
			@unlink($item->getPathname());
		}
	}

	@rmdir($dir);
}

/**
 * Start the PHP built-in HTTP server serving real automation_networks.php.
 *
 * @param  array<string, string>            $workspace
 * @param  array<string, string>            $extraEnv
 * @return array{proc: resource, port: int}
 */
function cidr_e2e_start_server(array $workspace, array $extraEnv = []) : array {
	$root   = dirname(__DIR__, 2);
	$port   = cidr_e2e_pick_port();
	$router = dirname(__DIR__) . '/Fixtures/Integration/cidr_discovery_ignore_server.php';

	$command = [
		PHP_BINARY,
		'-d', 'session.save_path=' . $workspace['sessions'],
		'-d', 'display_errors=1',
		'-S', '127.0.0.1:' . $port,
		$router,
	];

	$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

	$descriptors = [
		0 => ['file', $null, 'r'],
		1 => ['file', $null, 'w'],
		2 => ['file', $workspace['stderr'], 'a'],
	];

	$env = array_merge($_ENV ?: [], [
		'PATH'                  => getenv('PATH') ?: '/usr/bin:/bin',
		'CACTI_E2E_SQLITE_PATH' => $workspace['db'],
	], $extraEnv);

	$proc = proc_open($command, $descriptors, $pipes, $root, $env);

	if (!is_resource($proc)) {
		throw new RuntimeException('Failed to start php -S');
	}

	$deadline = microtime(true) + 5.0;
	set_error_handler(static function () : bool {
		return true;
	});

	try {
		while (microtime(true) < $deadline) {
			$probe = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.2);

			if ($probe !== false) {
				fclose($probe);

				return ['proc' => $proc, 'port' => $port];
			}

			$status = proc_get_status($proc);

			if (!$status['running']) {
				break;
			}

			usleep(25_000);
		}
	} finally {
		restore_error_handler();
	}

	cidr_e2e_stop_server($proc);

	$stderr = is_file($workspace['stderr']) ? trim((string) file_get_contents($workspace['stderr'])) : '';

	throw new RuntimeException('php -S did not start on port ' . $port . ($stderr !== '' ? ': ' . $stderr : ''));
}

function cidr_e2e_stop_server(mixed $proc) : void {
	if (!is_resource($proc)) {
		return;
	}

	proc_terminate($proc);
	$deadline = microtime(true) + 2.0;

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
 * Send a real HTTP GET or POST request to the live server.
 *
 * @param  array<string, string>                                           $headers
 * @param  array<string, string>|null                                      $postFields
 * @return array{status: int, location: string, body: string, raw: string}
 */
function cidr_e2e_http_request(int $port, string $path, string $cookieJar, ?array $postFields = null, array $headers = []) : array {
	$ch = curl_init('http://127.0.0.1:' . $port . $path);

	$options = [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HEADER         => true,
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_TIMEOUT        => 10,
		CURLOPT_COOKIEJAR      => $cookieJar,
		CURLOPT_COOKIEFILE     => $cookieJar,
		CURLOPT_USERAGENT      => 'CactiE2ETest/1.0',
	];

	if ($headers !== []) {
		$headerLines = [];

		foreach ($headers as $name => $value) {
			$headerLines[] = $name . ': ' . $value;
		}

		$options[CURLOPT_HTTPHEADER] = $headerLines;
	}

	if ($postFields !== null) {
		$options[CURLOPT_POST]       = true;
		$options[CURLOPT_POSTFIELDS] = http_build_query($postFields);
	}

	curl_setopt_array($ch, $options);
	$raw = curl_exec($ch);

	if ($raw === false) {
		$error = curl_error($ch);
		curl_close($ch);

		throw new RuntimeException('HTTP request failed: ' . $error);
	}

	$status     = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	$headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	curl_close($ch);

	$rawHeaders = substr((string) $raw, 0, $headerSize);
	$body       = substr((string) $raw, $headerSize);
	$location   = '';

	foreach (preg_split('/\r?\n/', trim($rawHeaders)) as $line) {
		if (stripos($line, 'Location:') === 0) {
			$location = trim(substr($line, strlen('Location:')));
		}
	}

	return [
		'status'   => $status,
		'location' => $location,
		'body'     => $body,
		'raw'      => (string) $raw,
	];
}

function cidr_e2e_extract_csrf_token(string $html) : string {
	if (preg_match('/name=[\'"]__csrf_magic[\'"][^>]*value=[\'"]([^\'"]+)[\'"]/i', $html, $matches)) {
		return html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');
	}

	if (preg_match('/value=[\'"]([^\'"]+)[\'"][^>]*name=[\'"]__csrf_magic[\'"]/i', $html, $matches)) {
		return html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');
	}

	if (preg_match('/csrfMagicToken\s*=\s*[\'"]([^\'"]+)[\'"]/', $html, $matches)) {
		return $matches[1];
	}

	throw new RuntimeException('Unable to locate __csrf_magic token in response HTML');
}

/**
 * Build a complete automation_networks.php save form payload.
 *
 * @return array<string, string>
 */
function cidr_e2e_network_post_payload(string $csrfToken, array $overrides = []) : array {
	return array_merge([
		'__csrf_magic'           => $csrfToken,
		'action'                 => 'save',
		'save_component_network' => '1',
		'id'                     => '0',
		'name'                   => 'CIDR E2E Network',
		'poller_id'              => '1',
		'site_id'                => '1',
		'subnet_range'           => '192.0.2.0/29',
		'ignore_ips'             => '',
		'dns_servers'            => '',
		'threads'                => '1',
		'run_limit'              => '1200',
		'enabled'                => 'on',
		'notification_email'     => '',
		'notification_fromname'  => '',
		'notification_fromemail' => '',
		'snmp_id'                => '1',
		'ping_method'            => '1',
		'ping_port'              => '23',
		'ping_timeout'           => '400',
		'ping_retries'           => '1',
		'sched_type'             => '1',
		'start_at'               => '2026-01-01 00:00:00',
		'recur_every'            => '1',
		'orig_start_at'          => '',
		'orig_sched_type'        => '',
	], $overrides);
}

/**
 * Run a fresh CLI PHP subprocess against the persisted SQLite file to execute
 * real lib/api_automation.php and lib/client_address.php discovery matching.
 *
 * @param  list<string>         $probeIps
 * @return array<string, mixed>
 */
function cidr_e2e_run_discovery_subprocess(string $sqlitePath, int $networkId, array $probeIps) : array {
	$root   = dirname(__DIR__, 2);
	$script = <<<'PHP'
<?php
set_time_limit(10);

$root       = $argv[1];
$sqlitePath = $argv[2];
$networkId  = (int) $argv[3];
$probeIps   = json_decode($argv[4], true, 512, JSON_THROW_ON_ERROR);

require_once $root . '/tests/Helpers/FakeMySQLPDO.php';

class CidrE2eCliPDO extends FakeMySQLPDO {
	public function __construct(string $path) {
		PDO::__construct('sqlite:' . $path);
		$this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
		$this->exec('PRAGMA busy_timeout = 5000');
	}
}

$dbSessionKey = (static function (string $cactiRoot) : string {
	$database_hostname = 'localhost';
	$database_port     = 3306;
	$database_default  = 'cacti';

	if (is_file($cactiRoot . '/include/config.php')) {
		include $cactiRoot . '/include/config.php';
	} elseif (is_file($cactiRoot . '/include/config.php.dist')) {
		include $cactiRoot . '/include/config.php.dist';
	}

	return $database_hostname . ':' . $database_port . ':' . $database_default;
})($root);

$pdo                          = new CidrE2eCliPDO($sqlitePath);
$GLOBALS['database_sessions'] = [$dbSessionKey => $pdo];

require_once $root . '/include/global.php';

$GLOBALS['debug'] = false;

$pdo->exec('DELETE FROM automation_ips');
automation_primeIPAddressTable($networkId);

$primed = $pdo->prepare('SELECT ip_address FROM automation_ips WHERE network_id = ? ORDER BY ip_address');
$primed->execute([$networkId]);
$primedIps = $primed->fetchAll(PDO::FETCH_COLUMN);

$rowStmt = $pdo->prepare('SELECT subnet_range, ignore_ips FROM automation_networks WHERE id = ?');
$rowStmt->execute([$networkId]);
$network = $rowStmt->fetch(PDO::FETCH_ASSOC);

$rawIgnore     = $network['ignore_ips'] !== '' ? array_map('trim', explode(',', (string) $network['ignore_ips'])) : [];
$filteredRange = cacti_ip_ranges_filter($rawIgnore, 'e2e verification for network ' . $networkId);

$ignoredResults = [];
$proxyResults   = [];

foreach ($probeIps as $candidate) {
	$ignoredResults[$candidate] = cacti_ip_in_ranges($candidate, $filteredRange);
	$proxyResults[$candidate]   = cacti_trusted_proxy_match($candidate, $rawIgnore);
}

$ipv6Client = cacti_resolve_client_addr(
	[
		'REMOTE_ADDR'          => '2001:db8:abcd::10',
		'HTTP_X_FORWARDED_FOR' => '2001:db8:9999::5, 2001:db8:abcd::20',
	],
	$rawIgnore,
	['X-Forwarded-For']
);

print json_encode([
	'subnet_range'    => $network['subnet_range'],
	'ignore_ips'      => $network['ignore_ips'],
	'filtered_ranges' => $filteredRange,
	'primed_ips'      => $primedIps,
	'ignored_results' => $ignoredResults,
	'proxy_results'   => $proxyResults,
	'ipv6_client'     => $ipv6Client,
], JSON_THROW_ON_ERROR);
PHP;

	$tmpScript = dirname($sqlitePath) . '/run_discovery.php';
	file_put_contents($tmpScript, $script);

	$command = [
		PHP_BINARY,
		$tmpScript,
		$root,
		$sqlitePath,
		(string) $networkId,
		json_encode($probeIps, JSON_THROW_ON_ERROR),
	];

	$descriptors = [
		0 => ['pipe', 'r'],
		1 => ['pipe', 'w'],
		2 => ['pipe', 'w'],
	];

	$proc = proc_open($command, $descriptors, $pipes, $root);

	if (!is_resource($proc)) {
		throw new RuntimeException('Unable to launch discovery subprocess');
	}

	fclose($pipes[0]);
	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$exitCode = proc_close($proc);

	if ($exitCode !== 0) {
		throw new RuntimeException("Discovery subprocess failed (exit $exitCode): stdout=$stdout stderr=$stderr");
	}

	return json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR);
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('debug');
});

beforeEach()
	->skip(fn () => !function_exists('curl_init'), 'ext-curl is not available')
	->skip(fn () => !extension_loaded('pdo_sqlite'), 'ext-pdo_sqlite is not available');

test('live HTTP save of IPv4 and IPv6 CIDR ignore lists drives discovery priming and client address matching', function () : void {
	$workspace = cidr_e2e_setup_workspace();
	$server    = cidr_e2e_start_server($workspace, [
		'CACTI_E2E_TRUSTED_PROXIES' => '127.0.0.0/8, 2001:db8:abcd::/48',
		'CACTI_E2E_PROXY_HEADERS'   => 'X-Forwarded-For',
	]);

	try {
		$edit = cidr_e2e_http_request(
			$server['port'],
			'/cacti/automation_networks.php?action=edit',
			$workspace['cookies'],
			null,
			['X-Forwarded-For' => '198.51.100.42']
		);

		expect($edit['status'])->toBe(200)
			->and($edit['body'])->toContain('CIDR blocks')
			->and($edit['body'])->toContain('ignore_ips');

		$pdo        = new PDO('sqlite:' . $workspace['db']);
		$loggedAddr = $pdo->query('SELECT ip FROM user_log ORDER BY rowid DESC LIMIT 1')->fetchColumn();
		expect($loggedAddr)->toBe('198.51.100.42');

		$csrf      = cidr_e2e_extract_csrf_token($edit['body']);
		$ignoreVal = '192.0.2.0/30, 2001:db8:abcd::/48, 192.0.2.6';
		$save      = cidr_e2e_http_request(
			$server['port'],
			'/cacti/automation_networks.php',
			$workspace['cookies'],
			cidr_e2e_network_post_payload($csrf, [
				'name'         => 'CIDR E2E Valid',
				'subnet_range' => '192.0.2.0/29',
				'ignore_ips'   => $ignoreVal,
			])
		);

		expect($save['status'])->toBe(302)
			->and($save['location'])->toMatch('/automation_networks\.php\?action=edit&id=(\d+)/');

		preg_match('/id=(\d+)/', $save['location'], $idMatches);
		$networkId = (int) $idMatches[1];
		expect($networkId)->toBeGreaterThan(0);

		$reloaded = cidr_e2e_http_request(
			$server['port'],
			'/cacti/' . ltrim($save['location'], '/'),
			$workspace['cookies']
		);

		expect($reloaded['status'])->toBe(200)
			->and($reloaded['body'])->toContain('192.0.2.0/30, 2001:db8:abcd::/48, 192.0.2.6');

		$persisted = $pdo->query('SELECT id, subnet_range, ignore_ips, total_ips FROM automation_networks WHERE id = ' . $networkId)
			->fetch(PDO::FETCH_ASSOC);

		expect($persisted['subnet_range'])->toBe('192.0.2.0/29')
			->and($persisted['ignore_ips'])->toBe($ignoreVal)
			->and((int) $persisted['total_ips'])->toBe(6);

		$probeIps = [
			'192.0.2.1',
			'192.0.2.3',
			'192.0.2.4',
			'192.0.2.5',
			'192.0.2.6',
			'2001:db8:abcd::1',
			'2001:db8:abcd:ffff::99',
			'2001:db8:abce::1',
			'::ffff:192.0.2.1',
		];

		$result = cidr_e2e_run_discovery_subprocess($workspace['db'], $networkId, $probeIps);

		expect($result['primed_ips'])->toBe(['192.0.2.4', '192.0.2.5'])
			->and($result['filtered_ranges'])->toBe(['192.0.2.0/30', '2001:db8:abcd::/48', '192.0.2.6'])
			->and($result['ignored_results'])->toBe([
				'192.0.2.1'              => true,
				'192.0.2.3'              => true,
				'192.0.2.4'              => false,
				'192.0.2.5'              => false,
				'192.0.2.6'              => true,
				'2001:db8:abcd::1'       => true,
				'2001:db8:abcd:ffff::99' => true,
				'2001:db8:abce::1'       => false,
				'::ffff:192.0.2.1'       => false,
			])
			->and($result['proxy_results']['192.0.2.1'])->toBeTrue()
			->and($result['proxy_results']['192.0.2.4'])->toBeFalse()
			->and($result['proxy_results']['2001:db8:abcd::1'])->toBeTrue()
			->and($result['proxy_results']['2001:db8:abce::1'])->toBeFalse()
			->and($result['proxy_results']['::ffff:192.0.2.1'])->toBeFalse()
			->and($result['ipv6_client'])->toBe('2001:db8:9999::5');

		$logContents = (string) file_get_contents($workspace['log']);
		expect($logContents)->not->toContain('Ignoring invalid IP address or CIDR block');
	} finally {
		cidr_e2e_stop_server($server['proc']);
		cidr_e2e_cleanup_workspace($workspace['dir']);
	}
});

test('live HTTP rejects malformed subnet CIDRs and discovery drops malformed ignore CIDRs while honouring valid IPv4 and IPv6 blocks', function () : void {
	$workspace = cidr_e2e_setup_workspace();
	$server    = cidr_e2e_start_server($workspace, [
		'CACTI_E2E_TRUSTED_PROXIES' => '127.0.0.0/2x, 127.0.0.0/33',
		'CACTI_E2E_PROXY_HEADERS'   => 'X-Forwarded-For',
	]);

	try {
		$edit = cidr_e2e_http_request(
			$server['port'],
			'/cacti/automation_networks.php?action=edit',
			$workspace['cookies'],
			null,
			['X-Forwarded-For' => '203.0.113.99']
		);

		expect($edit['status'])->toBe(200);

		$pdo        = new PDO('sqlite:' . $workspace['db']);
		$loggedAddr = $pdo->query('SELECT ip FROM user_log ORDER BY rowid DESC LIMIT 1')->fetchColumn();
		expect($loggedAddr)->toBe('127.0.0.1');

		$csrf        = cidr_e2e_extract_csrf_token($edit['body']);
		$badSubnet   = cidr_e2e_http_request(
			$server['port'],
			'/cacti/automation_networks.php',
			$workspace['cookies'],
			cidr_e2e_network_post_payload($csrf, [
				'name'         => 'Bad Subnet Network',
				'subnet_range' => '192.0.2.0/99',
				'ignore_ips'   => '192.0.2.0/30',
			])
		);

		expect($badSubnet['status'])->toBe(302)
			->and($badSubnet['location'])->toContain('action=edit&id=0');

		$rowCount = (int) $pdo->query('SELECT COUNT(*) FROM automation_networks')->fetchColumn();
		expect($rowCount)->toBe(0);

		$afterReject = cidr_e2e_http_request(
			$server['port'],
			'/cacti/automation_networks.php?action=edit&id=0',
			$workspace['cookies']
		);

		expect($afterReject['status'])->toBe(200)
			->and($afterReject['body'])->toContain('192.0.2.0/99');

		$csrf2       = cidr_e2e_extract_csrf_token($afterReject['body']);
		$mixedIgnore = '192.0.2.0/2x, 2001:db8::/129, 192.0.2.0/30, 2001:db8:abcd::/48';
		$savedMixed  = cidr_e2e_http_request(
			$server['port'],
			'/cacti/automation_networks.php',
			$workspace['cookies'],
			cidr_e2e_network_post_payload($csrf2, [
				'name'         => 'Mixed Ignore Network',
				'subnet_range' => '192.0.2.0/29',
				'ignore_ips'   => $mixedIgnore,
			])
		);

		expect($savedMixed['status'])->toBe(302)
			->and($savedMixed['location'])->toMatch('/automation_networks\.php\?action=edit&id=(\d+)/');

		preg_match('/id=(\d+)/', $savedMixed['location'], $idMatches);
		$networkId = (int) $idMatches[1];
		expect($networkId)->toBeGreaterThan(0);

		$result = cidr_e2e_run_discovery_subprocess($workspace['db'], $networkId, [
			'192.0.2.1',
			'192.0.2.4',
			'2001:db8:abcd::1',
			'2001:db8:beef::1',
		]);

		expect($result['primed_ips'])->toBe(['192.0.2.4', '192.0.2.5', '192.0.2.6'])
			->and($result['filtered_ranges'])->toBe(['192.0.2.0/30', '2001:db8:abcd::/48'])
			->and($result['ignored_results'])->toBe([
				'192.0.2.1'        => true,
				'192.0.2.4'        => false,
				'2001:db8:abcd::1' => true,
				'2001:db8:beef::1' => false,
			])
			->and($result['proxy_results']['192.0.2.1'])->toBeTrue()
			->and($result['proxy_results']['2001:db8:abcd::1'])->toBeTrue()
			->and($result['proxy_results']['2001:db8:beef::1'])->toBeFalse();

		$logContents = (string) file_get_contents($workspace['log']);
		expect($logContents)->toContain('Ignoring invalid IP address or CIDR block "192.0.2.0/2x"')
			->and($logContents)->toContain('Ignoring invalid IP address or CIDR block "2001:db8::/129"');
	} finally {
		cidr_e2e_stop_server($server['proc']);
		cidr_e2e_cleanup_workspace($workspace['dir']);
	}
});

test('ignoring an entire persisted subnet over HTTP finishes discovery priming without stalling', function () : void {
	$workspace = cidr_e2e_setup_workspace();
	$server    = cidr_e2e_start_server($workspace);

	try {
		$edit = cidr_e2e_http_request(
			$server['port'],
			'/cacti/automation_networks.php?action=edit',
			$workspace['cookies']
		);

		expect($edit['status'])->toBe(200);

		$csrf = cidr_e2e_extract_csrf_token($edit['body']);
		$save = cidr_e2e_http_request(
			$server['port'],
			'/cacti/automation_networks.php',
			$workspace['cookies'],
			cidr_e2e_network_post_payload($csrf, [
				'name'         => 'Fully Ignored Network',
				'subnet_range' => '192.0.2.0/29',
				'ignore_ips'   => '192.0.2.0/29',
			])
		);

		expect($save['status'])->toBe(302)
			->and($save['location'])->toMatch('/automation_networks\.php\?action=edit&id=(\d+)/');

		preg_match('/id=(\d+)/', $save['location'], $idMatches);
		$networkId = (int) $idMatches[1];

		$result = cidr_e2e_run_discovery_subprocess($workspace['db'], $networkId, ['192.0.2.1', '192.0.2.6']);

		expect($result['primed_ips'])->toBe([])
			->and($result['ignored_results'])->toBe([
				'192.0.2.1' => true,
				'192.0.2.6' => true,
			]);
	} finally {
		cidr_e2e_stop_server($server['proc']);
		cidr_e2e_cleanup_workspace($workspace['dir']);
	}
});

afterEach(function () : void {
	$this->restoreGlobals();
});
