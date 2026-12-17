<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Use a disposable MariaDB or MySQL database with the Cacti schema. RRDcheck
 * must run under ONLY_FULL_GROUP_BY, the default of MySQL 5.7 and later. All
 * test writes use connection-local temporary copies of the application tables.
 */

namespace RrdcheckGroupByFixture;

require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';

function db() {
	return $GLOBALS['rrdcheck_groupby']['db'];
}

function db_fetch_assoc($sql) {
	$statement = db()->query($sql);

	if ($statement === false) {
		throw new \RuntimeException(implode(' ', db()->errorInfo()));
	}

	$rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
	$GLOBALS['rrdcheck_groupby']['profiles'] = $rows;

	return $rows;
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	$statement = db()->prepare($sql);

	if ($statement === false) {
		throw new \RuntimeException(implode(' ', db()->errorInfo()));
	}

	if ($statement->execute($params) === false) {
		throw new \RuntimeException(implode(' ', $statement->errorInfo()));
	}

	return $statement->fetchAll(\PDO::FETCH_ASSOC);
}

function read_poller_interval() {
	return 300;
}

function rrdcheck_debug($message) {
}

function read_config_option($name) {
	return $name == 'rrdcheck_parallel' ? 1 : 0;
}

function set_config_option($name, $value) {
}

function rrdcheck_rrdtool_init() {
	return array('process', array());
}

function rrdcheck_rrdtool_close($process) {
}

beforeAll(function () {
	\cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/rrdcheck.php', 'do_rrdcheck', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/rrdcheck.php', 'get_rrdfiles', __NAMESPACE__);
});

beforeEach(function () {
	if (!getenv('CACTI_TEST_MYSQL_DSN')) {
		$this->markTestSkipped('Requires a disposable Cacti database');
	}

	$this->db = new \PDO(getenv('CACTI_TEST_MYSQL_DSN'), getenv('CACTI_TEST_MYSQL_USER'), getenv('CACTI_TEST_MYSQL_PASS'), array(
		\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT
	));

	foreach (array('data_source_profiles', 'data_source_profiles_rra', 'data_template_data', 'data_template_rrd', 'graph_templates_item', 'graph_local', 'host') as $table) {
		$ddl = $this->db->query("SHOW CREATE TABLE $table")->fetch(\PDO::FETCH_NUM)[1];

		if ($this->db->exec(preg_replace('/^CREATE TABLE/', 'CREATE TEMPORARY TABLE', $ddl)) === false) {
			throw new \RuntimeException("Could not isolate $table");
		}
	}

	$this->db->exec("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES'");

	$GLOBALS['rrdcheck_groupby'] = array('db' => $this->db, 'profiles' => array());
	$GLOBALS['config']['rra_path'] = '/rra';
});

test('the Data Source Profile query is valid under ONLY_FULL_GROUP_BY and takes the RRA with the fewest steps', function () {
	$this->db->exec("INSERT INTO data_source_profiles (id, name, step) VALUES (5, 'five', 300), (6, 'six', 60), (7, 'no RRAs', 30)");
	$this->db->exec("INSERT INTO data_source_profiles_rra (data_source_profile_id, name, steps, `rows`) VALUES
		(5, 'weekly', 6, 700), (5, 'daily', 1, 600), (5, 'yearly', 288, 797),
		(6, 'daily', 1, 2900), (6, 'weekly', 15, 1440)");

	$GLOBALS['rrd_files'] = 0;
	$GLOBALS['type']      = '';
	$GLOBALS['rrdcheck_groupby']['files'] = array();

	do_rrdcheck(1);

	$rows = array_column($GLOBALS['rrdcheck_groupby']['profiles'], null, 'id');

	expect($rows)->toHaveCount(2)
		->and((int) $rows[5]['step'])->toBe(300)
		->and((int) $rows[5]['steps'])->toBe(1)
		->and((int) $rows[5]['rows'])->toBe(600)
		->and((int) $rows[6]['rows'])->toBe(2900);
});

test('the RRDfile list query is valid under ONLY_FULL_GROUP_BY', function () {
	$this->db->exec("INSERT INTO data_source_profiles (id, name, step, heartbeat) VALUES (5, 'five', 300, 600)");
	$this->db->exec("INSERT INTO data_template_data (id, local_data_id, data_source_profile_id, data_source_path, rrd_step) VALUES (1, 11, 5, '<path_rra>/a.rrd', 300)");
	$this->db->exec("INSERT INTO data_template_rrd (id, local_data_id, data_source_name, rrd_heartbeat) VALUES (21, 11, 'in', 600), (22, 11, 'out', 600)");
	$this->db->exec('INSERT INTO graph_templates_item (id, local_graph_id, task_item_id) VALUES (31, 41, 21), (32, 41, 22)');
	$this->db->exec('INSERT INTO host (id, disabled) VALUES (51, "")');
	$this->db->exec('INSERT INTO graph_local (id, host_id) VALUES (41, 51)');

	$files = get_rrdfiles(1, 1);

	expect($files)->toHaveCount(1)
		->and($files[0]['data_source_path'])->toBe('/rra/a.rrd')
		->and($files[0]['data_source_names'])->toBe('in,out')
		->and((int) $files[0]['profile_step'])->toBe(300);
});
