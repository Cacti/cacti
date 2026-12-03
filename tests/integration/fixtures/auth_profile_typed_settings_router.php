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
 * Live HTTP router served by `php -S` for UserSettingsTypedValidationE2eTest.
 *
 * Pre-wires a file-backed FakeMySQLPDO SQLite handle into $database_sessions
 * before requiring the real auth_profile.php (which loads the real
 * include/auth.php, include/global.php, include/global_settings.php, and
 * lib/user_setting_validation.php).
 */

if (PHP_SAPI !== 'cli-server') {
	http_response_code(404);
	exit;
}

$root   = realpath(dirname(__DIR__, 3));
$dbPath = getenv('CACTI_TYPED_SETTINGS_DB');

if ($root === false || !is_string($dbPath) || $dbPath === '') {
	http_response_code(500);
	print 'Missing CACTI_TYPED_SETTINGS_DB';
	exit;
}

require_once $root . '/tests/Helpers/FakeMySQLPDO.php';

/**
 * File-backed FakeMySQLPDO subclass that persists state across built-in server
 * HTTP requests and normalizes MySQL double-quoted string comparisons so the
 * queries in include/global_settings.php and include/auth.php work under
 * SQLite builds compiled with SQLITE_DQS=0.
 */
final class TypedSettingsFilePDO extends FakeMySQLPDO {
	public function __construct(string $path) {
		PDO::__construct('sqlite:' . $path);
		$this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
		PDO::exec('PRAGMA busy_timeout = 5000');
	}

	private function normalizeMySqlLiterals(string $sql) : string {
		$sql = (string) preg_replace('/=\s*"([^"]*)"/', "= '$1'", $sql);

		return (string) preg_replace('/\bNOW\s*\(\s*\)/i', 'CURRENT_TIMESTAMP', $sql);
	}

	public function prepare(string $query, array $options = []) : PDOStatement|false {
		return parent::prepare($this->normalizeMySqlLiterals($query), $options);
	}

	public function query(string $statement, ?int $fetchMode = null, mixed ...$fetchModeArgs) : PDOStatement|false {
		$normalized = $this->normalizeMySqlLiterals($statement);

		return $fetchMode === null
			? parent::query($normalized)
			: parent::query($normalized, $fetchMode, ...$fetchModeArgs);
	}

	public function exec(string $statement) : int|false {
		return parent::exec($this->normalizeMySqlLiterals($statement));
	}
}

/**
 * Plugin config_insert hook used when CACTI_TYPED_SETTINGS_EXTRA_SCHEMA=1 to
 * exercise every remaining value_type variant and plugin fallback over HTTP.
 *
 * @return void
 */
function cacti_test_typed_settings_config_insert() : void {
	global $settings_user;

	if (getenv('CACTI_TYPED_SETTINGS_EXTRA_SCHEMA') !== '1') {
		return;
	}

	$settings_user['plugin_typed'] = [
		'plugin_string_setting' => [
			'friendly_name' => 'Plugin String',
			'method'        => 'textbox',
			'value_type'    => 'string',
			'max_length'    => '8',
			'default'       => 'abc',
		],
		'plugin_int_setting' => [
			'friendly_name' => 'Plugin Int',
			'method'        => 'textbox',
			'value_type'    => 'int',
			'min'           => -50,
			'max'           => 50,
			'default'       => '0',
		],
		'plugin_non_neg_setting' => [
			'friendly_name' => 'Plugin Non-Negative Int',
			'method'        => 'textbox',
			'value_type'    => 'non_negative_int',
			'min'           => -5,
			'max'           => 500,
			'default'       => '10',
		],
		'plugin_double_setting' => [
			'friendly_name' => 'Plugin Double',
			'method'        => 'textbox',
			'value_type'    => 'double',
			'min'           => 0.5,
			'max'           => 10.5,
			'default'       => '1.5',
		],
		'plugin_float_setting' => [
			'friendly_name' => 'Plugin Float',
			'method'        => 'textbox',
			'value_type'    => 'float',
			'min'           => -2.5,
			'max'           => 2.5,
			'default'       => '0.0',
		],
		'plugin_unknown_vt_setting' => [
			'friendly_name' => 'Plugin Unknown Type',
			'method'        => 'textbox',
			'value_type'    => 'bogus_type',
			'default'       => '1',
		],
		'plugin_fallback_int' => [
			'friendly_name' => 'Plugin Fallback Int',
			'method'        => 'textbox',
			'default'       => '100',
		],
		'plugin_fallback_double' => [
			'friendly_name' => 'Plugin Fallback Double',
			'method'        => 'textbox',
			'default'       => '1.5',
		],
		'plugin_fallback_string' => [
			'friendly_name' => 'Plugin Fallback String',
			'method'        => 'textbox',
			'max_length'    => '6',
			'default'       => 'ok',
		],
	];
}

/**
 * Wire the SQLite FakeMySQLPDO connection into $database_sessions for both the
 * default Cacti coordinates and any local include/config.php coordinates so
 * include/global.php never attempts a real MySQL connection.
 *
 * @param string $root   Cacti repository root directory.
 * @param string $dbPath Path to the SQLite database file.
 *
 * @return void
 */
function cacti_test_wire_sqlite_sessions(string $root, string $dbPath) : void {
	global $database_sessions;

	$conn              = new TypedSettingsFilePDO($dbPath);
	$database_sessions = ['localhost:3306:cacti' => $conn];

	$configFile = $root . '/include/config.php';

	if (is_file($configFile) && is_readable($configFile)) {
		$coords = (static function (string $file) : array {
			$database_hostname = 'localhost';
			$database_port     = 3306;
			$database_default  = 'cacti';
			include $file;

			return [
				(string) $database_hostname,
				(string) (empty($database_port) ? 3306 : $database_port),
				(string) $database_default,
			];
		})($configFile);

		$database_sessions[$coords[0] . ':' . $coords[1] . ':' . $coords[2]] = $conn;
	}
}

chdir($root);
cacti_test_wire_sqlite_sessions($root, $dbPath);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path === '/__test/session') {
	$_SERVER['SCRIPT_NAME']     = '/__test/session';
	$_SERVER['PHP_SELF']        = '/__test/session';
	$_SERVER['SCRIPT_FILENAME'] = __FILE__;

	require_once $root . '/include/global.php';

	$userId = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0;

	if ($userId > 0) {
		$_SESSION[SESS_USER_ID]     = $userId;
		$_SESSION[SESS_USER_AGENT]  = $_SERVER['HTTP_USER_AGENT'] ?? 'CactiE2eTest';
		$_SESSION[SESS_CLIENT_ADDR] = get_client_addr();
		$_SESSION[SESS_USER_2FA]    = time();
	} else {
		unset($_SESSION[SESS_USER_ID]);
	}

	header('Content-Type: application/json');
	print json_encode([
		'user_id' => $_SESSION[SESS_USER_ID] ?? 0,
		'csrf'    => csrf_get_tokens(),
	], JSON_THROW_ON_ERROR);
	exit;
}

if ($path === '/auth_profile.php') {
	$_SERVER['SCRIPT_NAME']     = '/auth_profile.php';
	$_SERVER['PHP_SELF']        = '/auth_profile.php';
	$_SERVER['SCRIPT_FILENAME'] = $root . '/auth_profile.php';

	require $root . '/auth_profile.php';
	exit;
}

http_response_code(404);
print 'Not Found';
