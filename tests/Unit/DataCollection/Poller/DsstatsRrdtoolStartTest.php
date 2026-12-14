<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The end of a DSStats process ends its RRDtool. With a shell between them,
 * only the shell would end. Windows has no exec, so its command stays the same.
 */

namespace DsstatsRrdtoolStartTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

foreach (array('dsstats_rrdtool_init', 'dsstats_rrdtool_close') as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/dsstats.php', $function, __NAMESPACE__);
}

function read_config_option($name) {
	return $name == 'path_rrdtool' ? $GLOBALS['dsstats_start_path'] : '';
}

function cacti_escapeshellarg($value) {
	return escapeshellarg($value);
}

/* Records the command. The error output of Windows is no device here. */
function proc_open($command, $descriptors, &$pipes) {
	$GLOBALS['dsstats_start_command'] = $command;

	$descriptors[2] = array('file', '/dev/null', 'a');

	return \proc_open($command, $descriptors, $pipes);
}

test('the process that DSStats ends is RRDtool itself', function () {
	$GLOBALS['config']['cacti_server_os'] = 'unix';
	$GLOBALS['dsstats_start_path']        = tempnam(sys_get_temp_dir(), 'dsstats rrdtool');

	/* prints its process ID, and does not end with its last command */
	file_put_contents($GLOBALS['dsstats_start_path'], "#!/bin/sh\necho $$\nsleep 20\ntrue\n");
	chmod($GLOBALS['dsstats_start_path'], 0700);

	[$process, $pipes] = dsstats_rrdtool_init();

	stream_set_blocking($pipes[1], true);

	$rrdtool = (int) fgets($pipes[1]);
	$started = proc_get_status($process)['pid'];

	dsstats_rrdtool_close($process);
	unlink($GLOBALS['dsstats_start_path']);

	expect($rrdtool)->toBeGreaterThan(0)
		->and($started)->toBe($rrdtool);
});

test('the command for Windows stays the same', function () {
	$GLOBALS['config']['cacti_server_os'] = 'win32';
	$GLOBALS['dsstats_start_path']        = '/bin/true';

	[$process] = dsstats_rrdtool_init();

	dsstats_rrdtool_close($process);

	expect($GLOBALS['dsstats_start_command'])->toBe("'/bin/true' - ");
});
