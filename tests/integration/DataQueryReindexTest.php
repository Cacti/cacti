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

/*
 * Data query discovery, reindex and poller command acknowledgement against a
 * disposable MariaDB database (#8643, #8862, #9049, #9089/#9094).
 *
 * Requires CACTI_DQ_DB_PORT and a database named cacti_dq_test; see
 * tests/Helpers/DataQueryHarness.php. Runs through
 * tests/phpunit-data-query-integration.xml.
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

function cache_snapshot(string $table = 'host_snmp_cache') : array {
	$columns = $table === 'host_snmp_cache' ? 'host_id,snmp_query_id,field_name,field_value,snmp_index,oid,present' : 'host_id,data_query_id,action,op,assert_value,arg1,present';

	return sql('SELECT ' . $columns . ' FROM ' . $table . ' ORDER BY 1,2,3,4,5,6')->fetchAll(\PDO::FETCH_ASSOC);
}

function command_count() : int {
	return (int) sql('SELECT COUNT(*) FROM poller_command')->fetchColumn();
}

/**
 * Runs a PHP fixture in a child process with the test database settings.
 *
 * @param string $script The fixture file.
 * @param array  $args   The fixture arguments.
 *
 * @return array The process, and its stdin, stdout and stderr pipes.
 */
function fixture_process(string $script, array $args = []) : array {
	$process = proc_open(array_merge([PHP_BINARY, $script], $args),
		[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	if (!is_resource($process)) {
		throw new \RuntimeException('Could not start ' . basename($script));
	}

	stream_set_timeout($pipes[1], 30);

	return [$process, $pipes];
}

test('a complete unchanged query preserves all data-source identities', function () {
	expect(run_data_query(1, 1))->toBeTrue()
		->and(sql('SELECT id,snmp_index,orphan FROM data_local ORDER BY id')->fetchAll(\PDO::FETCH_NUM))->toBe([[1, '1', 0], [2, '2', 0]])
		->and($GLOBALS['pushes'])->toBe([])
		->and($GLOBALS['poller_updates'])->toBe([]);
});

test('a sort-field migration is independent of source row order', function ($reverse_rows) {
	sql("UPDATE host_snmp_query SET sort_field='ifDescr'");
	sql("UPDATE data_input_data SET value='ifDescr' WHERE data_template_data_id=2 AND data_input_field_id=2");
	sql("UPDATE data_input_data SET value='description2' WHERE data_template_data_id=2 AND data_input_field_id=1");
	$GLOBALS['reverse'] = $reverse_rows;

	expect(run_data_query(1, 1))->toBeTrue()
		->and(sql('SELECT value FROM data_input_data WHERE data_template_data_id=2 ORDER BY data_input_field_id')->fetchAll(\PDO::FETCH_COLUMN))->toBe(['port2', 'ifName']);
})->with([false, true]);

test('an orphan returning at its original index resumes polling', function () {
	$GLOBALS['xml']['index_orphan_removal'] = 'true';
	$complete                               = $GLOBALS['script'];
	$GLOBALS['script']                      = ['index' => ['1'], 'count' => ['1'], 'query ifName' => ['1!port1'], 'query ifDescr' => ['1!description1']];

	expect(run_data_query(1, 1))->toBeTrue()
		->and((int) sql('SELECT orphan FROM data_local WHERE id=2')->fetchColumn())->toBe(1)
		->and((int) sql('SELECT COUNT(*) FROM poller_item WHERE local_data_id=2')->fetchColumn())->toBe(0);

	$GLOBALS['script'] = $complete;

	expect(run_data_query(1, 1))->toBeTrue()
		->and((int) sql('SELECT orphan FROM data_local WHERE id=2')->fetchColumn())->toBe(0)
		->and($GLOBALS['pushes'])->toBe([[1, 2, 0]])
		->and((int) sql('SELECT COUNT(*) FROM poller_item WHERE local_data_id=2')->fetchColumn())->toBe(1);
});

test('an unrelated orphan stays orphaned when no index changes (#8643)', function () {
	sql("UPDATE data_local SET orphan=1, snmp_index='9' WHERE id=2");
	sql('DELETE FROM poller_item WHERE local_data_id=2');
	sql("UPDATE data_input_data SET value='gone' WHERE data_template_data_id=2 AND data_input_field_id=1");

	expect(run_data_query(1, 1))->toBeTrue()
		->and((int) sql('SELECT orphan FROM data_local WHERE id=2')->fetchColumn())->toBe(1)
		->and($GLOBALS['pushes'])->toBe([]);
});

test('a renamed identity at an index the device still reports is not orphaned (#8862)', function () {
	$GLOBALS['xml']['index_orphan_removal'] = 'true';
	$GLOBALS['script']['query ifName']      = ['1!port1', '2!renamed'];

	expect(run_data_query(1, 1))->toBeTrue()
		->and(sql('SELECT id,snmp_index,orphan FROM data_local ORDER BY id')->fetchAll(\PDO::FETCH_NUM))->toBe([[1, '1', 0], [2, '2', 0]])
		->and((int) sql('SELECT COUNT(*) FROM poller_item WHERE local_data_id=2')->fetchColumn())->toBe(1)
		->and($GLOBALS['pushes'])->toBe([]);
});

test('a re-index clears the orphan state of a source whose index the device still reports (#8862)', function () {
	sql('UPDATE data_local SET orphan=1 WHERE id=2');
	sql('DELETE FROM poller_item WHERE local_data_id=2');
	$GLOBALS['script']['query ifName'] = ['1!port1', '2!renamed'];

	expect(run_data_query(1, 1))->toBeTrue()
		->and((int) sql('SELECT orphan FROM data_local WHERE id=2')->fetchColumn())->toBe(0)
		->and($GLOBALS['pushes'])->toBe([[1, 2, 0]])
		->and((int) sql('SELECT COUNT(*) FROM poller_item WHERE local_data_id=2')->fetchColumn())->toBe(1);
});

test('an incomplete identity field retains the complete previous cache', function ($values) {
	$before                                 = cache_snapshot();
	$GLOBALS['xml']['index_orphan_removal'] = 'true';
	$GLOBALS['script']['query ifName']      = $values;

	expect(run_data_query(1, 1))->toBeFalse()
		->and(cache_snapshot())->toBe($before)
		->and((int) sql('SELECT COUNT(*) FROM poller_item')->fetchColumn())->toBe(2)
		->and((int) sql('SELECT SUM(orphan) FROM data_local')->fetchColumn())->toBe(0);
})->with(['empty' => [[]], 'partial' => [['1!port1']]]);

test('a previously collected field cannot hide a later partial script result', function () {
	expect(query_script_host(1, 1))->toBeTrue();

	$before                            = cache_snapshot();
	$GLOBALS['script']['query ifName'] = ['1!port1'];

	expect(query_script_host(1, 1))->toBeFalse()->and(cache_snapshot())->toBe($before);
});

test('initial discovery may choose a supported alternate identity field', function () {
	sql('DELETE FROM data_local');
	$GLOBALS['script']['query ifName'] = [];

	expect(run_data_query(1, 1))->toBeTrue()
		->and(sql('SELECT sort_field FROM host_snmp_query')->fetchColumn())->toBe('ifDescr');
});

test('cache replacement rolls back each failed stage', function ($stage) {
	$before                            = cache_snapshot();
	$GLOBALS['script']['query ifName'] = ['1!changed1', '2!changed2'];

	if ($stage === 'begin' || $stage === 'commit') {
		$GLOBALS['dq_' . $stage . '_failure'] = true;
	} else {
		$GLOBALS['dq_failure'] = $stage;
	}

	expect(query_script_host(1, 1))->toBeFalse()
		->and(cache_snapshot())->toBe($before)
		->and($GLOBALS['db']->inTransaction())->toBeFalse();
})->with(['begin', '/FROM host_snmp_query\s+WHERE host_id = \?\s+AND snmp_query_id = \?\s+FOR UPDATE/', '/UPDATE host_snmp_cache/', '/INSERT INTO host_snmp_cache/', '/DELETE FROM host_snmp_cache/', 'commit']);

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
	$before                             = cache_snapshot();
	$GLOBALS['script']['query ifDescr'] = ['1!description1'];

	expect(query_script_host(1, 1))->toBeFalse()->and(cache_snapshot())->toBe($before);
});

test('a missing query association does not delete cached rows', function () {
	$before = cache_snapshot();
	sql('DELETE FROM host_snmp_query');
	$records = [];
	$empty   = [];

	expect(data_query_update_host_cache_from_buffer(1, 1, $records, $empty))->toBeFalse()
		->and(cache_snapshot())->toBe($before);
});

test('a failure after a successful insert batch also rolls back that batch', function () {
	$before  = cache_snapshot();
	$records = [];

	for ($i = 1; $i <= 2000; $i++) {
		$records[] = data_query_format_record(1, 1, 'ifName', null, str_repeat('a', 400), (string) $i, '');
	}

	$empty                    = [];
	$GLOBALS['dq_failure']    = '/INSERT INTO host_snmp_cache/';
	$GLOBALS['dq_failure_at'] = 2;

	expect(data_query_update_host_cache_from_buffer(1, 1, $records, $empty))->toBeFalse()
		->and($GLOBALS['dq_failure_hits'])->toBe(2)
		->and(cache_snapshot())->toBe($before);
});

test('reindex baseline failures retain the old baseline and do not replicate it', function ($failure) {
	sql("INSERT INTO poller_reindex (host_id,data_query_id,action,op,assert_value,arg1,present) VALUES (1,1,1,'=','2','count',1)");
	$before                = cache_snapshot('poller_reindex');
	$stack                 = ["(1,1,1,'=','3','count',1)"];
	$GLOBALS['dq_failure'] = $failure;

	expect(poller_update_poller_reindex_from_buffer(1, 1, $stack))->toBeFalse()
		->and(cache_snapshot('poller_reindex'))->toBe($before)
		->and($GLOBALS['dq_replicated'])->toBe([]);
})->with(['/UPDATE poller_reindex/', '/INSERT INTO poller_reindex/', '/DELETE FROM poller_reindex/']);

test('successful baseline replacement replicates only committed rows', function () {
	$stack = ["(1,1,1,'=','3','count',1)"];

	expect(poller_update_poller_reindex_from_buffer(1, 1, $stack))->toBeTrue()
		->and($GLOBALS['db']->inTransaction())->toBeFalse()
		->and($GLOBALS['dq_replicated'])->toBe([[1, 1]])
		->and(sql('SELECT assert_value FROM poller_reindex')->fetchColumn())->toBe('3');
});

test('a baseline failure still propagates changed indexes before returning failure', function () {
	sql('UPDATE host_snmp_query SET reindex_method=2');
	$GLOBALS['script']['index']         = ['11', '12'];
	$GLOBALS['script']['query ifName']  = ['11!port1', '12!port2'];
	$GLOBALS['script']['query ifDescr'] = ['11!description1', '12!description2'];
	$GLOBALS['dq_failure']              = '/INSERT INTO poller_reindex/';

	expect(run_data_query(1, 1))->toBeFalse()
		->and($GLOBALS['poller_updates'])->toBe([[1, 2]]);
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

	expect(array_column($rows, 'current_index', 'local_data_id'))->toBe([1 => '1', 2 => '2'])
		->and(array_column($rows, 'index_type', 'local_data_id'))->toBe([1 => 'ifName', 2 => 'ifDescr']);
});

/**
 * Converts host_snmp_cache and data_input_data to different collations of one
 * character set, as a partially converted upgrade leaves them, runs the
 * callback, and drops both tables so the next fixture reset recreates them
 * from cacti.sql.
 *
 * @param callable $callback The assertions to run against the mixed-collation schema.
 */
function with_mixed_collations(callable $callback) : void {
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
			->and(array_column($rows, 'current_index', 'local_data_id'))->toBe([1 => '1', 2 => '2']);

		sql("UPDATE data_input_data SET value='port1' WHERE data_template_data_id=1 AND data_input_field_id=1");

		expect(run_data_query(1, 1))->toBeTrue()
			->and(sql('SELECT id,snmp_index,orphan FROM data_local ORDER BY id')->fetchAll(\PDO::FETCH_NUM))->toBe([[1, '1', 0], [2, '2', 0]]);
	});
});

test('identity matching works when the field_value index is missing', function () {
	try {
		sql('ALTER TABLE host_snmp_cache DROP INDEX field_value');
		$rows = data_query_local_data(1, 1, 'ifName', 'ifName');

		expect($rows)->toBeArray()
			->and(array_column($rows, 'current_index', 'local_data_id'))->toBe([1 => '1', 2 => '2']);
	} finally {
		sql('DROP TABLE IF EXISTS host_snmp_cache');
	}
});

test('an unreadable cache collation falls back to the plain comparison', function () {
	expect(data_query_cache_compare('did.value', 'field_value', []))->toBe('did.value')
		->and(data_query_cache_compare('did.value', 'field_value', ['field_value' => ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_bin']]))
		->toBe('CONVERT(did.value USING utf8mb4) COLLATE utf8mb4_bin');

	$GLOBALS['dq_failure'] = '/information_schema/';

	expect(data_query_cache_collations())->toBe([])
		->and(data_query_local_data(1, 1, 'ifName', 'ifName'))->toHaveCount(2);
});

test('a new index without an identity value does not block discovery', function () {
	$GLOBALS['script']['index'][]         = '3';
	$GLOBALS['script']['count']           = ['3'];
	$GLOBALS['script']['query ifDescr'][] = '3!description3';

	expect(run_data_query(1, 1))->toBeTrue()
		->and((int) sql("SELECT COUNT(*) FROM host_snmp_cache WHERE snmp_index='3'")->fetchColumn())->toBe(1)
		->and(sql('SELECT id,snmp_index,orphan FROM data_local ORDER BY id')->fetchAll(\PDO::FETCH_NUM))->toBe([[1, '1', 0], [2, '2', 0]])
		->and($GLOBALS['dq_logs'])->not->toContain('ERROR: Device[1] DQ[1] identity field [ifName] is missing for index [3]. Retaining the previous data query cache.');
});

test('a field the data query no longer collects does not block discovery', function () {
	sql("UPDATE data_input_data SET value='ifAlias' WHERE data_template_data_id=2 AND data_input_field_id=2");

	expect(query_script_host(1, 1))->toBeTrue();
});

test('an orphaned source does not block discovery of its old index', function () {
	sql('UPDATE data_local SET orphan=1 WHERE id=2');
	$GLOBALS['script']['query ifName'] = ['1!port1'];

	expect(query_script_host(1, 1))->toBeTrue();
});

test('removing a data query from a device drops its queued reindex', function () {
	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (1,NOW(),1,'1:1'),(1,NOW(),1,'1:2'),(1,NOW(),2,'1')");
	api_device_dq_remove(1, 1);

	expect(sql('SELECT action,command FROM poller_command ORDER BY action,command')->fetchAll(\PDO::FETCH_NUM))->toBe([[1, '1:2'], [2, '1']])
		->and((int) sql('SELECT COUNT(*) FROM host_snmp_query')->fetchColumn())->toBe(0);
});

test('unchanged reindex database calls stay bounded as sources increase', function () {
	reset_fixture(1000);

	expect(run_data_query(1, 1))->toBeTrue()->and($GLOBALS['dq_calls'])->toBeLessThan(40);
});

test('bulk identity matching uses bounded indexed reads', function () {
	reset_fixture(1000);
	$before = (int) sql("SHOW SESSION STATUS LIKE 'Handler_read_next'")->fetch(\PDO::FETCH_NUM)[1];
	$rows   = data_query_local_data(1, 1, 'ifName', 'ifName');
	$after  = (int) sql("SHOW SESSION STATUS LIKE 'Handler_read_next'")->fetch(\PDO::FETCH_NUM)[1];

	expect($rows)->toHaveCount(1000)->and($after - $before)->toBeLessThan(30000);
});

test('duplicate identities produce one deterministic match per source', function () {
	sql("UPDATE host_snmp_cache SET field_value='port1' WHERE field_name='ifName'");
	$rows = data_query_local_data(1, 1, 'ifName', 'ifName');

	expect($rows)->toHaveCount(2)
		->and(array_column($rows, 'current_index', 'local_data_id'))->toBe([1 => '1', 2 => '']);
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

test('exact identity matching uses the connection encoding for a legacy cache', function () {
	try {
		sql('ALTER TABLE host_snmp_cache CONVERT TO CHARACTER SET latin1 COLLATE latin1_swedish_ci');
		sql("UPDATE host_snmp_cache SET field_value=IF(snmp_index='1', '/café', '/Café') WHERE field_name='ifName'");
		sql("UPDATE data_input_data SET value='/Café' WHERE data_template_data_id=2 AND data_input_field_id=1");

		expect(data_query_index('ifName', '/Café', 1, 1))->toBe('2')
			->and(data_query_index('ifName', '/café', 1, 1))->toBe('1')
			->and(array_column(data_query_local_data(1, 1, 'ifName', 'ifName'), 'current_index', 'local_data_id')[2])->toBe('2');
	} finally {
		sql('DROP TABLE IF EXISTS host_snmp_cache');
	}
});

test('an identity that was renamed only in case is still found', function () {
	$GLOBALS['script']['query ifName'] = ['1!port2', '2!PORT1'];

	expect(run_data_query(1, 1))->toBeTrue()
		->and(sql('SELECT id,snmp_index,orphan FROM data_local ORDER BY id')->fetchAll(\PDO::FETCH_NUM))->toBe([[1, '2', 0], [2, '1', 0]]);
});

test('long identity values are never truncated into false matches', function () {
	$value = str_repeat('x', 512);
	sql("UPDATE host_snmp_cache SET field_value=? WHERE field_name='ifName' AND snmp_index='1'", [$value]);
	sql('UPDATE data_input_data SET value=? WHERE data_input_field_id=1 AND data_template_data_id=1', [$value . 'y']);
	$rows = data_query_local_data(1, 1, 'ifName', 'ifName');

	expect(array_column($rows, 'current_index', 'local_data_id'))->toBe([1 => '', 2 => '2']);
});

test('an unavailable host acknowledges its reindex request (#9049)', function ($state) {
	if ($state === 'site disabled') {
		sql("INSERT INTO sites (id,name,disabled) VALUES (1,'fixture','on')");
		sql('UPDATE host SET site_id=1');
	} else {
		sql('UPDATE host SET status=?,disabled=?', [$state === 'disabled' ? HOST_UP : HOST_DOWN, $state === 'disabled' ? 'on' : '']);
	}

	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (1,NOW(),1,'1:1')");

	expect(run_data_query(1, 1))->toBeTrue();
	worker_fixture();
	expect(command_count())->toBe(0);
})->with(['down', 'disabled', 'site disabled']);

test('remote discovery acknowledges only a successful response', function ($response, $expected) {
	sql('UPDATE host SET poller_id=2');
	$GLOBALS['dq_remote_response']     = $response;
	$automated                         = 0;
	$GLOBALS['dq_automation_callback'] = function () use (&$automated) {
		$automated++;
	};

	expect(run_data_query(1, 1))->toBe($expected)->and($automated)->toBe($expected ? 1 : 0);
})->with([
	'failure'          => ['{"result":false,"data_query":"failed"}', false],
	'success'          => ['{"result":true,"data_query":"complete"}', true],
	'nothing to index' => ['{"result":null,"data_query":"empty"}', null],
	'missing log'      => ['{"result":true}', true],
	'malformed'        => ['{', false],
	'missing result'   => ['{}', false],
	'empty'            => ['', false],
]);

test('automatic walks keep the selected successful session and close every trial', function ($failure) {
	sql('UPDATE host SET bulk_walk_size=0');
	$GLOBALS['xml'] = ['oid_index' => '.1.2.1', 'index_order' => 'ifName:ifIndex', 'fields' => [
		'ifIndex' => ['direction' => 'input', 'source' => 'index'],
		'ifName'  => ['direction' => 'input', 'source' => 'value', 'method' => 'walk', 'oid' => '.1.2.2'],
	]];
	$GLOBALS['clock_samples']    = $failure === 'faster' ? [0.0, 0.01, 1.0, 1.005, 2.0, 3.0] : [0.0, 0.001, 1.0, 1.01];
	$GLOBALS['fail_second_walk'] = $failure === 'walk';
	$selected                    = $failure === 'faster' ? 5 : 1;

	if ($failure === 'session') {
		$GLOBALS['dq_session_failure_size'] = 5;
	}

	expect(query_snmp_host(1, 1))->toBeTrue()
		->and((int) sql('SELECT bulk_walk_size FROM host')->fetchColumn())->toBe($selected)
		->and(end($GLOBALS['walks']))->toBe(['oid' => '.1.2.2', 'size' => $selected]);

	foreach ($GLOBALS['dq_sessions'] as $session) {
		expect($session->closed)->toBeTrue();
	}
})->with(['slower', 'faster', 'walk', 'session']);

test('a completely failed automatic discovery leaves cache and settings intact', function () {
	sql('UPDATE host SET bulk_walk_size=0');
	$before                             = cache_snapshot();
	$GLOBALS['xml']                     = ['oid_index' => '.1.2.1', 'fields' => []];
	$GLOBALS['dq_session_failure_size'] = 1;

	expect(query_snmp_host(1, 1))->toBeFalse()
		->and(cache_snapshot())->toBe($before)
		->and((int) sql('SELECT bulk_walk_size FROM host')->fetchColumn())->toBe(0);
});

test('filtered walks preserve matching indexes for every field source', function ($source, $expected) {
	$GLOBALS['xml'] = ['oid_index' => '.1.2.1', 'index_order' => 'ifName',
		'oid_index_parse'             => 'OID/REGEXP:.*\.([0-9]+)$', 'value_index_parse' => 'VALUE/REGEXP:^([12])$',
		'fields'                      => ['ifName' => ['direction' => 'input', 'method' => 'walk', 'source' => $source, 'oid' => '.1.2.2']]];
	$GLOBALS['benchmark_walks'] = [
		'.1.2.1' => ['.1.2.1.1' => '1', '.1.2.1.2' => '2', '.1.2.1.3' => '3'],
		'.1.2.2' => ['.1.2.2.0' => 'noise', '.1.2.2.1' => 'port1', '.1.2.2.2' => 'port2', '.1.2.2.3' => 'noise'],
	];

	expect(query_snmp_host(1, 1))->toBeTrue()
		->and(sql('SELECT snmp_index FROM host_snmp_cache ORDER BY snmp_index')->fetchAll(\PDO::FETCH_COLUMN))->toBe(['1', '2'])
		->and(sql('SELECT field_value FROM host_snmp_cache ORDER BY snmp_index')->fetchAll(\PDO::FETCH_COLUMN))->toBe($expected);
})->with([
	'value'     => ['value', ['port1', 'port2']],
	'oid'       => ['OID/REGEXP:.*\.([0-9]+)$', ['1', '2']],
	'hex'       => ['OID2HEX/REGEXP:.*\.([0-9]+)$', ['01', '02']],
	'oid value' => ['OIDVALUE/REGEXP:.*\.([0-9]+)$:$1', ['1', '2']],
]);

test('a failed reindex command remains queued and is acknowledged after recovery', function () {
	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (1,NOW(),1,'1:1')");
	$complete                         = $GLOBALS['script'];
	$GLOBALS['script']['index']       = [];
	$GLOBALS['script_exit']['index']  = 1;

	worker_fixture();
	expect(command_count())->toBe(1);

	$GLOBALS['script']      = $complete;
	$GLOBALS['script_exit'] = [];

	worker_fixture();
	expect(command_count())->toBe(0);
});

test('a script that exits cleanly without indexes acknowledges the request and keeps the cache (#9049)', function () {
	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (1,NOW(),1,'1:1')");
	$before                     = cache_snapshot();
	$GLOBALS['script']['index'] = [];

	expect(run_data_query(1, 1))->toBeNull()
		->and(cache_snapshot())->toBe($before)
		->and((int) sql('SELECT SUM(orphan) FROM data_local')->fetchColumn())->toBe(0);

	worker_fixture();
	expect(command_count())->toBe(0)
		->and(cache_snapshot())->toBe($before);
});

function empty_snmp_index_fixture(int $walk_size, array $status, bool $num_indexes = false) : void {
	sql('UPDATE data_input SET type_id=?', [DATA_INPUT_TYPE_SNMP_QUERY]);
	sql('UPDATE host SET bulk_walk_size=?', [$walk_size]);
	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (1,NOW(),1,'1:1')");

	$GLOBALS['xml'] = ['oid_index' => '.1.2.1', 'index_order' => 'ifName', 'fields' => [
		'ifName' => ['direction' => 'input', 'source' => 'value', 'method' => 'walk', 'oid' => '.1.2.2'],
	]];

	if ($num_indexes) {
		$GLOBALS['xml']['oid_num_indexes'] = '.1.2.3.0';
	}

	$GLOBALS['benchmark_walks'] = ['.1.2.1' => []];
	$GLOBALS['dq_walk_status']  = $status;
}

test('an SNMP agent that reports an empty index table acknowledges the request and keeps the cache (#9089)', function ($walk_size, $status) {
	$before = cache_snapshot();
	empty_snmp_index_fixture($walk_size, $status);

	expect(run_data_query(1, 1))->toBeNull()
		->and($GLOBALS['dq_gets'])->toBe([])
		->and(cache_snapshot())->toBe($before)
		->and((int) sql('SELECT bulk_walk_size FROM host')->fetchColumn())->toBe($walk_size);

	foreach ($GLOBALS['dq_sessions'] as $session) {
		expect($session->closed)->toBeTrue();
	}

	worker_fixture();
	expect(command_count())->toBe(0)
		->and(cache_snapshot())->toBe($before);
})->with([
	'fixed no such instance'     => [10, [8, "Error in packet at '.1.2.1': No Such Instance currently exists at this OID"]],
	'fixed no such object'       => [10, [8, "Error in packet at '.1.2.1': No Such Object available on this agent at this OID"]],
	'fixed v1 noSuchName'        => [10, [8, 'Error in packet. Reason: (noSuchName) There is no such variable name in this MIB.']],
	'fixed end of mib'           => [10, [8, "Error in packet at '.1.2.1': No more variables left in this MIB View (It is past the end of the MIB tree)"]],
	'fixed clean empty walk'     => [10, [0, '']],
	'automatic no such instance' => [0, [8, "Error in packet at '.1.2.1': No Such Instance currently exists at this OID"]],
]);

test('a failed SNMP index walk is a failure and stays queued (#9089)', function ($walk_size, $status, $num_indexes) {
	$before = cache_snapshot();
	empty_snmp_index_fixture($walk_size, $status, $num_indexes);

	expect(run_data_query(1, 1))->toBeFalse()
		->and(cache_snapshot())->toBe($before);

	worker_fixture();
	expect(command_count())->toBe(1);
})->with([
	'fixed timeout'                       => [10, [4, 'No response from fixture.invalid'], false],
	'fixed timeout then a successful get' => [10, [4, 'No response from fixture.invalid'], true],
	'fixed generic error'                 => [10, [2, 'Fatal error: Unknown user name'], false],
	'fixed other error in reply'          => [10, [8, 'Error in packet. Reason: authorizationError (access denied to that object)'], false],
	'automatic timeout'                   => [0, [4, 'No response from fixture.invalid'], false],
	'fixed warning-only failure'          => [10, [0, '', true], false],
	'automatic warning-only failure'      => [0, [0, '', true], false],
]);

test('an empty walk from the binary SNMP session cannot be confirmed and stays queued (#9089)', function ($walk_size) {
	$before                       = cache_snapshot();
	$GLOBALS['dq_binary_session'] = true;
	empty_snmp_index_fixture($walk_size, [0, '']);

	expect(run_data_query(1, 1))->toBeFalse()
		->and(cache_snapshot())->toBe($before);

	worker_fixture();
	expect(command_count())->toBe(1);
})->with(['fixed' => 10, 'automatic' => 0]);

test('a script that exits non-zero is a failure even when it prints output (#9049)', function ($command) {
	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (1,NOW(),1,'1:1')");
	$before                            = cache_snapshot();
	$GLOBALS['script_exit'][$command]  = 2;

	expect(query_script_host(1, 1))->toBeFalse()
		->and(cache_snapshot())->toBe($before)
		->and(end($GLOBALS['dq_logs']))->toContain('exited with code 2');

	worker_fixture();
	expect(command_count())->toBe(1);
})->with(['index', 'query ifDescr']);

test('an online remote poller reports its discovery result to the main poller (#9049)', function ($mode, $expected, $log) {
	[$process, $pipes] = fixture_process(dirname(__DIR__) . '/fixtures/Core/DataQueryRemoteDiscovery.php', [$mode]);
	$output            = stream_get_contents($pipes[1]);
	$errors            = stream_get_contents($pipes[2]);

	foreach ($pipes as $pipe) {
		fclose($pipe);
	}

	expect(proc_close($process))->toBe(0, $errors);

	$lines    = explode("\n", trim((string) $output));
	$response = json_decode($lines[0], true);
	$result   = json_decode($lines[1], true);

	expect($result)->toBe(['result' => $expected, 'session' => false])
		->and($response)->toBeArray()
		->and(array_key_exists('result', $response))->toBeTrue()
		->and($response['result'])->toBe($expected)
		->and($response['data_query'] ?? null)->toBe($log);
})->with([
	'nothing to index'        => ['empty', null, null],
	'complete'                => ['complete', true, null],
	'complete from a session' => ['session', true, 'fixture log'],
]);

test('a failed data source lookup stops the reindex before any source changes', function () {
	$GLOBALS['dq_failure'] = '/dl\.id AS local_data_id/';

	expect(run_data_query(1, 1))->toBeFalse()
		->and(sql('SELECT id,snmp_index,orphan FROM data_local ORDER BY id')->fetchAll(\PDO::FETCH_NUM))->toBe([[1, '1', 0], [2, '2', 0]]);
});

test('an SNMP walk that loses an identity value retains the previous cache', function () {
	sql('UPDATE data_input SET type_id=?', [DATA_INPUT_TYPE_SNMP_QUERY]);
	$before         = cache_snapshot();
	$GLOBALS['xml'] = ['oid_index' => '.1.2.1', 'index_order' => 'ifName', 'fields' => [
		'ifName' => ['direction' => 'input', 'source' => 'value', 'method' => 'walk', 'oid' => '.1.2.2'],
	]];
	$GLOBALS['benchmark_walks'] = [
		'.1.2.1' => ['.1.2.1.1' => '1', '.1.2.1.2' => '2'],
		'.1.2.2' => ['.1.2.2.1' => 'port1'],
	];

	expect(query_snmp_host(1, 1))->toBeFalse()
		->and(cache_snapshot())->toBe($before)
		->and(end($GLOBALS['dq_logs']))->toContain('identity field [ifName] is missing for index [2]');
});

test('a failed identity GET retains the previous cache, but an empty value does not', function ($value, $expected) {
	sql('UPDATE data_input SET type_id=?', [DATA_INPUT_TYPE_SNMP_QUERY]);
	$before         = cache_snapshot();
	$GLOBALS['xml'] = ['oid_index' => '.1.2.1', 'index_order' => 'ifName', 'fields' => [
		'ifName' => ['direction' => 'input', 'source' => 'value', 'method' => 'get', 'oid' => '.1.2.2'],
	]];
	$GLOBALS['benchmark_walks']           = ['.1.2.1' => ['.1.2.1.1' => '1', '.1.2.1.2' => '2']];
	$GLOBALS['dq_get_values']['.1.2.2.2'] = $value;

	expect(query_snmp_host(1, 1))->toBe($expected);

	if ($expected) {
		expect(sql("SELECT field_value FROM host_snmp_cache WHERE field_name='ifName' AND snmp_index='2'")->fetchColumn())->toBe('');
	} else {
		expect(cache_snapshot())->toBe($before)
			->and(end($GLOBALS['dq_logs']))->toContain('identity field [ifName] is missing for index [2]');
	}
})->with([
	'failed get'  => [false, false],
	'empty value' => ['', true],
]);

test('every SNMP GET path keeps a failed identity from replacing the cache', function ($field, $failure) {
	sql('UPDATE data_input SET type_id=?', [DATA_INPUT_TYPE_SNMP_QUERY]);
	$before         = cache_snapshot();
	$GLOBALS['xml'] = ['oid_index' => '.1.2.1', 'index_order' => 'ifName', 'fields' => [
		'ifName' => $field + ['direction' => 'input', 'method' => 'get', 'oid' => '.1.2.2'],
	]];
	$GLOBALS['benchmark_walks'] = ['.1.2.1' => ['.1.2.1.1' => '1', '.1.2.1.2' => '2']];
	$GLOBALS['dq_get_values']   = ['.1.2.2.1' => 'port1', '.1.2.2.2' => $failure];

	expect(query_snmp_host(1, 1))->toBeFalse()
		->and(cache_snapshot())->toBe($before)
		->and(end($GLOBALS['dq_logs']))->toContain('identity field [ifName] is missing for index [2]');

	$GLOBALS['dq_get_values']['.1.2.2.2'] = 'port2';

	expect(query_snmp_host(1, 1))->toBeTrue()
		->and(sql("SELECT field_value FROM host_snmp_cache WHERE field_name='ifName' ORDER BY snmp_index")->fetchAll(\PDO::FETCH_COLUMN))->toBe(['port1', 'port2']);
})->with([
	'session regexp'       => [['source' => 'VALUE/REGEXP:^(.*)$'], false],
	'output format value'  => [['source' => 'value', 'output_format' => 'ascii'], 'U'],
	'output format regexp' => [['source' => 'VALUE/REGEXP:^(.*)$', 'output_format' => 'hex'], 'U'],
	'rewrite index'        => [['source' => 'VALUE/REGEXP:^(.*)$', 'rewrite_index' => '|index|'], 'U'],
]);

test('a field with an output format is requested in that format', function ($field, $format) {
	sql('UPDATE data_input SET type_id=?', [DATA_INPUT_TYPE_SNMP_QUERY]);
	sql("UPDATE host SET snmp_retries=4, snmp_engine_id='8000'");
	$GLOBALS['xml'] = ['oid_index' => '.1.2.1', 'index_order' => 'ifName', 'fields' => [
		'ifName' => $field + ['direction' => 'input', 'method' => 'get', 'oid' => '.1.2.2'],
	]];
	$GLOBALS['benchmark_walks'] = ['.1.2.1' => ['.1.2.1.1' => '1', '.1.2.1.2' => '2']];
	$GLOBALS['dq_get_args']     = [];

	query_snmp_host(1, 1);

	// retries, environ, engineid and value_output_format of cacti_snmp_get()
	expect($GLOBALS['dq_get_args'])->toHaveCount(2)
		->and(array_slice($GLOBALS['dq_get_args'][0], 12))->toEqual([4, SNMP_POLLER, '8000', $format]);
})->with([
	'value as hex'      => [['source' => 'value', 'output_format' => 'hex'], SNMP_STRING_OUTPUT_HEX],
	'value as text'     => [['source' => 'value', 'output_format' => 'ascii'], SNMP_STRING_OUTPUT_ASCII],
	'regexp as hex'     => [['source' => 'VALUE/REGEXP:^(.*)$', 'output_format' => 'hex'], SNMP_STRING_OUTPUT_HEX],
	'rewritten indexes' => [['source' => 'value', 'output_format' => 'hex', 'rewrite_index' => '|index|'], SNMP_STRING_OUTPUT_HEX],
	'unknown format'    => [['source' => 'value', 'output_format' => 'other'], SNMP_STRING_OUTPUT_GUESS],
	'implicit format'   => [['source' => 'value', 'rewrite_index' => '|index|'], SNMP_STRING_OUTPUT_GUESS],
]);

test('a walk-method field uses the SNMP retries of the Device, as its gets do', function () {
	sql('UPDATE data_input SET type_id=?', [DATA_INPUT_TYPE_SNMP_QUERY]);
	sql('UPDATE host SET snmp_retries=4, ping_retries=9');
	$GLOBALS['xml'] = ['oid_index' => '.1.2.1', 'index_order' => 'ifName', 'fields' => [
		'ifName'  => ['direction' => 'input', 'method' => 'get', 'source' => 'value', 'oid' => '.1.2.2', 'output_format' => 'hex'],
		'ifAlias' => ['direction' => 'input', 'method' => 'walk', 'source' => 'value', 'oid' => '.1.2.3', 'output_format' => 'ascii'],
	]];
	$GLOBALS['benchmark_walks'] = ['.1.2.1' => ['.1.2.1.1' => '1', '.1.2.1.2' => '2']];
	$GLOBALS['dq_walk_args']    = [];
	$GLOBALS['dq_get_args']     = [];

	query_snmp_host(1, 1);

	// A field with an output format is walked and read without the session.
	// retries is the thirteenth argument of both cacti_snmp_walk() and cacti_snmp_get().
	expect(array_column($GLOBALS['dq_walk_args'], 12))->toEqual([4])
		->and(array_unique(array_column($GLOBALS['dq_get_args'], 12)))->toEqual([4]);
});

test('an OID rewrite pattern that does not compile fails the read and is logged', function ($field) {
	sql('UPDATE data_input SET type_id=?', [DATA_INPUT_TYPE_SNMP_QUERY]);
	$before         = cache_snapshot();
	$rewrite        = ['oid_rewrite_pattern' => 'OID/REGEXP:(', 'oid_rewrite_replacement' => '.1.2.3'];
	$GLOBALS['xml'] = ['oid_index' => '.1.2.1', 'index_order' => 'ifName', 'fields' => [
		'ifName' => $field + $rewrite + ['direction' => 'input', 'method' => 'get', 'source' => 'value', 'oid' => '.1.2.2'],
	]];
	$GLOBALS['benchmark_walks'] = ['.1.2.1' => ['.1.2.1.1' => '1', '.1.2.1.2' => '2']];

	// No request is sent for an OID that could not be rewritten, and the cache is kept.
	expect(query_snmp_host(1, 1))->toBeFalse()
		->and($GLOBALS['dq_gets'])->not->toContain('')
		->and(cache_snapshot())->toBe($before)
		->and(array_values(array_filter($GLOBALS['dq_logs'], static fn ($line) => str_contains($line, 'OID rewrite pattern'))))
		->toHaveCount(1)
		->each->toContain('WARNING: Device[1] DQ[1] field [ifName] OID rewrite pattern \'/(/\' failed for OID .1.2.2.1: ');
})->with([
	'session get'   => [[]],
	'output format' => [['output_format' => 'hex']],
]);

test('the SNMP walk wrapper records a failed walk for the empty table check', function () {
	$session = new class extends FixtureNativeSnmpSession {
		public $info = ['hostname' => 'fixture.invalid', 'timeout' => 500];

		public $value_output_format = 1;
	};

	$session->bulk_walk_size    = 10;
	$GLOBALS['dq_walk_result']  = false;
	$GLOBALS['dq_walk_warning'] = 'Could not open snmp connection';

	expect(SnmpWalk\cacti_snmp_session_walk($session, '.1.2.1'))->toBe([])
		->and($session->walk_failed)->toBeTrue()
		->and(data_query_snmp_walk_empty($session))->toBeFalse();

	$GLOBALS['dq_walk_result'] = ['.1.2.1.1' => '1'];

	expect(SnmpWalk\cacti_snmp_session_walk($session, '.1.2.1'))->toBe(['.1.2.1.1' => '1'])
		->and($session->walk_failed)->toBeFalse()
		->and(data_query_snmp_walk_empty($session))->toBeTrue();
});

test('a walk whose filters exclude every index acknowledges the request and keeps the cache', function () {
	$before = cache_snapshot();
	empty_snmp_index_fixture(10, [0, '']);
	$GLOBALS['xml']['value_index_parse'] = 'VALUE/REGEXP:^([12])$';
	$GLOBALS['benchmark_walks']          = ['.1.2.1' => ['.1.2.1.7' => '7']];

	expect(run_data_query(1, 1))->toBeNull()
		->and(cache_snapshot())->toBe($before)
		->and($GLOBALS['dq_sessions'][0]->closed)->toBeTrue();

	worker_fixture();
	expect(command_count())->toBe(0);
});

test('a failed cached index read stops the reindex before any source is orphaned', function () {
	$GLOBALS['xml']['index_orphan_removal'] = 'true';
	$GLOBALS['script']['query ifName']      = ['1!port1', '2!renamed'];
	$GLOBALS['dq_failure']                  = '/SELECT DISTINCT snmp_index/';

	expect(run_data_query(1, 1))->toBeFalse()
		->and(sql('SELECT id,snmp_index,orphan FROM data_local ORDER BY id')->fetchAll(\PDO::FETCH_NUM))->toBe([[1, '1', 0], [2, '2', 0]])
		->and((int) sql('SELECT COUNT(*) FROM poller_item WHERE local_data_id=2')->fetchColumn())->toBe(1)
		->and(end($GLOBALS['dq_logs']))->toContain('failed to read the cached indexes');
});

test('the identity check never approves a refresh without indexes or source identities', function () {
	expect(data_query_identity_complete(1, 1, [], 'ifName', $GLOBALS['xml']['fields']))->toBeFalse();

	$GLOBALS['dq_failure'] = '/COALESCE\(did\.value/';

	expect(data_query_identity_complete(1, 1, ['1', '2'], 'ifName', $GLOBALS['xml']['fields']))->toBeFalse();
});

test('fields without data keep their cached rows through a replacement', function ($failure) {
	$before  = cache_snapshot();
	$records = [
		data_query_format_record(1, 1, 'ifName', null, 'port1', '1', ''),
		data_query_format_record(1, 1, 'ifName', null, 'port2', '2', ''),
	];
	$empty                 = ['ifDescr'];
	$GLOBALS['dq_failure'] = $failure ? '/SET present = 1/' : null;

	expect(data_query_update_host_cache_from_buffer(1, 1, $records, $empty))->toBe(!$failure)
		->and(cache_snapshot())->toBe($before);
})->with(['retained' => false, 'retention fails' => true]);

test('a rollback the server already performed still reports the failed refresh', function () {
	$before                         = cache_snapshot();
	$records                        = [data_query_format_record(1, 1, 'ifName', null, 'changed', '1', '')];
	$empty                          = [];
	$stack                          = ["(1,1,1,'=','3','count',1)"];
	$GLOBALS['dq_commit_failure']   = true;
	$GLOBALS['dq_rollback_failure'] = true;

	try {
		expect(data_query_update_host_cache_from_buffer(1, 1, $records, $empty))->toBeFalse();
		$GLOBALS['db']->rollBack();
		expect(poller_update_poller_reindex_from_buffer(1, 1, $stack))->toBeFalse();
	} finally {
		if ($GLOBALS['db']->inTransaction()) {
			$GLOBALS['db']->rollBack();
		}
	}

	expect(cache_snapshot())->toBe($before)
		->and(cache_snapshot('poller_reindex'))->toBe([])
		->and($GLOBALS['dq_replicated'])->toBe([]);
});

test('a reindex baseline that cannot start or lock keeps the old baseline', function ($stage) {
	sql("INSERT INTO poller_reindex (host_id,data_query_id,action,op,assert_value,arg1,present) VALUES (1,1,1,'=','2','count',1)");
	$before = cache_snapshot('poller_reindex');
	$stack  = ["(1,1,1,'=','3','count',1)"];

	if ($stage === 'begin') {
		$GLOBALS['dq_begin_failure'] = true;
	} else {
		sql('DELETE FROM host_snmp_query');
	}

	expect(poller_update_poller_reindex_from_buffer(1, 1, $stack))->toBeFalse()
		->and(cache_snapshot('poller_reindex'))->toBe($before)
		->and($GLOBALS['dq_replicated'])->toBe([]);
})->with(['begin', 'missing association']);

test('a reindex baseline failure after a successful batch also rolls back that batch', function () {
	$stack = [];

	for ($i = 1; $i <= 2000; $i++) {
		$stack[] = "(1,1,1,'=','" . str_repeat('a', 90) . "','$i-" . str_repeat('b', 150) . "',1)";
	}

	$GLOBALS['dq_failure']    = '/INSERT INTO poller_reindex/';
	$GLOBALS['dq_failure_at'] = 2;

	expect(poller_update_poller_reindex_from_buffer(1, 1, $stack))->toBeFalse()
		->and($GLOBALS['dq_failure_hits'])->toBe(2)
		->and(cache_snapshot('poller_reindex'))->toBe([]);

	$GLOBALS['dq_failure'] = null;

	expect(poller_update_poller_reindex_from_buffer(1, 1, $stack))->toBeTrue()
		->and((int) sql('SELECT COUNT(*) FROM poller_reindex')->fetchColumn())->toBe(2000);
});

test('a completed purge command is acknowledged', function () {
	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (1,NOW(),?,'1')", [POLLER_COMMAND_PURGE]);

	worker_fixture();
	expect($GLOBALS['dq_purges'])->toBe(['1'])
		->and(command_count())->toBe(0);
});

test('removing a data query from a remote device drops its queued reindex there too', function () {
	sql('UPDATE host SET poller_id=2');
	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (2,NOW(),1,'1:1')");
	$GLOBALS['dq_remote_db'] = $GLOBALS['db'];
	$GLOBALS['dq_capture']   = true;

	api_device_dq_remove(1, 1);

	$deletes = array_filter($GLOBALS['dq_queries'], function ($query) {
		return str_contains($query, 'DELETE FROM poller_command');
	});

	expect(count($deletes))->toBe(2)
		->and(command_count())->toBe(0);
});

test('a worker deadline leaves unprocessed requests in the queue', function () {
	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (1,NOW(),1,'1:1'),(1,NOW(),1,'1:2')");
	$GLOBALS['clock_samples'] = [1000.0];

	worker_fixture(0);
	expect(sql('SELECT command FROM poller_command')->fetchAll(\PDO::FETCH_COLUMN))->toBe(['1:2']);
});

test('acknowledgement preserves a request with a newer timestamp', function () {
	sql("INSERT INTO poller_command (poller_id,time,action,command) VALUES (1,NOW(),1,'1:1')");
	$GLOBALS['dq_automation_callback'] = function () {
		sql('UPDATE poller_command SET time=DATE_ADD(time, INTERVAL 1 SECOND), last_updated=DATE_ADD(last_updated, INTERVAL 1 SECOND)');
	};

	worker_fixture();
	expect(command_count())->toBe(1);
});

test('concurrent refreshes serialize and readers never see the mark phase', function () {
	$before                       = cache_snapshot();
	$script                       = dirname(__DIR__) . '/fixtures/Core/DataQueryConcurrentRefresh.php';
	[$first, $first_pipes]        = fixture_process($script, ['pause']);
	$second                       = null;
	$second_pipes                 = [];
	$released                     = false;

	try {
		expect((int) fgets($first_pipes[1]))->toBeGreaterThan(0);
		expect(trim((string) fgets($first_pipes[1])))->toBe('marked');
		expect(cache_snapshot())->toBe($before);

		[$second, $second_pipes] = fixture_process($script, ['run']);
		$connection              = (int) fgets($second_pipes[1]);
		$waiting                 = false;
		$deadline                = \microtime(true) + 2;

		do {
			$waiting = sql('SELECT trx_state FROM information_schema.innodb_trx WHERE trx_mysql_thread_id=?', [$connection])->fetchColumn() === 'LOCK WAIT';

			// MariaDB caches the InnoDB diagnostic snapshot between close reads.
			if (!$waiting) {
				usleep(200000);
			}
		} while (!$waiting && \microtime(true) < $deadline);

		if (!$waiting) {
			stream_set_blocking($second_pipes[2], false);

			throw new \RuntimeException(json_encode(['connection' => $connection, 'status' => proc_get_status($second), 'stderr' => stream_get_contents($second_pipes[2]), 'transactions' => sql('SELECT trx_mysql_thread_id,trx_state FROM information_schema.innodb_trx')->fetchAll()]));
		}

		expect($waiting)->toBeTrue()->and(cache_snapshot())->toBe($before);

		fwrite($first_pipes[0], "continue\n");
		$released = true;

		expect(json_decode((string) fgets($first_pipes[1]), true))->toBe(['result' => true, 'transaction' => false]);
		expect(json_decode((string) fgets($second_pipes[1]), true))->toBe(['result' => true, 'transaction' => false]);
		expect((int) sql('SELECT COUNT(*) FROM host_snmp_cache')->fetchColumn())->toBe(100)
			->and((int) sql("SELECT COUNT(*) FROM host_snmp_cache WHERE field_value LIKE 'second%' AND present=1")->fetchColumn())->toBe(100);
	} finally {
		if (!$released) {
			fwrite($first_pipes[0], "continue\n");
		}

		foreach ($first_pipes as $pipe) {
			fclose($pipe);
		}

		proc_close($first);

		if (is_resource($second)) {
			foreach ($second_pipes as $pipe) {
				fclose($pipe);
			}

			proc_close($second);
		}
	}
})->repeat(10);

test('an index_order that the XML file does not name keeps the sort field in use', function (string $stored, string $expected, string $direction = 'input') {
	if (!function_exists(__NAMESPACE__ . '\\calculate_or_set_index_order')) {
		load_functions(dirname(__DIR__, 2) . '/lib/data_query.php', ['calculate_or_set_index_order']);
	}

	unset($GLOBALS['xml']['index_order']);
	$GLOBALS['xml']['fields']['ifName']['direction'] = $direction;
	$GLOBALS['xml']['index_order_type']              = 'alphanumeric';
	$GLOBALS['xml']['fields']['ifIndex']             = ['name' => 'Index', 'direction' => 'input', 'source' => 'index', 'query_name' => 'ifIndex'];
	$GLOBALS['script']['query ifIndex']              = ['1!1', '2!2'];
	calculate_or_set_index_order($GLOBALS['xml']);

	sql('UPDATE host_snmp_query SET sort_field=?', [$stored]);

	expect($GLOBALS['xml']['index_order'])->toBe('ifIndex')
		->and(run_data_query(1, 1))->toBeTrue()
		->and(sql('SELECT sort_field FROM host_snmp_query')->fetchColumn())->toBe($expected);

	if ($expected !== 'ifName') {
		return;
	}

	// the device gives the same interfaces other indexes
	$GLOBALS['script']['query ifName']  = ['1!port2', '2!port1'];
	$GLOBALS['script']['query ifDescr'] = ['1!description2', '2!description1'];

	expect(run_data_query(1, 1))->toBeTrue()
		->and(sql('SELECT id,snmp_index FROM data_local ORDER BY id')->fetchAll(\PDO::FETCH_NUM))->toBe([[1, '2'], [2, '1']]);
})->with([
	'in use'      => ['ifName', 'ifName'],
	'new device'  => ['', 'ifIndex'],
	'not in XML'  => ['ifGone', 'ifIndex'],
	'output only' => ['ifName', 'ifIndex', 'output'],
]);
