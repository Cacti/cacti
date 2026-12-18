<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A forced Boost run started while another run writes its archive must say
 * that the other run holds the lock, not that it found retained work.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function boost_forced_overlap(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/BoostForcedOverlapProbe.php', array(json_encode($scenario)));
}

test('a forced run reports an archive another session holds without --debug, not as retained work', function () {
	$verdict = boost_forced_overlap(array('case' => 'schedule', 'lock_held' => true));

	expect($verdict['log'])->toBe(array(array('NOTE: Another session holds the Boost archive lock.', true, 1)))
		->and($verdict['debug'])->not->toContain('Another session holds the Boost archive lock.')
		->and($verdict['debug'])->not->toContain('Retained Boost work found; scheduling bounded automatic recovery.')
		->and($verdict['locks'])->toBe(array(0))
		->and($verdict['run_now'])->toBeTrue();
});

test('an archive no run holds is still recovered', function () {
	$verdict = boost_forced_overlap(array('case' => 'schedule', 'lock_held' => false));

	expect($verdict['debug'])->toContain('Retained Boost work found; scheduling bounded automatic recovery.')
		->and($verdict['released'])->toBe(array('boost.archive.lifecycle'));
});

test('a scheduled run still honours due retries and the live-row threshold while another run holds the archive', function (array $scenario) {
	$verdict = boost_forced_overlap($scenario + array('case' => 'schedule', 'lock_held' => true, 'forcerun' => false));

	expect($verdict['debug'])->toContain('Another session holds the Boost archive lock.')
		->and($verdict['log'])->toBe(array())
		->and($verdict['run_now'])->toBeTrue();
})->with(array(
	'due retries'          => array(array('due_failures' => true)),
	'live rows over limit' => array(array('live' => 5000, 'rows' => 5000)),
));

test('a scheduled run with nothing else to do waits while another run holds the archive', function () {
	$verdict = boost_forced_overlap(array('case' => 'schedule', 'lock_held' => true, 'forcerun' => false));

	expect($verdict['debug'])->not->toContain('Retained Boost work found; scheduling bounded automatic recovery.')
		->and($verdict['run_now'])->toBeFalse();
});

test('a scheduled check that waits for a run holding the archive leaves that run marked as running', function (array $archives) {
	$verdict = boost_forced_overlap(array('case' => 'caller', 'lock_held' => true, 'archives' => $archives));

	expect($verdict['debug'])->toContain('Another session holds the Boost archive lock.')
		->and($verdict['config'])->not->toHaveKey('boost_poller_status')
		->and($verdict['config'])->not->toHaveKey('boost_poller_started');
})->with(array(
	'with its archive'         => array(array('poller_output_boost_arch_1797562609')),
	'before its archive exists' => array(array()),
));

test('a scheduled check counts only the live rows against the threshold while another run holds the archive', function () {
	$archived = boost_forced_overlap(array('case' => 'schedule', 'lock_held' => true, 'forcerun' => false, 'rows' => 5000, 'live' => 10));
	$free     = boost_forced_overlap(array('case' => 'schedule', 'lock_held' => false, 'forcerun' => false, 'archives' => array(), 'rows' => 5000, 'live' => 10));

	expect($archived['run_now'])->toBeFalse()
		->and($archived['debug'])->toContain('Records Found:10, Max Threshold:1000.')
		->and($free['run_now'])->toBeTrue();
});

test('a scheduled check with nothing to do still marks Boost complete', function () {
	$verdict = boost_forced_overlap(array('case' => 'caller', 'archives' => array()));

	expect($verdict['config'])->toMatchArray(array('boost_poller_status' => 'complete', 'boost_poller_started' => 0));
});

test('an archive whose lock could not be checked is still recovered', function ($holder) {
	$verdict = boost_forced_overlap(array('case' => 'schedule', 'lock_held' => true, 'forcerun' => false, 'holder' => $holder));

	expect($verdict['debug'])->toContain('Retained Boost work found; scheduling bounded automatic recovery.')
		->and($verdict['debug'])->not->toContain('Another session holds the Boost archive lock.')
		->and($verdict['run_now'])->toBeTrue();
})->with(array('failed lock query' => array(false), 'lock released meanwhile' => array(null)));

test('a Boost run that could not register its process says so without naming a cause', function (bool $forcerun, int $level) {
	$verdict = boost_forced_overlap(array('case' => 'register', 'forcerun' => $forcerun));

	expect($verdict['log'])->toBe(array(array('NOTE: Boost could not register its master process, so this run ends without processing.', $forcerun, $level)));
})->with(array(
	'forced'    => array(true, 1),
	'scheduled' => array(false, 3),
));
