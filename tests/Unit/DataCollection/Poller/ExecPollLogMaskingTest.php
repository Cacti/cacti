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
 * issue#8676: when a script exits with an error, exec_poll() and
 * exec_with_timeout() log the command, its output and its stderr, and a
 * script data source command carries the device SNMP credentials.  The
 * production functions are loaded unchanged into a fixture namespace; only
 * logging is replaced, and real processes are run.
 */

namespace CactiExecPollLogMaskingFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

if (!defined('CACTI_SERVER_OS')) {
	define('CACTI_SERVER_OS', 'unix');
}

$GLOBALS['exec_mask_log'] = [];

$GLOBALS['exec_mask_verbosity'] = POLLER_VERBOSITY_MEDIUM;

function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['exec_mask_log'][] = $string;
}

function read_config_option($name, $force = false) {
	return $name === 'log_verbosity' ? $GLOBALS['exec_mask_verbosity'] : '';
}

function get_selective_log_level() : mixed {
	return -1;
}

if (!function_exists(__NAMESPACE__ . '\\exec_poll')) {
	foreach (['exec_poll', 'exec_with_timeout', 'poller_redact_snmp_secrets', 'poller_log_level_enabled', 'script_server_log_level_enabled'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', $function, __NAMESPACE__);
	}
}

/**
 * A command that prints the credentials to stdout and stderr and fails.
 *
 * @return string The shell command.
 */
function exec_mask_failing_command() : string {
	$script = 'fwrite(STDOUT, "out " . $argv[1] . "\n"); fwrite(STDERR, "err " . $argv[2] . "\n"); exit(3);';

	return PHP_BINARY . ' -r ' . escapeshellarg($script) . ' ' . escapeshellarg('c0mmunity') . ' ' . escapeshellarg("auth'pass");
}

beforeEach(function () {
	$GLOBALS['exec_mask_log'] = [];
});

test('a failing script logs its command, output and stderr with the device credentials masked', function () {
	$item = ['snmp_community' => 'c0mmunity', 'snmp_password' => "auth'pass", 'snmp_priv_passphrase' => ''];

	expect(exec_poll(exec_mask_failing_command(), 5, $item))->toBe('out c0mmunity');

	$log = implode("\n", $GLOBALS['exec_mask_log']);

	expect($log)->toContain('ErrorCode:3')
		->and($log)->toContain('exited with code 3')
		->and($log)->toContain('out ********')
		->and($log)->toContain('err ********')
		->and($log)->not->toContain('c0mmunity')
		->and($log)->not->toContain('auth');
});

test('exec_with_timeout logs the command as given when the caller passes no mask', function () {
	$output = [];
	$return = 0;

	exec_with_timeout(exec_mask_failing_command(), $output, $return, 5);

	expect($return)->toBe(3)
		->and(implode("\n", $GLOBALS['exec_mask_log']))->toContain('c0mmunity');
});

// the line of the next test is masked on the base as well; the test keeps it so
test('exec_with_timeout masks the command when its output passes the limit', function () {
	$output = [];
	$return = 0;

	exec_with_timeout(PHP_BINARY . ' -r ' . escapeshellarg('print str_repeat("x", 64);') . ' ' . escapeshellarg('c0mmunity'), $output, $return, 5, function (string $string) : string {
		return str_replace('c0mmunity', '********', $string);
	}, 8);

	expect($return)->toBe(1)
		->and(implode("\n", $GLOBALS['exec_mask_log']))->toEndWith("'********'' exceeded its output limit");
});

test('exec_with_timeout does not call the mask for a line that the log level drops', function (string $script, int $limit, int $code) {
	$calls  = 0;
	$redact = function (string $string) use (&$calls) : string {
		$calls++;

		return str_replace('c0mmunity', '********', $string);
	};

	$command = PHP_BINARY . ' -r ' . escapeshellarg($script) . ' ' . escapeshellarg('c0mmunity');
	$output  = [];
	$return  = 0;

	$GLOBALS['exec_mask_verbosity'] = POLLER_VERBOSITY_LOW;

	try {
		exec_with_timeout($command, $output, $return, 5, $redact, $limit);

		expect($return)->toBe($code)
			->and($calls)->toBe(0)
			->and($GLOBALS['exec_mask_log'])->toBe([]);

		// the same command at the level of the line
		$GLOBALS['exec_mask_verbosity'] = POLLER_VERBOSITY_MEDIUM;

		exec_with_timeout($command, $output, $return, 5, $redact, $limit);
	} finally {
		$GLOBALS['exec_mask_verbosity'] = POLLER_VERBOSITY_MEDIUM;
	}

	expect($calls)->toBeGreaterThan(0)
		->and($GLOBALS['exec_mask_log'])->toHaveCount(1)
		->and($GLOBALS['exec_mask_log'][0])->not->toContain('c0mmunity');
})->with([
	'a script that fails'            => ['fwrite(STDERR, "err " . $argv[1]); exit(3);', 0, 3],
	'output that passes the limit'   => ['print str_repeat("x", 64);', 8, 1],
]);

test('a failing script is logged at every level with its credentials masked', function () {
	$GLOBALS['exec_mask_verbosity'] = POLLER_VERBOSITY_LOW;

	try {
		exec_poll(exec_mask_failing_command(), 5, ['snmp_community' => 'c0mmunity', 'snmp_password' => "auth'pass", 'snmp_priv_passphrase' => '']);
	} finally {
		$GLOBALS['exec_mask_verbosity'] = POLLER_VERBOSITY_MEDIUM;
	}

	// the warning of exec_poll(), and not the line of exec_with_timeout()
	expect($GLOBALS['exec_mask_log'])->toHaveCount(1)
		->and($GLOBALS['exec_mask_log'][0])->toStartWith('WARNING: Script:')
		->and($GLOBALS['exec_mask_log'][0])->toContain('Output:out ********')
		->and($GLOBALS['exec_mask_log'][0])->not->toContain('c0mmunity')
		->and($GLOBALS['exec_mask_log'][0])->not->toContain('auth');
});

test('every script data source caller passes the poller item to exec_poll', function () {
	$root = dirname(__DIR__, 4);

	expect(file_get_contents($root . '/cmd.php'))->toContain('exec_poll($item[\'arg1\'], $script_timeout, $item)')
		->and(file_get_contents($root . '/cmd.php'))->toContain('exec_poll($index_item[\'arg1\'], $script_timeout, $query_item($index_item))')
		->and(file_get_contents($root . '/cmd_realtime.php'))->toContain('exec_poll($item[\'arg1\'], 2, $item)')
		->and(file_get_contents($root . '/remote_agent.php'))->toContain('exec_poll($item[\'arg1\'], 5, $item)');
});
