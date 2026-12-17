<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

beforeAll(function (): void {
	$GLOBALS['realtime_create_verdict'] = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/RealtimeCreateCommand.php');
});

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('realtime_create_verdict');
});

test('a data source whose create command cannot be built is skipped', function (string $scenario): void {
	$r = $GLOBALS['realtime_create_verdict'][$scenario];

	expect($r['executed'])->toBe([])
		->and($r['updated'])->toBe([])
		->and($r['processed'])->toBe(0);
})->with(['false', 'failed']);

test('a failed step rewrite skips the data source instead of running a partial command', function (): void {
	$r = $GLOBALS['realtime_create_verdict']['pattern'];

	expect($r['executed'])->toBe([])
		->and($r['updated'])->toBe([]);
});

test('a built create command runs against the realtime path at a one second step', function (): void {
	$r = $GLOBALS['realtime_create_verdict']['built'];

	expect($r['executed'])->toBe(['create  /cache/user_1_7.rrd --step 1 DS:in:GAUGE:600:0:U'])
		->and($r['updated'])->toBe(['/cache/user_1_7.rrd'])
		->and($r['processed'])->toBe(1);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
