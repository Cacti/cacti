<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('the Data Collector duplicate checks bind every value and accept interface names as IPv6 zones', function () {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/CollectorDuplicateChecks.php');

	expect($verdict['failed'])->toBe([])
		->and($verdict['passed'])->toBe(50);
});
