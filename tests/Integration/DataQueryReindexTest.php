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

namespace Cacti\Test\DataQuery;

require_once dirname(__DIR__) . '/Helpers/DataQueryHarness.php';

beforeEach(function () {
	$GLOBALS['dq_session_before_test'] = $_SESSION ?? null;
	if (!getenv('CACTI_DQ_DB_PORT')) {
		$this->markTestSkipped('Set CACTI_DQ_DB_PORT for an isolated cacti_dq_test MariaDB database');
	}
	reset_fixture();
});

afterEach(function () {
	if ($GLOBALS['dq_session_before_test'] === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $GLOBALS['dq_session_before_test'];
	}
});

function cache_snapshot($table = 'host_snmp_cache') {
	$columns = $table === 'host_snmp_cache' ? 'host_id,snmp_query_id,field_name,field_value,snmp_index,oid,present' : 'host_id,data_query_id,action,op,assert_value,arg1,present';
	return sql('SELECT ' . $columns . ' FROM ' . $table . ' ORDER BY 1,2,3,4,5,6')->fetchAll(\PDO::FETCH_ASSOC);
}

test('rejected discovery commands leave the existing index cache intact', function ($args) {
	$before = cache_snapshot();
	$GLOBALS['dq_reject_args'] = $args;
	expect(query_script_host(1, 1))->toBeFalse()->and(cache_snapshot())->toBe($before);
})->with(['count', 'index', 'query ifName']);

test('replacing a reindex command with an unsupported path retires it', function ($mode, $type, $count_arg, $expected) {
	sql('UPDATE data_input SET type_id = ?', [$type]);
	sql('UPDATE host_snmp_query SET reindex_method = ?', [$mode]);
	$GLOBALS['xml']['script_function'] = 'sample';
	$GLOBALS['xml']['arg_get'] = 'get';

	if (!$count_arg) {
		unset($GLOBALS['xml']['arg_num_indexes']);
	}

	update_reindex_cache(1, 1);
	expect(sql('SELECT arg1 FROM poller_reindex ORDER BY arg1')->fetchAll(\PDO::FETCH_COLUMN))->toBe($expected);

	$GLOBALS['xml']['script_path'] = 'unsupported';
	update_reindex_cache(1, 1);
	expect(cache_snapshot('poller_reindex'))->toBe([]);
})->with([
	'index count' => [DATA_QUERY_AUTOINDEX_INDEX_NUM_CHANGE, DATA_INPUT_TYPE_SCRIPT_QUERY, true, ['count']],
	'index list' => [DATA_QUERY_AUTOINDEX_INDEX_NUM_CHANGE, DATA_INPUT_TYPE_SCRIPT_QUERY, false, ['index']],
	'script server' => [DATA_QUERY_AUTOINDEX_INDEX_NUM_CHANGE, DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER, true, ['sample count']],
	'field values' => [DATA_QUERY_AUTOINDEX_FIELD_VERIFICATION, DATA_INPUT_TYPE_SCRIPT_QUERY, false, ['get ifName "1"', 'get ifName "2"']]
]);

test('a complete unchanged query preserves all data-source identities', function () {
	expect(run_data_query(1, 1))->toBeTrue()
		->and(sql('SELECT id,snmp_index,orphan FROM data_local ORDER BY id')->fetchAll(\PDO::FETCH_NUM))->toBe(array(array(1, '1', 0), array(2, '2', 0)))
		->and($GLOBALS['pushes'])->toBe(array())
		->and($GLOBALS['poller_updates'])->toBe(array());
});

test('a sort-field migration is independent of source row order', function ($reverse_rows) {
	sql("UPDATE host_snmp_query SET sort_field='ifDescr'");
	sql("UPDATE data_input_data SET value='ifDescr' WHERE data_template_data_id=2 AND data_input_field_id=2");
	sql("UPDATE data_input_data SET value='description2' WHERE data_template_data_id=2 AND data_input_field_id=1");
	$GLOBALS['reverse'] = $reverse_rows;
	expect(run_data_query(1, 1))->toBeTrue()
		->and(sql('SELECT value FROM data_input_data WHERE data_template_data_id=2 ORDER BY data_input_field_id')->fetchAll(\PDO::FETCH_COLUMN))->toBe(array('port2', 'ifName'));
})->with(array(false, true));

test('an orphan returning at its original index resumes polling', function () {
	$GLOBALS['xml']['index_orphan_removal'] = 'true';
	$complete = $GLOBALS['script'];
	$GLOBALS['script'] = array('index' => array('1'), 'count' => array('1'), 'query ifName' => array('1!port1'), 'query ifDescr' => array('1!description1'));
	expect(run_data_query(1, 1))->toBeTrue()
		->and((int) sql('SELECT orphan FROM data_local WHERE id=2')->fetchColumn())->toBe(1)
		->and((int) sql('SELECT COUNT(*) FROM poller_item WHERE local_data_id=2')->fetchColumn())->toBe(0);
	$GLOBALS['script'] = $complete;
	expect(run_data_query(1, 1))->toBeTrue()
		->and((int) sql('SELECT orphan FROM data_local WHERE id=2')->fetchColumn())->toBe(0)
		->and($GLOBALS['pushes'])->toBe(array(array(1, 2, 0)))
		->and((int) sql('SELECT COUNT(*) FROM poller_item WHERE local_data_id=2')->fetchColumn())->toBe(1);
});

test('a renamed identity at an index the device still reports is not orphaned', function () {
	$GLOBALS['xml']['index_orphan_removal'] = 'true';
	$GLOBALS['script']['query ifName'] = array('1!port1', '2!renamed');
	expect(run_data_query(1, 1))->toBeTrue()
		->and(sql('SELECT id,snmp_index,orphan FROM data_local ORDER BY id')->fetchAll(\PDO::FETCH_NUM))->toBe(array(array(1, '1', 0), array(2, '2', 0)))
		->and((int) sql('SELECT COUNT(*) FROM poller_item WHERE local_data_id=2')->fetchColumn())->toBe(1)
		->and($GLOBALS['pushes'])->toBe(array());
});

test('a re-index clears the orphan state of a source whose index the device still reports', function () {
	sql('UPDATE data_local SET orphan=1 WHERE id=2');
	sql('DELETE FROM poller_item WHERE local_data_id=2');
	$GLOBALS['script']['query ifName'] = array('1!port1', '2!renamed');
	expect(run_data_query(1, 1))->toBeTrue()
		->and((int) sql('SELECT orphan FROM data_local WHERE id=2')->fetchColumn())->toBe(0)
		->and($GLOBALS['pushes'])->toBe(array(array(1, 2, 0)))
		->and((int) sql('SELECT COUNT(*) FROM poller_item WHERE local_data_id=2')->fetchColumn())->toBe(1);
});

test('an incomplete identity field retains the complete previous cache', function ($values) {
	$before = cache_snapshot();
	$GLOBALS['xml']['index_orphan_removal'] = 'true';
	$GLOBALS['script']['query ifName'] = $values;
	expect(run_data_query(1, 1))->toBeFalse()
		->and(cache_snapshot())->toBe($before)
		->and((int) sql('SELECT COUNT(*) FROM poller_item')->fetchColumn())->toBe(2)
		->and((int) sql('SELECT SUM(orphan) FROM data_local')->fetchColumn())->toBe(0);
})->with(array('empty' => array(array()), 'partial' => array(array('1!port1'))));

test('a previously collected field cannot hide a later partial script result', function () {
	expect(query_script_host(1, 1))->toBeTrue();
	$before = cache_snapshot();
	$GLOBALS['script']['query ifName'] = array('1!port1');
	expect(query_script_host(1, 1))->toBeFalse()->and(cache_snapshot())->toBe($before);
});

test('initial discovery may choose a supported alternate identity field', function () {
	sql('DELETE FROM data_local');
	$GLOBALS['script']['query ifName'] = array();
	expect(run_data_query(1, 1))->toBeTrue()
		->and(sql('SELECT sort_field FROM host_snmp_query')->fetchColumn())->toBe('ifDescr');
});

test('cache replacement rolls back each failed stage', function ($stage) {
	$before = cache_snapshot();
	$GLOBALS['script']['query ifName'] = array('1!changed1', '2!changed2');
	if ($stage === 'begin' || $stage === 'commit') {
		$GLOBALS['dq_' . $stage . '_failure'] = true;
	} else {
		$GLOBALS['dq_failure'] = $stage;
	}
	expect(query_script_host(1, 1))->toBeFalse()
		->and(cache_snapshot())->toBe($before)
		->and($GLOBALS['db']->inTransaction())->toBeFalse();
})->with(array('begin', '/SELECT host_id FROM host_snmp_query/', '/UPDATE host_snmp_cache/', '/INSERT INTO host_snmp_cache/', '/DELETE FROM host_snmp_cache/', 'commit'));

test('a real MariaDB insertion error rolls back the mark phase', function () {
	$before = cache_snapshot();
	sql("CREATE TRIGGER dq_reject_insert BEFORE INSERT ON host_snmp_cache FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture insertion failure'");
	try {
		expect(query_script_host(1, 1))->toBeFalse()->and(cache_snapshot())->toBe($before);
	} finally {
		sql('DROP TRIGGER dq_reject_insert');
	}
});

test('a real lock timeout retains the cache and the next attempt succeeds', function () {
	$before = cache_snapshot();
	connect_fixture();
	$blocker = $GLOBALS['db'];
	connect_fixture();
	sql('SET SESSION innodb_lock_wait_timeout=1');
	$blocker->beginTransaction();
	$blocker->query('SELECT host_id FROM host_snmp_query WHERE host_id=1 AND snmp_query_id=1 FOR UPDATE')->fetchAll();
	try {
		expect(query_script_host(1, 1))->toBeFalse()
			->and(cache_snapshot())->toBe($before)
			->and($GLOBALS['db']->inTransaction())->toBeFalse();
	} finally {
		$blocker->rollBack();
	}
	expect(query_script_host(1, 1))->toBeTrue()->and(cache_snapshot())->toBe($before);
});

test('an incomplete forced identity also preserves the previous generation', function () {
	sql("UPDATE data_input_data SET value='ifDescr' WHERE data_input_field_id=2 AND data_template_data_id=2");
	$before = cache_snapshot();
	$GLOBALS['script']['query ifDescr'] = array('1!description1');
	expect(query_script_host(1, 1))->toBeFalse()->and(cache_snapshot())->toBe($before);
});

test('a missing query association does not delete cached rows', function () {
	$before = cache_snapshot();
	sql('DELETE FROM host_snmp_query');
	$records = array();
	$empty = array();
	expect(data_query_update_host_cache_from_buffer(1, 1, $records, $empty))->toBeFalse()
		->and(cache_snapshot())->toBe($before);
});

test('a failure after a successful insert batch also rolls back that batch', function () {
	$before = cache_snapshot();
	$records = array();
	for ($i = 1; $i <= 2000; $i++) {
		$records[] = data_query_format_record(1, 1, 'ifName', null, str_repeat('a', 400), (string) $i, '');
	}
	$empty = array();
	$GLOBALS['dq_failure'] = '/INSERT INTO host_snmp_cache/';
	$GLOBALS['dq_failure_at'] = 2;
	expect(data_query_update_host_cache_from_buffer(1, 1, $records, $empty))->toBeFalse()
		->and($GLOBALS['dq_failure_hits'])->toBe(2)
		->and(cache_snapshot())->toBe($before);
});

test('reindex baseline failures retain the old baseline and do not replicate it', function ($failure) {
	sql("INSERT INTO poller_reindex (host_id,data_query_id,action,op,assert_value,arg1,present) VALUES (1,1,1,'=','2','count',1)");
	$before = cache_snapshot('poller_reindex');
	$stack = array("(1,1,1,'=','3','count',1)");
	$GLOBALS['dq_failure'] = $failure;
	expect(poller_update_poller_reindex_from_buffer(1, 1, $stack))->toBeFalse()
		->and(cache_snapshot('poller_reindex'))->toBe($before)
		->and($GLOBALS['dq_replicated'])->toBe(array());
})->with(array('/UPDATE poller_reindex/', '/INSERT INTO poller_reindex/', '/DELETE FROM poller_reindex/'));

test('successful baseline replacement replicates only committed rows', function () {
	$stack = array("(1,1,1,'=','3','count',1)");
	expect(poller_update_poller_reindex_from_buffer(1, 1, $stack))->toBeTrue()
		->and($GLOBALS['db']->inTransaction())->toBeFalse()
		->and($GLOBALS['dq_replicated'])->toBe(array(array(1, 1)))
		->and(sql('SELECT assert_value FROM poller_reindex')->fetchColumn())->toBe('3');
});

test('a baseline failure still propagates changed indexes before returning failure', function () {
	sql('UPDATE host_snmp_query SET reindex_method=2');
	$GLOBALS['script']['index'] = array('11', '12');
	$GLOBALS['script']['query ifName'] = array('11!port1', '12!port2');
	$GLOBALS['script']['query ifDescr'] = array('11!description1', '12!description2');
	$GLOBALS['dq_failure'] = '/INSERT INTO poller_reindex/';
	expect(run_data_query(1, 1))->toBeFalse()
		->and($GLOBALS['poller_updates'])->toBe(array(array(1, 2)));
});

test('cache refresh does not commit or roll back its callers transaction', function () {
	$before = cache_snapshot();
	$GLOBALS['db']->beginTransaction();
	try {
		expect(query_script_host(1, 1))->toBeFalse()
			->and($GLOBALS['db']->inTransaction())->toBeTrue()
			->and(cache_snapshot())->toBe($before);
	} finally {
		$GLOBALS['db']->rollBack();
	}
});

test('batched identity matching preserves database collation and overrides', function () {
	sql("UPDATE data_input_data SET value='PORT1   ' WHERE data_template_data_id=1 AND data_input_field_id=1");
	sql("UPDATE data_input_data SET value='ifDescr' WHERE data_template_data_id=2 AND data_input_field_id=2");
	sql("UPDATE data_input_data SET value='DESCRIPTION2' WHERE data_template_data_id=2 AND data_input_field_id=1");
	$rows = data_query_local_data(1, 1, 'ifName', 'ifDescr');
	expect(array_column($rows, 'current_index', 'local_data_id'))->toBe(array(1 => '1', 2 => '2'))
		->and(array_column($rows, 'index_type', 'local_data_id'))->toBe(array(1 => 'ifName', 2 => 'ifDescr'));
});

/**
 * Converts host_snmp_cache and data_input_data to different collations of one character set,
 * as a partially converted upgrade leaves them, runs the callback, and drops both tables so the
 * next fixture reset recreates them from cacti.sql.
 *
 * @param callable $callback The assertions to run against the mixed-collation schema.
 *
 * @return void
 */
function with_mixed_collations($callback) {
	try {
		sql('ALTER TABLE host_snmp_cache CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
		sql('ALTER TABLE data_input_data CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
		$callback();
	} finally {
		sql('DROP TABLE IF EXISTS host_snmp_cache, data_input_data');
	}
}

test('identity matching works when the cache and input tables use different collations', function () {
	with_mixed_collations(function () {
		sql("UPDATE data_input_data SET value='PORT1   ' WHERE data_template_data_id=1 AND data_input_field_id=1");
		$rows = data_query_local_data(1, 1, 'ifName', 'ifName');
		expect($rows)->toBeArray()
			->and(array_column($rows, 'current_index', 'local_data_id'))->toBe(array(1 => '1', 2 => '2'));
		sql("UPDATE data_input_data SET value='port1' WHERE data_template_data_id=1 AND data_input_field_id=1");
		expect(run_data_query(1, 1))->toBeTrue()
			->and(sql('SELECT id,snmp_index,orphan FROM data_local ORDER BY id')->fetchAll(\PDO::FETCH_NUM))->toBe(array(array(1, '1', 0), array(2, '2', 0)));
	});
});

test('identity matching works when the field_value index is missing', function () {
	try {
		sql('ALTER TABLE host_snmp_cache DROP INDEX field_value');
		$rows = data_query_local_data(1, 1, 'ifName', 'ifName');
		expect($rows)->toBeArray()
			->and(array_column($rows, 'current_index', 'local_data_id'))->toBe(array(1 => '1', 2 => '2'));
	} finally {
		sql('DROP TABLE IF EXISTS host_snmp_cache');
	}
});

test('an unreadable cache collation falls back to the plain comparison', function () {
	expect(data_query_cache_compare('did.value', 'field_value', array()))->toBe('did.value')
		->and(data_query_cache_compare('did.value', 'field_value', array('field_value' => array('charset' => 'utf8mb4', 'collation' => 'utf8mb4_bin'))))
		->toBe('CONVERT(did.value USING utf8mb4) COLLATE utf8mb4_bin');
	$GLOBALS['dq_failure'] = '/information_schema/';
	expect(data_query_cache_collations())->toBe(array())
		->and(data_query_local_data(1, 1, 'ifName', 'ifName'))->toHaveCount(2);
});

test('a new index without an identity value does not block discovery', function () {
	$GLOBALS['script']['index'][] = '3';
	$GLOBALS['script']['count'] = array('3');
	$GLOBALS['script']['query ifDescr'][] = '3!description3';
	expect(run_data_query(1, 1))->toBeTrue()
		->and((int) sql("SELECT COUNT(*) FROM host_snmp_cache WHERE snmp_index='3'")->fetchColumn())->toBe(1)
		->and(sql('SELECT id,snmp_index,orphan FROM data_local ORDER BY id')->fetchAll(\PDO::FETCH_NUM))->toBe(array(array(1, '1', 0), array(2, '2', 0)))
		->and($GLOBALS['dq_logs'])->not->toContain('ERROR: Device[1] DQ[1] identity field [ifName] is missing for index [3]. Retaining the previous data query cache.');
});

test('a field the data query no longer collects does not block discovery', function () {
	sql("UPDATE data_input_data SET value='ifAlias' WHERE data_template_data_id=2 AND data_input_field_id=2");
	expect(query_script_host(1, 1))->toBeTrue();
});

test('an orphaned source does not block discovery of its old index', function () {
	sql('UPDATE data_local SET orphan=1 WHERE id=2');
	$GLOBALS['script']['query ifName'] = array('1!port1');
	expect(query_script_host(1, 1))->toBeTrue();
});

test('removing a data query from a device drops its queued reindex', function () {
	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (1,NOW(),1,'1:1'),(1,NOW(),1,'1:2'),(1,NOW(),2,'1')");
	api_device_dq_remove(1, 1);
	expect(sql('SELECT action,command FROM poller_command ORDER BY action,command')->fetchAll(\PDO::FETCH_NUM))->toBe(array(array(1, '1:2'), array(2, '1')))
		->and((int) sql('SELECT COUNT(*) FROM host_snmp_query')->fetchColumn())->toBe(0);
});

test('unchanged reindex database calls stay bounded as sources increase', function () {
	reset_fixture(1000);
	expect(run_data_query(1, 1))->toBeTrue()->and($GLOBALS['dq_calls'])->toBeLessThan(40);
});

test('bulk identity matching uses bounded indexed reads', function () {
	reset_fixture(1000);
	$before = (int) sql("SHOW SESSION STATUS LIKE 'Handler_read_next'")->fetch(\PDO::FETCH_NUM)[1];
	$rows = data_query_local_data(1, 1, 'ifName', 'ifName');
	$after = (int) sql("SHOW SESSION STATUS LIKE 'Handler_read_next'")->fetch(\PDO::FETCH_NUM)[1];
	expect($rows)->toHaveCount(1000)->and($after - $before)->toBeLessThan(30000);
});

test('duplicate identities produce one deterministic match per source', function () {
	sql("UPDATE host_snmp_cache SET field_value='port1' WHERE field_name='ifName'");
	$rows = data_query_local_data(1, 1, 'ifName', 'ifName');
	expect($rows)->toHaveCount(2)
		->and(array_column($rows, 'current_index', 'local_data_id'))->toBe(array(1 => '1', 2 => ''));
});

test('identities that differ only in case keep their own index', function () {
	// without a second field, the reindex cannot change to one whose values are unique
	$GLOBALS['xml']['index_order'] = 'ifName';
	sql("UPDATE data_input_data SET value=IF(data_template_data_id=1, '/data', '/Data') WHERE data_input_field_id=1");
	sql('INSERT INTO graph_local (id,host_id,snmp_query_id,snmp_index) VALUES (51,1,1,1),(52,1,1,2)');
	sql('INSERT INTO data_template_rrd (id,local_data_id) VALUES (61,1),(62,2)');
	sql('INSERT INTO graph_templates_item (local_graph_id,task_item_id) VALUES (51,61),(52,62)');

	$indexes = function ($names) {
		$GLOBALS['script']['query ifName'] = $names;

		expect(run_data_query(1, 1))->toBeTrue();

		return [
			sql('SELECT id,snmp_index FROM data_local ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR),
			sql('SELECT id,snmp_index FROM graph_local WHERE id > 50 ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR),
		];
	};

	// the same order, then the other order after a restart of the device
	expect($indexes(['1!/data', '2!/Data']))->toBe([[1 => '1', 2 => '2'], [51 => '1', 52 => '2']])
		->and($indexes(['1!/Data', '2!/data']))->toBe([[1 => '2', 2 => '1'], [51 => '2', 52 => '1']]);

	// a reindex puts back what an older version mixed up
	sql("UPDATE data_local SET snmp_index='1'");
	sql("UPDATE graph_local SET snmp_index='1'");

	expect($indexes(['1!/Data', '2!/data']))->toBe([[1 => '2', 2 => '1'], [51 => '2', 52 => '1']]);
});

test('a new data source gets the index of the value with the same case', function ($value, $index) {
	sql("UPDATE host_snmp_cache SET field_value=IF(snmp_index='1', '/data', '/Data') WHERE field_name='ifName'");

	expect(data_query_index('ifName', $value, 1, 1))->toBe($index);
})->with(array(array('/data', '1'), array('/Data', '2'), array('/DATA', '1')));

test('the first of several rows with the same value is taken', function () {
	// the order of rows that compare equal only shows with many of them
	sql('DELETE FROM host_snmp_cache');

	for ($index = 1; $index < 120; $index++) {
		sql("INSERT INTO host_snmp_cache (host_id,snmp_query_id,field_name,field_value,snmp_index,oid) VALUES (1,1,'ifName',?,?,'')", [$index % 6 === 2 ? '/data' : "port$index", $index]);
	}

	sql("INSERT INTO host_snmp_cache (host_id,snmp_query_id,field_name,field_value,snmp_index,oid) VALUES (1,1,'ifName','/Data','200','')");
	sql("UPDATE data_input_data SET value='/data' WHERE data_template_data_id=1 AND data_input_field_id=1");

	expect(data_query_index('ifName', '/data', 1, 1))->toBe('104')
		->and(data_query_index('ifName', '/Data', 1, 1))->toBe('200')
		->and(array_column(data_query_local_data(1, 1, 'ifName', 'ifName'), 'current_index', 'local_data_id')[1])->toBe('104');
});

test('an identity that was renamed only in case is still found', function () {
	$GLOBALS['script']['query ifName'] = ['1!port2', '2!PORT1'];

	expect(run_data_query(1, 1))->toBeTrue()
		->and(sql('SELECT id,snmp_index,orphan FROM data_local ORDER BY id')->fetchAll(\PDO::FETCH_NUM))->toBe([[1, '2', 0], [2, '1', 0]]);
});

test('long identity values are never truncated into false matches', function () {
	$value = str_repeat('x', 512);
	sql("UPDATE host_snmp_cache SET field_value=? WHERE field_name='ifName' AND snmp_index='1'", array($value));
	sql('UPDATE data_input_data SET value=? WHERE data_input_field_id=1 AND data_template_data_id=1', array($value . 'y'));
	$rows = data_query_local_data(1, 1, 'ifName', 'ifName');
	expect(array_column($rows, 'current_index', 'local_data_id'))->toBe(array(1 => '', 2 => '2'));
});

test('an unavailable host acknowledges its reindex request', function ($disabled) {
	sql('UPDATE host SET status=?,disabled=?', array($disabled ? HOST_UP : HOST_DOWN, $disabled ? 'on' : ''));
	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (1,NOW(),1,'1:1')");
	expect(run_data_query(1, 1))->toBeTrue();
	worker_fixture();
	expect((int) sql('SELECT COUNT(*) FROM poller_command')->fetchColumn())->toBe(0);
})->with(array(false, true));

test('remote discovery acknowledges only a successful response', function ($response, $expected) {
	sql('UPDATE host SET poller_id=2');
	$GLOBALS['dq_remote_response'] = $response;
	$automated = 0;
	$GLOBALS['dq_automation_callback'] = function () use (&$automated) { $automated++; };
	expect(run_data_query(1, 1))->toBe($expected)->and($automated)->toBe($expected ? 1 : 0);
})->with(array(
	'failure' => array('{"result":false,"data_query":"failed"}', false),
	'success' => array('{"result":true,"data_query":"complete"}', true),
	'nothing to index' => array('{"result":null,"data_query":"empty"}', null),
	'missing log' => array('{"result":true}', true),
	'malformed' => array('{', false),
	'missing result' => array('{}', false),
	'empty' => array('', false),
));

test('automatic walks keep the selected successful session and close every trial', function ($failure) {
	sql('UPDATE host SET bulk_walk_size=0');
	$GLOBALS['xml'] = array('oid_index' => '.1.2.1', 'index_order' => 'ifName:ifIndex', 'fields' => array(
		'ifIndex' => array('direction' => 'input', 'source' => 'index'),
		'ifName' => array('direction' => 'input', 'source' => 'value', 'method' => 'walk', 'oid' => '.1.2.2'),
	));
	$GLOBALS['clock_samples'] = array(0.0, 0.001, 1.0, 1.01);
	$GLOBALS['fail_second_walk'] = $failure === 'walk';
	if ($failure === 'session') $GLOBALS['dq_session_failure_size'] = 5;
	expect(query_snmp_host(1, 1))->toBeTrue()
		->and((int) sql('SELECT bulk_walk_size FROM host')->fetchColumn())->toBe(1)
		->and(end($GLOBALS['walks']))->toBe(array('oid' => '.1.2.2', 'size' => 1));
	foreach ($GLOBALS['dq_sessions'] as $session) expect($session->closed)->toBeTrue();
})->with(array('slower', 'walk', 'session'));

test('a completely failed automatic discovery leaves cache and settings intact', function () {
	sql('UPDATE host SET bulk_walk_size=0');
	$before = cache_snapshot();
	$GLOBALS['xml'] = array('oid_index' => '.1.2.1', 'fields' => array());
	$GLOBALS['dq_session_failure_size'] = 1;
	expect(query_snmp_host(1, 1))->toBeFalse()
		->and(cache_snapshot())->toBe($before)
		->and((int) sql('SELECT bulk_walk_size FROM host')->fetchColumn())->toBe(0);
});

test('filtered walks preserve matching indexes for every field source', function ($source, $expected) {
	$GLOBALS['xml'] = array('oid_index' => '.1.2.1', 'index_order' => 'ifName',
		'oid_index_parse' => 'OID/REGEXP:.*\.([0-9]+)$', 'value_index_parse' => 'VALUE/REGEXP:^([12])$',
		'fields' => array('ifName' => array('direction' => 'input', 'method' => 'walk', 'source' => $source, 'oid' => '.1.2.2')));
	$GLOBALS['benchmark_walks'] = array(
		'.1.2.1' => array('.1.2.1.1' => '1', '.1.2.1.2' => '2', '.1.2.1.3' => '3'),
		'.1.2.2' => array('.1.2.2.0' => 'noise', '.1.2.2.1' => 'port1', '.1.2.2.2' => 'port2', '.1.2.2.3' => 'noise'),
	);
	expect(query_snmp_host(1, 1))->toBeTrue()
		->and(sql('SELECT snmp_index FROM host_snmp_cache ORDER BY snmp_index')->fetchAll(\PDO::FETCH_COLUMN))->toBe(array('1', '2'))
		->and(sql('SELECT field_value FROM host_snmp_cache ORDER BY snmp_index')->fetchAll(\PDO::FETCH_COLUMN))->toBe($expected);
})->with(array(
	'value' => array('value', array('port1', 'port2')),
	'oid' => array('OID/REGEXP:.*\.([0-9]+)$', array('1', '2')),
	'hex' => array('OID2HEX/REGEXP:.*\.([0-9]+)$', array('01', '02')),
	'oid value' => array('OIDVALUE/REGEXP:.*\.([0-9]+)$:$1', array('1', '2')),
));

test('a failed reindex command remains queued and is acknowledged after recovery', function () {
	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (1,NOW(),1,'1:1')");
	$complete = $GLOBALS['script'];
	$GLOBALS['script']['index'] = array();
	$GLOBALS['script_exit']['index'] = 1;
	worker_fixture();
	expect((int) sql('SELECT COUNT(*) FROM poller_command')->fetchColumn())->toBe(1);
	$GLOBALS['script'] = $complete;
	$GLOBALS['script_exit'] = array();
	worker_fixture();
	expect((int) sql('SELECT COUNT(*) FROM poller_command')->fetchColumn())->toBe(0);
});

test('a script that exits cleanly without indexes acknowledges the request and keeps the cache', function () {
	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (1,NOW(),1,'1:1')");
	$before = cache_snapshot();
	$GLOBALS['script']['index'] = array();
	expect(run_data_query(1, 1))->toBeNull()
		->and(cache_snapshot())->toBe($before)
		->and((int) sql('SELECT SUM(orphan) FROM data_local')->fetchColumn())->toBe(0);
	worker_fixture();
	expect((int) sql('SELECT COUNT(*) FROM poller_command')->fetchColumn())->toBe(0)
		->and(cache_snapshot())->toBe($before);
});

function empty_snmp_index_fixture($walk_size, $status, $num_indexes = false) {
	sql('UPDATE data_input SET type_id=?', array(DATA_INPUT_TYPE_SNMP_QUERY));
	sql('UPDATE host SET bulk_walk_size=?', array($walk_size));
	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (1,NOW(),1,'1:1')");
	$GLOBALS['xml'] = array('oid_index' => '.1.2.1', 'index_order' => 'ifName', 'fields' => array(
		'ifName' => array('direction' => 'input', 'source' => 'value', 'method' => 'walk', 'oid' => '.1.2.2'),
	));
	if ($num_indexes) $GLOBALS['xml']['oid_num_indexes'] = '.1.2.3.0';
	$GLOBALS['benchmark_walks'] = array('.1.2.1' => array());
	$GLOBALS['dq_walk_status'] = $status;
}

test('an SNMP agent that reports an empty index table acknowledges the request and keeps the cache', function ($walk_size, $status) {
	$before = cache_snapshot();
	empty_snmp_index_fixture($walk_size, $status);
	expect(run_data_query(1, 1))->toBeNull()
		->and($GLOBALS['dq_gets'])->toBe(array())
		->and(cache_snapshot())->toBe($before)
		->and((int) sql('SELECT bulk_walk_size FROM host')->fetchColumn())->toBe($walk_size);
	foreach ($GLOBALS['dq_sessions'] as $session) expect($session->closed)->toBeTrue();
	worker_fixture();
	expect((int) sql('SELECT COUNT(*) FROM poller_command')->fetchColumn())->toBe(0)
		->and(cache_snapshot())->toBe($before);
})->with(array(
	'fixed no such instance' => array(10, array(8, "Error in packet at '.1.2.1': No Such Instance currently exists at this OID")),
	'fixed no such object' => array(10, array(8, "Error in packet at '.1.2.1': No Such Object available on this agent at this OID")),
	'fixed v1 noSuchName' => array(10, array(8, 'Error in packet. Reason: (noSuchName) There is no such variable name in this MIB.')),
	'fixed end of mib' => array(10, array(8, "Error in packet at '.1.2.1': No more variables left in this MIB View (It is past the end of the MIB tree)")),
	'fixed clean empty walk' => array(10, array(0, '')),
	'automatic no such instance' => array(0, array(8, "Error in packet at '.1.2.1': No Such Instance currently exists at this OID")),
));

test('a failed SNMP index walk is a failure and stays queued', function ($walk_size, $status, $num_indexes) {
	$before = cache_snapshot();
	empty_snmp_index_fixture($walk_size, $status, $num_indexes);
	expect(run_data_query(1, 1))->toBeFalse()
		->and(cache_snapshot())->toBe($before);
	worker_fixture();
	expect((int) sql('SELECT COUNT(*) FROM poller_command')->fetchColumn())->toBe(1);
})->with(array(
	'fixed timeout' => array(10, array(4, 'No response from fixture.invalid'), false),
	'fixed timeout then a successful get' => array(10, array(4, 'No response from fixture.invalid'), true),
	'fixed generic error' => array(10, array(2, 'Fatal error: Unknown user name'), false),
	'fixed other error in reply' => array(10, array(8, 'Error in packet. Reason: authorizationError (access denied to that object)'), false),
	'automatic timeout' => array(0, array(4, 'No response from fixture.invalid'), false),
));

test('an empty walk from the binary SNMP session cannot be confirmed and stays queued', function ($walk_size) {
	$before = cache_snapshot();
	$GLOBALS['dq_binary_session'] = true;
	empty_snmp_index_fixture($walk_size, array(0, ''));
	expect(run_data_query(1, 1))->toBeFalse()
		->and(cache_snapshot())->toBe($before);
	worker_fixture();
	expect((int) sql('SELECT COUNT(*) FROM poller_command')->fetchColumn())->toBe(1);
})->with(array('fixed' => 10, 'automatic' => 0));

test('a script that exits non-zero is a failure even when it prints output', function ($command) {
	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (1,NOW(),1,'1:1')");
	$before = cache_snapshot();
	$GLOBALS['script_exit'][$command] = 2;
	expect(query_script_host(1, 1))->toBeFalse()
		->and(cache_snapshot())->toBe($before)
		->and(end($GLOBALS['dq_logs']))->toContain('exited with code 2');
	worker_fixture();
	expect((int) sql('SELECT COUNT(*) FROM poller_command')->fetchColumn())->toBe(1);
})->with(array('index', 'query ifDescr'));

test('an online remote poller reports a clean empty discovery to the main poller', function () {
	$config = $GLOBALS['config'];
	unset($_SESSION);
	sql('UPDATE host SET poller_id=2');
	$GLOBALS['config']['poller_id'] = 2;
	$GLOBALS['config']['connection'] = 'online';
	$GLOBALS['script']['index'] = array();
	ob_start();
	try {
		$result = run_data_query(1, 1);
	} finally {
		$output = ob_get_clean();
		$GLOBALS['config'] = $config;
	}
	$response = json_decode($output, true);
	expect($result)->toBeNull()
		->and($response)->toBeArray()
		->and(array_key_exists('result', $response))->toBeTrue()
		->and($response['result'])->toBeNull();
});

test('a worker deadline leaves unprocessed requests in the queue', function () {
	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (1,NOW(),1,'1:1'),(1,NOW(),1,'1:2')");
	$GLOBALS['clock_samples'] = array(1000.0);
	worker_fixture(0);
	expect(sql('SELECT command FROM poller_command')->fetchAll(\PDO::FETCH_COLUMN))->toBe(array('1:2'));
});

test('acknowledgement preserves a request with a newer timestamp', function () {
	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (1,NOW(),1,'1:1')");
	$GLOBALS['dq_automation_callback'] = function () {
		sql('UPDATE poller_command SET time=DATE_ADD(time, INTERVAL 1 SECOND), last_updated=DATE_ADD(last_updated, INTERVAL 1 SECOND)');
	};
	worker_fixture();
	expect((int) sql('SELECT COUNT(*) FROM poller_command')->fetchColumn())->toBe(1);
});

function refresh_process($mode) {
	$process = proc_open(array(PHP_BINARY, dirname(__DIR__) . '/fixtures/Core/DataQueryConcurrentRefresh.php', $mode),
		array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	if (!is_resource($process)) throw new \RuntimeException('Could not start the concurrent refresh');
	stream_set_timeout($pipes[1], 10);
	return array($process, $pipes);
}

test('concurrent refreshes serialize and readers never see the mark phase', function () {
	$before = cache_snapshot();
	list($first, $first_pipes) = refresh_process('pause');
	$second = null;
	$released = false;
	try {
		expect((int) fgets($first_pipes[1]))->toBeGreaterThan(0);
		expect(trim(fgets($first_pipes[1])))->toBe('marked');
		expect(cache_snapshot())->toBe($before);
		list($second, $second_pipes) = refresh_process('run');
		$connection = (int) fgets($second_pipes[1]);
		$waiting = false;
		$deadline = microtime(true) + 2;
		do {
			$waiting = sql('SELECT trx_state FROM information_schema.innodb_trx WHERE trx_mysql_thread_id=?', array($connection))->fetchColumn() === 'LOCK WAIT';
			// MariaDB caches the InnoDB diagnostic snapshot between close reads.
			if (!$waiting) usleep(200000);
		} while (!$waiting && microtime(true) < $deadline);
		if (!$waiting) {
			stream_set_blocking($second_pipes[2], false);
			throw new \RuntimeException(json_encode(array('connection' => $connection, 'status' => proc_get_status($second), 'stderr' => stream_get_contents($second_pipes[2]), 'transactions' => sql('SELECT trx_mysql_thread_id,trx_state FROM information_schema.innodb_trx')->fetchAll())));
		}
		expect($waiting)->toBeTrue()->and(cache_snapshot())->toBe($before);
		fwrite($first_pipes[0], "continue\n");
		$released = true;
		expect(json_decode(fgets($first_pipes[1]), true))->toBe(array('result' => true, 'transaction' => false));
		expect(json_decode(fgets($second_pipes[1]), true))->toBe(array('result' => true, 'transaction' => false));
		expect((int) sql('SELECT COUNT(*) FROM host_snmp_cache')->fetchColumn())->toBe(100)
			->and((int) sql("SELECT COUNT(*) FROM host_snmp_cache WHERE field_value LIKE 'second%' AND present=1")->fetchColumn())->toBe(100);
	} finally {
		if (!$released) fwrite($first_pipes[0], "continue\n");
		foreach ($first_pipes as $pipe) fclose($pipe);
		proc_close($first);
		if (is_resource($second)) {
			foreach ($second_pipes as $pipe) fclose($pipe);
			proc_close($second);
		}
	}
})->repeat(10);

function renumbered_fixture($index_order, $stored) {
	unset($GLOBALS['xml']['index_order']);

	if ($index_order !== null) {
		$GLOBALS['xml']['index_order'] = $index_order;
	}

	$GLOBALS['xml']['fields']['ifIndex'] = array('name' => 'Index', 'direction' => 'input', 'source' => 'index', 'query_name' => 'ifIndex');
	$GLOBALS['script']['query ifIndex']  = array('1!1', '2!2');
	Xml\use_xml_file($GLOBALS['xml']);
	sql('UPDATE host_snmp_query SET sort_field=?', array($stored));
}

test('reading the XML file derives index_order from the index field', function ($direction, $expected) {
	$GLOBALS['xml']['fields']['ifIndex'] = array('direction' => $direction, 'source' => 'index', 'query_name' => 'ifIndex');
	unset($GLOBALS['xml']['index_order']);
	Xml\use_xml_file($GLOBALS['xml']);

	$xml = get_data_query_array(1);

	expect($xml['index_order'] ?? null)->toBe($expected)
		->and(!empty($xml['index_order_derived']))->toBe($expected !== null)
		->and(verify_index_order($xml))->toBeTrue();
})->with(array(
	'input field'  => array('input', 'ifIndex'),
	'output field' => array('output', null),
));

test('an index_order in the XML file is not replaced', function () {
	$GLOBALS['xml']['fields']['ifIndex'] = array('direction' => 'input', 'source' => 'index', 'query_name' => 'ifIndex');
	Xml\use_xml_file($GLOBALS['xml']);

	$xml = get_data_query_array(1);

	expect($xml['index_order'])->toBe('ifName:ifDescr')
		->and($xml)->not->toHaveKey('index_order_derived');
});

test('a derived index_order offers every suitable field with the index first', function () {
	renumbered_fixture(null, 'ifName');

	expect(run_data_query(1, 1))->toBeTrue()
		->and(get_ordered_index_type_list(1, 1))->toBe(array('ifIndex', 'ifName', 'ifDescr'));

	sql("UPDATE host_snmp_cache SET field_value='same' WHERE field_name='ifIndex'");

	expect(get_ordered_index_type_list(1, 1))->toBe(array('ifName', 'ifDescr'));
});

test('a re-index chooses the sort field of the device', function ($index_order, $stored, $expected, $duplicate = false, $direction = 'input') {
	if ($duplicate) {
		$GLOBALS['script']['query ifDescr'] = array('1!same', '2!same');
	}

	$GLOBALS['xml']['fields']['ifDescr']['direction'] = $direction;
	renumbered_fixture($index_order, $stored);

	expect(run_data_query(1, 1))->toBeTrue()
		->and(sql('SELECT sort_field FROM host_snmp_query')->fetchColumn())->toBe($expected);
})->with(array(
	'no index_order, field in use'     => array(null, 'ifName', 'ifName'),
	'no index_order, new device'       => array(null, '', 'ifIndex'),
	'no index_order, field not in XML' => array(null, 'ifGone', 'ifIndex'),
	'no index_order, field not unique' => array(null, 'ifDescr', 'ifIndex', true),
	'no index_order, not an input'     => array(null, 'ifDescr', 'ifIndex', false, 'output'),
	'index_order names another field'  => array('ifIndex', 'ifName', 'ifIndex'),
));

test('data sources follow their interface when the device renumbers', function ($index_order) {
	renumbered_fixture($index_order, 'ifName');

	expect(run_data_query(1, 1))->toBeTrue();

	$GLOBALS['script']['query ifName']  = array('1!port2', '2!port1');
	$GLOBALS['script']['query ifDescr'] = array('1!description2', '2!description1');

	expect(run_data_query(1, 1))->toBeTrue()
		->and(sql('SELECT id,snmp_index FROM data_local ORDER BY id')->fetchAll(\PDO::FETCH_NUM))->toBe(array(array(1, '2'), array(2, '1')))
		->and(sql('SELECT value FROM data_input_data WHERE data_input_field_id=1 ORDER BY data_template_data_id')->fetchAll(\PDO::FETCH_COLUMN))->toBe(array('port1', 'port2'));
})->with(array('with index_order' => array('ifName:ifDescr'), 'without index_order' => array(null)));

test('a field with an output format is requested in that format', function ($field, $format) {
	sql('UPDATE data_input SET type_id=?', [DATA_INPUT_TYPE_SNMP_QUERY]);
	sql("UPDATE host SET snmp_engine_id='8000'");
	$GLOBALS['xml'] = ['oid_index' => '.1.2.1', 'index_order' => 'ifName', 'fields' => [
		'ifName' => $field + ['direction' => 'input', 'method' => 'get', 'oid' => '.1.2.2'],
	]];
	$GLOBALS['benchmark_walks'] = ['.1.2.1' => ['.1.2.1.1' => '1', '.1.2.1.2' => '2']];
	$GLOBALS['dq_get_args']     = [];

	query_snmp_host(1, 1);

	// retries, environ, engineid and value_output_format of cacti_snmp_get()
	expect($GLOBALS['dq_get_args'])->toHaveCount(2)
		->and(array_slice($GLOBALS['dq_get_args'][0], 12))->toEqual([read_config_option('snmp_retries'), SNMP_POLLER, '8000', $format]);
})->with([
	'value as hex'      => [['source' => 'value', 'output_format' => 'hex'], SNMP_STRING_OUTPUT_HEX],
	'value as text'     => [['source' => 'value', 'output_format' => 'ascii'], SNMP_STRING_OUTPUT_ASCII],
	'regexp as hex'     => [['source' => 'VALUE/REGEXP:^(.*)$', 'output_format' => 'hex'], SNMP_STRING_OUTPUT_HEX],
	'rewritten indexes' => [['source' => 'value', 'output_format' => 'hex', 'rewrite_index' => '|index|'], SNMP_STRING_OUTPUT_HEX],
]);
