<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Use a disposable MariaDB database with the Cacti schema. All test writes
 * use connection-local temporary copies of the application tables.
 *
 * Queuing an unused RRDfile stores Delete or Archive; any other value must
 * be refused, and queuing a file again must replace its earlier action.
 */

namespace RrdcleanerQueueFixture;

require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';

function get_nfilter_request_var($name) {
	return $GLOBALS['rrdcleaner_queue']['request'][$name] ?? '';
}

function db_execute_prepared($sql, $params = array()) {
	$statement = $GLOBALS['rrdcleaner_queue']['db']->prepare($sql);

	return $statement !== false && $statement->execute($params);
}

function db_execute($sql) {
	return $GLOBALS['rrdcleaner_queue']['db']->exec($sql);
}

function db_fetch_row_prepared($sql, $params = array()) {
	$statement = $GLOBALS['rrdcleaner_queue']['db']->prepare($sql);
	$statement->execute($params);

	return $statement->fetch(\PDO::FETCH_ASSOC) ?: array();
}

beforeAll(function () {
	if (!function_exists('rrdclean_error_handler')) {
		\cacti_fixture_source_function(dirname(__DIR__, 2) . '/rrdcleaner.php', 'rrdclean_error_handler', '');
	}

	foreach (array('do_rrd', 'remove_all_rrds') as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 2) . '/rrdcleaner.php', $function, __NAMESPACE__);
	}
});

beforeEach(function () {
	if (!getenv('CACTI_TEST_MYSQL_DSN')) {
		$this->markTestSkipped('Requires a disposable Cacti database');
	}

	$this->db = new \PDO(getenv('CACTI_TEST_MYSQL_DSN'), getenv('CACTI_TEST_MYSQL_USER'), getenv('CACTI_TEST_MYSQL_PASS'), array(
		\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT
	));

	foreach (array('data_source_purge_temp', 'data_source_purge_action') as $table) {
		$ddl = $this->db->query("SHOW CREATE TABLE $table")->fetch(\PDO::FETCH_NUM)[1];

		if ($this->db->exec(preg_replace('/^CREATE TABLE/', 'CREATE TEMPORARY TABLE', $ddl)) === false) {
			throw new \RuntimeException("Could not isolate $table");
		}
	}

	$this->db->exec("INSERT INTO data_source_purge_temp (id, name, local_data_id, in_cacti) VALUES (1, 'a.rrd', 0, 0), (2, 'b.rrd', 0, 0)");

	$GLOBALS['ds_actions']       = array(1 => 'Delete', 3 => 'Archive');
	$GLOBALS['rrdcleaner_queue'] = array('db' => $this->db, 'request' => array());
	$_POST                       = array();
});

afterEach(function () {
	$_POST = array();
});

function rrdcleaner_queue_actions($db) {
	return $db->query('SELECT name, action FROM data_source_purge_action ORDER BY name')->fetchAll(\PDO::FETCH_KEY_PAIR);
}

test('queuing a file again replaces its earlier action', function () {
	$_POST = array('chk_1' => 'on');
	$this->db->exec("INSERT INTO data_source_purge_action (name, local_data_id, action) VALUES ('a.rrd', 0, 1)");
	$GLOBALS['rrdcleaner_queue']['request']['drp_action'] = '3';

	do_rrd();

	expect(rrdcleaner_queue_actions($this->db))->toEqual(array('a.rrd' => 3));
});

test('an action other than Delete or Archive queues nothing', function (string $action) {
	$_POST = array('chk_1' => 'on', 'chk_2' => 'on');
	$GLOBALS['rrdcleaner_queue']['request']['drp_action'] = $action;

	do_rrd();

	expect(rrdcleaner_queue_actions($this->db))->toBe(array())
		->and((int) $this->db->query('SELECT COUNT(*) FROM data_source_purge_temp')->fetchColumn())->toBe(2);
})->with(array('zero' => '0', 'unknown' => '2', 'large' => '255', 'text' => 'delete', 'empty' => ''));

test('queuing every unused file with an invalid action queues nothing and keeps the list', function () {
	$GLOBALS['rrdcleaner_queue']['request']['raction'] = '9';

	remove_all_rrds();

	expect(rrdcleaner_queue_actions($this->db))->toBe(array())
		->and((int) $this->db->query('SELECT COUNT(*) FROM data_source_purge_temp')->fetchColumn())->toBe(2);
});

test('queuing every unused file stores the chosen action', function () {
	$GLOBALS['rrdcleaner_queue']['request']['raction'] = '3';

	remove_all_rrds();

	expect(rrdcleaner_queue_actions($this->db))->toEqual(array('a.rrd' => 3, 'b.rrd' => 3));
});

test('an action sent as a list queues nothing and does not raise an error', function () {
	$_POST = array('chk_1' => 'on');
	$GLOBALS['rrdcleaner_queue']['request']['drp_action'] = array('1');
	$GLOBALS['rrdcleaner_queue']['request']['raction']    = array('1');

	do_rrd();
	remove_all_rrds();

	expect(rrdcleaner_queue_actions($this->db))->toBe(array())
		->and((int) $this->db->query('SELECT COUNT(*) FROM data_source_purge_temp')->fetchColumn())->toBe(2);
});
