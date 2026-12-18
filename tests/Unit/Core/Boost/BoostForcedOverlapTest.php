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

test('an archive another run is writing is not reported as retained work', function () {
	$verdict = boost_forced_overlap(array('case' => 'schedule', 'lock_held' => true));

	expect($verdict['debug'])->toContain('Another Boost run holds the archive lock and is processing its archive.')
		->and($verdict['debug'])->not->toContain('Retained Boost work found; scheduling bounded automatic recovery.')
		->and($verdict['locks'])->toBe(array(0))
		->and($verdict['run_now'])->toBeTrue();
});

test('an archive no run holds is still recovered', function () {
	$verdict = boost_forced_overlap(array('case' => 'schedule', 'lock_held' => false));

	expect($verdict['debug'])->toContain('Retained Boost work found; scheduling bounded automatic recovery.')
		->and($verdict['released'])->toBe(array('boost.archive.lifecycle'));
});

test('a Boost run refused by the process lock says so', function (bool $forcerun, int $level) {
	$verdict = boost_forced_overlap(array('case' => 'register', 'forcerun' => $forcerun));

	expect($verdict['log'])->toBe(array(array('NOTE: Another Boost run holds the process lock, so this run ends without processing.', $forcerun, $level)));
})->with(array(
	'forced'    => array(true, 2),
	'scheduled' => array(false, 3),
));
