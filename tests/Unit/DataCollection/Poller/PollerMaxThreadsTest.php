<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* poller.php reads the thread count of spine from its Data Collector row. When that row cannot
 * be read, the count falls back to one thread, the same value as before, without reading an
 * undefined variable. The unchanged block runs here with each poller type and row. */

namespace PollerMaxThreadsFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function read_config_option($name, $force = false) {
	return $GLOBALS['poller_max_threads_type'];
}

function max_threads(string $poller_type, array $poller) : array {
	$GLOBALS['poller_max_threads_type'] = $poller_type;
	$warnings = array();

	set_error_handler(function ($errno, $errstr) use (&$warnings) {
		$warnings[] = $errstr;

		return true;
	});

	try {
		$state = \cacti_fixture_source_block(
			dirname(__DIR__, 4) . '/poller.php',
			__NAMESPACE__,
			'/\n(\t\$poller_type = read_config_option\(\'poller_type\'\);.*?\n\tif \(intval\(\$max_threads\) < 1\) \{\n.*?\n\t\})\n/s',
			array('poller' => $poller)
		);
	} finally {
		restore_error_handler();
	}

	return array($state['max_threads'], $warnings);
}

test('the thread count falls back to one thread', function ($poller_type, $poller, $threads) {
	[$max_threads, $warnings] = max_threads($poller_type, $poller);

	expect($warnings)->toBe(array())
		->and((int) $max_threads)->toBe($threads);
})->with(array(
	'cmd.php'                  => array('1', array('threads' => '8'), 1),
	'spine'                    => array('2', array('threads' => '8'), 8),
	'spine without a row'      => array('2', array(), 1),
	'spine with zero threads'  => array('2', array('threads' => '0'), 1),
));
