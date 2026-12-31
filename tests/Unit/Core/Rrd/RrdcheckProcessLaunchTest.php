<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * RRDcheck starts RRDtool from the configured path. The path is one program
 * name, so it must reach the operating system as a single argument.
 */

namespace RrdcheckProcessLaunchFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function cacti_log($message, $output = false, $environ = '', $level = 0) {
	$GLOBALS['rrdcheck_launch_log'][] = $message;
}

function read_config_option($name) {
	return $name == 'path_rrdtool' ? $GLOBALS['rrdcheck_launch_rrdtool'] : '';
}

beforeAll(function () {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrdcheck.php', 'rrdcheck_rrdtool_init', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrdcheck.php', 'rrdcheck_rrdtool_close', __NAMESPACE__);
});

test('the configured RRDtool path is started as one program with only the pipe option', function () {
	global $config;

	$previous = $config['cacti_server_os'] ?? null;
	$config['cacti_server_os'] = 'unix';

	$dir    = sys_get_temp_dir() . '/rrdcheck launch ' . getmypid();
	$tool   = $dir . '/rrd tool;echo';
	$record = $dir . '/args';

	mkdir($dir);
	file_put_contents($tool, "#!/bin/sh\nprintf '%s\\n' \"\$#\" \"\$@\" > " . escapeshellarg($record) . "\n");
	chmod($tool, 0700);

	$GLOBALS['rrdcheck_launch_rrdtool'] = $tool;

	try {
		list($process, $pipes) = rrdcheck_rrdtool_init();

		expect(is_resource($process))->toBeTrue();

		fclose($pipes[0]);
		fclose($pipes[1]);
		proc_close($process);

		expect(file_get_contents($record))->toBe("1\n-\n");
	} finally {
		@unlink($record);
		@unlink($tool);
		@rmdir($dir);
		$config['cacti_server_os'] = $previous;
	}
});

test('an RRDtool path that is not an executable file is logged and starts nothing', function ($path) {
	$GLOBALS['config']['cacti_server_os'] = $GLOBALS['config']['cacti_server_os'] ?? 'unix';
	$GLOBALS['rrdcheck_launch_rrdtool']   = $path;
	$GLOBALS['rrdcheck_launch_log']       = array();

	expect(rrdcheck_rrdtool_init())->toBe(array(false, false))
		->and($GLOBALS['rrdcheck_launch_log'])->toBe(array("ERROR: Unable to start RRDtool for RRDcheck, RRDtool executable not found or not executable in path '" . trim((string) $path) . "'"));
})->with(array(
	'empty'            => array(''),
	'blank'            => array(' '),
	'missing setting'  => array(null),
	'no such file'     => array(__DIR__ . '/no-such-rrdtool'),
	'directory'        => array(__DIR__),
	'not executable'   => array(__FILE__),
));

test('closing an RRDtool process that never started does nothing', function () {
	expect(rrdcheck_rrdtool_close(false))->toBeNull();
});
