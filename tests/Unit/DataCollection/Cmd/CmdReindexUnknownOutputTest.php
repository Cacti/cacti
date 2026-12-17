<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* cmd.php checks each re-index assert of a device against the value it reads now. When that read
 * fails, as when the script server or SNMP session is unavailable, it has no value: 'U', or ''
 * from the script server. Comparing that with the stored value queued a re-index and stored the
 * missing value as the new expected one, so every cycle queued another. Spine skips an undefined
 * value too. The unchanged loop runs here with stand-ins for its collectors. */

namespace CmdReindexUnknownOutputFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

defined('POLLER_ACTION_SNMP') || define('POLLER_ACTION_SNMP', 0);
defined('POLLER_ACTION_SCRIPT') || define('POLLER_ACTION_SCRIPT', 1);
defined('POLLER_ACTION_SCRIPT_PHP') || define('POLLER_ACTION_SCRIPT_PHP', 2);
defined('POLLER_ACTION_SNMP_COUNT') || define('POLLER_ACTION_SNMP_COUNT', 10);
defined('POLLER_ACTION_SCRIPT_COUNT') || define('POLLER_ACTION_SCRIPT_COUNT', 11);
defined('POLLER_ACTION_SCRIPT_PHP_COUNT') || define('POLLER_ACTION_SCRIPT_PHP_COUNT', 12);
defined('POLLER_COMMAND_REINDEX') || define('POLLER_COMMAND_REINDEX', 1);
defined('POLLER_VERBOSITY_MEDIUM') || define('POLLER_VERBOSITY_MEDIUM', 3);
defined('POLLER_VERBOSITY_DEBUG') || define('POLLER_VERBOSITY_DEBUG', 5);

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
	$GLOBALS['reindex_log'][] = $message;
}

function debug_level($host_id, $level) {
	return $level;
}

function poller_redact_snmp_secrets($arg, $item) {
	return $arg;
}

function open_snmp_session($host_id, $item) {
	return false;
}

function exec_poll_php($command, $using_proc_function, $pipes, $proc_fd) {
	/* without a script server exec_poll_php() runs the script on its own, where its arguments
	 * shift by one and it answers something else */
	if (!$using_proc_function) {
		$GLOBALS['reindex_log'][] = 'standalone run';

		return '7';
	}

	return $GLOBALS['script_server_output'];
}

function exec_poll($command) {
	return $GLOBALS['script_server_output'];
}

function prepare_validate_result(&$output) {
	return false;
}

function db_execute_prepared($sql, $params = array(), $log = true, $conn = false) {
	$GLOBALS['reindex_writes'][] = strtok(trim($sql), " \t\n");

	return true;
}

function run_reindex(array $index_item, string $script_server_output = '', bool $using_proc_function = true) : array {
	$GLOBALS['reindex_log']          = array();
	$GLOBALS['reindex_writes']       = array();
	$GLOBALS['script_server_output'] = $script_server_output;

	\cacti_fixture_source_block(
		dirname(__DIR__, 4) . '/cmd.php',
		__NAMESPACE__,
		'/\n(\t+foreach \(\$reindex as \$index_item\) \{.*?\n\t\t\t\})\n/s',
		array(
			'reindex'              => array($index_item + array('data_query_id' => 4, 'arg1' => '.1.3.6.1.2.1.1.3.0')),
			'host_id'              => 3,
			'item'                 => array('host_id' => 3, 'hostname' => 'device'),
			'poller_id'            => 1,
			'poller_db_cnn_id'     => false,
			'print_data_to_stdout' => false,
			'using_proc_function'  => $using_proc_function,
			'pipes'                => array(),
			'cactiphp'             => false,
			'device_uptime'        => false,
			'host_uptime'          => false,
		)
	);

	return array('log' => $GLOBALS['reindex_log'], 'writes' => $GLOBALS['reindex_writes']);
}

test('a re-index assert without a value queues no re-index and keeps the expected value', function ($index_item, $output) {
	$out = run_reindex($index_item, $output);

	expect($out['writes'])->toBe(array())
		->and(array_filter($out['log'], fn ($line) => str_contains($line, 'ASSERT FAILED')))->toBe(array())
		->and(array_filter($out['log'], fn ($line) => str_contains($line, 'RECACHE SKIPPED')))->toHaveCount(1);
})->with(array(
	'SNMP session unavailable'   => array(array('action' => POLLER_ACTION_SNMP, 'op' => '<', 'assert_value' => '1000'), ''),
	'script server unavailable'  => array(array('action' => POLLER_ACTION_SCRIPT_PHP, 'op' => '=', 'assert_value' => '12'), ''),
	'script server answers U'    => array(array('action' => POLLER_ACTION_SCRIPT_PHP, 'op' => '=', 'assert_value' => '12'), "U\n"),
));

test('a script server re-index check without a script server is not run on its own', function () {
	$out = run_reindex(array('action' => POLLER_ACTION_SCRIPT_PHP, 'op' => '=', 'assert_value' => '12'), '', false);

	expect($out['writes'])->toBe(array())
		->and($out['log'])->not->toContain('standalone run')
		->and(array_filter($out['log'], fn ($line) => str_contains($line, 'RECACHE SKIPPED')))->toHaveCount(1);
});

test('a re-index assert with a changed value still queues a re-index', function () {
	$out = run_reindex(array('action' => POLLER_ACTION_SCRIPT_PHP, 'op' => '=', 'assert_value' => '12'), '13');

	expect($out['writes'])->toBe(array('REPLACE', 'UPDATE'));
});

test('an empty answer from a script still queues a re-index', function () {
	$out = run_reindex(array('action' => POLLER_ACTION_SCRIPT, 'op' => '=', 'assert_value' => '12'), '');

	expect($out['writes'])->toBe(array('REPLACE', 'UPDATE'));
});
