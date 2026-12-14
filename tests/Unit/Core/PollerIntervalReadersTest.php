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

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

/*
 * The Poller Interval is stored as text. An empty, non-numeric, zero or
 * negative value is not an interval, so every reader gets the 300 second
 * default of the setting, and arithmetic and SQL built from it stay valid. A
 * valid interval gives the result it always gave.
 *
 * The probe runs the checked-in statement of each reader at its original line
 * number, with the stored value behind read_config_option().
 */

function poller_interval_readers() {
	static $verdict = null;

	if ($verdict === null) {
		$verdict = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/PollerIntervalReaders.php');
	}

	return $verdict;
}

/* what each reader makes of an interval, one entry for each place that reads it */
function poller_interval_expected() {
	return array(
		'settings'          => function ($interval) { return array(2 * $interval); },
		'remote settings'   => function ($interval) { return array(2 * $interval); },
		'plugin pollers'    => function ($interval) { return array(2 * $interval, 2 * $interval); },
		'remote poller'     => function ($interval) { return array(2 * $interval); },
		'devices'           => function ($interval) { return array($interval); },
		'graph end'         => function ($interval) { return array('-' . $interval); },
		'cmd'               => function ($interval) { return array($interval); },
		'poller'            => function ($interval) { return array($interval, $interval); },
		'script server'     => function ($interval) { return array($interval); },
		'installer'         => function ($interval) { return array($interval); },
		'forms'             => function ($interval) { return array($interval, 2 * $interval, $interval); },
		'heartbeat command' => function ($interval) { return array($interval); },
		'time in state'     => function ($interval) { return array($interval); },
		'boost'             => function ($interval) { return array($interval); },
		'report mailtime'   => function ($interval) { return array($interval, $interval); },
		'report events'     => function ($interval) { return array($interval); },
		'poller cache'      => function ($interval) { return array($interval); },
		'rrdcheck'          => function ($interval) { return array($interval); },
		'agent utilization' => function ($interval) { return array(round(30 / $interval * 100, 10)); },
		'agent interval'    => function ($interval) { return array($interval); },
	);
}

test('every reader of the Poller Interval is covered by the probe', function () {
	$probed = array_diff(array_keys(poller_interval_readers()), array('data source step'));
	$expected = array_keys(poller_interval_expected());

	sort($probed);
	sort($expected);

	expect($probed)->toEqual($expected);
});

test('a reader makes the default interval of an unusable stored value', function ($reader, $stored, $interval) {
	$expected = poller_interval_expected()[$reader]($interval);

	expect(poller_interval_readers()[$reader][$stored])->toEqual($expected);
})->with(function () {
	$cases = array();

	foreach (array_keys(poller_interval_expected()) as $reader) {
		foreach (array('' => 300, 'abc' => 300, '0' => 300, '-5' => 300) as $stored => $interval) {
			$cases[$reader . ' reads "' . $stored . '"'] = array($reader, (string) $stored, $interval);
		}
	}

	return $cases;
});

test('a reader keeps the result of a valid interval', function ($reader, $stored, $interval) {
	$expected = poller_interval_expected()[$reader]($interval);

	expect(poller_interval_readers()[$reader][$stored])->toEqual($expected);
})->with(function () {
	$cases = array();

	foreach (array_keys(poller_interval_expected()) as $reader) {
		foreach (array('300' => 300, '60' => 60, '10' => 10) as $stored => $interval) {
			$cases[$reader . ' reads ' . $stored] = array($reader, (string) $stored, $interval);
		}
	}

	return $cases;
});

test('a data source without a step is divided by the Poller Interval', function ($stored, $interval) {
	$steps = poller_interval_readers()['data source step'][$stored];

	// a data source with a step keeps it, one without gets the interval
	expect($steps)->toEqual(array('\'60\'' => '60', '\'0\'' => $interval, '\'\'' => $interval, 'false' => $interval));
})->with(array(
	'valid 300'   => array('300', 300),
	'valid 60'    => array('60', 60),
	'valid 10'    => array('10', 10),
	'empty'       => array('', 300),
	'text'        => array('abc', 300),
	'zero'        => array('0', 300),
	'negative'    => array('-5', 300),
));
