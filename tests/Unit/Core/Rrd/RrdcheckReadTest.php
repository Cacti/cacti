<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * RRDcheck sends several commands to one RRDtool process. It must read each
 * answer up to its status line and report each Data Source on its own.
 */

namespace RrdcheckReadFixture;

const CACTI_PATH_RRA = '/rra';

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_escapeshellarg($value) {
	return $value;
}

function cacti_log($message, $output = false, $environ = '', $level = 0) {
	$GLOBALS['rrdcheck_read_log'][] = $message;
}

function db_execute_prepared($sql, $params = []) {
	$GLOBALS['rrdcheck_read_messages'][] = explode('.  File', $params[1])[0];
}

function db_fetch_assoc_prepared($sql, $params = []) {
	return $GLOBALS['rrdcheck_read_rows'];
}

beforeAll(function () {
	foreach (['get_rrdfiles', 'rrdcheck_rrdtool_execute', 'rrdcheck_rrdtool_close'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrdcheck.php', $function, __NAMESPACE__);
	}

	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', 'cacti_rrdtool_read_answer', __NAMESPACE__);
});

// A child process that answers each input line with the next prepared answer.
function open_answers($answers) {
	$code    = '$a = ' . var_export($answers, true) . '; while (fgets(STDIN) !== false) { $n = array_shift($a); if ($n === null) { sleep(4); exit; } foreach ((array) $n as $part) { echo $part; usleep(20000); } }';
	$process = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes);

	stream_set_blocking($pipes[0], false);
	stream_set_blocking($pipes[1], false);

	return [$process, $pipes];
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('rrdcheck_read_log', 'rrdcheck_read_messages', 'rrdcheck_read_rows');
});

test('an answer is read up to its status line', function () {
	$first  = "ds[LOOKUPS].index = 0\nds[ERRORS].index = 1\nOK u:0.00 s:0.00 r:0.00\n";
	$second = "1700000000\nOK u:0.00 s:0.00 r:0.00\n";
	$third  = "ERROR: no file\n";

	[$process, $pipes] = open_answers([str_split($first, 30), $second, $third]);

	try {
		expect(rrdcheck_rrdtool_execute(['info', 'a.rrd'], $pipes))->toBe($first)
			->and(rrdcheck_rrdtool_execute(['last', 'a.rrd'], $pipes))->toBe($second)
			->and(rrdcheck_rrdtool_execute(['info', 'b.rrd'], $pipes))->toBe($third);
	} finally {
		proc_terminate($process);
	}
});

test('RRDcheck discards an incomplete reply when RRDtool exits', function (string $reply) {
	$GLOBALS['rrdcheck_read_log'] = [];
	$code                         = 'fgets(STDIN); echo ' . var_export($reply, true) . ';';
	$process                      = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
	stream_set_blocking($pipes[1], false);

	try {
		expect(rrdcheck_rrdtool_execute(['info', 'a.rrd'], $pipes))->toBeNull()
			->and(is_resource($pipes[1]))->toBeFalse()
			->and($GLOBALS['rrdcheck_read_log'][0])->toContain('status line');

		$next = [fopen('php://memory', 'w+'), $pipes[1]];
		expect(rrdcheck_rrdtool_execute(['last', 'b.rrd'], $next))->toBeNull()
			->and(ftell($next[0]))->toBe(0);
		fclose($next[0]);
	} finally {
		fclose($pipes[0]);
		proc_close($process);
	}
})->with(['', "ds[traffic].index = 0\n", "123\nOK", "123\nOK u:0", 'ERROR: incom']);

test('a silent RRDtool is given up after the time limit', function () {
	$GLOBALS['rrdcheck_read_log'] = [];

	[$process, $pipes] = open_answers([]);

	try {
		expect(rrdcheck_rrdtool_execute(['info', 'a.rrd'], $pipes, 1))->toBeNull()
			->and(is_resource($pipes[1]))->toBeFalse()
			->and($GLOBALS['rrdcheck_read_log'][0])->toContain('did not respond within 1 seconds');
	} finally {
		proc_terminate($process);
	}
});

test('waiting for RRDtool does not use the processor', function () {
	[$process, $pipes] = open_answers([]);

	$used = static function () : float {
		$usage = getrusage();

		return $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000000;
	};

	try {
		$before = $used();
		rrdcheck_rrdtool_execute(['info', 'a.rrd'], $pipes, 1);

		// a loop that polls the pipe uses the whole second
		expect($used() - $before)->toBeLessThan(0.5);
	} finally {
		proc_terminate($process);
	}
});

test('a silent RRDtool does not hold up the end of the check', function () {
	$process = proc_open([PHP_BINARY, '-r', 'echo "ready\n"; sleep(6);'], [1 => ['pipe', 'w']], $pipes);

	// the process runs once it has written
	fgets($pipes[1]);

	$start = microtime(true);

	rrdcheck_rrdtool_close($process);

	expect(microtime(true) - $start)->toBeLessThan(3);
});

test('each worker gets its own files, also when there are fewer files than workers', function () {
	$GLOBALS['rrdcheck_read_rows'] = [];

	expect(get_rrdfiles(1, 4))->toBe([]);

	$GLOBALS['rrdcheck_read_rows'] = [['local_data_id' => 1], ['local_data_id' => 2]];

	expect(array_column(get_rrdfiles(1, 4), 'local_data_id'))->toBe([1])
		->and(array_column(get_rrdfiles(2, 4), 'local_data_id'))->toBe([2])
		->and(get_rrdfiles(3, 4))->toBe([]);
});

test('a Data Source that is stale for a day does not hide another one', function () {
	$GLOBALS['rrdcheck_read_messages'] = [];

	\cacti_fixture_source_block(
		dirname(__DIR__, 4) . '/lib/rrdcheck.php',
		__NAMESPACE__,
		'/\n(\t+\$notified = [^;]+;\n.*?)\n\t+\} else \{\n\t+cacti_log\("WARNING: RRDcheck - no rrd data returned/s',
		[
			'local_data_id'     => 5,
			'data_source_names' => ['in', 'out', 'ok'],
			'lines_24'          => 288,
			'lines_1'           => 12,
			'nan_24'            => [288, 12, 0],
			'nan_1'             => [12, 12, 0],
		]
	);

	expect($GLOBALS['rrdcheck_read_messages'])->toBe([
		"Stale values for last 24 hours, Data Source 'in'",
		"Stale values for last hour, Data Source 'out'",
	]);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
