<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The RRDcheck and RRDcleaner error handlers name every kind of PHP error,
 * including the deprecation notices of PHP 8, without raising one themselves.
 */

namespace RrdErrorHandlerDeprecatedFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function read_config_option($name) {
	return 99;
}

function cacti_log($message, $output = false, $environ = '', $level = 0) {
	$GLOBALS['rrd_handler_log'][] = $message;
}

beforeAll(function () {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrdcheck.php', 'rrdcheck_error_handler', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/rrdcleaner.php', 'rrdclean_error_handler', __NAMESPACE__);
});

test('the RRDcheck handler names a deprecation', function (int $level, string $name) {
	$GLOBALS['rrd_handler_log'] = array();

	set_error_handler(function ($no, $message) {
		throw new \ErrorException($message);
	});

	try {
		rrdcheck_error_handler($level, 'old call', 'file.php', 7);
	} finally {
		restore_error_handler();
	}

	expect($GLOBALS['rrd_handler_log'])->toHaveCount(1)
		->and($GLOBALS['rrd_handler_log'][0])->toContain("TYPE:'$name'");
})->with(array('internal' => array(E_DEPRECATED, 'Deprecated'), 'user' => array(E_USER_DEPRECATED, 'User Deprecated')));

test('the RRDcleaner handler names a deprecation', function (int $level, string $name) {
	$GLOBALS['debug'] = true;

	set_error_handler(function ($no, $message) {
		throw new \ErrorException($message);
	});

	try {
		ob_start();
		rrdclean_error_handler($level, 'old call', 'file.php', 7);
		$printed = ob_get_clean();
	} finally {
		restore_error_handler();
		$GLOBALS['debug'] = false;
	}

	expect($printed)->toContain("TYPE:'$name'");
})->with(array('internal' => array(E_DEPRECATED, 'Deprecated'), 'user' => array(E_USER_DEPRECATED, 'User Deprecated')));

test('the RRDcheck handler gives an unmapped level a name instead of an error', function () {
	$GLOBALS['rrd_handler_log'] = array();

	set_error_handler(function ($no, $message) {
		throw new \ErrorException($message);
	});

	try {
		rrdcheck_error_handler(123456, 'odd', 'file.php', 7);
	} finally {
		restore_error_handler();
	}

	expect($GLOBALS['rrd_handler_log'][0])->toContain("TYPE:'Unknown error 123456'");
});

test('the RRDcleaner handler gives an unmapped level a name and knows catchable errors', function (int $level, string $name) {
	$GLOBALS['debug'] = true;

	set_error_handler(function ($no, $message) {
		throw new \ErrorException($message);
	});

	try {
		ob_start();
		rrdclean_error_handler($level, 'odd', 'file.php', 7);
		$printed = ob_get_clean();
	} finally {
		restore_error_handler();
		$GLOBALS['debug'] = false;
	}

	expect($printed)->toContain("TYPE:'$name'");
})->with(array('unmapped' => array(123456, 'Unknown error 123456'), 'catchable' => array(E_RECOVERABLE_ERROR, 'Catchable Fatal Error')));
