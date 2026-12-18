<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* On Windows the acknowledged RRDtool worker writes responses to a file that is polled with a
 * deadline, because a blocking pipe read cannot time out. Forcing PHP_OS_FAMILY inside a fixture
 * namespace exercises that branch on any platform (issue #8588). */

namespace RrdAcknowledgementResponseFileFixture;

const PHP_OS_FAMILY = 'Windows';

$root = dirname(__DIR__, 4);
require_once $root . '/tests/Helpers/SourceSlice.php';

function read_config_option($name) {
	return $name === 'path_rrdtool' ? $GLOBALS['rrd_ack_file_binary'] : '';
}

function rrdtool_set_language() {
}

function rrdtool_reset_language() {
	$GLOBALS['rrd_ack_file_resets']++;
}

/* Unqualified calls in the sliced functions resolve here first, so each startup failure can be forced. */
function tempnam($directory, $prefix) {
	return $GLOBALS['rrd_ack_file_fail'] === 'tempnam' ? false : \tempnam($directory, $prefix);
}

function proc_open($command, $descriptors, &$pipes) {
	$GLOBALS['rrd_ack_file_output'] = $descriptors[1][1] ?? null;

	return $GLOBALS['rrd_ack_file_fail'] === 'proc_open' ? false : \proc_open($command, $descriptors, $pipes);
}

function fopen($file, $mode) {
	return $GLOBALS['rrd_ack_file_fail'] === 'fopen' ? false : \fopen($file, $mode);
}

function proc_close($process) {
	$GLOBALS['rrd_ack_file_closed'] = $process;

	return \proc_close($process);
}

beforeEach(function () use ($root) {
	if (!function_exists(__NAMESPACE__ . '\\__rrd_read_acknowledgement')) {
		foreach(array('__rrd_init_acknowledged', '__rrd_read_acknowledgement', '__rrd_close') as $function) {
			\cacti_fixture_source_function($root . '/lib/rrd.php', $function, __NAMESPACE__);
		}
	}

	$binary = sys_get_temp_dir() . '/cacti-rrd-ack-file-' . bin2hex(random_bytes(8));
	file_put_contents($binary, '#!' . PHP_BINARY . "\n<?php\nwhile ((\$line = fgets(STDIN)) !== false) { if (trim(\$line) === 'hang') { sleep(30); } echo 'OK u:0.00 s:0.00 r:0.00', \"\\n\"; }\n");
	chmod($binary, 0700);
	$GLOBALS['rrd_ack_file_binary'] = $binary;
	$GLOBALS['rrd_ack_file_fail']   = '';
	$GLOBALS['rrd_ack_file_resets'] = 0;
	$GLOBALS['rrd_ack_file_output'] = null;
	$GLOBALS['rrd_ack_file_closed'] = null;
});

afterEach(function () {
	@unlink($GLOBALS['rrd_ack_file_binary']);
});

test('the response file acknowledges each command and is removed on close', function () {
	$pipe = __rrd_init_acknowledged();

	expect($pipe)->toBeResource();

	$options = stream_context_get_options($pipe);
	$file    = $options['cacti']['rrd_output_file'];

	expect(is_file($file))->toBeTrue();

	foreach(array('first', 'second') as $command) {
		fwrite($pipe, $command . "\n");
		fflush($pipe);

		expect(__rrd_read_acknowledgement($pipe, 5))->toBe("OK u:0.00 s:0.00 r:0.00\n");
	}

	__rrd_close($pipe);

	expect(file_exists($file))->toBeFalse();
});

test('a hung worker is terminated once the response deadline passes', function () {
	$pipe    = __rrd_init_acknowledged();
	$options = stream_context_get_options($pipe);

	fwrite($pipe, "hang\n");
	fflush($pipe);

	$start    = microtime(true);
	$response = __rrd_read_acknowledgement($pipe, 1);
	$elapsed  = microtime(true) - $start;

	expect($response)->toBeFalse()
		->and($elapsed)->toBeLessThan(5);

	usleep(200000);

	expect(proc_get_status($options['cacti']['rrd_process'])['running'])->toBeFalse();

	__rrd_close($pipe);

	expect(file_exists($options['cacti']['rrd_output_file']))->toBeFalse();
});

test('startup fails without launching RRDtool when no response file can be created', function () {
	$GLOBALS['rrd_ack_file_fail'] = 'tempnam';

	expect(__rrd_init_acknowledged())->toBeFalse()
		->and($GLOBALS['rrd_ack_file_output'])->toBeNull()
		->and($GLOBALS['rrd_ack_file_resets'])->toBe(1);
});

test('the response file is removed when RRDtool cannot be launched', function () {
	$GLOBALS['rrd_ack_file_fail'] = 'proc_open';

	expect(__rrd_init_acknowledged())->toBeFalse()
		->and($GLOBALS['rrd_ack_file_output'])->toBeString()
		->and(file_exists($GLOBALS['rrd_ack_file_output']))->toBeFalse()
		->and($GLOBALS['rrd_ack_file_resets'])->toBe(1);
});

test('the worker is stopped and the response file removed when the file cannot be reopened', function () {
	$GLOBALS['rrd_ack_file_fail'] = 'fopen';

	expect(__rrd_init_acknowledged())->toBeFalse()
		->and($GLOBALS['rrd_ack_file_closed'])->not->toBeNull()
		->and(file_exists($GLOBALS['rrd_ack_file_output']))->toBeFalse()
		->and($GLOBALS['rrd_ack_file_resets'])->toBe(1);
});
