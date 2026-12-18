<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Runs the unchanged main loop of script_server.php over a queue of requests, with its I/O
 * replaced by fixture functions. Once the queue is empty the loop is sent "quit", so it ends
 * through its own shutdown path. Prints the replies, the script files it resolved, the log and
 * any PHP errors as JSON when the process ends.
 *
 * Usage: php ScriptServerSingleToken.php <JSON array of requests> */

namespace ScriptServerSingleTokenFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

define('MAX_POLLER_RUNTIME', 300);
define('POLLER_VERBOSITY_MEDIUM', 3);
define('POLLER_VERBOSITY_HIGH', 4);
define('POLLER_VERBOSITY_DEBUG', 5);
define('SCRIPT_SERVER_MAX_REQUEST_LENGTH', 65536);

/* the loop names these classes without a leading backslash, and PHP 8.2 cannot alias an
 * internal class, so they resolve to these thin subclasses */
class ReflectionException extends \ReflectionException {
}

class ReflectionFunction extends \ReflectionFunction {
	public function __construct($function) {
		try {
			parent::__construct($function);
		} catch (\ReflectionException $e) {
			throw new ReflectionException($e->getMessage(), $e->getCode(), $e);
		}
	}
}

$GLOBALS['queue']    = json_decode($argv[1] ?? '[]', true);
$GLOBALS['replies']  = array();
$GLOBALS['realpath'] = array();
$GLOBALS['log']      = array();
$GLOBALS['errors']   = array();
$GLOBALS['quit']     = false;

function script_server_read_request($fd) {
	if (!count($GLOBALS['queue'])) {
		$GLOBALS['quit'] = true;

		return "quit\n";
	}

	return array_shift($GLOBALS['queue']);
}

function fputs($fd, $string) {
	if (!$GLOBALS['quit']) {
		$GLOBALS['replies'][] = $string;
	}

	return strlen($string);
}

function fflush($fd) {
	return true;
}

function realpath($path) {
	$GLOBALS['realpath'][] = $path;

	return \realpath((string) $path);
}

function cacti_log($message, $output = false, $environ = '', $level = 0) {
	$GLOBALS['log'][] = $message;
}

function db_close() {
}

function db_fetch_assoc($sql, $log = true, $conn = false) {
	return array();
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

foreach (array('script_server_path_is_allowed', 'parseArgs', 'script_server_redact_params') as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/script_server.php', $function, __NAMESPACE__);
}

set_error_handler(function ($errno, $errstr) {
	$GLOBALS['errors'][] = $errstr;

	return true;
});

register_shutdown_function(function () {
	print json_encode(array(
		'replies'  => $GLOBALS['replies'],
		'realpath' => $GLOBALS['realpath'],
		'errors'   => $GLOBALS['errors'],
		'quit'     => $GLOBALS['quit'],
	)) . PHP_EOL;
});

\cacti_fixture_source_block(
	dirname(__DIR__, 3) . '/script_server.php',
	__NAMESPACE__,
	'/^(while \(1\) \{\n.*?^\}\n)/ms',
	array(
		'config' => array(
			'base_path'       => dirname(__DIR__, 3),
			'scripts_path'    => dirname(__DIR__, 3) . '/scripts',
			'cacti_server_os' => 'unix',
		),
		'called_by_script_server' => false,
		'log_level'               => 0,
		'parent_pid'              => 0,
		'pid'                     => 1,
		'ctr'                     => 0,
		'start'                   => time(),
	)
);
