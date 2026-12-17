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
 * Integration coverage for push_out_host() (#9058 / #9061). Exercises the real
 * push_out_host() -> data_input_data -> update_poller_cache() -> poller_item
 * pipeline against an in-memory SQLite connection backed by FakeMySQLPDO.
 */

require_once dirname(__DIR__, 2) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/include/global_constants.php';
require_once dirname(__DIR__, 2) . '/lib/database.php';
require_once dirname(__DIR__, 2) . '/lib/functions.php';
require_once dirname(__DIR__) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__) . '/Helpers/FakeMySQLPDO.php';

if (!defined('VALID_HOST_FIELDS')) {
	define('VALID_HOST_FIELDS', '(hostname|host_id|location|snmp_community|snmp_username|snmp_password|snmp_auth_protocol|snmp_priv_passphrase|snmp_priv_protocol|snmp_context|snmp_engine_id|snmp_version|snmp_port|snmp_timeout|snmp_retries|external_id)');
}

foreach ([
	'CACTI_WEB'          => false,
	'CACTI_SERVER_OS'    => 'unix',
	'POLLER_ID'          => 1,
	'CACTI_PATH_BASE'    => dirname(__DIR__, 2),
	'CACTI_PATH_LIBRARY' => dirname(__DIR__, 2) . '/lib',
	'CACTI_PATH_RRA'     => dirname(__DIR__, 2) . '/rra',
	'CACTI_PATH_LOG'     => sys_get_temp_dir(),
] as $name => $value) {
	if (!defined($name)) {
		define($name, $value);
	}
}

require_once dirname(__DIR__, 2) . '/lib/utility.php';
require_once dirname(__DIR__, 2) . '/lib/plugins.php';

class PushOutHostStatement extends PDOStatement {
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

		return match ($mode) {
			PDO::FETCH_NUM    => array_values($row),
			PDO::FETCH_BOTH   => $row + array_values($row),
			PDO::FETCH_COLUMN => reset($row),
			PDO::FETCH_OBJ    => (object) $row,
			default           => $row,
		};
	}

	public function fetchColumn(int $column = 0) : mixed {
		if ($this->rows === null) {
			return parent::fetchColumn($column);
		}

		$row = $this->rows[$this->cursor++] ?? null;

		return $row === null ? false : (array_values($row)[$column] ?? false);
	}
}

class PushOutHostPDO extends FakeMySQLPDO {
	public function __construct() {
		parent::__construct();
		$this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PushOutHostStatement::class, []]);
	}

	private function translateSql(string $query) : string {
		$query = (string) preg_replace('/\bSQL_NO_CACHE\b/', '', $query);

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

		return $query;
	}

	public function prepare(string $query, array $options = []) : PDOStatement|false {
		return parent::prepare($this->translateSql($query), $options);
	}

	public function exec(string $statement) : int|false {
		return parent::exec($this->translateSql($statement));
	}
}

function push_out_host_seed_db() : PushOutHostPDO {
	$conn = new PushOutHostPDO();

	$conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$conn->exec("INSERT INTO settings (name, value) VALUES ('path_php_binary', '/usr/bin/php'), ('log_verbosity', '3'), ('log_destination', '1')");

	$conn->exec('CREATE TABLE host (
		id INTEGER PRIMARY KEY, poller_id INTEGER, site_id INTEGER, host_template_id INTEGER,
		description TEXT, hostname TEXT, location TEXT, notes TEXT, external_id TEXT,
		snmp_options TEXT, snmp_community TEXT, snmp_version INTEGER, snmp_username TEXT,
		snmp_password TEXT, snmp_auth_protocol TEXT, snmp_priv_passphrase TEXT,
		snmp_priv_protocol TEXT, snmp_context TEXT, snmp_engine_id TEXT, snmp_port INTEGER,
		snmp_timeout INTEGER, snmp_retries INTEGER, disabled TEXT, deleted TEXT
	)');

	$conn->exec('CREATE TABLE data_local (
		id INTEGER PRIMARY KEY, data_template_id INTEGER, host_id INTEGER,
		snmp_query_id INTEGER, snmp_index TEXT
	)');

	$conn->exec('CREATE TABLE data_input (
		id INTEGER PRIMARY KEY, hash TEXT, name TEXT, input_string TEXT, type_id INTEGER
	)');

	$conn->exec('CREATE TABLE data_input_fields (
		id INTEGER PRIMARY KEY, hash TEXT, data_input_id INTEGER, name TEXT,
		data_name TEXT, input_output TEXT, update_rra TEXT, sequence INTEGER,
		type_code TEXT, regexp_match TEXT, allow_nulls TEXT
	)');

	$conn->exec('CREATE TABLE data_template_data (
		id INTEGER PRIMARY KEY, local_data_template_data_id INTEGER, local_data_id INTEGER,
		data_template_id INTEGER, data_input_id INTEGER, name TEXT, data_source_path TEXT,
		active TEXT, rrd_step INTEGER
	)');

	$conn->exec('CREATE TABLE data_template_rrd (
		id INTEGER PRIMARY KEY, local_data_template_rrd_id INTEGER, local_data_id INTEGER,
		data_template_id INTEGER, data_source_name TEXT
	)');

	$conn->exec('CREATE TABLE data_input_data (
		data_input_field_id INTEGER NOT NULL,
		data_template_data_id INTEGER NOT NULL,
		data_template_id INTEGER DEFAULT 0,
		local_data_id INTEGER DEFAULT 0,
		host_id INTEGER DEFAULT 0,
		t_value TEXT DEFAULT NULL,
		value TEXT,
		PRIMARY KEY (data_input_field_id, data_template_data_id)
	)');

	$conn->exec('CREATE TABLE poller_item (
		local_data_id INTEGER NOT NULL, poller_id INTEGER, host_id INTEGER, action INTEGER,
		present INTEGER DEFAULT 1, hostname TEXT, snmp_community TEXT, snmp_version TEXT,
		snmp_username TEXT, snmp_password TEXT, snmp_auth_protocol TEXT, snmp_priv_passphrase TEXT,
		snmp_priv_protocol TEXT, snmp_context TEXT, snmp_engine_id TEXT, snmp_port TEXT,
		snmp_timeout TEXT, snmp_retries TEXT, rrd_name TEXT NOT NULL, rrd_path TEXT,
		rrd_num INTEGER, rrd_step INTEGER, rrd_next_step INTEGER, arg1 TEXT, arg2 TEXT, arg3 TEXT,
		PRIMARY KEY (local_data_id, rrd_name)
	)');

	return $conn;
}

function push_out_host_wire(PDO $conn) : void {
	$GLOBALS['database_hostname']      = 'push_out_host_test';
	$GLOBALS['database_port']          = 0;
	$GLOBALS['database_default']       = 'push_out_host_test';
	$GLOBALS['database_total_queries'] = 0;
	$GLOBALS['config']                 = $GLOBALS['config'] ?? [];
	$GLOBALS['database_sessions']      = ['push_out_host_test:0:push_out_host_test' => $conn];
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('database_total_queries', 'settings');
});

beforeEach(function () {
	$this->saved_globals = [];

	foreach (['database_sessions', 'database_hostname', 'database_port', 'database_default', 'database_total_queries', 'config', 'settings'] as $key) {
		$this->saved_globals[$key] = [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
	}

	$GLOBALS['settings'] = [];
});

afterEach(function () {
	foreach ($this->saved_globals as $key => [$exists, $value]) {
		if ($exists) {
			$GLOBALS[$key] = $value;
		} else {
			unset($GLOBALS[$key]);
		}
	}
});

test('push_out_host populates Ping Host poller_item when template marks <ip> per-data source with empty value and updates on hostname change', function () {
	$conn = push_out_host_seed_db();
	push_out_host_wire($conn);

	$conn->exec("INSERT INTO host (id, poller_id, site_id, host_template_id, description, hostname, snmp_community, snmp_version, snmp_port, snmp_timeout, snmp_retries, disabled, deleted)
		VALUES (101, 1, 0, 0, 'MikroTik', '10.9.8.7', 'public', 2, 161, 500, 3, '', '')");
	$conn->exec("INSERT INTO data_input VALUES (10, 'h10', 'Unix - Ping Host', 'perl <path_cacti>/scripts/ping.pl <ip>', 1)");
	$conn->exec("INSERT INTO data_input_fields VALUES
		(29, 'f29', 10, 'IP Address', 'ip', 'in', '', 1, 'hostname', '', ''),
		(30, 'f30', 10, 'Milliseconds', 'out_ms', 'out', 'on', 0, '', '', '')");
	$conn->exec("INSERT INTO data_local VALUES (501, 7, 101, 0, '')");
	$conn->exec("INSERT INTO data_template_data VALUES
		(70, 0, 0, 7, 10, 'Unix - Ping Host', '', 'on', 300),
		(71, 70, 501, 7, 10, 'MikroTik - Ping Host', '<path_rra>/501.rrd', 'on', 300)");
	$conn->exec("INSERT INTO data_template_rrd VALUES (91, 90, 501, 7, 'ping')");
	// Template row marks <ip> as Use Per-Data Source Value (t_value='on') with empty value
	$conn->exec("INSERT INTO data_input_data VALUES (29, 70, 7, 0, 0, 'on', '')");

	push_out_host(101);

	$ds_val = $conn->query('SELECT value FROM data_input_data WHERE data_input_field_id = 29 AND data_template_data_id = 71')->fetchColumn();
	$arg1   = $conn->query('SELECT arg1 FROM poller_item WHERE local_data_id = 501')->fetchColumn();

	expect($ds_val)->toBe('10.9.8.7')
		->and($arg1)->toContain("ping.pl '10.9.8.7'");

	// Updating the device IP and re-pushing updates both data_input_data and poller_item
	$conn->exec("UPDATE host SET hostname = '10.9.8.99' WHERE id = 101");

	push_out_host(101);

	$ds_val_after = $conn->query('SELECT value FROM data_input_data WHERE data_input_field_id = 29 AND data_template_data_id = 71')->fetchColumn();
	$arg1_after   = $conn->query('SELECT arg1 FROM poller_item WHERE local_data_id = 501')->fetchColumn();

	expect($ds_val_after)->toBe('10.9.8.99')
		->and($arg1_after)->toContain("ping.pl '10.9.8.99'");
});

test('push_out_host pushes host fields even when data_templates save omits unchecked template data_input_data rows', function () {
	$conn = push_out_host_seed_db();
	push_out_host_wire($conn);

	$conn->exec("INSERT INTO host (id, poller_id, site_id, host_template_id, description, hostname, snmp_community, snmp_version, snmp_port, snmp_timeout, snmp_retries, disabled, deleted)
		VALUES (102, 1, 0, 0, 'Router', '10.20.30.40', 'public', 2, 161, 500, 3, '', '')");
	$conn->exec("INSERT INTO data_input VALUES (11, 'h11', 'Ping Unchecked', 'perl <path_cacti>/scripts/ping.pl <ip>', 1)");
	$conn->exec("INSERT INTO data_input_fields VALUES
		(31, 'f31', 11, 'IP Address', 'ip', 'in', '', 1, 'hostname', '', ''),
		(32, 'f32', 11, 'Milliseconds', 'out_ms', 'out', 'on', 0, '', '', '')");
	$conn->exec("INSERT INTO data_local VALUES (502, 8, 102, 0, '')");
	$conn->exec("INSERT INTO data_template_data VALUES
		(80, 0, 0, 8, 11, 'Ping Unchecked', '', 'on', 300),
		(81, 80, 502, 8, 11, 'Router - Ping', '<path_rra>/502.rrd', 'on', 300)");
	$conn->exec("INSERT INTO data_template_rrd VALUES (92, 90, 502, 8, 'ping')");
	// Deliberately insert NO template row into data_input_data for field 31 / template 80

	push_out_host(102);

	$ds_val = $conn->query('SELECT value FROM data_input_data WHERE data_input_field_id = 31 AND data_template_data_id = 81')->fetchColumn();
	$arg1   = $conn->query('SELECT arg1 FROM poller_item WHERE local_data_id = 502')->fetchColumn();

	expect($ds_val)->toBe('10.20.30.40')
		->and($arg1)->toContain("ping.pl '10.20.30.40'");
});

test('push_out_host leaves non-empty template overrides alone while normalizing mixed-case type_code and host_id', function () {
	$conn = push_out_host_seed_db();
	push_out_host_wire($conn);

	$conn->exec("INSERT INTO host (id, poller_id, site_id, host_template_id, description, hostname, snmp_community, snmp_version, snmp_port, snmp_timeout, snmp_retries, disabled, deleted)
		VALUES (103, 1, 0, 0, 'Switch', '10.1.2.3', 's3cr3t-comm', 2, 161, 500, 3, '', '')");
	$conn->exec("INSERT INTO data_input VALUES (12, 'h12', 'Multi Field', 'perl <path_cacti>/scripts/test.pl <ip> <hid> <fixed> <comm> <idx>', 1)");
	$conn->exec("INSERT INTO data_input_fields VALUES
		(41, 'f41', 12, 'Host', 'ip', 'in', '', 1, 'Hostname', '', ''),
		(42, 'f42', 12, 'Host ID', 'hid', 'in', '', 2, 'HOST_ID', '', ''),
		(43, 'f43', 12, 'Fixed IP', 'fixed', 'in', '', 3, 'hostname', '', ''),
		(44, 'f44', 12, 'Community', 'comm', 'in', '', 4, 'snmp_community', '', ''),
		(45, 'f45', 12, 'Index', 'idx', 'in', '', 5, 'index_value', '', ''),
		(46, 'f46', 12, 'Out', 'out', 'out', 'on', 0, '', '', '')");
	$conn->exec("INSERT INTO data_local VALUES (503, 9, 103, 0, '')");
	$conn->exec("INSERT INTO data_template_data VALUES
		(90, 0, 0, 9, 12, 'Multi Field', '', 'on', 300),
		(91, 90, 503, 9, 12, 'Switch - Multi', '<path_rra>/503.rrd', 'on', 300)");
	$conn->exec("INSERT INTO data_template_rrd VALUES (93, 90, 503, 9, 'val')");
	$conn->exec("INSERT INTO data_input_data VALUES
		(41, 90, 9, 0, 0, '', ''),
		(42, 90, 9, 0, 0, 'on', '999'),
		(43, 90, 9, 0, 0, 'on', '192.0.2.10'),
		(44, 90, 9, 0, 0, '', ''),
		(45, 90, 9, 0, 0, '', ''),
		(43, 91, 9, 503, 103, '', '192.0.2.10'),
		(44, 91, 9, 503, 103, '', 'old-comm'),
		(45, 91, 9, 503, 103, '', 'keep-index')");

	push_out_host(103);

	$rows = [];

	foreach ($conn->query('SELECT data_input_field_id, value FROM data_input_data WHERE data_template_data_id = 91 ORDER BY data_input_field_id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$rows[(int) $row['data_input_field_id']] = $row['value'];
	}

	expect($rows[41])->toBe('10.1.2.3')
		->and($rows[42])->toBe('103')
		->and($rows[43])->toBe('192.0.2.10')
		->and($rows[44])->toBe('s3cr3t-comm')
		->and($rows[45])->toBe('keep-index');
});

afterEach(function () : void {
	$this->restoreGlobals();
});
