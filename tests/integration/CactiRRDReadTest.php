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

require_once dirname(__DIR__) . '/fixtures/Core/Rrd/ReadSeries.php';

test('the plugin RRD API and procedural callers agree with RRDtool on the same archive', function () {
	if (!is_executable('/usr/bin/rrdtool')) {
		$this->markTestSkipped('Install RRDtool to run the native archive comparison.');
	}

	cacti_rrd_read_fixture(function ($id, $path, $db) {
		$start = 1704067200;
		$end   = $start + 360;
		$pipe  = rrd_init(false);

		try {
			expect(rrdtool_execute(['create', $path, '--start', (string) $start, '--step', '60',
				'DS:in:GAUGE:60:U:U', 'DS:out:GAUGE:60:U:U', 'RRA:AVERAGE:0.5:1:60', 'RRA:MAX:0.5:3:60'], false, RRDTOOL_OUTPUT_BOOLEAN, $pipe))->toBeTrue();
			expect(rrdtool_execute(['update', $path, '1704067260:0:2', '1704067320:6:U', '1704067380:9:7',
				'1704067500:40:50', '1704067560:5:0'], false, RRDTOOL_OUTPUT_BOOLEAN, $pipe))->toBeTrue();

			$legacy = rrdtool_function_fetch(local_data_id: $id, start_time: $start, end_time: $end, resolution: 60,
				show_unknown: true, rrdtool_file: '', cf: 'AVERAGE', rrdtool_pipe: $pipe);
			$result = CactiRRD::fetch($id, null, $start, $end, 60, rrdtool_pipe: $pipe);

			expect($result->error)->toBeNull()
				->and($result->step)->toBe(60)
				->and($result->observed)->toBe(6)
				->and($result->expected)->toBe(6)
				->and($result->start_time)->toBe($start + 60)
				->and($result->end_time)->toBe($end)
				->and(array_keys($result->series))->toBe(['in', 'out'])
				->and(array_values($result->series['in']))->toBe([0.0, 6.0, 9.0, null, null, 5.0])
				->and(array_values($result->series['out']))->toBe([2.0, null, 7.0, null, null, 0.0])
				->and($legacy['data_source_names'])->toBe(['in', 'out'])
				->and(array_keys($legacy['values'][0]))->toBe(array_keys($result->series['in']))
				->and($legacy['values'][0][$start + 240])->toBe('U')
				->and($legacy['values'][1][$end])->toBeString();

			$automatic = CactiRRD::fetch($id, null, $start, $end, rrdtool_pipe: $pipe);
			expect($automatic->resolution)->toBe(0)
				->and($automatic->step)->toBe(60)
				->and($automatic->series)->toBe($result->series);

			$max = CactiRRD::fetch($id, null, $start, $end, 170, 'MAX', false, $pipe);
			expect($max->resolution)->toBe(170)
				->and($max->step)->toBe(180)
				->and($max->series['in'])->toBe([$start + 180 => 9.0, $end => null]);

			$one   = CactiRRD::fetch($id, null, $start, $start + 60, 60);
			$empty = CactiRRD::fetch($id, null, $start, $start + 20, 60);
			expect($one->step)->toBeNull()
				->and($one->observed)->toBe(1)
				->and($empty->error)->toBeNull()
				->and($empty->series)->toBe(['in' => [], 'out' => []])
				->and($empty->start_time)->toBeNull();

			$info = CactiRRD::info($id, null, rrdtool_pipe: $pipe);
			$raw  = CactiRRD::lastUpdate($id, null, rrdtool_pipe: $pipe);
			$old  = rrdtool_function_info(local_data_id: $id, rrdtool_pipe: $pipe);
			expect($info->step)->toBe(60)
				->and($info->last_update)->toBe($end)
				->and($info->ds['in']['type'])->toBe('GAUGE')
				->and($info->rra[1]['cf'])->toBe('MAX')
				->and($info->rra)->toBe($old['rra'])
				->and($raw->timestamp)->toBe($end)
				->and($raw->values)->toBe(['in' => '5', 'out' => '0'])
				->and(rrdtool_execute(['lastupdate', $path], false, RRDTOOL_OUTPUT_STDOUT, $pipe))->toContain("$end: 5 0");

			expect(CactiRRD::fetch($id, null, $start, $end + 3000000, 3000000, rrdtool_pipe: $pipe)->error)->toBe('limit_exceeded')
				->and(CactiRRD::fetch($id, null, $start, $start + 60000, 60, rrdtool_pipe: $pipe)->error)->toBeNull();

			$replacement = dirname($path) . '/replacement.rrd';
			CactiFilesystem::dumpFile($replacement, 'changed path');
			$move = $db->prepare('UPDATE data_template_data SET data_source_path = ? WHERE local_data_id = ?');
			$move->execute([$replacement, $id]);
			expect(CactiRRD::info($id, null, rrdtool_pipe: $pipe)->error)->toBe('read_failed')
				->and(CactiRRD::fetch($id, null, $start, $start + 60000, 60, rrdtool_pipe: $pipe)->error)->toBe('read_failed');

			$move->execute([$path, $id]);
			CactiFilesystem::dumpFile($path, 'not an RRD');
			expect(CactiRRD::fetch($id, null, $start, $end, 60, rrdtool_pipe: $pipe)->error)->toBe('read_failed')
				->and(CactiRRD::info($id, null, rrdtool_pipe: $pipe)->error)->toBe('read_failed')
				->and(rrdtool_is_process($pipe))->toBeTrue();
		} finally {
			rrd_close($pipe);
		}
	});
});

test('device policy applies before a fetch and diagnostic reads leave queued Boost data untouched', function () {
	if (!getenv('CACTI_RRD_TEST_HOST')) {
		$this->markTestSkipped('Requires a disposable rrd_read database initialized with cacti.sql.');
	}

	$db = new PDO('mysql:dbname=rrd_read;host=' . getenv('CACTI_RRD_TEST_HOST'), 'rrd', getenv('MYSQL_PASSWORD'));
	$db->exec("SET SESSION sql_mode = ''");
	cacti_rrd_read_fixture(function ($id, $path, $db) {
		global $config;
		$config[OPTIONS_CLI]['graph_auth_method']                       = 3;
		$config[OPTIONS_CLI]['boost_rrd_update_enable']                 = 'on';
		$config[OPTIONS_CLI]['boost_rrd_update_system_enable']          = 'on';
		$config[OPTIONS_CLI]['boost_rrd_update_string_length']          = 4096;
		$config[OPTIONS_CLI]['boost_rrd_update_max_records_per_select'] = 100;
		$db->exec('UPDATE user_auth SET policy_hosts = 2, policy_graphs = 2, policy_graph_templates = 2 WHERE id = 3');
		$db->prepare("INSERT INTO data_template_rrd (local_data_id, data_source_name) VALUES (?, 'in')")->execute([$id]);
		$db->prepare('INSERT INTO graph_templates_item (task_item_id) VALUES (?)')->execute([$db->lastInsertId()]);
		$db->prepare("INSERT INTO poller_item (local_data_id, rrd_name, rrd_path) VALUES (?, 'in', ?)")->execute([$id, $path]);
		$db->prepare("INSERT INTO poller_output_boost (local_data_id, rrd_name, time, output) VALUES (?, 'in', FROM_UNIXTIME(1704067320), '42')")->execute([$id]);

		$pending = $db->prepare('SELECT output FROM poller_output_boost WHERE local_data_id = ?');
		expect(rrdtool_execute(['create', $path, '--start', '1704067200', '--step', '60',
			'DS:in:GAUGE:60:U:U', 'RRA:AVERAGE:0.5:1:60'], false, RRDTOOL_OUTPUT_BOOLEAN))->toBeTrue();
		expect(rrdtool_execute(['update', $path, '1704067260:3'], false, RRDTOOL_OUTPUT_BOOLEAN))->toBeTrue();
		$before = hash_file('sha256', $path);

		$_SESSION[OPTIONS_USER]['hide_disabled'] = '';
		expect(CactiRRD::info($id, 3)->error)->toBe('access_denied')
			->and(CactiRRD::fetch($id, 3, 1704067200, 1704067320, 60)->error)->toBe('access_denied');

		$db->exec('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (3, 9, 3)');
		$read = CactiRRD::fetch($id, 3, 1704067200, 1704067320, 60, flush: false);
		$pending->execute([$id]);
		expect($read->error)->toBeNull()
			->and($read->series['in'])->toBe([1704067260 => 3.0, 1704067320 => null])
			->and(CactiRRD::lastUpdate($id, 3)->timestamp)->toBe(1704067260)
			->and($pending->fetchColumn())->toBe('42')
			->and(hash_file('sha256', $path))->toBe($before);

		$read = CactiRRD::fetch($id, 3, 1704067200, 1704067320);
		$pending->execute([$id]);
		expect($read->error)->toBeNull()
			->and($read->series['in'][1704067320])->toBe(42.0)
			->and(CactiRRD::lastUpdate($id, 3)->timestamp)->toBe(1704067320)
			->and($pending->fetchColumn())->toBeFalse();
	}, $db);
});
