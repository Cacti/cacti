<?php
declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__) . '/fixtures/Core/Rrd/BulkSeries.php';

test('bulk reads preserve order, gaps, unknowns and archive selection across chunks and profiles', function (): void {
	if (!is_executable('/usr/bin/rrdtool')) {
		$this->markTestSkipped('Install RRDtool for native archive comparisons.');
	}

	cacti_bulk_rrd_fixture(66, function ($ids, $paths, $db, $start, $end): void {
		global $database_total_queries;
		$db->exec('INSERT INTO data_source_profiles VALUES (2, 60)');
		$db->exec('INSERT INTO data_source_profiles_rra VALUES (2, 3, 50000000, 3600)');
		$db->prepare('UPDATE data_template_data SET data_source_profile_id = 2 WHERE local_data_id = ?')->execute([$ids[2]]);
		CactiFilesystem::remove($paths[$ids[1]]);
		$order   = array_reverse($ids);
		$query   = $database_total_queries;
		$results = iterator_to_array(CactiRRDBulk::fetchMany([...$order, $ids[0], $ids[65]], null, $start, $end));

		expect(array_keys($results))->toBe($order)
			->and($database_total_queries - $query)->toBe(4)
			->and($results[$ids[0]]->step)->toBe(60)
			->and($results[$ids[1]]->error)->toBe('missing_file')
			->and($results[$ids[2]]->step)->toBe(180)
			->and(array_values($results[$ids[0]]->series['out']))->toBe([1.0, null, 5.0, 7.0, 9.0, 0.0]);

		$pipe = rrd_init(false);

		try {
			foreach ($results as $id => $result) {
				expect($result)->toEqual(CactiRRD::fetch($id, null, $start, $end, rrdtool_pipe: $pipe));
			}

			$maximum = CactiRRDBulk::fetchMany([$ids[0], $ids[2]], null, $start, $end, 170, 'MAX', false);

			foreach ($maximum as $id => $result) {
				expect($result)->toEqual(CactiRRD::fetch($id, null, $start, $end, 170, 'MAX', false, $pipe))
					->and($result->series['in'])->toBe([$start + 180 => 4.0, $end => 10.0]);
			}
		} finally {
			rrd_close($pipe);
		}
	});
});

test('cancellation, early exit, consumer failure and expired deadlines release the owned pipe', function (): void {
	cacti_bulk_rrd_fixture(3, function ($ids, $paths, $db, $start, $end): void {
		$initial = count(get_resources('stream'));
		$stop    = false;
		$cancel  = static function () use (&$stop): bool {
			return $stop;
		};
		$errors = [];

		foreach (CactiRRDBulk::fetchMany($ids, null, $start, $end, 60, cancelled: $cancel) as $read) {
			if ($read->error === 'cancelled') {
				expect(count(get_resources('stream')))->toBe($initial);
			}

			$errors[] = $read->error;
			$stop     = true;
		}

		expect($errors)->toBe([null, 'cancelled', 'cancelled'])
			->and(count(get_resources('stream')))->toBe($initial);

		foreach (CactiRRDBulk::fetchMany($ids, null, $start, $end, 60) as $read) {
			expect($read->error)->toBeNull();

			break;
		}

		expect(count(get_resources('stream')))->toBe($initial);

		$failure = static function () use ($ids, $start, $end): void {
			foreach (CactiRRDBulk::fetchMany($ids, null, $start, $end, 60) as $read) {
				throw new RuntimeException('Stop after the first result.');
			}
		};
		expect($failure)->toThrow(RuntimeException::class, 'Stop after the first result.')
			->and(count(get_resources('stream')))->toBe($initial);

		$reads = CactiRRDBulk::fetchMany($ids, null, $start, $end, 60, timeout_ms: 300);
		expect($reads->current()->error)->toBeNull();
		usleep(350000);
		$reads->next();
		expect($reads->current()->error)->toBe('deadline_exceeded')
			->and(count(get_resources('stream')))->toBe($initial);
		unset($reads);
		expect(count(get_resources('stream')))->toBe($initial);
	}, native: is_executable('/usr/bin/rrdtool'));
});

test('a stalled RRDtool command preserves the completed prefix and the next batch recovers', function (): void {
	cacti_bulk_rrd_fixture(3, function ($ids, $paths, $db, $start, $end): void {
		global $config;
		$original = $config[OPTIONS_CLI]['path_rrdtool'];
		$stub     = dirname($paths[$ids[0]]) . '/slow';
		CactiFilesystem::dumpFile($stub, <<<'SCRIPT'
#!/usr/bin/env php
<?php
fgets(STDIN);
echo "in out\n1704067260: 0 nan\nOK u:0.0 s:0.0 r:0.0\n";
flush();
fgets(STDIN);
sleep(10);
SCRIPT
		);
		chmod($stub, 0700);
		$config[OPTIONS_CLI]['path_rrdtool'] = $stub;
		$streams                             = count(get_resources('stream'));
		$before                              = hrtime(true);
		$reads                               = iterator_to_array(CactiRRDBulk::fetchMany($ids, null, $start, $end, 60, timeout_ms: 600));

		expect((hrtime(true) - $before) / 1e9)->toBeLessThan(4.0)
			->and(array_column($reads, 'error'))->toBe([null, 'timeout', 'deadline_exceeded'])
			->and($reads[$ids[0]]->series['in'])->toBe([1704067260 => 0.0])
			->and(count(get_resources('stream')))->toBe($streams);

		$config[OPTIONS_CLI]['path_rrdtool'] = $stub . '.missing';
		$reads                               = iterator_to_array(CactiRRDBulk::fetchMany($ids, null, $start, $end, 60));
		expect(array_column($reads, 'error'))->toBe(['read_failed', 'read_failed', 'read_failed']);

		$config[OPTIONS_CLI]['path_rrdtool'] = $original;
		$reads                               = iterator_to_array(CactiRRDBulk::fetchMany($ids, null, $start, $end, 60));
		expect(array_column($reads, 'error'))->toBe([null, null, null])
			->and(count(get_resources('stream')))->toBe($streams);
	}, native: is_executable('/usr/bin/rrdtool'));
});

test('device visibility and pending writes match single reads across caller changes', function (): void {
	if (!getenv('CACTI_RRD_TEST_HOST')) {
		$this->markTestSkipped('Requires the disposable rrd_read database initialized with cacti.sql.');
	}

	$db = new PDO('mysql:dbname=rrd_read;host=' . getenv('CACTI_RRD_TEST_HOST'), 'rrd', getenv('MYSQL_PASSWORD'));
	$db->exec("SET SESSION sql_mode = ''");
	cacti_rrd_read_fixture(function ($id, $path, $db): void {
		global $config;
		$other                                                          = $id + 1;
		$config[OPTIONS_CLI]['graph_auth_method']                       = 3;
		$config[OPTIONS_CLI]['boost_rrd_update_enable']                 = 'on';
		$config[OPTIONS_CLI]['boost_rrd_update_system_enable']          = 'on';
		$config[OPTIONS_CLI]['boost_rrd_update_string_length']          = 4096;
		$config[OPTIONS_CLI]['boost_rrd_update_max_records_per_select'] = 100;
		$db->exec('UPDATE user_auth SET policy_hosts = 2, policy_graphs = 2, policy_graph_templates = 2 WHERE id = 3');
		$db->exec('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (3, 9, 3)');
		$db->prepare('INSERT INTO host (id, poller_id) VALUES (10, ?)')->execute([POLLER_ID]);
		$db->prepare('INSERT INTO data_local (id, host_id) VALUES (?, 10)')->execute([$other]);
		$db->prepare("INSERT INTO data_template_data (local_data_id, name, data_source_path, data_source_profile_id) VALUES (?, 'other', ?, 1)")->execute([$other, $path]);
		$db->prepare("INSERT INTO data_template_rrd (local_data_id, data_source_name) VALUES (?, 'in')")->execute([$id]);
		$db->prepare('INSERT INTO graph_templates_item (task_item_id) VALUES (?)')->execute([$db->lastInsertId()]);
		$db->prepare("INSERT INTO poller_item (local_data_id, rrd_name, rrd_path) VALUES (?, 'in', ?)")->execute([$id, $path]);
		$db->prepare("INSERT INTO poller_output_boost (local_data_id, rrd_name, time, output) VALUES (?, 'in', FROM_UNIXTIME(1704067320), '42')")->execute([$id]);
		$pending = $db->prepare('SELECT output FROM poller_output_boost WHERE local_data_id = ?');

		expect(rrdtool_execute(['create', $path, '--start', '1704067200', '--step', '60',
			'DS:in:GAUGE:60:U:U', 'RRA:AVERAGE:0.5:1:60'], false, RRDTOOL_OUTPUT_BOOLEAN))->toBeTrue();
		expect(rrdtool_execute(['update', $path, '1704067260:3'], false, RRDTOOL_OUTPUT_BOOLEAN))->toBeTrue();

		$ids   = [$other, $id, $other];
		$batch = static fn (bool $flush, ?int $user) => iterator_to_array(CactiRRDBulk::fetchMany($ids, $user, 1704067200, 1704067320, 60, flush: $flush));
		expect(array_column($batch(false, null), 'error'))->toBe([null, null])
			->and(array_column($batch(false, 3), 'error'))->toBe(['access_denied', null]);

		$_SESSION[SESS_USER_ID]                  = 3;
		$_SESSION[OPTIONS_USER]['hide_disabled'] = '';
		$reads                                   = $batch(false, 3);

		foreach ($reads as $key => $read) {
			expect($read)->toEqual(CactiRRD::fetch($key, 3, 1704067200, 1704067320, 60, flush: false));
		}

		$pending->execute([$id]);
		expect($reads[$other]->error)->toBe('access_denied')
			->and($reads[$id]->series['in'])->toBe([1704067260 => 3.0, 1704067320 => null])
			->and($pending->fetchColumn())->toBe('42');

		$reads = $batch(true, 3);
		$pending->execute([$id]);
		expect($reads[$other]->error)->toBe('access_denied')
			->and($reads[$id]->series['in'][1704067320])->toBe(42.0)
			->and($pending->fetchColumn())->toBeFalse();
	}, $db);
});

test('two proxy reads use one connection and release it after the final result', function (): void {
	cacti_bulk_rrd_fixture(2, function ($ids, $paths, $db, $start, $end): void {
		global $config, $encryption;

		$original = $encryption;
		$key      = phpseclib3\Crypt\RSA::createKey(2048);
		$public   = $key->getPublicKey();
		$server   = proc_open([PHP_BINARY, dirname(__DIR__) . '/fixtures/Core/Rrd/BulkProxy.php'],
			[['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
		expect($server)->toBeResource();

		try {
			$port = (int) fgets($pipes[1]);
			expect($port)->toBeGreaterThan(0);

			$encryption = true;
			$reply      = encrypt("in out\n1704067260: 0 nan\n1704067320: 1 2\nOK u:0.0 s:0.0 r:0.0\n", (string) $public);
			fwrite($pipes[0], base64_encode((string) $public) . "\n" . base64_encode($reply) . "\n");

			$config[OPTIONS_CLI] = array_replace($config[OPTIONS_CLI], [
				'rrdp_load_balancing' => '',
				'rrdp_server'         => '127.0.0.1',
				'rrdp_server_backup'  => '127.0.0.1',
				'rrdp_port'           => $port,
				'rrdp_port_backup'    => $port,
				'rrdp_fingerprint'    => $public->getFingerprint('md5'),
				'rsa_public_key'      => (string) $public,
				'rsa_private_key'     => (string) $key,
				'storage_location'    => '1',
			]);

			$results = iterator_to_array(CactiRRDBulk::fetchMany($ids, null, $start, $end, 60));
			expect(array_keys($results))->toBe($ids);

			foreach ($results as $read) {
				expect($read->error)->toBeNull()
					->and($read->series['out'])->toBe([1704067260 => null, 1704067320 => 2.0]);
			}
		} finally {
			$encryption = $original;

			foreach ($pipes as $pipe) {
				fclose($pipe);
			}

			$status = proc_close($server);
		}

		expect($status)->toBe(0);
	}, native: false);
});

test('a read that completes after the deadline is kept and only the remaining IDs are skipped', function (): void {
	cacti_bulk_rrd_fixture(2, function ($ids, $paths, $db, $start, $end): void {
		global $config, $encryption;

		$original = $encryption;
		$key      = phpseclib3\Crypt\RSA::createKey(2048);
		$public   = $key->getPublicKey();
		// The proxy is not bounded by the read budget, so its reply arrives after the deadline.
		$server = proc_open([PHP_BINARY, dirname(__DIR__) . '/fixtures/Core/Rrd/BulkProxy.php', '500'],
			[['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
		expect($server)->toBeResource();

		try {
			$port = (int) fgets($pipes[1]);
			expect($port)->toBeGreaterThan(0);

			$encryption = true;
			$reply      = encrypt("in out\n1704067260: 0 nan\n1704067320: 1 2\nOK u:0.0 s:0.0 r:0.0\n", (string) $public);
			fwrite($pipes[0], base64_encode((string) $public) . "\n" . base64_encode($reply) . "\n");

			$config[OPTIONS_CLI] = array_replace($config[OPTIONS_CLI], [
				'rrdp_load_balancing' => '',
				'rrdp_server'         => '127.0.0.1',
				'rrdp_server_backup'  => '127.0.0.1',
				'rrdp_port'           => $port,
				'rrdp_port_backup'    => $port,
				'rrdp_fingerprint'    => $public->getFingerprint('md5'),
				'rsa_public_key'      => (string) $public,
				'rsa_private_key'     => (string) $key,
				'storage_location'    => '1',
			]);

			$results = iterator_to_array(CactiRRDBulk::fetchMany($ids, null, $start, $end, 60, timeout_ms: 200));

			expect(array_column($results, 'error'))->toBe([null, 'deadline_exceeded'])
				->and($results[$ids[0]]->series['out'])->toBe([1704067260 => null, 1704067320 => 2.0]);
		} finally {
			$encryption = $original;

			foreach ($pipes as $pipe) {
				fclose($pipe);
			}

			proc_close($server);
		}
	}, native: false);
});
