<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Runs the real data_queries.php data_query_remove() against a sqlite-backed
// database and checks that removing a data query also removes the suggested
// values of its graph template associations, and nothing of another query.

namespace CactiDataQueryRemoveFixture;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/tests/Helpers/FakeMySQLPDO.php';
require $root . '/include/vendor/autoload.php';
require $root . '/lib/database.php';
require $root . '/lib/functions.php';

cacti_fixture_source_function($root . '/data_queries.php', 'data_query_remove', __NAMESPACE__);

$GLOBALS['cacti_fixture_contract'] = [
	'name'      => 'data-query-remove', 'complete' => false, 'assertions' => 0,
	'producers' => ['tests/Fixtures/Core/DataQueryRemove.php', 'tests/Helpers/FixtureCoverage.php', 'tests/Helpers/RequestCoverage.php'],
];

function update_replication_crc(int $poller_id, string $variable) : void {
}

$connection = new \FakeMySQLPDO();

$GLOBALS['database_hostname'] = 'fixture';
$GLOBALS['database_port']     = '3306';
$GLOBALS['database_default']  = 'cacti';
$GLOBALS['database_sessions'] = ['fixture:3306:cacti' => $connection];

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
	$connection->exec("CREATE TABLE $table ($columns)");
}

// data query 1 (associations 10 and 11) is removed, data query 2 (association 20) is kept
$connection->exec('INSERT INTO snmp_query VALUES (1), (2)');
$connection->exec('INSERT INTO snmp_query_graph VALUES (10, 1), (11, 1), (20, 2)');
$connection->exec('INSERT INTO snmp_query_graph_rrd VALUES (10), (11), (20)');
$connection->exec('INSERT INTO snmp_query_graph_rrd_sv VALUES (1, 10), (2, 11), (3, 20)');
$connection->exec('INSERT INTO snmp_query_graph_sv VALUES (1, 10), (2, 11), (3, 20)');
$connection->exec('INSERT INTO host_template_snmp_query VALUES (1), (2)');
$connection->exec('INSERT INTO host_snmp_query VALUES (1), (2)');
$connection->exec('INSERT INTO host_snmp_cache VALUES (1), (2)');

data_query_remove(1);

$id_column = [
	'snmp_query'       => 'id',
	'snmp_query_graph' => 'snmp_query_id',
];

foreach (array_keys($tables) as $table) {
	$column = $id_column[$table] ?? (str_starts_with($table, 'snmp_query_graph_') ? 'snmp_query_graph_id' : 'snmp_query_id');
	$left   = array_map('intval', $connection->query("SELECT $column FROM $table")->fetchAll(\PDO::FETCH_COLUMN));
	$kept   = str_starts_with($table, 'snmp_query_graph_') ? [20] : [2];

	if ($left !== $kept) {
		throw new RuntimeException("$table kept " . json_encode($left) . ', expected ' . json_encode($kept));
	}

	$GLOBALS['cacti_fixture_contract']['assertions']++;
}

$GLOBALS['cacti_fixture_contract']['complete'] = true;

print "Data query remove passed\n";
