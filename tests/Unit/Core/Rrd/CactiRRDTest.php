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
	foreach ([[0, 1, 2], [1, 0, 2], [1, 3, 2], [1, 2, 2], [1, 1, 2, -1], [1, 1, 2, 60, 'TOTAL']] as $args) {
		expect(CactiRRD::fetch(...$args)->error)->toBe('invalid_request');
	}

	expect(CactiRRD::info(-1)->error)->toBe('invalid_request')
		->and(CactiRRD::lastUpdate(0)->error)->toBe('invalid_request');
});

test('RRD reads distinguish unavailable storage, missing sources and a missing file', function () {
	cacti_rrd_read_fixture(function ($id, $path, $db) {
		expect(CactiRRD::fetch($id + 1, 1, 2, 60)->error)->toBe('not_found')
			->and(CactiRRD::info($id)->error)->toBe('missing_file')
			->and(CactiRRD::fetch($id, 1, 2, 60)->error)->toBe('missing_file');

		$db->exec("UPDATE data_template_data SET data_source_path = ''");
		expect(CactiRRD::lastUpdate($id)->error)->toBe('missing_file')
			->and($db->query('SELECT data_source_path FROM data_template_data')->fetchColumn())->toBe('');

		$db->exec("UPDATE data_template_data SET data_source_path = 'not a file.rrd'");
		expect(CactiRRD::info($id)->error)->toBe('read_failed');

		$db->exec('DELETE FROM host');
		expect(CactiRRD::fetch($id, 1, 2, 60)->error)->toBe('access_denied')
			->and(CactiRRD::lastUpdate($id)->values)->toBe([]);
	});
});

test('RRD reads refuse to flush for diagnostics and recover after a broken metadata lookup', function () {
	global $config;
	cacti_rrd_read_fixture(function ($id, $path, $db) use (&$config) {
		$config[OPTIONS_CLI]['storage_location'] = '1';
		expect(CactiRRD::fetch($id, 1, 2, 60, flush: false)->error)->toBe('non_flushing_unavailable')
			->and(CactiRRD::info($id)->error)->toBe('non_flushing_unavailable');

		$config[OPTIONS_CLI]['storage_location'] = '';
		$db->exec('ALTER TABLE data_local RENAME TO offline');
		expect(CactiRRD::fetch($id, 1, 2, 60)->error)->toBe('read_failed')
			->and(CactiRRD::info($id)->error)->toBe('read_failed');

		$db->exec('ALTER TABLE offline RENAME TO data_local');
		expect(CactiRRD::info($id)->error)->toBe('missing_file');
	});
});

test('explicitly empty user and collector mismatches do not reach the file', function () {
	cacti_rrd_read_fixture(function ($id, $path, $db) {
		$_SESSION[SESS_USER_ID] = 0;
		expect(CactiRRD::info($id)->error)->toBe('access_denied');

		unset($_SESSION[SESS_USER_ID]);
		$db->exec('UPDATE host SET poller_id = 1');
		expect(CactiRRD::info($id)->error)->toBe(POLLER_ID > 1 ? 'wrong_collector' : 'missing_file');
	});
});

test('malformed and oversized RRDtool replies fail without poisoning the next read', function () {
	global $config;
	cacti_rrd_read_fixture(function ($id, $path) use (&$config) {
		$binary = dirname($path) . '/rrdtool';
		CactiFilesystem::dumpFile($path, '');
		// Only the RRDtool executable is replaced. Use the ordinary Cacti pipe and parser.
		CactiFilesystem::dumpFile($binary, '#!' . PHP_BINARY . "\n" . <<<'SCRIPT'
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
		chmod($binary, 0700);
		$config[OPTIONS_CLI]['path_rrdtool'] = $binary;
		$pipe                                = rrd_init(false);

		try {
			$read = fn () => CactiRRD::fetch($id, 1704067200, 1704067440, 60, rrdtool_pipe: $pipe);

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
