<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

/*
 * Issue #9779: db_check_reconnect() replaced a lost connection only when its
 * own probe query did not fail the same way; it called itself without end
 * otherwise.  tests/Fixtures/Core/DatabaseReconnect.php runs the library
 * functions in a child process against SQLite connections that report error
 * 2006, and prints one verdict per check.
 */

it('replaces a lost connection with a new one and closes no other', function () {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/Fixtures/Core/DatabaseReconnect.php');

	expect($verdict)->not->toBeEmpty();

	foreach ($verdict as $check => $passed) {
		expect($passed, $check)->toBeTrue();
	}
});
