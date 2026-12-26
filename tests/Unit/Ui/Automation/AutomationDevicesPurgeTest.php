<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

/*
 * Purge deletes the results of the network the request names and empties the
 * whole table for "Any". The button must send the network in the variable the
 * handler reads; otherwise the handler falls back to the network stored in the
 * session, which another tab may have set to "Any".
 */
test('the Purge button sends the network the purge handler reads', function (): void {
	$source = file_get_contents(dirname(__DIR__, 4) . '/automation_devices.php');

	expect(preg_match("/\\\$\\('#purge'\\)\\.on\\('click', function\\(\\) \\{(.*?)\\n\\t\\t\\t\\}\\);/s", $source, $button))->toBe(1)
		->and(preg_match('/^function purge_discovery_results\([^)]*\) \{(.*?)^\}/ms', $source, $handler))->toBe(1);

	expect(preg_match("/get_filter_request_var\\('([a-z_]+)'\\)/", $handler[1], $read))->toBe(1);
	// the click handler is JavaScript: this checks the posted names only; tests/e2e covers the dialog itself
	expect($button[1])->toContain("var network = \$('#network').val();")
		->and($button[1])->toContain($read[1] . ': network')
		->and($button[1])->toContain('params.purge_all = 1')
		->and($handler[1])->toContain("isset_request_var('purge_all')")
		->and($button[1])->not->toContain('network_id:');
});

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('Purge deletes only the posted network', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/automation_devices_purge_probe.php', ['5']);
	expect($result['writes'])->toBe([['DELETE FROM automation_devices WHERE network_id = ?', [5]]])
		->and($result['location'])->toBe('Location: automation_devices.php?header=false');
});

test('Purge with Any posted but not confirmed deletes nothing and asks for confirmation', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/automation_devices_purge_probe.php', ['-1']);
	expect($result['writes'])->toBe([])
		->and($result['messages'])->toBe(['purge_all_unconfirmed'])
		->and($result['location'])->toBe('Location: automation_devices.php?header=false');
});

test('Purge with Any posted and confirmed empties the table', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/automation_devices_purge_probe.php', ['-1', 'confirm']);
	expect($result['writes'])->toBe([['TRUNCATE TABLE automation_devices', []]])
		->and($result['messages'])->toBe([]);
});

test('Purge of a selected network needs no confirmation field', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/automation_devices_purge_probe.php', ['5']);
	expect($result['messages'])->toBe([]);
});

test('Purge without a posted network deletes nothing', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/automation_devices_purge_probe.php', ['missing']);
	expect($result['writes'])->toBe([])
		->and($result['messages'])->toBe(['purge_network_missing'])
		->and($result['location'])->toBe('Location: automation_devices.php?header=false');
});

test('the controller notes a posted network before the stored filter is copied into $_POST', function (): void {
	$source = file_get_contents(dirname(__DIR__, 4) . '/automation_devices.php');

	$noted   = strpos($source, "\$network_posted = isset(\$_POST['network']);");
	$process = strpos($source, "\nprocess_request_vars();");

	expect($noted)->toBeInt()
		->and($process)->toBeInt()
		->and($noted)->toBeLessThan($process)
		->and($source)->toContain('purge_discovery_results($network_posted);');
});
