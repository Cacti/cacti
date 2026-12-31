<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * RRDcheck must not judge a remote RRDfile by the local filesystem, and a file
 * whose Data Source Profile cannot give a step must be reported, not divided by.
 */

namespace RrdcheckProxyFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function read_poller_interval() {
	return 300;
}

function rrdcheck_debug($message) {
}

function read_config_option($name) {
	return $GLOBALS['rrdcheck_proxy']['settings'][$name] ?? '';
}

function set_config_option($name, $value) {
}

function db_fetch_assoc($sql) {
	return $GLOBALS['rrdcheck_proxy']['profiles'];
}

function get_rrdfiles($thread_id, $max_threads) {
	return $GLOBALS['rrdcheck_proxy']['files'];
}

function rrd_init($logopt = true) {
	return 'pipe';
}

function rrd_close($pipe) {
}

function rrdcheck_rrdtool_init() {
	return $GLOBALS['rrdcheck_proxy']['settings']['path_rrdtool'] === '' ? array(false, false) : array('process', array());
}

function rrdcheck_rrdtool_close($process) {
	$GLOBALS['rrdcheck_proxy']['closed'][] = $process;
}

function rrdtool_execute($command, $log_to_stdout, $output_flag, $rrdtool_pipe = false, $logopt = 'WEBLOG') {
	$text = is_array($command) ? implode(' ', $command) : $command;
	$GLOBALS['rrdcheck_proxy']['commands'][] = $text;

	if (strpos($text, 'file_exists') === 0) {
		return true;
	}

	if (strpos($text, 'info') === 0) {
		return "step = 300\nlast_update = " . time() . "\n";
	}

	return '';
}

function is_resource_writable($file) {
	$GLOBALS['rrdcheck_proxy']['local'][] = 'writable ' . $file;

	return false;
}

function filemtime($file) {
	$GLOBALS['rrdcheck_proxy']['local'][] = 'filemtime ' . $file;

	return false;
}

function db_execute_prepared($sql, $params = array()) {
	if (strpos($sql, 'INSERT INTO rrdcheck') !== false) {
		$GLOBALS['rrdcheck_proxy']['messages'][] = array($params[0], $params[1]);
	}
}

function rrdtool_function_info_from_ds($local_data_id) {
	return array();
}

function rrdcheck_ds_findings($data_sources, $rrd_info, $cacti_ds, $file) {
	return array();
}

function cacti_log($message, $output = false, $environ = '', $level = 0) {
}

beforeAll(function () {
	foreach (array('do_rrdcheck', 'rrdcheck_parse_fetch_output') as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrdcheck.php', $function, __NAMESPACE__);
	}
});

function rrdcheck_proxy_file($id, $profile) {
	return array(
		'local_data_id'          => $id,
		'data_source_profile_id' => $profile,
		'data_source_path'       => "/remote/rra/$id.rrd",
		'data_source_names'      => 'traffic_in',
		'rrd_step'               => '300',
		'rrd_heartbeat'          => '600',
		'profile_step'           => '300',
		'profile_heartbeat'      => '600'
	);
}

function rrdcheck_proxy_run($files, $profiles, $proxy, $rrdtool = '/usr/bin/rrdtool') {
	$GLOBALS['rrdcheck_proxy'] = array(
		'settings' => array('storage_location' => $proxy ? 1 : 0, 'rrdcheck_parallel' => 1, 'path_rrdtool' => $rrdtool),
		'profiles' => $profiles,
		'files'    => $files,
		'commands' => array(),
		'local'    => array(),
		'messages' => array(),
		'closed'   => array()
	);

	$GLOBALS['config']['cacti_server_os'] = 'unix';
	$GLOBALS['rrd_files']                 = 0;
	$GLOBALS['type']      = '';

	do_rrdcheck(1);

	return $GLOBALS['rrdcheck_proxy'];
}

$profiles = array(array('id' => 1, 'step' => 300, 'steps' => 1, 'rows' => 600));

test('a remote RRDfile is not checked against the local filesystem', function () use ($profiles) {
	$run = rrdcheck_proxy_run(array(rrdcheck_proxy_file(7, 1)), $profiles, true);

	expect($run['local'])->toBe(array())
		->and($run['messages'])->toBe(array());
});

test('a file whose Data Source Profile is unknown is reported and the next file is still checked', function () use ($profiles) {
	$run = rrdcheck_proxy_run(array(rrdcheck_proxy_file(7, 99), rrdcheck_proxy_file(8, 1)), $profiles, true);

	expect($run['messages'])->toHaveCount(1)
		->and($run['messages'][0][0])->toBe(7)
		->and($run['messages'][0][1])->toContain('Data Source Profile')
		->and(implode("\n", $run['commands']))->toContain('/remote/rra/8.rrd')
		->and(implode("\n", $run['commands']))->not->toContain('/remote/rra/7.rrd');
});

test('a Data Source Profile with a step of zero does not divide by zero', function () {
	$run = rrdcheck_proxy_run(array(rrdcheck_proxy_file(7, 1)), array(array('id' => 1, 'step' => 0, 'steps' => 1, 'rows' => 600)), true);

	expect($run['messages'])->toHaveCount(1)
		->and($run['messages'][0][1])->toContain('Data Source Profile');
});

test('no file is checked when RRDtool did not start', function () use ($profiles) {
	$files = array(rrdcheck_proxy_file(7, 99));

	$run = rrdcheck_proxy_run($files, $profiles, false, '');

	expect($run['messages'])->toBe(array())
		->and($run['closed'])->toBe(array(false));

	/* the same file is reported when RRDtool runs */
	$run = rrdcheck_proxy_run($files, $profiles, false);

	expect($run['messages'])->toHaveCount(1)
		->and($run['closed'])->toBe(array('process'));
});
