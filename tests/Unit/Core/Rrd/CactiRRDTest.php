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

require_once dirname(__DIR__, 3) . '/fixtures/Core/Rrd/ReadSeries.php';

test('an invalid RRD request does not require a connection or resolve a path', function () {
	foreach ([[0, null, 1, 2], [1, null, 0, 2], [1, null, 3, 2], [1, null, 2, 2], [1, null, 1, 2, -1], [1, null, 1, 2, 60, 'TOTAL']] as $args) {
		expect(CactiRRD::fetch(...$args)->error)->toBe('invalid_request');
	}

	expect(CactiRRD::info(-1, null)->error)->toBe('invalid_request')
		->and(CactiRRD::lastUpdate(0, null)->error)->toBe('invalid_request');
});

test('RRD reads distinguish unavailable storage, missing sources and a missing file', function () {
	cacti_rrd_read_fixture(function ($id, $path, $db) {
		expect(CactiRRD::fetch($id + 1, null, 1, 2, 60)->error)->toBe('not_found')
			->and(CactiRRD::info($id, null)->error)->toBe('missing_file')
			->and(CactiRRD::fetch($id, null, 1, 2, 60)->error)->toBe('missing_file');

		$db->exec("UPDATE data_template_data SET data_source_path = ''");
		expect(CactiRRD::lastUpdate($id, null)->error)->toBe('missing_file')
			->and($db->query('SELECT data_source_path FROM data_template_data')->fetchColumn())->toBe('');

		$db->exec("UPDATE data_template_data SET data_source_path = 'not a file.rrd'");
		expect(CactiRRD::info($id, null)->error)->toBe('read_failed');

		$db->exec('DELETE FROM host');
		expect(CactiRRD::fetch($id, null, 1, 2, 60)->error)->toBe('access_denied')
			->and(CactiRRD::lastUpdate($id, null)->values)->toBe([]);
	});
});

test('RRD reads refuse to flush for diagnostics and recover after a broken metadata lookup', function () {
	global $config;
	cacti_rrd_read_fixture(function ($id, $path, $db) use (&$config) {
		$config[OPTIONS_CLI]['storage_location'] = '1';
		expect(CactiRRD::fetch($id, null, 1, 2, 60, flush: false)->error)->toBe('non_flushing_unavailable')
			->and(CactiRRD::info($id, null)->error)->toBe('non_flushing_unavailable');

		$config[OPTIONS_CLI]['storage_location'] = '';
		$db->exec('ALTER TABLE data_local RENAME TO offline');
		expect(CactiRRD::fetch($id, null, 1, 2, 60)->error)->toBe('read_failed')
			->and(CactiRRD::info($id, null)->error)->toBe('read_failed');

		$db->exec('ALTER TABLE offline RENAME TO data_local');
		expect(CactiRRD::info($id, null)->error)->toBe('missing_file');
	});
});

test('reads act for the user they are given and not for the session', function () {
	cacti_rrd_read_fixture(function ($id, $path, $db) {
		$db->exec('CREATE TEMPORARY TABLE user_auth (id INTEGER PRIMARY KEY)');

		foreach ([0, -1, $id] as $user) {
			expect(CactiRRD::info($id, $user)->error)->toBe('access_denied', "user $user")
				->and(CactiRRD::lastUpdate($id, $user)->error)->toBe('access_denied', "user $user")
				->and(CactiRRD::fetch($id, $user, 1, 2, 60)->error)->toBe('access_denied', "user $user");
		}

		// a job reading as the collector is not limited by a session it happens to carry
		$_SESSION[SESS_USER_ID] = $id;
		expect(CactiRRD::info($id, null)->error)->toBe('missing_file');
		unset($_SESSION[SESS_USER_ID]);

		$db->exec('UPDATE host SET poller_id = 1');
		expect(CactiRRD::info($id, null)->error)->toBe(POLLER_ID > 1 ? 'wrong_collector' : 'missing_file');
	});
});

test('malformed and oversized RRDtool replies fail without poisoning the next read', function () {
	cacti_rrd_read_fixture(function ($id, $path) {
		cacti_rrd_command_fixture($path, <<<'SCRIPT'
<?php
$replies = [
	"no data\n",
	"rx rx\n1704067260: 2 3\n",
	"rx tx\n1704067260: 2\n",
	"rx tx\n1704067260: 2 3 4\n",
	"rx tx\n1704067260: 2 3\n1704067200: 4 5\n",
	"rx tx\n1704067260: 2 3\n1704067260: 4 5\n",
	"rx tx\n1704067260: 2 3\n1704067320: 4 5\n1704067400: 6 7\n",
	"rx tx\n" . str_repeat("1704067260: 2 3\n", 50001),
	"rx tx\n1704067260: 0 1.5\n1704067320: nan -2\n1704067440: 9 4\n",
];
while (($line = fgets(STDIN)) !== false && trim($line) !== 'quit') {
	echo array_shift($replies), "OK u:0.0 s:0.0 r:0.0\n";
	flush();
}
SCRIPT
		);
		$pipe = rrd_init(false);

		try {
			$read = fn () => CactiRRD::fetch($id, null, 1704067200, 1704067440, 60, rrdtool_pipe: $pipe);

			foreach (['empty', 'duplicate name', 'short row', 'extra value', 'reversed', 'duplicate time', 'misaligned'] as $case) {
				expect($read()->error)->toBe('read_failed', $case);
			}

			expect($read()->error)->toBe('limit_exceeded');

			$success = $read();
			expect($success->error)->toBeNull()
				->and($success->observed)->toBe(3)
				->and($success->expected)->toBe(4)
				->and($success->series['rx'])->toBe([1704067260 => 0.0, 1704067320 => null, 1704067440 => 9.0])
				->and($success->series['tx'][1704067320])->toBe(-2.0);
		} finally {
			rrd_close($pipe);
		}
	});
});

test('metadata preserves exact counters and rejects partial replies and moved files', function () {
	cacti_rrd_read_fixture(function ($id, $path, $db) {
		cacti_rrd_command_fixture($path, <<<'SCRIPT'
<?php
while (($line = fgets(STDIN)) !== false && trim($line) !== 'quit') {
	if (str_starts_with(trim($line), 'info')) {
		echo "step = 60\n";
		if (!is_file(__DIR__ . '/partial')) {
			echo "last_update = 1704067320\nds[rx].type = COUNTER\nds[rx].last_ds = 18446744073709551615\n";
			echo "ds[tx].type = GAUGE\nds[tx].last_ds = U\nrra[0].cf = AVERAGE\nrra[0].pdp_per_row = 1\n";
		}
	} elseif (str_starts_with(trim($line), 'fetch')) {
		echo "rx tx\n1704067260: 0 nan\n1704067320: 2 -3\n";
	}
	echo "OK u:0.0 s:0.0 r:0.0\n";
	flush();
}
SCRIPT
		);
		$pipe = rrd_init(false);

		try {
			$info = CactiRRD::info($id, null, rrdtool_pipe: $pipe);
			$last = CactiRRD::lastUpdate($id, null, rrdtool_pipe: $pipe);
			$read = CactiRRD::fetch($id, null, 1704067200, 1704067320, rrdtool_pipe: $pipe);
			$wide = fn () => CactiRRD::fetch($id, null, 1704067200, 1708067200, 60, rrdtool_pipe: $pipe);

			expect($info->step)->toBe(60)
				->and($info->rra[0]['cf'])->toBe('AVERAGE')
				->and($last->timestamp)->toBe(1704067320)
				->and($last->values)->toBe(['rx' => '18446744073709551615', 'tx' => null])
				->and($read->series['tx'])->toBe([1704067260 => null, 1704067320 => -3.0])
				->and($wide()->error)->toBe('limit_exceeded');

			CactiFilesystem::dumpFile(dirname($path) . '/partial', '');
			expect(CactiRRD::info($id, null, rrdtool_pipe: $pipe)->error)->toBe('read_failed')
				->and($wide()->error)->toBe('read_failed');

			CactiFilesystem::remove(dirname($path) . '/partial');
			expect(CactiRRD::info($id, null, rrdtool_pipe: $pipe)->error)->toBeNull();

			$replacement = dirname($path) . '/replacement.rrd';
			CactiFilesystem::dumpFile($replacement, '');
			$db->prepare('UPDATE data_template_data SET data_source_path = ?')->execute([$replacement]);
			expect(CactiRRD::info($id, null, rrdtool_pipe: $pipe)->error)->toBe('read_failed');
		} finally {
			rrd_close($pipe);
		}
	});
});

test('the bulk reader and the health check read the session user through one rule', function (mixed $id, ?int $user): void {
	$saved = $_SESSION ?? null;

	if ($id === 'none') {
		unset($_SESSION[SESS_USER_ID]);
	} else {
		$_SESSION[SESS_USER_ID] = $id;
	}

	try {
		expect(CactiRRD::sessionUser())->toBe($user);
	} finally {
		$_SESSION = $saved;
	}
})->with([
	'a command without a session' => ['none', null],
	'an integer'                  => [5, 5],
	'a numeric string'            => ['5', 5],
	'a string with more'          => ['3extra', 0],
	'a boolean'                   => [true, 0],
	'a list'                      => [[], 0],
]);
