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
 * data_query_remove() in data_queries.php deletes a data query and the rows
 * that belong to it.  The suggested values of its graph template
 * associations (snmp_query_graph_sv and snmp_query_graph_rrd_sv) must go
 * with it, or they are left behind as orphans.
 *
 * The function is extracted from data_queries.php and run in a child process
 * against a sqlite-backed FakeMySQLPDO, so the stubs it needs do not leak into
 * the rest of the suite.
 */

function _data_query_remove_run() : array {
	$root = dirname(__DIR__, 4);
	$src  = file_get_contents($root . '/data_queries.php');

	if (preg_match('/^function data_query_remove\(int \$id\).*?^\}/sm', $src, $m) !== 1) {
		throw new RuntimeException('could not locate data_query_remove() in data_queries.php');
	}

	$stub = <<<'PHP'
<?php
require $argv[1] . '/tests/Helpers/FakeMySQLPDO.php';
require $argv[1] . '/include/vendor/autoload.php';
require $argv[1] . '/lib/database.php';
require $argv[1] . '/lib/functions.php';

function update_replication_crc($poller_id, $variable) {
}

$conn = new FakeMySQLPDO();

$database_hostname = 'fake';
$database_port     = '3306';
$database_default  = 'cacti';
$database_sessions = ["$database_hostname:$database_port:$database_default" => $conn];

$tables = [
	'snmp_query'               => 'id INTEGER',
	'snmp_query_graph'         => 'id INTEGER, snmp_query_id INTEGER',
	'snmp_query_graph_rrd'     => 'snmp_query_graph_id INTEGER',
	'snmp_query_graph_rrd_sv'  => 'id INTEGER, snmp_query_graph_id INTEGER',
	'snmp_query_graph_sv'      => 'id INTEGER, snmp_query_graph_id INTEGER',
	'host_template_snmp_query' => 'snmp_query_id INTEGER',
	'host_snmp_query'          => 'snmp_query_id INTEGER',
	'host_snmp_cache'          => 'snmp_query_id INTEGER',
];

foreach ($tables as $table => $columns) {
	$conn->exec("CREATE TABLE $table ($columns)");
}

// data query 1 (graphs 10, 11) is removed, data query 2 (graph 20) is kept
$conn->exec('INSERT INTO snmp_query VALUES (1), (2)');
$conn->exec('INSERT INTO snmp_query_graph VALUES (10, 1), (11, 1), (20, 2)');
$conn->exec('INSERT INTO snmp_query_graph_rrd VALUES (10), (11), (20)');
$conn->exec('INSERT INTO snmp_query_graph_rrd_sv VALUES (1, 10), (2, 11), (3, 20)');
$conn->exec('INSERT INTO snmp_query_graph_sv VALUES (1, 10), (2, 11), (3, 20)');
$conn->exec('INSERT INTO host_template_snmp_query VALUES (1), (2)');
$conn->exec('INSERT INTO host_snmp_query VALUES (1), (2)');
$conn->exec('INSERT INTO host_snmp_cache VALUES (1), (2)');

eval($argv[2]);

data_query_remove(1);

$left = [];

foreach (array_keys($tables) as $table) {
	$left[$table] = (int) $conn->query("SELECT COUNT(*) FROM $table")->fetchColumn();
}

$left['sv_ids'] = array_map('intval', $conn->query('SELECT snmp_query_graph_id FROM snmp_query_graph_sv UNION ALL SELECT snmp_query_graph_id FROM snmp_query_graph_rrd_sv')->fetchAll(PDO::FETCH_COLUMN));

print json_encode($left);
PHP;

	$script = tempnam(sys_get_temp_dir(), 'cacti_dqr_');
	file_put_contents($script, $stub);

	$cmd = escapeshellarg(PHP_BINARY) . ' ' .
		escapeshellarg($script) . ' ' .
		escapeshellarg($root) . ' ' .
		escapeshellarg($m[0]) . ' 2>&1';

	$output = [];
	$status = 0;
	exec($cmd, $output, $status);

	unlink($script);

	expect($status)->toBe(0, 'removing the data query must not error: ' . implode("\n", $output));

	return json_decode(implode("\n", $output), true);
}

test('removing a data query removes the suggested values of its graph associations', function () {
	$left = _data_query_remove_run();

	expect($left['snmp_query_graph_sv'])->toBe(1)
		->and($left['snmp_query_graph_rrd_sv'])->toBe(1)
		->and($left['sv_ids'])->toBe([20, 20]);
});

test('removing a data query still removes its other rows and keeps other data queries', function () {
	$left = _data_query_remove_run();

	expect($left['snmp_query'])->toBe(1)
		->and($left['snmp_query_graph'])->toBe(1)
		->and($left['snmp_query_graph_rrd'])->toBe(1)
		->and($left['host_template_snmp_query'])->toBe(1)
		->and($left['host_snmp_query'])->toBe(1)
		->and($left['host_snmp_cache'])->toBe(1);
});
