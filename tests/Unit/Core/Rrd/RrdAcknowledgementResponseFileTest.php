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
