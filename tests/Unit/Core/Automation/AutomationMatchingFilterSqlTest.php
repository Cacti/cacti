<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The Matching Devices search of the graph and tree rules returned no rows
 * for any term because it searched the non-existent column s.site, the
 * Enabled/Disabled/Not Up/Up status filters failed on '==', the tree rules'
 * Not Up filter left a parenthesis open, and the Template filter was read
 * from host_template_id while the filter form posts template_id.
 */

test('the matching devices and tree items filters build valid SQL that applies every filter', function () {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/Fixtures/Core/AutomationMatchingFilterSql.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect(is_resource($process))->toBeTrue();
	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	expect(proc_close($process))->toBe(0)->and($errors)->toBe('');

	$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

	expect($result['problems'])->toBe([])
		->and($result['checked'])->toBe(60);
});
