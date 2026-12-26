<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Stream data sources are written to poller_output_boost by a Stream
 * receiver and never have poller items.  Boost must still resolve their RRD
 * path and update template, while every other data source keeps resolving
 * through poller_item.
 */

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once CACTI_PATH_LIBRARY . '/database.php';
require_once CACTI_PATH_LIBRARY . '/boost.php';

/**
 * A statement that fails when the Stream metadata query runs, as on a lost table.
 */
class BoostStreamFailingStatement extends PDOStatement {
	protected function __construct() {
	}

	public function execute(?array $params = null) : bool {
		if (str_contains($this->queryString, 'FROM data_local')) {
			throw new PDOException('Table does not exist', 1146);
		}

		return parent::execute($params);
	}
}

/**
 * A statement that finds no data source when its path is read, as when it was
 * deleted after the Stream metadata was read.
 */
class BoostStreamVanishingPathStatement extends PDOStatement {
	protected function __construct() {
	}

	public function execute(?array $params = null) : bool {
		if (str_contains($this->queryString, 'SELECT name, data_source_path')) {
			throw new PDOException('Data source removed', 1146);
		}

		return parent::execute($params);
	}
}

/**
 * Adds what generate_data_source_path() reads: the settings, the Device and the
 * data query columns of data_local.
 *
 * @return PDO The test connection.
 */
function boost_stream_generated_path_schema() : PDO {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$pdo = $database_sessions["$database_hostname:$database_port:$database_default"];
	$pdo->exec('CREATE TABLE IF NOT EXISTS settings (name TEXT PRIMARY KEY, value TEXT)');
	$pdo->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, description TEXT, hostname TEXT)');
	$pdo->exec("INSERT INTO host VALUES (1, 'leaf1', 'leaf1')");
	$pdo->exec('ALTER TABLE data_local ADD COLUMN snmp_query_id INTEGER DEFAULT 0');
	$pdo->exec("ALTER TABLE data_local ADD COLUMN snmp_index TEXT DEFAULT ''");

	return $pdo;
}

beforeEach(function (): void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->saved = [$database_sessions, $database_hostname, $database_port, $database_default];

	$pdo = new FakeMySQLPDO();

	$pdo->exec('CREATE TABLE data_local (id INTEGER PRIMARY KEY, data_template_id INTEGER, host_id INTEGER)');
	$pdo->exec("CREATE TABLE data_template_data (local_data_id INTEGER, name TEXT, data_source_path TEXT, data_input_id INTEGER, active TEXT DEFAULT 'on')");
	$pdo->exec('CREATE TABLE data_input (id INTEGER PRIMARY KEY, type_id INTEGER)');
	$pdo->exec('CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, local_data_id INTEGER, data_source_name TEXT)');
	$pdo->exec('CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, task_item_id INTEGER)');
	$pdo->exec('CREATE TABLE poller_item (local_data_id INTEGER, rrd_name TEXT, rrd_path TEXT)');

	$pdo->prepare('INSERT INTO data_input (id, type_id) VALUES (1, ?), (2, ?)')->execute([DATA_INPUT_TYPE_SCRIPT, DATA_INPUT_TYPE_STREAM]);

	// 9101 is a templated Stream data source with one data source item left off its graph
	$pdo->exec('INSERT INTO data_local (id, data_template_id, host_id) VALUES (9101, 5, 1), (9102, 6, 1), (9103, 6, 1)');
	$pdo->exec("INSERT INTO data_template_data (local_data_id, name, data_source_path, data_input_id) VALUES
		(9101, 'stream', '<path_rra>/stream_9101.rrd', 2),
		(9102, 'script', '<path_rra>/script_9102.rrd', 1),
		(9103, 'script', '<path_rra>/script_9103.rrd', 1)");
	$pdo->exec("INSERT INTO data_template_rrd (id, local_data_id, data_source_name) VALUES
		(1, 9101, 'usage_user'), (2, 9101, 'usage_system'), (3, 9101, 'usage_unused'),
		(4, 9102, 'value'), (5, 9103, 'value')");
	$pdo->exec('INSERT INTO graph_templates_item (id, task_item_id) VALUES (1, 1), (2, 2), (3, 2), (4, 4), (5, 5)');

	// 9102 is polled, 9103 is a non Stream data source without poller items
	$pdo->exec("INSERT INTO poller_item (local_data_id, rrd_name, rrd_path) VALUES (9102, 'value', '/polled/script_9102.rrd')");

	$database_hostname = 'boost_stream_test_host';
	$database_port     = '0';
	$database_default  = 'boost_stream_test_db';

	$database_sessions["$database_hostname:$database_port:$database_default"] = $pdo;
});

afterEach(function (): void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->saved;
});

test('a Stream data source without poller items resolves from the data source', function (): void {
	expect(boost_get_rrd_filename_and_template(9101))->toBe([
		'rrd_path'     => CACTI_PATH_RRA . '/stream_9101.rrd',
		'rrd_template' => 'usage_system:usage_user'
	]);
});

test('the Stream metadata reports data source items without a graph item as unused', function (): void {
	$metadata = boost_get_stream_rrd_metadata([9101, 9102, 9103]);

	expect(array_keys($metadata))->toBe([9101])
		->and($metadata[9101]['unused'])->toBe(['usage_unused' => 'usage_unused']);
});

test('a polled data source still resolves through poller_item', function (): void {
	expect(boost_get_rrd_filename_and_template(9102))->toBe([
		'rrd_path'     => '/polled/script_9102.rrd',
		'rrd_template' => 'value'
	]);
});

test('a non Stream data source without poller items stays unresolved', function (): void {
	expect(boost_get_rrd_filename_and_template(9103)['rrd_path'])->toBe('');
});

test('bulk Boost skips the ungraphed fields of templated Stream data sources, as their update template leaves them out', function (): void {
	require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

	$names = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/Boost/StreamUnusedNamesProbe.php');

	expect($names)->toBe(['21' => ['spare' => 'spare'], '22' => ['drops' => 'drops'], '23' => []]);
});

test('a Stream data source without a stored path gets the generated one', function (): void {
	$pdo = boost_stream_generated_path_schema();
	$pdo->exec("UPDATE data_template_data SET data_source_path = '' WHERE local_data_id = 9101");

	expect(boost_get_stream_rrd_metadata([9101])[9101]['rrd_path'])->toBe(CACTI_PATH_RRA . '/leaf1_usage_user_9101.rrd');
});

test('a Stream data source removed while its path is read fails the lookup, so Boost retains its rows', function (): void {
	$pdo = boost_stream_generated_path_schema();
	$pdo->exec('INSERT INTO data_local (id, data_template_id, host_id) VALUES (9106, 5, 1)');
	$pdo->exec("INSERT INTO data_template_data (local_data_id, name, data_source_path, data_input_id) VALUES (9106, 'stream', '', 2)");
	$pdo->exec("INSERT INTO data_template_rrd (id, local_data_id, data_source_name) VALUES (16, 9106, 'value')");
	$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [BoostStreamVanishingPathStatement::class]);

	expect(boost_get_stream_rrd_metadata([9106]))->toBeFalse();
});

test('a disabled Stream data source no longer resolves, as a disabled polled one does not', function (): void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$database_sessions["$database_hostname:$database_port:$database_default"]->exec("UPDATE data_template_data SET active = '' WHERE local_data_id = 9101");

	expect(boost_get_stream_rrd_metadata([9101]))->toBe([])
		->and(boost_get_rrd_filename_and_template(9101)['rrd_path'])->toBe('');
});

test('stored Stream paths resolve with the batch, and an escaping one through get_data_source_path()', function (): void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$pdo = $database_sessions["$database_hostname:$database_port:$database_default"];
	// get_data_source_path() caches the fallback by id across tests.
	$pdo->exec("INSERT INTO data_template_data (local_data_id, name, data_source_path, data_input_id) VALUES (9107, 'stream', 'bare_9107.rrd', 2)");
	$pdo->exec("UPDATE data_template_data SET data_source_path = 'bare_9101.rrd' WHERE local_data_id = 9101");

	expect(boost_get_stream_rrd_metadata([9101])[9101]['rrd_path'])->toBe(CACTI_PATH_RRA . '/bare_9101.rrd')
		->and(boost_expand_stream_rrd_path(9101, '<path_rra>/stream_9101.rrd'))->toBe(CACTI_PATH_RRA . '/stream_9101.rrd')
		->and(boost_expand_stream_rrd_path(9107, '<path_rra>/../../www/9107.rrd'))->not->toContain('..')
		->and(boost_expand_stream_rrd_path(9107, '<path_rra>/../../www/9107.rrd'))->toBe(CACTI_PATH_RRA . '/bare_9107.rrd');
});

test('a failed Stream lookup yields no metadata, so Boost retains the rows instead of dropping them', function (): void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$pdo = $database_sessions["$database_hostname:$database_port:$database_default"];
	$pdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [BoostStreamFailingStatement::class]);

	expect(boost_get_rrd_filename_and_template(9101))->toBe([]);
});

// The on-demand drain is driven end to end by BoostOnDemandFailureTest's no-path scenario
test('the scheduled Boost drain parks a data source without resolved metadata for a retry', function (): void {
	$poller = file_get_contents(CACTI_PATH_BASE . '/poller_boost.php');
	$lookup = strpos($poller, '$rrd_data     = boost_get_rrd_filename_and_template($item[\'local_data_id\']);');

	expect($lookup)->toBeInt()
		->and(substr($poller, $lookup, 400))->toContain('if (!cacti_sizeof($rrd_data)) {')
		->and(substr($poller, $lookup, 400))->toContain('$failed_ids[(int) $item[\'local_data_id\']]');
});

test('the Stream metadata of no valid data source ids is empty, and of a failed read false', function (): void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	expect(boost_get_stream_rrd_metadata([0, -3]))->toBe([]);

	$pdo = $database_sessions["$database_hostname:$database_port:$database_default"];

	// The failure is logged, which reads the settings
	$pdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [BoostStreamFailingStatement::class]);

	expect(boost_get_stream_rrd_metadata([9101]))->toBeFalse();
});
