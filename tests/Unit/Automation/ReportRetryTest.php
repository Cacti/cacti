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
 * A scheduled report whose mail failed was rendered and sent again in every
 * poller cycle. It is now tried three more times, with longer waits, and then
 * waits for its next scheduled run.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function report_retry_probe(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/ReportRetryProbe.php', array(json_encode($scenario + array('report' => array('name' => 'Report'), 'sent' => false))));
}

test('a report whose mail fails is tried three more times and then waits for its next run', function () {
	$runs = report_retry_probe(array('runs' => 5));

	expect(array_column($runs, 'attempts'))->toBe(array(1, 1, 1, 1, 0))
		->and(array_column($runs, 'retry_count'))->toBe(array(1, 2, 3, 0, 0))
		->and(array_column($runs, 'retry_in'))->toBe(array(5, 15, 45, 0, 0))
		->and(array_column($runs, 'rescheduled'))->toBe(array(false, false, false, true, true))
		->and($runs[0]['log'])->toBe(array("NOTE: Report 'Report' was not sent. Retry 1 of 3 is due at TIME."))
		->and($runs[3]['log'])->toBe(array("WARNING: Report 'Report' was not sent. Attempts: 4. Its next run is due at TIME."));
});

test('a retry that is not due yet is left alone', function () {
	expect(array_column(report_retry_probe(array('runs' => 2, 'early' => true)), 'attempts'))->toBe(array(1, 0));
});

test('a report that runs again before the retry waits for that run', function () {
	$runs = report_retry_probe(array('runs' => 1, 'report' => array('intrvl' => 10, 'count' => 5)));

	expect($runs[0]['rescheduled'])->toBeTrue()
		->and($runs[0]['retry_count'])->toBe(0)
		->and($runs[0]['log'][0])->toContain('Attempts: 1.');
});

test('a report that is sent on a retry starts over', function () {
	$runs = report_retry_probe(array('runs' => 1, 'sent' => true, 'report' => array('retry_count' => 2, 'retry_time' => time() - 1)));

	expect($runs[0])->toMatchArray(array('attempts' => 1, 'retry_count' => 0, 'retry_in' => 0, 'rescheduled' => true, 'sent' => true, 'log' => array()));
});

test('a forced run leaves the planned retry as it is', function () {
	$runs = report_retry_probe(array('runs' => 1, 'force' => true, 'report' => array('retry_count' => 1, 'retry_time' => time() + 600)));

	expect($runs[0])->toMatchArray(array('attempts' => 1, 'retry_count' => 1, 'retry_in' => 10, 'rescheduled' => false));
});
