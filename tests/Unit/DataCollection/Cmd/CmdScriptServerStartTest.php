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

/*
 * cmd.php starts one PHP Script Server for its script server items. When
 * proc_open() cannot start it (for example when the process runs out of file
 * descriptors) there are no pipes to read, and cmd.php must not end with a
 * fatal error before it has polled any device. The unchanged start and stop
 * blocks of cmd.php run here against a proc_open() that fails or starts a
 * stand-in that does not answer like the script server.
 */

namespace CmdScriptServerStartFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$GLOBALS['cmd_ss_log']        = array();
$GLOBALS['cmd_ss_proc_open']  = false;

function proc_open($command, $descriptors, &$pipes) {
	if ($GLOBALS['cmd_ss_proc_open'] === false) {
		return false;
	}

	return \proc_open($GLOBALS['cmd_ss_proc_open'], $descriptors, $pipes);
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
	$GLOBALS['cmd_ss_log'][] = $message;
}

if (!function_exists(__NAMESPACE__ . '\\poller_script_server_started')) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', 'poller_script_server_started', __NAMESPACE__);
}

function cmd_ss_start(array $locals) : array {
	return \cacti_fixture_source_block(
		dirname(__DIR__, 4) . '/cmd.php',
		__NAMESPACE__,
		'/\n\t(if \(\$script_server_calls > 0\) \{.*?\n\t\})\n\n\tforeach \(\$poller_items as \$item\)/s',
		$locals
	);
}

function cmd_ss_stop(array $locals) : array {
	return \cacti_fixture_source_block(
		dirname(__DIR__, 4) . '/cmd.php',
		__NAMESPACE__,
		'/\n\t(if \(\$using_proc_function && \$script_server_calls > 0[^\n]*\) \{.*?\n\t\})\n/s',
		$locals
	);
}

function cmd_ss_locals() : array {
	return array(
		'script_server_calls'  => 1,
		'config'               => array('base_path' => '/var/www/cacti', 'connection' => 'online'),
		'poller_id'            => 1,
		'print_data_to_stdout' => false,
	);
}

beforeEach(function () {
	$GLOBALS['cmd_ss_log']       = array();
	$GLOBALS['cmd_ss_proc_open'] = false;
});

test('a script server that cannot be started is logged and its items are answered with U', function () {
	$state = cmd_ss_start(cmd_ss_locals());

	expect($state['cactiphp'])->toBeFalse()
		->and($state['using_proc_function'])->toBeTrue()
		->and(implode("\n", $GLOBALS['cmd_ss_log']))->toContain('ERROR: Unable to start the PHP Script Server');

	/* a script server item is not run on its own, where its arguments would shift by one */
	if (!function_exists(__NAMESPACE__ . '\\exec_poll_php')) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', 'exec_poll_php', __NAMESPACE__);
	}

	expect(exec_poll_php('/var/www/cacti/scripts/ss_fixture.php ss_fixture 1', $state['using_proc_function'], $state['pipes'], $state['cactiphp']))->toBe('');

	/* the shutdown block then has no script server to stop */
	$stopped = cmd_ss_stop($state);

	expect(array_key_exists('return_value', $stopped))->toBeFalse();
});

test('a script server that reports its start is used for script server items', function ($command) {
	$GLOBALS['cmd_ss_proc_open'] = $command;

	$state = cmd_ss_start(cmd_ss_locals());

	expect(is_resource($state['cactiphp']))->toBeTrue()
		->and($state['using_proc_function'])->toBeTrue()
		->and($GLOBALS['cmd_ss_log'])->toContain('PHP Script Server Started Properly');

	$stopped = cmd_ss_stop($state);

	expect($stopped['return_value'])->toBe(0);
})->with(array(
	'straight away'      => 'echo "PHP Script Server has Started - Parent is cmd"; exec cat > /dev/null',
	'after warning lines' => 'echo "PHP Warning:  Module \\"snmp\\" is already loaded"; echo "Deprecated: a notice"; echo "PHP Script Server has Started - Parent is cmd"; exec cat > /dev/null',
));

test('a script server that exits without reporting its start is closed and its items are answered with U', function () {
	/* proc_open() runs the command through a shell, so a missing PHP binary still yields a process */
	$GLOBALS['cmd_ss_proc_open'] = 'echo "php: not found" >&2; exit 127';

	$state = cmd_ss_start(cmd_ss_locals());

	expect(implode("\n", $GLOBALS['cmd_ss_log']))->toContain('ERROR: The PHP Script Server did not report its start')
		->and($state['cactiphp'])->toBeFalse()
		->and($state['using_proc_function'])->toBeTrue();

	if (!function_exists(__NAMESPACE__ . '\\exec_poll_php')) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', 'exec_poll_php', __NAMESPACE__);
	}

	/* nothing is written to the pipe of the ended process */
	$errors = array();

	set_error_handler(function ($errno, $errstr) use (&$errors) {
		$errors[] = $errstr;

		return true;
	});

	try {
		$output = exec_poll_php('/var/www/cacti/scripts/ss_fixture.php ss_fixture 1', $state['using_proc_function'], $state['pipes'], $state['cactiphp']);
	} finally {
		restore_error_handler();

		if (is_resource($state['cactiphp'])) {
			proc_close($state['cactiphp']);
		}
	}

	expect($output)->toBe('')
		->and($errors)->toBe(array());

	/* the shutdown block then has no script server to stop */
	$stopped = cmd_ss_stop($state);

	expect(array_key_exists('return_value', $stopped))->toBeFalse();
});
