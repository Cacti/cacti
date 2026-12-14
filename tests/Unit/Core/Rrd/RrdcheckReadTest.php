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

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['rrdcheck_read_messages'][] = explode('.  File', $params[1])[0];
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return $GLOBALS['rrdcheck_read_rows'];
}

beforeAll(function () {
	foreach (array('get_rrdfiles', 'rrdcheck_rrdtool_execute', 'rrdcheck_rrdtool_close') as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrdcheck.php', $function, __NAMESPACE__);
	}
});

/* A child process that answers each input line with the next prepared answer. */
function open_answers($answers) {
	$code    = '$a = ' . var_export($answers, true) . '; while (fgets(STDIN) !== false) { $n = array_shift($a); if ($n === null) { sleep(4); exit; } foreach ((array) $n as $part) { echo $part; usleep(20000); } }';
	$process = proc_open(array(PHP_BINARY, '-r', $code), array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'a')), $pipes);

	stream_set_blocking($pipes[0], false);
	stream_set_blocking($pipes[1], false);

	return array($process, $pipes);
}

test('an answer is read up to its status line', function () {
	$first  = "ds[LOOKUPS].index = 0\nds[ERRORS].index = 1\nOK u:0.00 s:0.00 r:0.00\n";
	$second = "1700000000\nOK u:0.00 s:0.00 r:0.00\n";
	$third  = "ERROR: no file\n";

	[$process, $pipes] = open_answers(array(str_split($first, 30), $second, $third));

	try {
		expect(rrdcheck_rrdtool_execute(array('info', 'a.rrd'), $pipes))->toBe($first)
			->and(rrdcheck_rrdtool_execute(array('last', 'a.rrd'), $pipes))->toBe($second)
			->and(rrdcheck_rrdtool_execute(array('info', 'b.rrd'), $pipes))->toBe($third);
	} finally {
		proc_terminate($process);
	}
});

test('a silent RRDtool is given up after the time limit', function () {
	$GLOBALS['rrdcheck_read_log'] = array();

	[$process, $pipes] = open_answers(array());

	try {
		expect(rrdcheck_rrdtool_execute(array('info', 'a.rrd'), $pipes, 1))->toBeNull()
			->and(is_resource($pipes[1]))->toBeFalse()
			->and($GLOBALS['rrdcheck_read_log'][0])->toContain('did not respond within 1 seconds');
	} finally {
		proc_terminate($process);
	}
});

test('a silent RRDtool does not hold up the end of the check', function () {
	$process = proc_open(array(PHP_BINARY, '-r', 'echo "ready\n"; sleep(6);'), array(1 => array('pipe', 'w')), $pipes);

	/* the process runs once it has written */
	fgets($pipes[1]);

	$start = microtime(true);

	rrdcheck_rrdtool_close($process);

	expect(microtime(true) - $start)->toBeLessThan(3);
});

test('each worker gets its own files, also when there are fewer files than workers', function () {
	$GLOBALS['config']['rra_path'] = '/rra';
	$GLOBALS['rrdcheck_read_rows'] = array();

	expect(get_rrdfiles(1, 4))->toBe(array());

	$GLOBALS['rrdcheck_read_rows'] = array(array('local_data_id' => 1), array('local_data_id' => 2));

	expect(array_column(get_rrdfiles(1, 4), 'local_data_id'))->toBe(array(1))
		->and(array_column(get_rrdfiles(2, 4), 'local_data_id'))->toBe(array(2))
		->and(get_rrdfiles(3, 4))->toBe(array());
});

test('a Data Source that is stale for a day does not hide another one', function () {
	$GLOBALS['rrdcheck_read_messages'] = array();

	\cacti_fixture_source_block(
		dirname(__DIR__, 4) . '/lib/rrdcheck.php',
		__NAMESPACE__,
		'/\n(\t+\$notified = [^;]+;\n.*?)\n\t+\} else \{\n\t+cacti_log\("WARNING: RRDcheck - no rrd data returned/s',
		array(
			'local_data_id'     => 5,
			'data_source_names' => array('in', 'out', 'ok'),
			'lines_24'          => 288,
			'lines_1'           => 12,
			'nan_24'            => array(288, 12, 0),
			'nan_1'             => array(12, 12, 0),
		)
	);

	expect($GLOBALS['rrdcheck_read_messages'])->toBe(array(
		"Stale values for last 24 hours, Data Source 'in'",
		"Stale values for last hour, Data Source 'out'",
	));
});
