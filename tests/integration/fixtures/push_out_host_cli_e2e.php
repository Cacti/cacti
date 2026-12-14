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
*/

/*
 * Isolated CLI subprocess runner for PushOutHostCliE2eTest.php.
 *
 * Executes the real push_out_host() -> data_input_data -> update_poller_cache()
 * -> poller_item pipeline against a persisted file-based SQLite database and an
 * isolated CACTI_PATH_LOG directory, then prints a JSON verdict on stdout.
 */

if ($argc < 4) {
	fwrite(STDERR, "Usage: push_out_host_cli_e2e.php <db_path> <log_dir> <host_id> [local_data_id] [data_template_id]\n");

	exit(2);
}

$db_path          = (string) $argv[1];
$log_dir          = (string) $argv[2];
$host_id          = (int) $argv[3];
$local_data_id    = isset($argv[4]) ? (int) $argv[4] : 0;
$data_template_id = isset($argv[5]) ? (int) $argv[5] : 0;

if ($db_path === '' || !is_file($db_path)) {
	fwrite(STDERR, 'SQLite database not found: ' . $db_path . "\n");

	exit(2);
}

if ($log_dir === '' || !is_dir($log_dir)) {
	fwrite(STDERR, 'Log directory not found: ' . $log_dir . "\n");

	exit(2);
}

if ($host_id <= 0) {
	fwrite(STDERR, 'Invalid host_id: ' . $argv[3] . "\n");

	exit(2);
}

$root = dirname(__DIR__, 3);

if (!defined('VALID_HOST_FIELDS')) {
	define('VALID_HOST_FIELDS', '(hostname|host_id|location|snmp_community|snmp_username|snmp_password|snmp_auth_protocol|snmp_priv_passphrase|snmp_priv_protocol|snmp_context|snmp_engine_id|snmp_version|snmp_port|snmp_timeout|snmp_retries|external_id)');
}

foreach ([
	'CACTI_WEB'          => false,
	'CACTI_SERVER_OS'    => 'unix',
	'POLLER_ID'          => 1,
	'CACTI_PATH_BASE'    => $root,
	'CACTI_PATH_LIBRARY' => $root . '/lib',
	'CACTI_PATH_RRA'     => $root . '/rra',
	'CACTI_PATH_LOG'     => $log_dir,
] as $name => $value) {
	if (!defined($name)) {
		define($name, $value);
	}
}

require_once $root . '/include/vendor/autoload.php';
require_once $root . '/include/global_constants.php';
require_once $root . '/lib/database.php';
require_once $root . '/lib/functions.php';
require_once $root . '/tests/Helpers/UnitStubs.php';
require_once $root . '/lib/utility.php';
require_once $root . '/lib/plugins.php';

class PushOutHostCliE2eStatement extends PDOStatement {
	/** @var array<int, array<string, mixed>>|null */
	private ?array $rows = null;
	private int $cursor  = 0;

	protected function __construct() {
	}

	public function execute(?array $params = null) : bool {
		$executed     = parent::execute($params);
		$this->rows   = $this->columnCount() > 0 ? parent::fetchAll(PDO::FETCH_ASSOC) : null;
		$this->cursor = 0;

		return $executed;
	}

	public function rowCount() : int {
		return $this->rows === null ? parent::rowCount() : count($this->rows);
	}

	public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args) : array {
		return $this->rows ?? parent::fetchAll($mode, ...$args);
	}

	public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0) : mixed {
		if ($this->rows === null) {
			return parent::fetch($mode, $cursorOrientation, $cursorOffset);
		}

		$row = $this->rows[$this->cursor++] ?? null;

		if ($row === null) {
			return false;
		}

		switch ($mode) {
			case PDO::FETCH_NUM:
				return array_values($row);
			case PDO::FETCH_BOTH:
				return $row + array_values($row);
			case PDO::FETCH_COLUMN:
				return reset($row);
			case PDO::FETCH_OBJ:
				return (object) $row;
			default:
				return $row;
		}
	}

	public function fetchColumn(int $column = 0) : mixed {
		if ($this->rows === null) {
			return parent::fetchColumn($column);
		}

		$row = $this->rows[$this->cursor++] ?? null;

		return $row === null ? false : (array_values($row)[$column] ?? false);
	}
}

class PushOutHostCliE2ePDO extends PDO {
	public function __construct(string $db_path) {
		parent::__construct('sqlite:' . $db_path);
		$this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
		$this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PushOutHostCliE2eStatement::class, []]);
	}

	private function translateSql(string $query) : string {
		$query = (string) preg_replace('/\bSQL_NO_CACHE\b/i', '', $query);

		if (preg_match('/^\s*UPDATE\s+poller_item\s+AS\s+pi\s+INNER\s+JOIN\s+data_local\s+AS\s+dl\s+ON\s+pi\.local_data_id\s*=\s*dl\.id\s+INNER\s+JOIN\s+data_template_data\s+AS\s+dtd\s+ON\s+dl\.id\s*=\s*dtd\.local_data_id\s+SET\s+pi\.present\s*=\s*0\s+WHERE\s+(.+)$/is', $query, $m)) {
			return 'UPDATE poller_item SET present = 0 WHERE local_data_id IN (SELECT dl.id FROM data_local AS dl INNER JOIN data_template_data AS dtd ON dl.id = dtd.local_data_id WHERE ' . $m[1] . ')';
		}

		if (preg_match('/^\s*DELETE\s+pi\s+FROM\s+poller_item\s+AS\s+pi\s+INNER\s+JOIN\s+data_local\s+AS\s+dl\s+ON\s+pi\.local_data_id\s*=\s*dl\.id\s+INNER\s+JOIN\s+data_template_data\s+AS\s+dtd\s+ON\s+dl\.id\s*=\s*dtd\.local_data_id\s+WHERE\s+(.+)$/is', $query, $m)) {
			$where = (string) preg_replace('/\s+AND\s+present\s*=\s*0\s*$/i', '', $m[1]);

			if (preg_match('/^\s*present\s*=\s*0\s*$/i', $where)) {
				return 'DELETE FROM poller_item WHERE present = 0';
			}

			return 'DELETE FROM poller_item WHERE present = 0 AND local_data_id IN (SELECT dl.id FROM data_local AS dl INNER JOIN data_template_data AS dtd ON dl.id = dtd.local_data_id WHERE ' . $where . ')';
		}

		if (preg_match('/^\s*INSERT\s+INTO\s+poller_item\s*\((.+?)\)\s*VALUES\s*(.+?)\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\b/is', $query, $m)) {
			return 'REPLACE INTO poller_item (' . $m[1] . ') VALUES ' . $m[2];
		}

		if (preg_match("/^\s*REPLACE\s+INTO\s+settings\s+SET\s+value\s*=\s*\?,\s*name\s*=\s*'([^']+)'\s*$/is", $query, $m)) {
			return "REPLACE INTO settings (name, value) VALUES ('" . $m[1] . "', ?)";
		}

		if (preg_match('/^\s*INSERT\s+INTO\s+`?([A-Za-z0-9_]+)`?\s*\(([^)]+)\)\s*VALUES\s*(.+?)\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\b.*$/is', $query, $m)) {
			return "INSERT OR REPLACE INTO `{$m[1]}` ({$m[2]}) VALUES {$m[3]}";
		}

		return $query;
	}

	public function prepare(string $query, array $options = []) : PDOStatement|false {
		return parent::prepare($this->translateSql($query), $options);
	}

	public function query(string $statement, ?int $fetchMode = null, mixed ...$fetchModeArgs) : PDOStatement|false {
		$translated = $this->translateSql($statement);

		return $fetchMode === null
			? parent::query($translated)
			: parent::query($translated, $fetchMode, ...$fetchModeArgs);
	}

	public function exec(string $statement) : int|false {
		return parent::exec($this->translateSql($statement));
	}
}

$conn = new PushOutHostCliE2ePDO($db_path);

$GLOBALS['database_hostname']      = 'push_out_host_cli_e2e';
$GLOBALS['database_port']          = 0;
$GLOBALS['database_default']       = 'push_out_host_cli_e2e';
$GLOBALS['database_total_queries'] = 0;
$GLOBALS['config']                 = $GLOBALS['config'] ?? [];
$GLOBALS['settings']               = [];
$GLOBALS['database_sessions']      = ['push_out_host_cli_e2e:0:push_out_host_cli_e2e' => $conn];

push_out_host($host_id, $local_data_id, $data_template_id);

$log_file = cacti_log_file();
$conn     = null;
unset($GLOBALS['database_sessions']);

print json_encode([
	'ok'               => true,
	'pid'              => getmypid(),
	'host_id'          => $host_id,
	'local_data_id'    => $local_data_id,
	'data_template_id' => $data_template_id,
	'log_file'         => $log_file,
], JSON_THROW_ON_ERROR) . PHP_EOL;
