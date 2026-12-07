<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs the unchanged local sign-in functions of lib/auth.php against a
 * disposable MariaDB database built from the cacti.sql user_auth and settings
 * tables, and prints the outcome as JSON. Each case runs in its own process,
 * because the No Authentication case may end the request.
 *
 *   php LocalSignInProbe.php messages|verifies|lockout|ldap|csrf_secret|noauth
 *
 * PROCESS_DB_HOST, PROCESS_DB_PORT, PROCESS_DB_USER and PROCESS_DB_PASSWORD
 * name a disposable server whose account can create databases.
 */

namespace CactiLocalSignInProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
$case = $argv[1] ?? 'messages';

require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';
require $root . '/lib/database.php';

foreach (['cacti_sizeof', 'cacti_count', 'clean_up_lines', 'array_rekey'] as $function) {
	\cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

/* The password helpers load into the global namespace, so the wrapper below
 * can observe each verification and still run the real one. */
foreach (['compat_password_verify', 'compat_hash_equals', 'compat_password_hash', 'compat_password_needs_rehash'] as $function) {
	\cacti_fixture_source_function($root . '/lib/auth.php', $function, '');
}

$functions = [
	'secpass_login_process',
	'local_auth_login_process',
	'auth_checkclear_lockout',
	'auth_process_lockout_check',
	'auth_process_lockout',
	'check_reset_no_authentication',
];

foreach (['cacti_password_decoy_hash', 'auth_ldap_search_account_failed', 'auth_ldap_search_account_rejected'] as $function) {
	if (str_contains(file_get_contents($root . '/lib/auth.php'), "\nfunction $function(")) {
		$functions[] = $function;
	}
}

if ($case === 'ldap') {
	$functions[] = 'ldap_login_process';
	$functions[] = 'domains_login_process';
}

/* The form token secret: csrf_startup() and what it calls, unchanged. */
if ($case === 'csrf_secret') {
	$csrf_source = file_get_contents($root . '/include/csrf.php');

	preg_match_all('/^function (csrf_startup|cacti_csrf_\w+)\(/m', $csrf_source, $csrf_functions);

	foreach ($csrf_functions[1] as $function) {
		\cacti_fixture_source_function($root . '/include/csrf.php', $function, __NAMESPACE__);
	}

	\cacti_fixture_source_function($root . '/include/vendor/csrf/csrf-magic.php', 'csrf_generate_secret', __NAMESPACE__);
}

foreach ($functions as $function) {
	\cacti_fixture_source_function($root . '/lib/auth.php', $function, __NAMESPACE__);
}

function compat_password_verify($password, $hash) {
	$GLOBALS['probe_verified'][] = $hash;

	return \compat_password_verify($password, $hash);
}

function __($text, ...$args) {
	return $args ? vsprintf($text, $args) : $text;
}

function get_nfilter_request_var($name, $default = '') {
	return $_REQUEST[$name] ?? $default;
}

function api_plugin_hook_function($name, $data = '') {
	return $data;
}

function read_config_option($name, $force = false) {
	$value = \db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?', [$name]);

	return $value === false || $value === null ? '' : $value;
}

function set_config_option($name, $value, $remote = false) {
	\db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', [$name, $value]);
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
}

function db_check_password_length() {
}

function header($header) {
	$GLOBALS['probe_headers'][] = $header;
}

function validate_redirect_url($url, $default = 'index.php') {
	return $default;
}

function get_client_addr() {
	return '192.0.2.1';
}

/* The directory replies the ldap case scripts: [search response, bind response]. */
function cacti_ldap_search_dn($username) {
	return $GLOBALS['probe_ldap'][0];
}

function cacti_ldap_auth($username, $password, $dn) {
	return $GLOBALS['probe_ldap'][1];
}

function domains_ldap_search_dn($username, $realm) {
	return $GLOBALS['probe_ldap'][0];
}

function domains_ldap_auth($username, $password, $dn, $realm) {
	return $GLOBALS['probe_ldap'][1];
}

function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = []) {
	return $_REQUEST[$name] ?? '';
}

function get_auth_realms($login = false) {
	return [0 => ['name' => 'Local'], 1001 => ['name' => 'probe']];
}

function admin_email($subject, $message) {
}

function csrf_conf($key, $value) {
	$GLOBALS['probe_csrf'][$key] = $value;
}

function csrf_internal_hash($secret, $value) {
	return hash_hmac('sha1', $value, $secret);
}

function html_escape($string) {
	return htmlspecialchars((string) $string, ENT_QUOTES, 'UTF-8');
}

function cacti_table_ddl(string $sql, string $table) : string {
	if (!preg_match('/^CREATE TABLE ' . $table . ' \(.*?^\) ENGINE=InnoDB[^;]*;/ms', $sql, $match)) {
		throw new \RuntimeException('Cannot locate the ' . $table . ' table in cacti.sql');
	}

	return $match[0];
}

function login(string $username, string $password) : array {
	global $error, $error_msg;

	$error     = false;
	$error_msg = '';

	$_REQUEST['login_password']  = $password;
	$GLOBALS['probe_verified']   = [];

	$user = local_auth_login_process($username);

	/* auth_login.php accepts the account only when no error was raised */
	return [
		'signed_in' => !$error && cacti_sizeof($user) > 0,
		'message'   => $error ? $error_msg : '',
		'verified'  => $GLOBALS['probe_verified'],
	];
}

function add_user(string $username, string $password, array $columns = []) : void {
	$columns += ['enabled' => 'on', 'locked' => '', 'failed_attempts' => 0, 'lastfail' => 0];

	\db_execute_prepared('INSERT INTO user_auth (username, password, realm, enabled, `locked`, failed_attempts, lastfail)
		VALUES (?, ?, 0, ?, ?, ?, ?)',
		[$username, password_hash($password, PASSWORD_DEFAULT), $columns['enabled'], $columns['locked'], $columns['failed_attempts'], $columns['lastfail']]);
}

function user_row(string $username) : array {
	return \db_fetch_row_prepared('SELECT password, `locked`, failed_attempts FROM user_auth WHERE username = ?', [$username]);
}

$host     = getenv('PROCESS_DB_HOST') ?: '127.0.0.1';
$port     = getenv('PROCESS_DB_PORT') ?: '3306';
$user     = getenv('PROCESS_DB_USER') ?: 'root';
$password = getenv('PROCESS_DB_PASSWORD') ?: '';
$dsn      = "mysql:host=$host;port=$port;charset=utf8mb4";
$admin    = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$name     = 'cacti_test_signin_' . preg_replace('/\W/', '', $case) . '_' . getmypid();

// A database name can't be a bound parameter, so the throwaway name is checked
// against a strict pattern before it's used as an identifier.
if (!preg_match('/^cacti_test_signin_\w{1,40}_\d{1,10}$/', $name)) {
	fwrite(STDERR, "Unexpected test database name\n");
	exit(2);
}

$admin->exec("CREATE DATABASE `$name`"); // NOSONAR - identifier checked above

register_shutdown_function(static function () use ($admin, $name) : void {
	if (isset($GLOBALS['probe_report'])) {
		($GLOBALS['probe_report'])();
	}

	$admin->exec("DROP DATABASE IF EXISTS `$name`"); // NOSONAR - identifier checked above
});

$cnn = new \PDO("$dsn;dbname=$name", $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
$sql = file_get_contents($root . '/cacti.sql');

$cnn->exec(cacti_table_ddl($sql, 'user_auth'));
$cnn->exec(cacti_table_ddl($sql, 'settings'));
$cnn->exec(cacti_table_ddl($sql, 'user_log'));

$database_hostname = $host;
$database_port     = $port;
$database_default  = $name;
$database_sessions = ["$host:$port:$name" => $cnn];
$config            = ['url_path' => '/cacti/', 'is_web' => false, 'poller_id' => 1];
$_SESSION          = [];

$GLOBALS['probe_headers'] = [];
$result                   = [];

switch ($case) {
	case 'messages':
		add_user('probe-enabled', 'right-password');
		add_user('probe-disabled', 'right-password', ['enabled' => '']);

		foreach ([
			'unknown'                => ['probe-unknown', 'any-password'],
			'unknown empty password' => ['probe-unknown', ''],
			'wrong password'         => ['probe-enabled', 'wrong-password'],
			'empty password'         => ['probe-enabled', ''],
			'disabled'               => ['probe-disabled', 'right-password'],
			'disabled empty password'=> ['probe-disabled', ''],
		] as $label => [$username, $secret]) {
			$result[$label] = login($username, $secret)['message'];
		}

		break;
	case 'verifies':
		add_user('probe-enabled', 'right-password');
		add_user('probe-disabled', 'right-password', ['enabled' => '']);

		$result['bcrypt_prefix'] = substr(password_hash('x', PASSWORD_DEFAULT), 0, 7);

		foreach ([
			'unknown'        => ['probe-unknown', 'any-password'],
			'disabled'       => ['probe-disabled', 'right-password'],
			'wrong password' => ['probe-enabled', 'wrong-password'],
			'right password' => ['probe-enabled', 'right-password'],
		] as $label => [$username, $secret]) {
			$outcome = login($username, $secret);

			$result[$label] = [
				'signed_in' => $outcome['signed_in'],
				'verifies'  => count($outcome['verified']),
				'prefixes'  => array_map(static function ($hash) {
					return substr($hash, 0, 7);
				}, $outcome['verified']),
			];
		}

		break;
	case 'lockout':
		set_config_option('secpass_lockfailed', '3');
		set_config_option('secpass_unlocktime', '1');

		// Locked by an administrator: no failed attempts behind the lock.
		add_user('probe-admin-locked', 'right-password', ['locked' => 'on']);
		// Locked by failed attempts, both inside and past the unlock time.
		add_user('probe-recent-lock', 'right-password', ['locked' => 'on', 'failed_attempts' => 3, 'lastfail' => time()]);
		add_user('probe-expired-lock', 'right-password', ['locked' => 'on', 'failed_attempts' => 3, 'lastfail' => time() - 600]);

		foreach (['probe-admin-locked', 'probe-recent-lock', 'probe-expired-lock'] as $username) {
			$outcome = login($username, 'right-password');
			$row     = user_row($username);

			$result[$username] = [
				'signed_in' => $outcome['signed_in'],
				'message'   => $outcome['message'],
				'locked'    => $row['locked'],
			];
		}

		break;
	case 'ldap':
		set_config_option('secpass_lockfailed', '3');
		set_config_option('secpass_unlocktime', '1440');

		$found    = ['error_num' => 0, 'error_text' => '', 'dn' => 'uid=probe'];
		$rejected = ['error_num' => 1, 'error_text' => 'Invalid credentials', 'dn' => ''];

		foreach ([
			'unreachable directory'    => [['error_num' => 9, 'error_text' => 'Unable to connect', 'dn' => ''], $found],
			'directory timeout'        => [['error_num' => 10, 'error_text' => 'Timeout', 'dn' => ''], $found],
			'search account rejected'  => [$rejected, $found],
			'search account missing'   => [['error_num' => 16, 'error_text' => 'Specific DN and Password required', 'dn' => ''], $found],
			'user not in directory'    => [['error_num' => 14, 'error_text' => 'Unable to find users DN', 'dn' => ''], $found],
			'no domain configuration'  => [false, $found],
			'password rejected'        => [$found, $rejected],
		] as $label => $replies) {
			$GLOBALS['probe_ldap'] = $replies;

			foreach (['ldap' => 3, 'domain' => 1001] as $source => $realm) {
				if ($source === 'ldap' && $replies[0] === false) {
					continue;
				}

				$username = 'probe-' . $source;

				\db_execute_prepared('DELETE FROM user_auth WHERE username = ?', [$username]);
				\db_execute_prepared('INSERT INTO user_auth (username, password, realm, enabled) VALUES (?, "", ?, "on")', [$username, $realm]);

				$message = '';

				for ($attempt = 0; $attempt < 3; $attempt++) {
					$error     = false;
					$error_msg = '';

					$_REQUEST = ['login_password' => 'any-password', 'realm' => $realm];

					if ($source === 'ldap') {
						ldap_login_process($username);
					} else {
						domains_login_process($username);
					}

					$message = $error_msg;
				}

				$row = \db_fetch_row_prepared('SELECT failed_attempts, `locked` FROM user_auth WHERE username = ?', [$username]);

				$result["$source: $label"] = $row['failed_attempts'] . ':' . ($row['locked'] == 'on' ? 'locked' : 'open') .
					(str_contains($message, 'configuration error') ? ':configuration error' : '');
			}
		}

		break;
	case 'csrf_secret':
		/* One web request: returns the secret csrf_startup() configured. */
		$request = static function () : string {
			$GLOBALS['probe_csrf'] = [];
			$_SESSION              = [];

			csrf_startup();

			return (string) ($GLOBALS['probe_csrf']['secret'] ?? '');
		};

		$config['is_web']           = true;
		$config['connection']       = 'online';
		$config['cacti_db_version'] = '1.2.31';
		define('CACTI_VERSION', '1.2.31');

		$first  = $request();
		$second = $request();
		$stored = read_config_option('csrf_secret');

		set_config_option('csrf_secret', '5829483104da972116dde2a1e1e444d52df679c0');
		$replaced        = $request();
		$replaced_stored = read_config_option('csrf_secret');

		$config['cacti_db_version'] = 'new_install';
		\db_execute_prepared('DELETE FROM settings WHERE name = ?', ['csrf_secret']);
		$pending        = $request();
		$pending_stored = read_config_option('csrf_secret');

		/* a packager-managed file outside the document root */
		$config['cacti_db_version'] = '1.2.31';
		$config['base_path']        = $root;
		$packaged                   = sys_get_temp_dir() . '/cacti-probe-csrf-' . getmypid();
		$config['path_csrf_secret'] = $packaged;

		file_put_contents($packaged, '<?php $secret = "5829483104da972116dde2a1e1e444d52df679c0";' . "\n");
		$from_shipped_file = $request();

		file_put_contents($packaged, str_repeat('7', 64) . "\n");
		$from_own_file = $request();

		unlink($packaged);
		$from_missing_file = $request();

		/* a request that read a stale value does not replace a secret another request stored */
		$kept = read_config_option('csrf_secret');
		$cas  = function_exists(__NAMESPACE__ . '\\cacti_csrf_create_install_secret') ? cacti_csrf_create_install_secret('') : '';

		$result = [
			'random secret'     => (bool) preg_match('/^[0-9a-f]{64}$/', $first),
			'stored'            => $first !== '' && $stored === $first,
			'same next request' => $second === $first,
			'invalid replaced'  => strlen($replaced) === 64 && $replaced !== $first && $replaced_stored === $replaced,
			'install pending'   => strlen($pending) === 64 && $pending_stored === '',
			'shipped file'      => strlen($from_shipped_file) === 64 && $from_shipped_file === read_config_option('csrf_secret'),
			'packaged file'     => $from_own_file === str_repeat('7', 64),
			'missing file'      => strlen($from_missing_file) === 64 && $from_missing_file === $kept,
			'stored kept'       => strlen($kept) === 64 && $cas === $kept && read_config_option('csrf_secret') === $kept,
		];

		break;
	case 'noauth':
		add_user('admin', 'right-password');
		set_config_option('admin_user', \db_fetch_cell('SELECT id FROM user_auth WHERE username = "admin"'));
		set_config_option('auth_method', '0');

		$GLOBALS['probe_admin_hash'] = user_row('admin')['password'];

		/* The legacy branch ends the request, so report from shutdown. */
		$GLOBALS['probe_report'] = static function () : void {
			print json_encode([
				'session_user'   => $_SESSION['sess_user_id'] ?? null,
				'password_kept'  => user_row('admin')['password'] === $GLOBALS['probe_admin_hash'],
				'auth_method'    => read_config_option('auth_method'),
				'redirected'     => $GLOBALS['probe_headers'] !== [],
			]);
		};

		check_reset_no_authentication(0);

		return;
	default:
		throw new \RuntimeException('Unknown case ' . $case);
}

print json_encode($result);
