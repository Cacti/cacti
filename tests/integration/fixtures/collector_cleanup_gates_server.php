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
 * Dual-mode live E2E harness fixture for CollectorCleanupGatesE2eTest:
 *
 * 1. HTTP router under `php -S 127.0.0.1:<port> -t <root> <this-file>`:
 *    binds a file-backed FakeMySQLPDO SQLite database into Cacti's default
 *    $database_sessions slot and dispatches live HTTP requests to the real
 *    pollers.php, rrdcleaner.php, user_admin.php, and user_group_admin.php
 *    controllers with real PHP sessions and Symfony CSRF tokens.
 *
 * 2. CLI auto_prepend_file for `php -d auto_prepend_file=<this-file> poller_maintenance.php`:
 *    wires the same file-backed SQLite database and isolated RRA root before
 *    the real poller_maintenance.php CLI runs.
 *
 * 3. Direct CLI modes (`win32-escape`, `rrd-proxy-queue`) invoked as child
 *    processes to exercise Windows escaping in lib/functions.php and RRDproxy
 *    queue filtering against the same SQLite database.
 */

$e2e_root = dirname(__DIR__, 3);

if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === 'win32-escape') {
	define('CACTI_SERVER_OS', 'win32');
	require $e2e_root . '/include/global_constants.php';
	require $e2e_root . '/lib/functions.php';

	$slash  = chr(92);
	$result = [
		'words'        => cacti_escapeshellarg('two words'),
		'quotes'       => cacti_escapeshellarg('a"&b"c'),
		'trailing'     => cacti_escapeshellarg('C:' . $slash . 'data' . $slash),
		'trailing_two' => cacti_escapeshellarg('share' . $slash . $slash),
		'inner'        => cacti_escapeshellarg('C:' . $slash . 'data' . $slash . 'file'),
		'percent'      => cacti_escapeshellarg('%5.2lf %%'),
		'empty'        => cacti_escapeshellarg(''),
		'unquoted'     => cacti_escapeshellarg('pla"in' . $slash, false),
		'cmd_quotes'   => cacti_escapeshellarg_cmd('a"&b|c'),
		'cmd_trailing' => cacti_escapeshellarg_cmd('host' . $slash),
		'cmd_unquoted' => cacti_escapeshellarg_cmd('host' . $slash, false),
		'cmd_strip'    => cacti_escapeshellarg_cmd('host%PATH%', true, true),
	];

	print json_encode($result, JSON_THROW_ON_ERROR) . "\n";
	exit(0);
}

require_once $e2e_root . '/tests/Helpers/FakeMySQLPDO.php';

if (!class_exists('CollectorCleanupGatesPDO', false)) {
	/**
	 * File-backed FakeMySQLPDO subclass so the PHPUnit runner, the php -S web
	 * server, and CLI subprocesses observe and mutate the same SQLite file.
	 */
	class CollectorCleanupGatesPDO extends FakeMySQLPDO {
		public function __construct(string $db_file) {
			PDO::__construct('sqlite:' . $db_file);
			$this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
			$this->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
			parent::exec('PRAGMA busy_timeout = 5000');
		}

		public function prepare(string $query, array $options = []) : PDOStatement|false {
			return parent::prepare($this->translateForE2e($query), $options);
		}

		public function query(string $statement, ?int $fetchMode = null, mixed ...$fetchModeArgs) : PDOStatement|false {
			$translated = $this->translateForE2e($statement);

			return $fetchMode === null
				? parent::query($translated)
				: parent::query($translated, $fetchMode, ...$fetchModeArgs);
		}

		public function exec(string $statement) : int|false {
			return parent::exec($this->translateForE2e($statement));
		}

		private function translateForE2e(string $sql) : string {
			$trim = ltrim($sql);

			// Preserve untouched columns on upsert, matching MySQL's
			// INSERT ... ON DUPLICATE KEY UPDATE semantics instead of
			// SQLite's INSERT OR REPLACE (which deletes and recreates rows).
			if (preg_match('/^(INSERT\s+INTO\s+`?[A-Za-z0-9_]+`?\s*\([^)]+\)\s*(?:VALUES\s*.+?|SELECT\s+.+?))\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\s+(.+?)\s*;?\s*$/is', $trim, $m)) {
				$prefix = $m[1];
				$assign = preg_replace('/VALUES\s*\(\s*`?([A-Za-z0-9_]+)`?\s*\)/i', 'excluded.`$1`', $m[2]);

				return $prefix . ' ON CONFLICT DO UPDATE SET ' . $assign;
			}

			// FLOOR(RAND() * n) -> a SQLite random integer below n, for reset_user_perms()
			$sql  = preg_replace('/FLOOR\(\s*RAND\(\)\s*\*\s*(\d+)\s*\)/i', '(ABS(RANDOM()) % $1)', $sql);
			$trim = ltrim($sql);

			// TRUNCATE TABLE -> DELETE FROM
			if (preg_match('/^TRUNCATE\s+TABLE\s+`?([A-Za-z0-9_]+)`?\s*;?\s*$/i', $trim, $m)) {
				return 'DELETE FROM `' . $m[1] . '`';
			}

			// SHOW GLOBAL VARIABLES -> synthetic MySQL server info for get_mysql_info().
			if (preg_match('/^SHOW\s+GLOBAL\s+VARIABLES\b/i', $trim)) {
				return "SELECT 'version' AS Variable_name, '8.0.0' AS Value UNION ALL SELECT 'max_allowed_packet', '4194304'";
			}

			// SHOW TABLE STATUS LIKE '...' -> synthetic status row for rrdcleaner_lastupdate().
			if (preg_match('/^SHOW\s+TABLE\s+STATUS\s+LIKE\s+/i', $trim)) {
				return "SELECT '2026-01-01 00:00:00' AS Update_time";
			}

			// SHOW COLUMNS FROM table -> lowercase Type to match MySQL's type
			// casing so sql_save() classifies integer columns accurately.
			if (preg_match('/^SHOW\s+COLUMNS\s+FROM\s+`?([A-Za-z0-9_]+)`?(?:\s+LIKE\s+(.+))?\s*;?\s*$/is', $trim, $m)) {
				$table = $m[1];
				$like  = isset($m[2]) ? trim($m[2], "'\" ;") : null;
				$where = $like !== null ? ' WHERE name = ' . $this->quote($like) : '';

				return "SELECT name AS Field, LOWER(type) AS Type, CASE WHEN \"notnull\" = 0 THEN 'YES' ELSE 'NO' END AS \"Null\", '' AS Collation, '' AS Key, dflt_value AS \"Default\", '' AS Extra FROM pragma_table_info('$table')$where";
			}

			// MySQL resolves ORDER BY `name` to rc.name when dt.name is aliased;
			// SQLite rejects the unqualified column name as ambiguous.
			if (str_contains($trim, 'data_source_purge_temp AS rc')) {
				$trim = preg_replace('/ORDER\s+BY\s+(?:`name`|name\b)/i', 'ORDER BY rc.name', $trim);
			}

			// MySQL time zone catalog table used by pollers.php edit form.
			$trim = str_ireplace('mysql.time_zone_name', 'time_zone_name', $trim);

			// Basic MySQL date/time functions used in poller_maintenance.php.
			$trim = preg_replace('/\bNOW\s*\(\s*\)/i', "datetime('now')", $trim);
			$trim = preg_replace('/\bFROM_UNIXTIME\s*\(\s*UNIX_TIMESTAMP\s*\(\s*\)\s*-\s*(\d+)\s*\)/i', "datetime('now', '-$1 seconds')", $trim);
			$trim = preg_replace('/\bFROM_UNIXTIME\s*\(([^()]+)\)/i', "datetime($1, 'unixepoch')", $trim);
			$trim = preg_replace('/\bDATE_SUB\s*\(\s*datetime\(\'now\'\)\s*,\s*INTERVAL\s+\?\s+SECOND\s*\)/i', "datetime('now', '-' || ? || ' seconds')", $trim);
			$trim = preg_replace('/\bDATE_SUB\s*\(\s*datetime\(\'now\'\)\s*,\s*INTERVAL\s+(\d+)\s+DAY\s*\)/i', "datetime('now', '-$1 days')", $trim);
			$trim = preg_replace('/\bDATE_SUB\s*\(\s*datetime\(\'now\'\)\s*,\s*INTERVAL\s+(\d+)\s+HOUR\s*\)/i', "datetime('now', '-$1 hours')", $trim);
			$trim = preg_replace('/\bDATE_SUB\s*\(\s*datetime\(\'now\'\)\s*,\s*INTERVAL\s+(\d+)\s+SECOND\s*\)/i', "datetime('now', '-$1 seconds')", $trim);
			$trim = preg_replace('/\bIFNULL\s*\(/i', 'COALESCE(', $trim);
			// SQLite 3.45 (Ubuntu 24.04) has iif(), not the SQLite 3.48 IF() alias.
			$trim = preg_replace('/\bIF\s*\(/i', 'iif(', $trim);

			// SQLite accepts single quotes for string literals; rewrite Cacti's
			// double-quoted empty strings and 'on' literals in WHERE/SET clauses.
			$trim = preg_replace('/=\s*""/', "= ''", $trim);
			$trim = preg_replace('/!=\s*""/', "!= ''", $trim);
			$trim = preg_replace('/=\s*"on"/i', "= 'on'", $trim);
			$trim = preg_replace('/=\s*"phpver_last"/i', "= 'phpver_last'", $trim);
			$trim = str_replace('("phpver_last",', "('phpver_last',", $trim);
			$trim = str_replace('"time_last_change_"', "'time_last_change_'", $trim);

			return $trim;
		}
	}
}

/**
 * Register the file-backed SQLite connection under Cacti's default session key
 * (and any checkout-local include/config.php key if one happens to exist).
 */
function collector_e2e_bind_database(string $root, string $db_file) : CollectorCleanupGatesPDO {
	$pdo = new CollectorCleanupGatesPDO($db_file);

	$keys = ['localhost:3306:cacti'];

	if (is_file($root . '/include/config.php') && is_readable($root . '/include/config.php')) {
		$cfg_key = (static function (string $config_path) : ?string {
			$database_hostname = 'localhost';
			$database_port     = 3306;
			$database_default  = 'cacti';

			include $config_path;

			$port = empty($database_port) ? 3306 : $database_port;

			return "$database_hostname:$port:$database_default";
		})($root . '/include/config.php');

		if ($cfg_key !== null && !in_array($cfg_key, $keys, true)) {
			$keys[] = $cfg_key;
		}
	}

	foreach ($keys as $key) {
		$GLOBALS['database_sessions'][$key] = $pdo;
	}

	return $pdo;
}

$e2e_db  = (string) getenv('CACTI_E2E_DB');
$e2e_rra = (string) getenv('CACTI_E2E_RRA');

if ($e2e_db === '') {
	if (PHP_SAPI === 'cli-server') {
		http_response_code(500);
		print 'Missing CACTI_E2E_DB';
	} else {
		fwrite(STDERR, "Missing CACTI_E2E_DB\n");
	}
	exit(1);
}

// CLI mode: auto_prepend_file for the real poller_maintenance.php script.
if (PHP_SAPI === 'cli' && basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === 'poller_maintenance.php') {
	if ($e2e_rra !== '') {
		$rra_path = $e2e_rra;
	}

	collector_e2e_bind_database($e2e_root, $e2e_db);

	return;
}

if (PHP_SAPI !== 'cli-server') {
	http_response_code(404);
	exit(1);
}

// HTTP router mode for php -S.
$session_dir = (string) getenv('CACTI_E2E_SESSION_DIR');

if ($session_dir !== '' && is_dir($session_dir)) {
	session_save_path($session_dir);
}

if ($e2e_rra !== '') {
	$rra_path = $e2e_rra;
}

collector_e2e_bind_database($e2e_root, $e2e_db);

$request_path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

if (str_starts_with($request_path, '/cacti/')) {
	$endpoint = substr($request_path, strlen('/cacti/'));
} else {
	$endpoint = ltrim($request_path, '/');
}

chdir($e2e_root);

if ($endpoint === '__e2e_login') {
	$_SERVER['SCRIPT_NAME']     = '/cacti/index.php';
	$_SERVER['SCRIPT_FILENAME'] = $e2e_root . '/index.php';
	$_SERVER['PHP_SELF']        = '/cacti/index.php';

	require $e2e_root . '/include/global.php';

	$uid = (int) ($_GET['user_id'] ?? 0);

	$_SESSION[SESS_USER_ID]     = $uid;
	$_SESSION[SESS_USER_AGENT]  = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
	$_SESSION[SESS_CLIENT_ADDR] = get_client_addr();
	$_SESSION[SESS_MESSAGES]    = [];

	header('Content-Type: application/json');
	print json_encode([
		'user_id'    => $uid,
		'csrf_token' => csrf_guard()->token(),
	], JSON_THROW_ON_ERROR);

	return true;
}

if ($endpoint === '__e2e_messages') {
	$_SERVER['SCRIPT_NAME']     = '/cacti/index.php';
	$_SERVER['SCRIPT_FILENAME'] = $e2e_root . '/index.php';
	$_SERVER['PHP_SELF']        = '/cacti/index.php';

	require $e2e_root . '/include/global.php';

	$messages                = $_SESSION[SESS_MESSAGES] ?? [];
	$_SESSION[SESS_MESSAGES] = [];

	header('Content-Type: application/json');
	print json_encode($messages, JSON_THROW_ON_ERROR);

	return true;
}

$_SERVER['SCRIPT_NAME']     = '/cacti/' . $endpoint;
$_SERVER['SCRIPT_FILENAME'] = $e2e_root . '/' . $endpoint;
$_SERVER['PHP_SELF']        = '/cacti/' . $endpoint;

switch ($endpoint) {
	case 'user_admin.php':
		require $e2e_root . '/user_admin.php';

		return true;
	case 'user_group_admin.php':
		require $e2e_root . '/user_group_admin.php';

		return true;
	case 'rrdcleaner.php':
		require $e2e_root . '/rrdcleaner.php';

		return true;
	case 'pollers.php':
		require $e2e_root . '/pollers.php';

		return true;
	default:
		http_response_code(404);
		print 'Not Found';

		return true;
}
