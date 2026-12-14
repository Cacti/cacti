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
 * poller_rrdcheck.php --force must run a check while Boost is enabled, and only
 * a check that ran may restart the rrdcheck interval.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function rrdcheck_force_run_probe() : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/RrdcheckForceRunProbe.php');
}

test('a forced check runs while Boost is enabled and restarts the interval', function () {
	expect(rrdcheck_force_run_probe()['boost_forced'])->toBe(array(
		'checked'  => true,
		'launched' => array('pmaster'),
		'writes'   => array('rrdcheck_last_run_time'),
		'interval' => 'boost',
	));
});

test('an unforced check leaves the Boost cycle and the last run time alone', function () {
	expect(rrdcheck_force_run_probe()['boost_unforced'])->toBe(array(
		'checked'  => false,
		'launched' => array(),
		'writes'   => array(),
		'interval' => 'boost',
	));
});

test('a poll before the interval is due does not push the next check back', function () {
	$result = rrdcheck_force_run_probe();

	expect($result['not_due'])->toBe(array('checked' => false, 'launched' => array(), 'writes' => array(), 'interval' => 240))
		->and($result['due'])->toBe(array('checked' => true, 'launched' => array('pmaster'), 'writes' => array('rrdcheck_last_run_time'), 'interval' => 240));
});