<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* cmd_realtime.php and the polldata action of remote_agent.php start a PHP Script Server for
 * their script server items, as cmd.php does. When proc_open() fails there are no pipes to read,
 * and a shell started for a PHP binary that is missing or fails never reports its start. In both
 * cases the items are answered with U, and nothing is written to or read from a process that is
 * not a script server. The unchanged blocks run here against a proc_open() that fails or starts a
 * stand-in. */

namespace RealtimeScriptServerStartFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

defined('POLLER_ACTION_SCRIPT_PHP') || define('POLLER_ACTION_SCRIPT_PHP', 2);
defined('SCRIPT_SERVER_MAX_REQUEST_LENGTH') || define('SCRIPT_SERVER_MAX_REQUEST_LENGTH', 1021);

/* a stand-in that starts like the script server and answers one request */
const STARTS  = 'echo "PHP Script Server has Started - Parent is realtime"; read request; echo 42; exec cat > /dev/null';
const WARNS   = 'echo "PHP Warning:  Module \\"snmp\\" is already loaded"; echo "PHP Script Server has Started - Parent is realtime"; read request; echo 42; exec cat > /dev/null';
const NEVER   = 'echo "php: not found" >&2; exit 127';

function proc_open($command, $descriptors, &$pipes) {
	if ($GLOBALS['rt_ss_proc_open'] === false) {
		return false;
	}

	return \proc_open($GLOBALS['rt_ss_proc_open'], $descriptors, $pipes);
}

function read_config_option($name, $force = false) {
	return '/usr/bin/php';
}

function cacti_escapeshellcmd($value) {
	return escapeshellcmd($value);
}

function cacti_escapeshellarg($value) {
	return escapeshellarg($value);
}

function cacti_log($message, $output = false, $environ = '', $level = 0) {
	$GLOBALS['rt_ss_log'][] = $message;
}

function prepare_validate_result(&$output) {
	return is_numeric($output);
}

if (!function_exists(__NAMESPACE__ . '\\exec_poll_php')) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', 'exec_poll_php', __NAMESPACE__);
}

if (!function_exists(__NAMESPACE__ . '\\poller_script_server_started')) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', 'poller_script_server_started', __NAMESPACE__);
}

/* runs a block while recording PHP warnings, such as a write to a closed pipe */
function run_block(string $file, string $pattern, array $locals) : array {
	$GLOBALS['rt_ss_errors'] = array();

	set_error_handler(function ($errno, $errstr) {
		$GLOBALS['rt_ss_errors'][] = $errstr;

		return true;
	});

	try {
		return \cacti_fixture_source_block(dirname(__DIR__, 4) . '/' . $file, __NAMESPACE__, $pattern, $locals);
	} finally {
		restore_error_handler();
	}
}

function realtime_start() : array {
	return run_block('cmd_realtime.php', '/\n\t(if \(\$script_server_calls > 0\) \{.*?\n\t\} else \{\n\t\t\$using_proc_function = false;\n\t\})\n/s', array(
		'script_server_calls' => 1,
		'config'              => array('base_path' => '/var/www/cacti'),
		'poller_id'           => 1,
	));
}

function realtime_stop(array $state) : array {
	return run_block('cmd_realtime.php', '/\n\t(if \(\(\$using_proc_function == true\) && \(\$script_server_calls > 0\)\) \{.*?\n\t\})\n/s', $state);
}

function remote_agent_poll() : array {
	return run_block('remote_agent.php', '/\n(\t+\$cactides = array\(.*?\$return_value = proc_close\(\$cactiphp\);\n\t+\})\n/s', array(
		'item'                => array('action' => POLLER_ACTION_SCRIPT_PHP, 'arg1' => '/var/www/cacti/scripts/ss_fixture.php ss_fixture 1', 'rrd_name' => 'value'),
		'local_data_id'       => 5,
		'i'                   => 0,
		'return'              => array(),
		'script_server_calls' => 1,
		'config'              => array('base_path' => '/var/www/cacti'),
		'poller_id'           => 1,
	));
}

beforeEach(function () {
	$GLOBALS['rt_ss_log'] = array();
});

test('cmd_realtime.php answers script server items with U when the script server does not start', function ($proc_open, $message) {
	$GLOBALS['rt_ss_proc_open'] = $proc_open;

	$state = realtime_start();

	expect($state['using_proc_function'])->toBeFalse()
		->and(implode("\n", $GLOBALS['rt_ss_log']))->toContain($message)
		->and($GLOBALS['rt_ss_errors'])->toBe(array());

	/* the shutdown block then has no script server to stop */
	expect(array_key_exists('return_value', realtime_stop($state)))->toBeFalse();
})->with(array(
	'proc_open() fails'           => array(false, 'ERROR: Unable to start the PHP Script Server'),
	'the start is never reported' => array(NEVER, 'ERROR: The PHP Script Server did not report its start'),
));

test('cmd_realtime.php uses a script server that reports its start', function ($command) {
	$GLOBALS['rt_ss_proc_open'] = $command;

	$state = realtime_start();

	expect($state['using_proc_function'])->toBeTrue()
		->and(is_resource($state['cactiphp']))->toBeTrue()
		->and(trim(exec_poll_php('/var/www/cacti/scripts/ss_fixture.php ss_fixture 1', $state['using_proc_function'], $state['pipes'], $state['cactiphp'])))->toBe('42')
		->and(realtime_stop($state)['return_value'])->toBe(0);
})->with(array('straight away' => STARTS, 'after warning lines' => WARNS));

test('remote_agent.php answers a script server item with U when the script server does not start', function ($proc_open, $message) {
	$GLOBALS['rt_ss_proc_open'] = $proc_open;

	$state = remote_agent_poll();

	expect($state['return'][0]['value'])->toBe('U')
		->and($state['using_proc_function'])->toBeFalse()
		->and(implode("\n", $GLOBALS['rt_ss_log']))->toContain($message)
		->and($GLOBALS['rt_ss_errors'])->toBe(array());
})->with(array(
	'proc_open() fails'           => array(false, 'ERROR: Unable to start the PHP Script Server'),
	'the start is never reported' => array(NEVER, 'ERROR: The PHP Script Server did not report its start'),
));

test('remote_agent.php answers a script server item from a script server that reports its start', function ($command) {
	$GLOBALS['rt_ss_proc_open'] = $command;

	$state = remote_agent_poll();

	expect($state['return'][0])->toBe(array('value' => '42', 'rrd_name' => 'value', 'local_data_id' => 5))
		->and($state['return_value'])->toBe(0);
})->with(array('straight away' => STARTS, 'after warning lines' => WARNS));
