<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A Data Source has one poller item for each OID. The file list of DSStats
 * returned the RRDfile once per item, so several workers read the same file.
 */

namespace DsstatsFileListTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function db_fetch_assoc($sql) {
	return $GLOBALS['dsstats_list_pdo']->query(str_replace('""', "''", $sql))->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_cell($sql) {
	return $GLOBALS['dsstats_list_pdo']->query(str_replace('""', "''", $sql))->fetchColumn();
}

beforeEach(function () {
	if (!function_exists(__NAMESPACE__ . '\\get_rrdfile_names')) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/dsstats.php', 'get_rrdfile_names', __NAMESPACE__);
	}

	$pdo = new \PDO('sqlite::memory:');
	$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
	$pdo->exec('CREATE TABLE data_template_data (local_data_id INTEGER, data_source_path TEXT, data_input_id INTEGER)');
	$pdo->exec('CREATE TABLE data_input (id INTEGER PRIMARY KEY, type_id INTEGER)');
	$pdo->exec('CREATE TABLE poller_item (local_data_id INTEGER, rrd_name TEXT, rrd_num INTEGER)');
	$pdo->exec("INSERT INTO data_template_data VALUES (2, '<path_rra>/2.rrd', 0), (1, '<path_rra>/1.rrd', 0)");
	$pdo->exec("INSERT INTO poller_item VALUES (1, 'a', 3), (1, 'b', 3), (1, 'c', 3), (2, 'a', 1)");

	$GLOBALS['dsstats_list_pdo'] = $pdo;
});

test('an RRDfile with several Data Sources is listed once', function () {
	expect(array_column(get_rrdfile_names(1, 1), 'local_data_id'))->toBe(array(1, 2));

	$ids = array();

	for ($thread = 1; $thread <= 4; $thread++) {
		$ids = array_merge($ids, array_column(get_rrdfile_names($thread, 4), 'local_data_id'));
	}

	expect($ids)->toBe(array(1, 2));
});
