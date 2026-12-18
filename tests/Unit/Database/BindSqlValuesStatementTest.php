<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace CactiBindSqlValuesUnit;

require_once dirname(__DIR__, 2) . '/Helpers/BindSqlStatements.php';

/*
 * Each row of tests/fixtures/BindSqlValuesStatements.json names a statement in
 * a production file, the variables it reads and the SQL and values it must
 * send. The statement runs unchanged against recording stubs.
 */

/** @return array<string, array{0: array<string, mixed>}> */
function statement_rows() : array {
	$rows = [];

	$fixture = file_get_contents(dirname(__DIR__, 2) . '/fixtures/BindSqlValuesStatements.json');

	foreach (json_decode($fixture, true, 512, JSON_THROW_ON_ERROR) as $index => $row) {
		$rows[$row['file'] . ' #' . $index] = [$row];
	}

	return $rows;
}

/** @return array{0: string, 1: array<int, mixed>, 2: string} */
function only_query() : array {
	expect(Recorder::$queries)->toHaveCount(1);
	[$function, $sql, $params] = Recorder::$queries[0];
	expect(substr_count($sql, '?'))->toBe(count($params))
		->and(array_is_list($params))->toBeTrue();

	return [preg_replace('/\s+/', ' ', trim($sql)), $params, $function];
}

beforeEach(function () : void {
	Recorder::reset();
	$this->session = $_SESSION ?? null;
});

afterEach(function () : void {
	if ($this->session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $this->session;
	}
});

test('a converted statement sends its own SQL and binds every value', function (array $row) : void {
	$_SESSION = $row['session'] ?? [];
	run_statements($row['file'], $row['needles'], $row['locals']);

	[$sql, $params, $function] = only_query();
	expect($function)->toBe($row['function'])
		->and($sql)->toBe($row['sql'])
		->and($params)->toBe($row['params']);
})->with(statement_rows());

/**
 * The statements that ran, as [SQL with single spaces, values, connection].
 *
 * @return array<int, array{0: string, 1: array<int, mixed>, 2: mixed}>
 */
function ran() : array {
	return array_map(static function (array $query) : array {
		expect(substr_count($query[1], '?'))->toBe(count($query[2]));

		return [preg_replace('/\s+/', ' ', trim($query[1])), $query[2], $query[3]];
	}, Recorder::$queries);
}

function delete_where(string $table, string $column, string $in) : string {
	return 'DELETE FROM ' . $table . ' WHERE ' . $column . ' ' . $in;
}

test('removing data sources binds each chunk of ids, the purge method and the remote copies', function () : void {
	load_function('lib/poller.php', 'get_remote_poller_ids_from_data_sources');
	load_function('lib/api_data_source.php', 'api_data_source_remove_multi');
	Recorder::$request = ['config' => ['rrd_autoclean' => 'on', 'rrd_autoclean_method' => '2', 'boost_rrd_update_enable' => 'on'], 'remote' => 'conn'];
	// pollers of the chunk, then the data template data rows of the chunk
	Recorder::$results = [[['poller_id' => '2']], [['id' => '501'], ['id' => '502']]];

	api_data_source_remove_multi([11, 12, 13]);

	$ids   = ['11', '12', '13'];
	$in    = 'IN (?, ?, ?)';
	$stats = static fn (string $table) : array => [delete_where($table, 'local_data_id', 'IN(?, ?, ?)'), ['11', '12', '13'], false];
	$input = delete_where('data_input_data', 'data_template_data_id', 'IN (?,?)');
	expect(ran())->toBe([
		['SELECT DISTINCT poller_id FROM host AS h INNER JOIN data_local AS dl ON h.id = dl.host_id WHERE poller_id != 1 AND dl.id IN (?, ?, ?)', $ids, false],
		['SELECT id FROM data_template_data WHERE local_data_id ' . $in, $ids, false],
		[$input, ['501', '502'], false],
		[$input, ['501', '502'], 'conn'],
		["INSERT INTO data_source_purge_action (local_data_id, name, action) SELECT local_data_id, REPLACE(data_source_path, '<path_rra>/', ''), ? FROM data_template_data WHERE local_data_id " . $in . ' ON DUPLICATE KEY UPDATE action=VALUES(action)', ['2', '11', '12', '13'], false],
		[delete_where('data_template_data', 'local_data_id', $in), $ids, false],
		[delete_where('data_template_rrd', 'local_data_id', $in), $ids, false],
		[delete_where('poller_item', 'local_data_id', $in), $ids, false],
		[delete_where('data_local', 'id', $in), $ids, false],
		[delete_where('data_debug', 'datasource', $in), $ids, false],
		$stats('data_source_stats_daily'),
		$stats('data_source_stats_hourly'),
		$stats('data_source_stats_hourly_cache'),
		$stats('data_source_stats_hourly_last'),
		$stats('data_source_stats_monthly'),
		$stats('data_source_stats_weekly'),
		$stats('data_source_stats_yearly'),
		[delete_where('poller_output', 'local_data_id', $in), $ids, false],
		[delete_where('data_template_data', 'local_data_id', $in), $ids, 'conn'],
		[delete_where('data_template_rrd', 'local_data_id', $in), $ids, 'conn'],
		[delete_where('poller_item', 'local_data_id', $in), $ids, 'conn'],
		[delete_where('data_local', 'id', $in), $ids, 'conn'],
		[delete_where('poller_output', 'local_data_id', $in), $ids, 'conn'],
	])->and(Recorder::$request['crc'])->toBe(['2']);
});

test('removing more than one chunk of data sources keeps each chunk and each batch of rows in its own statement', function () : void {
	load_function('lib/poller.php', 'get_remote_poller_ids_from_data_sources');
	load_function('lib/api_data_source.php', 'api_data_source_remove_multi');
	Recorder::$request = ['config' => ['boost_rrd_update_enable' => '']];
	$rows              = array_map(static fn (int $id) : array => ['id' => $id], range(1, 1001));
	// first chunk: no pollers, 1001 rows; second chunk: no pollers, no rows
	Recorder::$results = [[], $rows, [], []];

	api_data_source_remove_multi(range(1, 1001));

	$queries = ran();
	$input   = array_values(array_filter($queries, static fn (array $q) : bool => str_starts_with($q[0], 'DELETE FROM data_input_data')));
	expect($input)->toHaveCount(2)
		->and($input[0][1])->toBe(range(1, 1000))
		->and(substr_count($input[0][0], '?'))->toBe(1000)
		->and($input[1][1])->toBe([1001]);

	$boost = array_values(array_filter($queries, static fn (array $q) : bool => str_starts_with($q[0], 'DELETE FROM poller_output_boost')));
	expect($boost)->toHaveCount(2)
		->and($boost[0][1])->toBe(array_map('strval', range(1, 1000)))
		->and($boost[1][1])->toBe(['1001'])
		->and(substr_count($boost[1][0], '?'))->toBe(1);
	expect(array_filter($queries, static fn (array $q) : bool => str_starts_with($q[0], 'INSERT INTO data_source_purge_action')))->toBe([])
		->and(Recorder::$request)->not->toHaveKey('crc');
});

test('disabling data sources binds each batch of ids and the remote copies', function () : void {
	load_function('lib/api_data_source.php', 'api_data_source_disable_multi');
	Recorder::$request = ['remote' => 'conn'];
	// 1000 ids flush a batch, the last id is a second batch; both batches find poller 3
	Recorder::$results = [[['poller_id' => '3']], [['poller_id' => '3']]];

	api_data_source_disable_multi(range(1, 1001));

	$queries = ran();
	expect($queries)->toHaveCount(10);
	$first = array_slice($queries, 0, 5);
	$last  = array_slice($queries, 5);

	foreach ([[$first, range(1, 1000)], [$last, [1001]]] as [$batch, $ids]) {
		$in = 'IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')';
		expect($batch)->toBe([
			['SELECT poller_id FROM poller_item WHERE local_data_id ' . str_replace('IN (', 'IN(', $in), $ids, false],
			['DELETE FROM poller_item WHERE local_data_id ' . $in, $ids, false],
			["UPDATE data_template_data SET active='' WHERE local_data_id " . $in, $ids, false],
			['DELETE FROM poller_item WHERE local_data_id ' . $in, $ids, 'conn'],
			["UPDATE data_template_data SET active='' WHERE local_data_id " . $in, $ids, 'conn'],
		]);
	}

	// the same poller is refreshed once, not once per batch
	expect(Recorder::$request['crc'])->toBe(['3']);
});

test('the remote poller lookups bind the graph, data source and device ids', function () : void {
	load_function('lib/poller.php', 'get_remote_poller_ids_from_graphs');
	load_function('lib/poller.php', 'get_remote_poller_ids_from_data_sources');
	load_function('lib/poller.php', 'get_remote_poller_ids_from_devices');

	foreach (['graphs' => 'gl.id', 'data_sources' => 'dl.id', 'devices' => 'id'] as $kind => $column) {
		Recorder::reset();
		Recorder::$results = [[['poller_id' => '4'], ['poller_id' => '5']]];
		$function          = __NAMESPACE__ . '\\get_remote_poller_ids_from_' . $kind;
		$ids               = [21, 22, 23];

		expect($function($ids))->toBe(['4' => '4', '5' => '5']);
		[$sql, $params] = only_query();
		expect($params)->toBe(['21', '22', '23'])
			->and($sql)->toEndWith('AND ' . $column . ' IN (?, ?, ?)');

		Recorder::reset();
		$none = '';
		expect($function($none))->toBe([])
			->and(Recorder::$queries)->toBe([]);

		/* core callers never pass an empty list, a plugin may */
		Recorder::reset();
		$none = [];
		expect($function($none))->toBe([])
			->and(Recorder::$queries)->toBe([]);
	}
});

test('poller output cleanup binds the ids found for each queued item', function () : void {
	run_statements('lib/poller.php', [['$ids = explode('], ["db_execute_prepared('DELETE FROM poller_output WHERE local_data_id IN("]], ['item' => ['local_data_ids' => '31,32,33']]);

	expect(ran())->toBe([[delete_where('poller_output', 'local_data_id', 'IN(?,?,?)'), ['31', '32', '33'], false]]);
});

test('discovered devices are stored with bound values and the current time', function () : void {
	$device = [];

	foreach (['dnsname', 'ip_address', 'snmp_community', 'snmp_version', 'snmp_port', 'snmp_username', 'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_sysName', 'snmp_sysLocation', 'snmp_sysContact', 'snmp_sysDescr', 'snmp_sysUptime', 'os'] as $key) {
		$device[$key] = "o'" . $key;
	}
	$values = array_values($device);

	foreach ([0 => [...array_slice($values, 0, 17)], 1 => array_slice($values, 0, 16)] as $nth => $expected) {
		Recorder::reset();
		$before = time();
		run_statements('poller_automation.php', [["db_execute_prepared('REPLACE INTO automation_devices", $nth]], ['network_id' => 9, 'device' => $device]);
		[$sql, $params] = only_query();

		$time = array_pop($params);
		expect($params)->toBe([9, ...$expected])
			->and($time)->toBeGreaterThanOrEqual($before)
			->and($time)->toBeLessThanOrEqual(time())
			->and($sql)->toContain($nth === 0 ? '?, 1, 1, ?)' : '"", 0, 1, ?)');
	}
});

test('the boost output length setting binds the time and length', function () : void {
	$before = time();
	run_statements('utilities.php', [['db_execute_prepared("REPLACE INTO settings (name, value) VALUES (\'boost_max_output_length\'']], ['max_length' => 1234]);
	[$sql, $params] = only_query();

	expect($params)->toHaveCount(1)
		->and($params[0])->toMatch('/^\d+:1234$/')
		->and((int) $params[0])->toBeGreaterThanOrEqual($before)
		->and($sql)->toContain("'boost_max_output_length', ?");
});

test('the template export file name comes from a bound title lookup', function () : void {
	Recorder::$request = ['export_type' => 'graph_template', 'export_item_id' => "7' OR '1'='1"];
	Recorder::$results = ['My Template'];
	$types             = ['graph_template' => ['title_sql' => 'SELECT name FROM graph_templates WHERE id=|id|']];

	run_statements('templates_export.php', [['$item_name = db_fetch_cell_prepared('], ["header('Content-Disposition: attachment; filename=cacti_'"]], ['export_types' => $types, 'export_type' => 'graph_template']);
	[$sql, $params] = only_query();

	expect($sql)->toBe('SELECT name FROM graph_templates WHERE id=?')
		->and($params)->toBe(["7' OR '1'='1"])
		->and(Recorder::$headers)->toBe(['Content-Disposition: attachment; filename=cacti_graph_template_' . strtolower(clean_up_file_name('My Template')) . '.xml']);
});

test('repair_graphs filters by device only when one is given', function () : void {
	run_statements('cli/repair_graphs.php', [['$graph = db_fetch_assoc_prepared(\'SELECT *']], ['graph_template_id' => 6]);
	[$sql, $params] = only_query();
	expect($params)->toBe([6])
		->and($sql)->toBe('SELECT * FROM graph_local WHERE graph_template_id = ?');

	Recorder::reset();
	run_statements('cli/repair_graphs.php', [['$graph = db_fetch_assoc_prepared(\'SELECT *']], ['graph_template_id' => 6, 'host_id' => 8]);
	[$sql, $params] = only_query();
	expect($params)->toBe([8, 6])
		->and($sql)->toBe('SELECT * FROM graph_local WHERE host_id = ? AND graph_template_id = ?');
});

test('removing data sources copies full batches of rows and the boost table to a remote poller', function () : void {
	load_function('lib/poller.php', 'get_remote_poller_ids_from_data_sources');
	load_function('lib/api_data_source.php', 'api_data_source_remove_multi');
	Recorder::$request = ['config' => ['boost_rrd_update_enable' => ''], 'remote' => 'conn'];
	$rows              = array_map(static fn (int $id) : array => ['id' => $id], range(1, 1000));
	Recorder::$results = [[['poller_id' => '2']], $rows];

	api_data_source_remove_multi([41, 42]);

	$input = array_values(array_filter(ran(), static fn (array $q) : bool => str_starts_with($q[0], 'DELETE FROM data_input_data')));
	expect($input)->toHaveCount(2)
		->and($input[0][1])->toBe(range(1, 1000))
		->and($input[0][2])->toBeFalse()
		->and($input[1][1])->toBe(range(1, 1000))
		->and($input[1][2])->toBe('conn')
		->and($input[0][0])->toBe(delete_where('data_input_data', 'data_template_data_id', 'IN (' . implode(',', array_fill(0, 1000, '?')) . ')'))
		->and($input[1][0])->toBe($input[0][0]);

	$boost = array_values(array_filter(ran(), static fn (array $q) : bool => str_starts_with($q[0], 'DELETE FROM poller_output_boost')));
	expect($boost)->toBe([
		[delete_where('poller_output_boost', 'local_data_id', 'IN (?, ?)'), ['41', '42'], false],
		[delete_where('poller_output_boost', 'local_data_id', 'IN (?, ?)'), ['41', '42'], 'conn'],
	]);
});

test('id lists with gaps in their keys still bind as plain lists', function (string $file, array $needles, array $locals, array $expected) : void {
	run_statements($file, $needles, $locals);

	$last = Recorder::$queries[array_key_last(Recorder::$queries)];
	expect($last[2])->toBe($expected)
		->and(substr_count($last[1], '?'))->toBe(count($expected));
})->with([
	'remove_device' => ['cli/remove_device.php', [['$hosts = db_fetch_assoc_prepared(']], ['ids' => [3 => 31, 7 => 71]], [31, 71]],
	'poller_spikekill' => ['poller_spikekill.php', [['$rrdfiles = array_rekey(db_fetch_assoc_prepared(']], ['templates' => [4 => 41, 9 => 91]], [41, 91]],
	'variables local data ids' => ['lib/variables.php', [['$data_template_data_id = db_fetch_cell_prepared(']], ['local_data_ids' => [2 => 21, 5 => 51]], [21, 51]],
]);

test('cmd_realtime binds the data source ids and then the device ids as one list', function () : void {
	Recorder::$results = [[['id' => 1], ['id' => 2]]];
	run_statements('cmd_realtime.php', [['$polling_items = db_fetch_assoc_prepared(']], ['ids' => [6 => 61, 8 => 81], 'hosts' => [5 => 5, 9 => 9]]);

	expect(Recorder::$queries[0][2])->toBe([61, 81, 5, 9]);
});

test('add_perms rejects a missing, zero or unknown host before it lists graphs', function (array $locals, bool $found, bool $rejected) : void {
	Recorder::$results = [$found ? 5 : 0];
	$result = run_condition('cli/add_perms.php', "db_fetch_cell_prepared('SELECT id FROM host WHERE id = ?'", '$rejected = true; else $rejected = false;', $locals + ['rejected' => null]);
	$result = $result['rejected'];

	expect($result)->toBe($rejected);
})->with([
	'unset host'   => [[], true, true],
	'host zero'    => [['hostId' => 0], true, true],
	'unknown host' => [['hostId' => 9], false, true],
	'known host'   => [['hostId' => 5], true, false],
]);

// tests/Unit/Core/StructureRraPathsLockTest.php covers the repeated tries
test('structure_rra_paths binds the name of the boost lock', function () : void {
	Recorder::$results = [1];
	run_statements('cli/structure_rra_paths.php', [["db_fetch_cell_prepared('SELECT GET_LOCK(?, 1)'"]], ['local_data_id' => 77]);

	expect(count(Recorder::$queries))->toBe(1)
		->and(Recorder::$queries[0][2])->toBe(['boost.single_ds.77']);
});
