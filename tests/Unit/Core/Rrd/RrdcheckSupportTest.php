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

declare(strict_types = 1);

/*
 * RRDcheck children are named after their parent's type, log PHP errors at
 * debug verbosity and report their summed statistics from the settings table.
 */

namespace RrdcheckSupportFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function read_config_option(string $name) : mixed {
	return $GLOBALS['rrdcheck_support']['verbosity'];
}

function cacti_log(string $message, bool $output = false, string $environ = '') : void {
	$GLOBALS['rrdcheck_support']['log'][] = [$message, $output, $environ];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	$GLOBALS['rrdcheck_support']['queries'][] = $params[0];

	// Settings rows are summed per statistic; a type with no rows sums to NULL.
	return $GLOBALS['rrdcheck_support']['sums'][explode('_', $params[0])[1] . '_' . explode('_', $params[0])[2]] ?? null;
}

beforeAll(function () : void {
	foreach (['rrdcheck_get_subtype', 'rrdcheck_error_handler', 'rrdcheck_log_child_stats'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrdcheck.php', $function, __NAMESPACE__);
	}
});

beforeEach(function () : void {
	$GLOBALS['rrdcheck_support'] = ['verbosity' => POLLER_VERBOSITY_DEBUG, 'log' => [], 'queries' => [], 'sums' => []];
});

afterEach(function () : void {
	unset($GLOBALS['rrdcheck_support']);
});

describe('rrdcheck_get_subtype', function () : void {
	it('names the child of each master type', function (string $type, string $expected) : void {
		expect(rrdcheck_get_subtype($type))->toBe($expected);
	})->with([
		'master'          => ['master', 'child'],
		'poller master'   => ['pmaster', 'child'],
		'boost master'    => ['bmaster', 'bchild'],
		'unknown'         => ['other', 'unknown'],
		'empty'           => ['', 'unknown'],
		'case matters'    => ['MASTER', 'unknown'],
	]);
});

describe('rrdcheck_error_handler', function () : void {
	it('logs a described error at debug verbosity', function (int $errno, string $label) : void {
		$result = rrdcheck_error_handler($errno, 'boom', 'a.php', 7);
		$log    = $GLOBALS['rrdcheck_support']['log'];

		expect($result)->toBeTrue()
			->and($log)->toHaveCount(1)
			->and($log[0][0])->toContain("TYPE:'$label'")->toContain("MESSAGE:'boom'")->toContain("IN FILE:'a.php'")->toContain("LINE NO:'7'")
			->and($log[0][2])->toBe('RRDCHECK');
	})->with([
		'warning'     => [E_WARNING, 'Warning'],
		'notice'      => [E_NOTICE, 'Notice'],
		'user error'  => [E_USER_ERROR, 'User Error'],
		'recoverable' => [E_RECOVERABLE_ERROR, 'Catchable Fatal Error'],
	]);

	it('logs nothing below debug verbosity', function () : void {
		$GLOBALS['rrdcheck_support']['verbosity'] = POLLER_VERBOSITY_DEBUG - 1;

		expect(rrdcheck_error_handler(E_WARNING, 'boom', 'a.php', 7))->toBeTrue()
			->and($GLOBALS['rrdcheck_support']['log'])->toBe([]);
	});

	it('skips the timezone and by-reference messages', function (string $message) : void {
		rrdcheck_error_handler(E_WARNING, $message, 'a.php', 7);

		expect($GLOBALS['rrdcheck_support']['log'])->toBe([]);
	})->with([
		'timezone'  => ['date_default_timezone_get(): bad'],
		'reference' => ['Only variables should be passed by reference'],
	]);
});

describe('rrdcheck_log_child_stats', function () : void {
	it('logs one system line naming the type, thread and totals', function () : void {
		$GLOBALS['rrdcheck_support']['sums'] = ['rrd_user' => 1.5, 'rrd_system' => 0.25, 'rrd_real' => 3.0, 'total_rrds' => 40, 'total_dsses' => 90];

		rrdcheck_log_child_stats('master', 3, 12.345);

		[$message, $output, $environ] = $GLOBALS['rrdcheck_support']['log'][0];

		expect($GLOBALS['rrdcheck_support']['log'])->toHaveCount(1)
			->and($message)->toBe('RRDCHECK CHILD STATS: Time:12.35 Type:MASTER ProcessNumber:3 RRDfiles:40 DSSes:90 RRDUser:1.50 RRDSystem:0.25 RRDReal:3.00')
			->and($output)->toBeTrue()
			->and($environ)->toBe('SYSTEM');
	});

	it('looks up the settings of this type and thread only', function () : void {
		rrdcheck_log_child_stats('bmaster', 2, 1.0);

		expect($GLOBALS['rrdcheck_support']['queries'])->toContain('rrdcheck_rrd_user_%bmaster_2%')
			->toContain('rrdcheck_total_rrds_%bmaster_2%');
	});

	it('reports zero totals when the child recorded nothing', function () : void {
		rrdcheck_log_child_stats('master', 1, 0.0);

		expect($GLOBALS['rrdcheck_support']['log'][0][0])->toContain('RRDUser:0.00')->toContain('RRDReal:0.00');
	});
});
