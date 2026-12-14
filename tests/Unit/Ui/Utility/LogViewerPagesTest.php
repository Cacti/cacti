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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

beforeAll(function () {
	$GLOBALS['log_viewer_pages'] = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/LogViewerPagesProbe.php');
});

test('the user Log Viewer pages through clog_user.php and the admin one through clog.php', function () {
	$clog = $GLOBALS['log_viewer_pages']['clog'];

	expect($clog['user_body']['url'])->toBe('/cacti/clog_user.php')
		->and($clog['admin']['url'])->toBe('/cacti/clog.php');
});

test('the exclusion regex takes a delimited pattern or a bare one, and an invalid one is logged once', function () {
	$clog = $GLOBALS['log_viewer_pages']['clog'];

	expect($clog['user_delimited']['total'])->toBe(4)
		->and(implode("\n", $clog['user_delimited']['lines']))->not->toContain('AUTH')->not->toContain('STATS')
		->and($clog['user_body']['total'])->toBe(5)
		->and(implode("\n", $clog['user_body']['lines']))->not->toContain('AUTH')
		->and($clog['user_body']['log'])->toBe([])
		->and($clog['user_invalid']['total'])->toBe(6)
		->and($clog['user_invalid']['log'])->toHaveCount(1)
		->and($clog['admin']['total'])->toBe(6);

	foreach ($clog as $case) {
		expect($case['error'])->toBe('');
	}
});

test('excluded lines are left out before paging so a page is still full', function () {
	expect($GLOBALS['log_viewer_pages']['clog_paged'])->toBe([
		'total' => 4,
		'lines' => [
			'POLLER WARNING: Poller[1] is running slow',
			'CMDPHP ERROR: Device[1] did not respond (timeout)',
		],
	]);
});

test('a non numeric or empty maximum rows setting falls back to 1000 lines in both viewers', function () {
	$res = $GLOBALS['log_viewer_pages'];

	foreach (['clog_rows', 'util_rows'] as $viewer) {
		expect($res[$viewer]['abc'])->toBe(['error' => '', 'rows' => 1000])
			->and($res[$viewer]['zero'])->toBe(['error' => '', 'rows' => 1000])
			->and($res[$viewer]['valid'])->toBe(['error' => '', 'rows' => 3]);
	}
});

test('the utilities log viewer offers the types the line filter implements', function () {
	$res = $GLOBALS['log_viewer_pages'];

	expect($res['util_types']['4'])->toBe('Errors')
		->and($res['util_types']['6'])->toBe('Debug')
		->and($res['util_types']['7'])->toBe('SQL Calls')
		->and($res['util_types'])->toHaveCount(13)
		->and($res['util_type_lines']['debug'])->toBe(['CMDPHP DEBUG: Device[1] checking availability'])
		->and($res['util_type_lines']['errors'])->toBe(['CMDPHP ERROR: Device[1] did not respond (timeout)'])
		->and($res['util_type_lines']['sql'])->toBe(['DBCALL DEBUG SQL Cell: SELECT 1']);
});

test('the utilities log viewer searches text with quotes or regex characters literally', function () {
	$res = $GLOBALS['log_viewer_pages'];

	expect($res['util_rfilter'])->toBeTrue()
		->and($res['util_search']['quote'])->toBe(["AUTH LOGIN: User 'admin' authenticated"])
		->and($res['util_search']['paren'])->toBe(['CMDPHP ERROR: Device[1] did not respond (timeout)']);
});
