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

require_once CACTI_PATH_LIBRARY . '/CactiRRDBulk.php';

test('bulk RRD requests reject oversized input, non-integer IDs and invalid budgets immediately', function (): void {
	foreach (['1', false, null, 1.5, []] as $bad) {
		expect(fn () => CactiRRDBulk::fetchMany([1, $bad], null, 1, 2))->toThrow(InvalidArgumentException::class);
	}

	foreach ([-1, 0, 120001] as $bad) {
		expect(fn () => CactiRRDBulk::fetchMany([1], null, 1, 2, timeout_ms: $bad))->toThrow(InvalidArgumentException::class);
	}

	expect(fn () => CactiRRDBulk::fetchMany(array_fill(0, 10001, 1), null, 1, 2))->toThrow(LengthException::class)
		->and(iterator_to_array(CactiRRDBulk::fetchMany([], null, 1, 2)))->toBe([]);
});

test('invalid windows preserve per-ID failure identity without opening a reader', function (): void {
	foreach ([[1, 1, 60, 'MAX'], [1, 2, -1, 'MAX'], [1, 2, 60, 'BAD']] as $options) {
		$reads = iterator_to_array(CactiRRDBulk::fetchMany([2, 3, 2], null, ...$options));
		expect(array_keys($reads))->toBe([2, 3])
			->and($reads[2])->toEqual(CactiRRD::fetch(2, null, ...$options))
			->and($reads[3]->error)->toBe('invalid_request');
	}

	$negative = iterator_to_array(CactiRRDBulk::fetchMany([0, -1], null, 1, 2));
	expect($negative[-1]->error)->toBe('invalid_request')->and($negative[0]->error)->toBe('invalid_request');
});

test('deferred iteration does not inherit a different user or perform cancelled work', function (): void {
	$saved = $_SESSION;

	try {
		$_SESSION[SESS_USER_ID] = 3;
		$reads                  = CactiRRDBulk::fetchMany([1, 2], 3, 1, 2);
		unset($_SESSION[SESS_USER_ID]);

		expect(array_column(iterator_to_array($reads), 'error'))->toBe(['context_changed', 'context_changed']);

		$reads = CactiRRDBulk::fetchMany(range(1, 10000), null, 1, 2, timeout_ms: 120000, cancelled: static fn () => true);
		expect(iterator_count($reads))->toBe(10000);
	} finally {
		$_SESSION = $saved;
	}
});

test('a failed metadata chunk is isolated and the next request can recover', function (): void {
	require_once dirname(__DIR__, 3) . '/fixtures/Core/Rrd/ReadSeries.php';

	cacti_rrd_read_fixture(function ($id, $path, $db): void {
		global $config;
		$db->exec('ALTER TABLE data_local RENAME TO offline');
		$results = iterator_to_array(CactiRRDBulk::fetchMany([$id, $id + 1], null, 1, 2));
		expect(array_column($results, 'error'))->toBe(['read_failed', 'read_failed']);
		$db->exec('ALTER TABLE offline RENAME TO data_local');
		$results = iterator_to_array(CactiRRDBulk::fetchMany([$id, $id + 1], null, 1, 2));
		expect(array_column($results, 'error'))->toBe(['missing_file', 'not_found']);

		foreach ([0, null, '3extra', true, []] as $invalid) {
			$_SESSION[SESS_USER_ID] = $invalid;
			expect(CactiRRDBulk::fetchMany([$id], null, 1, 2)->current()->error)->toBe('access_denied');
		}

		$db->exec('CREATE TEMPORARY TABLE user_auth (id INTEGER PRIMARY KEY)');
		$_SESSION[SESS_USER_ID] = $id;
		expect(CactiRRDBulk::fetchMany([$id], $id, 1, 2)->current()->error)->toBe('access_denied');
		unset($_SESSION[SESS_USER_ID]);

		$config[OPTIONS_CLI]['storage_location'] = '1';
		expect(CactiRRDBulk::fetchMany([$id], null, 1, 2, flush: false)->current()->error)->toBe('non_flushing_unavailable');
		$config[OPTIONS_CLI]['storage_location'] = '';
		$db->exec('UPDATE host SET poller_id = 9');
		$result = CactiRRDBulk::fetchMany([$id], null, 1, 2)->current();
		expect($result->error)->toBe(POLLER_ID > 1 ? 'wrong_collector' : 'missing_file');
	});
});

test('an engine error in one read yields read_failed and the next ID is still read', function (): void {
	require_once dirname(__DIR__, 3) . '/fixtures/Core/Rrd/ReadSeries.php';

	cacti_rrd_read_fixture(function ($id, $path, $db): void {
		CactiFilesystem::dumpFile($path, '');
		// A non-numeric step makes the resolution lookup throw a TypeError, which is not an Exception.
		$db->exec("UPDATE data_source_profiles SET step = 'sixty'");
		$results = iterator_to_array(CactiRRDBulk::fetchMany([$id, $id + 1], null, 1704067200, 1704067260));

		expect(array_column($results, 'error'))->toBe(['read_failed', 'not_found']);
	});
});

test('an engine error is logged and the RRDtool process is closed before the next read', function (): void {
	require_once dirname(__DIR__, 3) . '/fixtures/Core/Rrd/ReadSeries.php';

	cacti_rrd_read_fixture(function ($id, $path, $db): void {
		global $config;

		$log = dirname($path) . '/cacti.log';

		$config[OPTIONS_CLI] = array_replace($config[OPTIONS_CLI], ['log_destination' => 1, 'path_cactilog' => $log, 'log_verbosity' => POLLER_VERBOSITY_LOW]);
		// A stand-in command, so that a process runs on a host without RRDtool too.
		cacti_rrd_command_fixture($path, 'while (($line = fgets(STDIN)) !== false && trim($line) !== "quit") {}');
		$db->exec("UPDATE data_source_profiles SET step = 'sixty'");

		// A process left by an earlier read is in an unknown state after the error.
		$results = CactiRRDBulk::fetchMany([$id], null, 1704067200, 1704067260);
		$reader  = (new ReflectionGenerator($results))->getThis();
		$pipe    = new ReflectionProperty($reader, 'pipe');
		$process = rrd_init(false);
		$pipe->setValue($reader, $process);

		expect(rrdtool_is_process($process))->toBeTrue()
			->and($process->alive)->toBeTrue()
			->and($results->current()->error)->toBe('read_failed')
			->and($pipe->getValue($reader))->toBeNull()
			->and($process->alive)->toBeFalse()
			->and(is_resource($process->process))->toBeFalse()
			->and((string) file_get_contents($log))->toContain('ERROR: RRD bulk read of Data Source ' . $id . ' failed: ');
	});
});
