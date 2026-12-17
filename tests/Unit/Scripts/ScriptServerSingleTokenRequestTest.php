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
 * A script server request is "<script file> <function> [arguments]". A
 * request without a space, as a Data Input Method with a one-word input
 * string sends, names neither, so it must be answered with U without reading
 * a script file name left over from an earlier request or from no request at
 * all. The unchanged body of the script server main loop runs here over a
 * queue of requests, with its I/O replaced by fixture functions.
 */

namespace ScriptServerSingleTokenFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

defined('MAX_POLLER_RUNTIME') || define('MAX_POLLER_RUNTIME', 300);

function script_server_read_request($fd) {
	return array_shift($GLOBALS['ss_single_queue']);
}

function fputs($fd, $string) {
	$GLOBALS['ss_single_replies'][] = $string;

	return strlen($string);
}

function fflush($fd) {
	return true;
}

function realpath($path) {
	$GLOBALS['ss_single_realpath'][] = $path;

	return \realpath((string) $path);
}

function cacti_log($message, $output = false, $environ = '', $level = 0) {
	$GLOBALS['ss_single_log'][] = $message;
}

function db_close() {
}

function db_fetch_assoc($sql, $log = true, $conn = false) {
	return array();
}

function ss_single_run(array $queue) : array {
	static $loop = null;

	if ($loop === null) {
		$root = dirname(__DIR__, 3);

		foreach (array('script_server_path_is_allowed', 'parseArgs', 'script_server_redact_params') as $function) {
			\cacti_fixture_source_function($root . '/script_server.php', $function, __NAMESPACE__);
		}

		$source = file_get_contents($root . '/script_server.php');

		if (!preg_match('/^while \(1\) \{\n(.*?)^\}\n/ms', $source, $match)) {
			throw new \RuntimeException('Cannot locate the script server main loop');
		}

		$loop = $match[1];
	}

	$GLOBALS['ss_single_queue']    = $queue;
	$GLOBALS['ss_single_replies']  = array();
	$GLOBALS['ss_single_realpath'] = array();
	$GLOBALS['ss_single_log']      = array();

	$errors    = array();
	$reporting = error_reporting();

	set_error_handler(function ($errno, $errstr) use (&$errors) {
		$errors[] = $errstr;

		return true;
	});

	try {
		$runner = function () use ($loop) {
			$config = array(
				'base_path'       => dirname(__DIR__, 3),
				'scripts_path'    => dirname(__DIR__, 3) . '/scripts',
				'cacti_server_os' => 'unix',
			);

			$called_by_script_server = false;
			$log_level               = 0;
			$parent_pid              = 0;
			$pid                     = 1;
			$ctr                     = 0;
			$start                   = time();

			eval('namespace ' . __NAMESPACE__ . '; use ReflectionFunction; use ReflectionException;
				while (cacti_sizeof($GLOBALS[\'ss_single_queue\'])) {' . $loop . '}');
		};

		$runner();
	} finally {
		restore_error_handler();
		error_reporting($reporting);
	}

	return array(
		'replies'  => $GLOBALS['ss_single_replies'],
		'realpath' => $GLOBALS['ss_single_realpath'],
		'errors'   => $errors,
	);
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

test('a one-word first request is answered with U without an undefined script file', function () {
	$result = ss_single_run(array('ss_fixture_function'));

	expect($result['replies'])->toBe(array("U\n"))
		->and($result['errors'])->toBe(array())
		->and($result['realpath'])->toBe(array());
});

test('a one-word request does not reuse the script file of the previous request', function () {
	$result = ss_single_run(array('scripts/ss_missing_fixture.php ss_missing_fixture 1', 'ss_fixture_function'));

	expect($result['replies'])->toBe(array("U\n", "U\n"))
		->and($result['errors'])->toBe(array())
		->and($result['realpath'])->toBe(array('scripts/ss_missing_fixture.php'));
});

test('a request of 0 is answered with U like any other one-word request', function ($request) {
	$result = ss_single_run(array($request));

	expect($result['replies'])->toBe(array("U\n"))
		->and($result['errors'])->toBe(array())
		->and($result['realpath'])->toBe(array());
})->with(array(
	'CR LF terminated'          => "0\r\n",
	'LF terminated'             => "0\n",
	'last line, no terminator'  => '0',
));

test('a blank request line is still not answered', function ($request) {
	$result = ss_single_run(array($request));

	expect($result['replies'])->toBe(array())
		->and($result['errors'])->toBe(array());
})->with(array(
	'CR LF' => "\r\n",
	'LF'    => "\n",
	'empty' => '',
));
