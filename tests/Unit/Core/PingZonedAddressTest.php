<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

test('Net_Ping reports a zoned IPv6 address down on a missing interface and up on the local link', function () {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/PingZonedAddress.php');

	expect($verdict['failed'])->toBe([])
		->and($verdict['passed'] + $verdict['skipped'])->toBe(4);
});
