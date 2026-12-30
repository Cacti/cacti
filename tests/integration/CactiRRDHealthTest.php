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

require_once dirname(__DIR__) . '/fixtures/Core/Rrd/HealthSeries.php';

test('the last file update is not a known sample for every series', function () {
	cacti_rrd_health_fixture(function ($id, $path, $db, $clock) {
		$result = CactiRRDHealth::inspect($id, null, intervals: 4);
		expect($result['findings'])->toBe([])
			->and($result['reason'])->toBe('unknown')
			->and($result['last_update'])->toBe(1704067440)
			->and($result['observed_at'])->toBe(1704067440)
			->and($result['start'])->toBe(1704067200)
			->and($result['interval'])->toBe(60)
			->and($result['step'])->toBe(60)
			->and($result['expected'])->toBe(4)
			->and($result['observed'])->toBe(4)
			->and($result['series']['in'])->toBe(['reason' => 'zero', 'last_known' => 1704067440, 'value' => 0.0, 'known' => 3, 'coverage' => 0.75])
			->and($result['series']['out'])->toBe(['reason' => 'unknown', 'last_known' => null, 'value' => null, 'known' => 0, 'coverage' => 0.0])
			->and(CactiRRDHealth::inspect($id, null, ['in'], 2)['reason'])->toBe('zero')
			->and(CactiRRDHealth::inspect($id, null, ['absent'], 120)['reason'])->toBe('missing_series');

		$clock->sleep(119);
		$latest = CactiRRDHealth::inspect($id, null, ['in']);
		expect($latest['reason'])->toBe('unknown')
			->and($latest['series']['in']['last_known'])->toBe(1704067440);

		$clock->sleep(1);
		expect(CactiRRDHealth::inspect($id, null, ['in'])['reason'])->toBe('stale');
		expect(rrdtool_execute(['update', $path, '1704067500:U:U', '1704067560:12:1'], false, RRDTOOL_OUTPUT_BOOLEAN))->toBeTrue();
		expect(CactiRRDHealth::inspect($id, null)['reason'])->toBe('observed');

		$clock->sleep(240);
		$expired = CactiRRDHealth::inspect($id, null, intervals: 2);
		expect($expired['reason'])->toBe('stale')
			->and($expired['series']['in']['last_known'])->toBeNull()
			->and($expired['update_status'])->toBe('stale');

		$clock->modify('-300 seconds');
		expect(CactiRRDHealth::inspect($id, null)['reason'])->toBe('clock_skew');
	});
});

test('a row the next update has yet to fill is not an unknown reading', function () {
	cacti_rrd_health_fixture(function ($id, $path, $db, $clock) {
		$inspect = function (int $now) use ($id, $clock) : array {
			$clock->modify('@' . $now);

			return CactiRRDHealth::inspect($id, null, ['in'], 4);
		};

		// one update five seconds after each minute, the last at 1704067565
		expect(rrdtool_execute(['tune', $path, '-h', 'in:120', '-h', 'out:120'], false, RRDTOOL_OUTPUT_BOOLEAN))->toBeTrue();
		$db->exec('UPDATE data_source_profiles SET heartbeat = 120 WHERE id = 1');
		$db->prepare('UPDATE data_template_rrd SET rrd_heartbeat = 120 WHERE local_data_id = ?')->execute([$id]);
		expect(rrdtool_execute(['update', $path, '1704067505:5:6', '1704067565:5:6'], false, RRDTOOL_OUTPUT_BOOLEAN))->toBeTrue();

		// before and after the minute that starts a new row, until the next update is due
		foreach ([1704067566, 1704067619, 1704067620, 1704067624] as $now) {
			$report = $inspect($now);
			expect($report['reason'])->toBe('observed')
				->and($report['series']['in']['last_known'])->toBe(1704067560)
				->and($report['update_status'])->toBe('current');
		}

		// the update did not come
		expect($inspect(1704067625)['reason'])->toBe('unknown')
			->and($inspect(1704067679)['reason'])->toBe('unknown')
			->and($inspect(1704067680)['reason'])->toBe('stale');

		// after a missed update, one without a value leaves the row before it unknown
		expect(rrdtool_execute(['update', $path, '1704067685:U:6'], false, RRDTOOL_OUTPUT_BOOLEAN))->toBeTrue();
		expect($inspect(1704067686)['reason'])->toBe('unknown');
	});
});

test('an update written while the file is inspected is not an unknown reading', function () {
	cacti_rrd_health_fixture(function ($id, $path, $db, $clock) {
		global $data_source_types;

		expect(rrdtool_execute(['tune', $path, '-h', 'in:120', '-h', 'out:120'], false, RRDTOOL_OUTPUT_BOOLEAN))->toBeTrue();
		$db->exec('UPDATE data_source_profiles SET heartbeat = 120 WHERE id = 1');
		$db->prepare('UPDATE data_template_rrd SET rrd_heartbeat = 120 WHERE local_data_id = ?')->execute([$id]);
		expect(rrdtool_execute(['update', $path, '1704067505:5:6', '1704067565:5:6'], false, RRDTOOL_OUTPUT_BOOLEAN))->toBeTrue();

		// the definition is looked up after the last update is read and before the rows are
		$data_source_types = new class($data_source_types, $path) extends ArrayObject {
			public ?bool $written = null;

			public function __construct(array $types, private string $path) {
				parent::__construct($types);
			}

			public function offsetGet(mixed $key): mixed {
				$this->written ??= rrdtool_execute(['update', $this->path, '1704067622:5:6'], false, RRDTOOL_OUTPUT_BOOLEAN);

				return parent::offsetGet($key);
			}
		};

		$clock->modify('@1704067623');
		$report = CactiRRDHealth::inspect($id, null, ['in'], 4);
		expect($data_source_types->written)->toBeTrue()
			->and($report['last_update'])->toBe(1704067565)
			->and($report['series']['in']['last_known'])->toBe(1704067620)
			->and($report['reason'])->toBe('observed');
	});
});

test('every row after the last update is pending when the poller interval spans several', function () {
	cacti_rrd_health_fixture(function ($id, $path, $db, $clock) {
		global $config;
		$config[OPTIONS_CLI]['poller_interval'] = 300;

		$clock->sleep(299);
		$report = CactiRRDHealth::inspect($id, null, ['in']);
		expect($report['reason'])->toBe('zero')
			->and($report['interval'])->toBe(300)
			->and($report['step'])->toBe(60)
			->and($report['series']['in']['last_known'])->toBe(1704067440);

		$clock->sleep(1);
		expect(CactiRRDHealth::inspect($id, null, ['in'])['reason'])->toBe('unknown');
		$clock->sleep(300);
		expect(CactiRRDHealth::inspect($id, null, ['in'])['reason'])->toBe('stale');

		// pending rows do not hide a recorded unknown before them
		expect(rrdtool_execute(['update', $path, '1704067500:U:U'], false, RRDTOOL_OUTPUT_BOOLEAN))->toBeTrue();
		$clock->modify('@1704067620');
		$report = CactiRRDHealth::inspect($id, null, ['in']);
		expect($report['reason'])->toBe('unknown')
			->and($report['series']['in']['last_known'])->toBe(1704067440);
	});
});

test('structural diagnostics preserve both file bytes and the unpropagated heartbeat', function () {
	cacti_rrd_health_fixture(function ($id, $path, $db) {
		$before = hash_file('sha256', $path);
		$db->prepare('UPDATE data_template_data SET rrd_step = 120 WHERE local_data_id = ?')->execute([$id]);
		$db->prepare("UPDATE data_template_rrd SET data_source_type_id = 2, rrd_heartbeat = 99 WHERE local_data_id = ? AND data_source_name = 'in'")->execute([$id]);
		$db->prepare("UPDATE data_template_rrd SET data_source_name = 'other' WHERE local_data_id = ? AND data_source_name = 'out'")->execute([$id]);
		$db->exec('UPDATE data_source_profiles SET heartbeat = 120 WHERE id = 1');
		$db->exec('UPDATE data_source_profiles_rra SET steps = 2, `rows` = 20 WHERE data_source_profile_id = 1');
		$result = CactiRRDHealth::inspect($id, null);
		expect($result['reason'])->toBe('structure_mismatch')
			->and($result['interval'])->toBe(120)
			->and($result['findings'])->toContain(
				['component' => 'file', 'key' => '', 'field' => 'step'],
				['component' => 'ds', 'key' => 'in', 'field' => 'type'],
				['component' => 'ds', 'key' => 'in', 'field' => 'minimal_heartbeat'],
				['component' => 'ds', 'key' => 'in', 'field' => 'profile_heartbeat'],
				['component' => 'ds', 'key' => 'other', 'field' => 'missing'],
				['component' => 'ds', 'key' => 'out', 'field' => 'unexpected'],
				['component' => 'rra', 'key' => '0', 'field' => 'pdp_per_row_error'],
				['component' => 'rra', 'key' => '0', 'field' => 'rows']
			)->and(json_encode($result))->not->toContain($path, '--heartbeat', 'GROW', 'SHRINK')
			->and(hash_file('sha256', $path))->toBe($before);

		$query = $db->prepare("SELECT rrd_heartbeat FROM data_template_rrd WHERE local_data_id = ? AND data_source_name = 'in'");
		$query->execute([$id]);
		expect((int) $query->fetchColumn())->toBe(99);

		// The RRD check report prints every leaf of a comparison, so each one is a message.
		$leaves = static function (array $diff) : array {
			$found = [];
			array_walk_recursive($diff, static function ($value) use (&$found) : void {
				$found[] = $value;
			});

			return $found;
		};
		$file  = rrdtool_function_info($id);
		$plain = rrdtool_compare_definitions($id, $file, rrdtool_function_info_from_ds($id), false);
		expect($plain['ds']['in'])->toHaveKey('profile_heartbeat')
			->and(array_filter($leaves($plain), static fn ($leaf) : bool => !is_string($leaf)))->toBe([]);

		// The original inspection path still performs its documented propagation.
		$info = rrdtool_function_info($id);
		$diff = rrdtool_cacti_compare($id, $info);
		$query->execute([$id]);
		expect((int) $query->fetchColumn())->toBe(120)
			->and($diff['ds']['in'])->toHaveKeys(['type', 'minimal_heartbeat'])
			->and($diff['ds']['in'])->not->toHaveKey('profile_heartbeat');

		// The repair report lists the same messages as before the diagnostics were added.
		ob_start();
		rrdtool_tune_print_cli($path, $diff);
		$report = (string) ob_get_clean();
		expect($report)->not->toContain('Data Source Profile')
			->and(explode(PHP_EOL, $report))->not->toContain('1');

		$db->exec('DELETE FROM data_source_profiles_cf WHERE data_source_profile_id = 1');
		expect(CactiRRDHealth::inspect($id, null)['reason'])->toBe('definition_unavailable');
	});
});

test('deferred writes, inaccessible storage and failure recovery leave the queue untouched', function () {
	cacti_rrd_health_fixture(function ($id, $path, $db) {
		global $config;
		$before                                         = hash_file('sha256', $path);
		$config[OPTIONS_CLI]['boost_rrd_update_enable'] = 'on';
		expect(CactiRRDHealth::inspect($id, null)['reason'])->toBe('pending_unknown');
		$db->prepare("INSERT INTO poller_output_boost (local_data_id, output) VALUES (?, '42')")->execute([$id]);
		$report = CactiRRDHealth::inspect($id, null);
		expect($report['reason'])->toBe('pending_writes')
			->and($report['pending'])->toBeTrue()
			->and($report['last_update'])->toBe(1704067440)
			->and($report['series']['in']['value'])->toBe(0.0);

		$config[OPTIONS_CLI]['storage_location'] = '1';
		expect(CactiRRDHealth::inspect($id, null)['reason'])->toBe('non_flushing_unavailable');
		$config[OPTIONS_CLI]['storage_location'] = '';
		$old                                     = getenv('RRDCACHED_ADDRESS');

		try {
			putenv('RRDCACHED_ADDRESS=unix:/unreachable.sock');
			expect(CactiRRDHealth::inspect($id, null)['reason'])->toBe('non_flushing_unavailable');
		} finally {
			putenv($old === false ? 'RRDCACHED_ADDRESS' : 'RRDCACHED_ADDRESS=' . $old);
		}

		$db->exec('UPDATE host SET poller_id = 501 WHERE id = 9');
		expect(CactiRRDHealth::inspect($id, null)['reason'])->toBe(POLLER_ID > 1 ? 'wrong_collector' : 'pending_writes');
		$db->prepare('UPDATE host SET poller_id = ? WHERE id = 9')->execute([POLLER_ID]);

		$_SESSION[SESS_USER_ID] = 0;
		expect(CactiRRDHealth::inspect($id, null)['reason'])->toBe('access_denied');
		unset($_SESSION[SESS_USER_ID]);

		rename($path, $path . '.bak');
		expect(CactiRRDHealth::inspect($id, null)['reason'])->toBe('missing_file');
		CactiFilesystem::dumpFile($path, 'corrupt');
		expect(CactiRRDHealth::inspect($id, null)['reason'])->toBe('read_failed');
		rename($path . '.bak', $path);

		$query = $db->prepare('SELECT output FROM poller_output_boost WHERE local_data_id = ?');
		$query->execute([$id]);
		expect(CactiRRDHealth::inspect($id, null))->toBe($report)
			->and($query->fetchAll(PDO::FETCH_COLUMN))->toBe(['42'])
			->and(hash_file('sha256', $path))->toBe($before);
	});
});

test('malformed series selections and excessive windows do not start reads', function () {
	foreach ([[0], [1, [], 1], [1, [], 121], [1, ['']], [1, ['bad name']], [1, [false]],
		[1, [2 => 'in']], [1, array_fill(0, 33, 'in')]] as $args) {
		expect(CactiRRDHealth::inspect(array_shift($args), null, ...$args)['reason'])->toBe('invalid_request');
	}
});

test('a diagnostic plugin registers only visible sources and publishes the same reason', function () {
	cacti_rrd_health_fixture(function ($id, $path, $db) {
		$health = CactiHealth::registry();
		expect(CactiRRDHealth::register($health, 'core', $id))->toBeFalse()
			->and(CactiRRDHealth::register($health, 'sample', -1))->toBeFalse()
			->and(CactiRRDHealth::register($health, 'sample', $id + 1))->toBeFalse()
			->and(CactiRRDHealth::register($health, 'sample', $id))->toBeTrue()
			->and(CactiRRDHealth::register($health, 'sample', $id))->toBeFalse()
			->and($health->probe('sample.rrd_' . $id))->toBe('unknown');

		foreach ([0, null, '3extra', true, []] as $invalid) {
			$_SESSION[SESS_USER_ID] = $invalid;
			expect(CactiRRDHealth::register($health, 'other', $id))->toBeFalse()
				->and(CactiRRDHealth::inspect($id, null)['reason'])->toBe('access_denied');
		}

		$_SESSION[SESS_USER_ID] = '3';
		expect(fn () => $health->probe('sample.rrd_' . $id))->toThrow(RuntimeException::class, 'FORBIDDEN');
		expect(CactiRRDHealth::inspect($id, 1)['reason'])->toBe('access_denied');

		if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
			global $config;
			$config[OPTIONS_CLI]['graph_auth_method'] = 3;
			$_SESSION[OPTIONS_USER]['hide_disabled']  = '';
			$db->exec('UPDATE user_auth SET policy_hosts = 2, policy_graphs = 2, policy_graph_templates = 2 WHERE id = 3');
			expect(CactiRRDHealth::inspect($id, 3)['reason'])->toBe('access_denied')
				->and(CactiRRDHealth::register($health, 'viewer', $id))->toBeFalse();
			$db->exec('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (3, 9, 3)');
			expect(CactiRRDHealth::register($health, 'viewer', $id))->toBeTrue()
				->and(CactiRRDHealth::inspect($id, 3)['reason'])->toBe('unknown');
			$db->exec('DELETE FROM user_auth_perms WHERE user_id = 3 AND item_id = 9 AND type = 3');
			unset($_SESSION[SESS_USER_ID]);
			expect(CactiRRDHealth::inspect($id, 3)['reason'])->toBe('access_denied');
			$_SESSION[SESS_USER_ID] = 3;
			expect(CactiRRDHealth::register($health, 'revoked', $id))->toBeFalse();
		}

		unset($_SESSION[SESS_USER_ID]);

		unlink($path);
		expect($health->probe('sample.rrd_' . $id))->toBe('missing_file');
	});
});

test('an excessive file or definition fails before fetching samples', function () {
	cacti_rrd_health_fixture(function ($id, $path, $db) {
		$insert = $db->prepare("INSERT INTO data_template_rrd (local_data_id, data_source_name, data_source_type_id, rrd_heartbeat, rrd_minimum, rrd_maximum)
			VALUES (?, ?, 1, 60, '0', 'U')");
		$create = ['create', $path, '--start', '1704067200', '--step', '60'];

		foreach (range(1, 33) as $n) {
			$insert->execute([$id, 'v' . $n]);
			$create[] = 'DS:v' . $n . ':GAUGE:60:0:U';
		}

		expect(CactiRRDHealth::inspect($id, null)['reason'])->toBe('limit_exceeded');
		unlink($path);
		$create[] = 'RRA:AVERAGE:0.5:1:60';
		expect(rrdtool_execute($create, false, RRDTOOL_OUTPUT_BOOLEAN))->toBeTrue()
			->and(CactiRRDHealth::inspect($id, null)['reason'])->toBe('limit_exceeded');
	});
});

test('a rejected fetch leaves metadata available and a subsequent read recovers', function () {
	cacti_rrd_health_fixture(function ($id, $path, $db) {
		global $config;
		$config[OPTIONS_CLI]['poller_interval'] = 86400;
		$result                                 = CactiRRDHealth::inspect($id, null, intervals: 120);
		expect($result['reason'])->toBe('limit_exceeded')
			->and($result['last_update'])->toBe(1704067440)
			->and($result['series'])->toBe([]);
		$config[OPTIONS_CLI]['poller_interval'] = 60;
		expect(CactiRRDHealth::inspect($id, null, ['in'])['reason'])->toBe('zero');
	});
});

test('a failed definition lookup cannot leak diagnostics or poison later reads', function () {
	cacti_rrd_health_fixture(function ($id, $path, $db) {
		global $data_source_types;
		$saved = $data_source_types;

		try {
			$data_source_types = new class extends ArrayObject {
				public function offsetGet(mixed $key): mixed {
					throw new RuntimeException('private definition diagnostic');
				}
			};
			$result = CactiRRDHealth::inspect($id, null);
			expect($result['reason'])->toBe('read_failed')
				->and($result['series'])->toBe([])
				->and(json_encode($result))->not->toContain('private definition diagnostic');
		} finally {
			$data_source_types = $saved;
		}

		expect(CactiRRDHealth::inspect($id, null, ['in'])['reason'])->toBe('zero');
	});
});
