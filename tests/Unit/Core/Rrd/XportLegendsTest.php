<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('export legends with XML characters are named by column and restored after parsing', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/Rrd/XportLegends.php');

	expect($result['ok'])->toBeTrue()
		->and($result['columns'])->toBe(['col1', 'col2']);
});
