<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The RRA path tool waits for the lock of a Data Source. It must give up after
 * a limited time and on a database error.
 */

namespace StructureRraPathsLockFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function db_fetch_cell_prepared($sql, $params = array()) {
	$GLOBALS['structure_lock_calls'][] = $params[0];

	return count($GLOBALS['structure_lock_calls']) > $GLOBALS['structure_lock_busy'] ? $GLOBALS['structure_lock_answer'] : 0;
}

function usleep($time) {
}

test('the lock is tried a limited number of times', function ($busy, $answer, $calls, $expected) {
	if (!function_exists(__NAMESPACE__ . '\\sp_acquire_data_source_lock')) {
		\cacti_fixture_source_function(dirname(__DIR__, 3) . '/cli/structure_rra_paths.php', 'sp_acquire_data_source_lock', __NAMESPACE__);
	}

	$GLOBALS['structure_lock_calls']  = array();
	$GLOBALS['structure_lock_busy']   = $busy;
	$GLOBALS['structure_lock_answer'] = $answer;

	expect(sp_acquire_data_source_lock(12))->toBe($expected)
		->and($GLOBALS['structure_lock_calls'])->toBe(array_fill(0, $calls, 'boost.single_ds.12'));
})->with(array(
	'free'           => array(0, 1, 1, true),
	'free later'     => array(3, '1', 4, true),
	'always busy'    => array(1000, 1, 60, false),
	'NULL answer'    => array(0, null, 1, false),
	'database error' => array(0, false, 1, false),
));
