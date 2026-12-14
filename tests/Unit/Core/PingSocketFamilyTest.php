<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

test('Net_Ping reports an IPv6 address down without IPv6 support and still connects over IPv4', function () {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/PingSocketFamily.php');

	expect($verdict['failed'])->toBe([])
		->and($verdict['passed'])->toBe(9);
});
