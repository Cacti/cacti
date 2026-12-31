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
 * Stand-alone HTTP router served by `php -S` for CidrDiscoveryIgnoreE2eTest.
 *
 * Pre-wires a file-backed FakeMySQLPDO handle into $database_sessions before
 * bootstrapping include/global.php and dispatching the unmodified
 * automation_networks.php entry point over real HTTP.
 */

if (PHP_SAPI !== 'cli-server') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require_once $root . '/tests/Helpers/FakeMySQLPDO.php';

/**
 * File-backed FakeMySQLPDO subclass shared across HTTP requests and the CLI
 * discovery subprocess. Translates the small MySQL-only fragments emitted by
 * include/auth.php and sql_save() for SQLite without altering FakeMySQLPDO.
 */
class CidrDiscoveryIgnoreFilePDO extends FakeMySQLPDO {
	public function __construct(string $sqlitePath) {
		PDO::__construct('sqlite:' . $sqlitePath);
		$this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
		$this->exec('PRAGMA busy_timeout = 5000');
	}

	public function prepare(string $query, array $options = []) : PDOStatement|false {
		return parent::prepare($this->rewriteForSqlite($query), $options);
	}

	public function query(string $statement, ?int $fetchMode = null, mixed ...$fetchModeArgs) : PDOStatement|false {
		$rewritten = $this->rewriteForSqlite($statement);

		return $fetchMode === null
			? parent::query($rewritten)
			: parent::query($rewritten, $fetchMode, ...$fetchModeArgs);
	}

	public function exec(string $statement) : int|false {
		return parent::exec($this->rewriteForSqlite($statement));
	}

	private function rewriteForSqlite(string $sql) : string {
		$trim = ltrim($sql);

		// Match MySQL's lowercase column type names (e.g. int, double) so
		// sql_save()'s str_contains($type, 'int') check recognizes SQLite
		// INTEGER primary keys and numeric columns without quoting them.
		if (preg_match('/^SHOW\s+COLUMNS\s+FROM\s+`?([A-Za-z0-9_]+)`?(?:\s+LIKE\s+(.+))?\s*;?\s*$/is', $trim, $m)) {
			$table = $m[1];
			$like  = isset($m[2]) ? trim($m[2], "'\" ;") : null;
			$where = $like !== null ? ' WHERE name = ' . $this->quote($like) : '';

			return "SELECT name AS Field, LOWER(type) AS Type, CASE WHEN \"notnull\" = 0 THEN 'YES' ELSE 'NO' END AS \"Null\", '' AS Collation, '' AS Key, dflt_value AS \"Default\", '' AS Extra FROM pragma_table_info('$table')$where";
		}

		$sql = preg_replace('/\bNOW\s*\(\s*\)/i', "datetime('now')", $sql);
		$sql = preg_replace('/^(\s*)UPDATE\s+IGNORE\s+/i', '$1UPDATE OR IGNORE ', $sql);

		// MySQL assigns the next auto-increment ID when sql_save() inserts 0
		// into an AUTO_INCREMENT primary key; SQLite requires NULL to do so.
		$sql = preg_replace(
			'/^(\s*INSERT\s+INTO\s+`?automation_networks`?\s*\(\s*`id`\s*,[^)]*\)\s*VALUES\s*\()\s*0\s*,/i',
			'$1NULL,',
			$sql
		);

		return $sql;
	}
}

$sqlitePath = getenv('CACTI_E2E_SQLITE_PATH');

if (!is_string($sqlitePath) || $sqlitePath === '' || !is_file($sqlitePath)) {
	http_response_code(500);
	print 'Missing CACTI_E2E_SQLITE_PATH';
	exit;
}

// Resolve the session key include/global.php will pass to db_connect_real().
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

$pdo                                    = new CidrDiscoveryIgnoreFilePDO($sqlitePath);
$GLOBALS['database_sessions']           = [$dbSessionKey => $pdo];
$_SERVER['REMOTE_USER']                 = 'admin';
$_SERVER['HTTP_USER_AGENT']             = $_SERVER['HTTP_USER_AGENT'] ?? 'CactiE2ETest/1.0';
$_SERVER['SCRIPT_NAME']                 = '/cacti/automation_networks.php';
$_SERVER['SCRIPT_FILENAME']             = $root . '/automation_networks.php';
$_SERVER['PHP_SELF']                    = '/cacti/automation_networks.php';

chdir($root);
require_once $root . '/include/global.php';

$trustedProxiesEnv = getenv('CACTI_E2E_TRUSTED_PROXIES');

if (is_string($trustedProxiesEnv) && $trustedProxiesEnv !== '') {
	$config['trusted_proxies'] = array_map('trim', explode(',', $trustedProxiesEnv));
}

$proxyHeadersEnv = getenv('CACTI_E2E_PROXY_HEADERS');

if (is_string($proxyHeadersEnv) && $proxyHeadersEnv !== '') {
	$config['proxy_headers'] = array_map('trim', explode(',', $proxyHeadersEnv));
}

require $root . '/automation_networks.php';
