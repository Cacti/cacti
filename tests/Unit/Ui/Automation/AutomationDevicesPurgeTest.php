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

	expect(preg_match("/\\\$\\('#purge'\\)\\.on\\('click', function\\(\\) \\{(.*?)\\}\\);/s", $source, $button))->toBe(1)
		->and(preg_match('/^function purge_discovery_results\(\) \{(.*?)^\}/ms', $source, $handler))->toBe(1);

	expect(preg_match("/get_filter_request_var\\('([a-z_]+)'\\)/", $handler[1], $read))->toBe(1);
	expect($button[1])->toContain($read[1] . ": \$('#network').val()")
		->and($button[1])->not->toContain('network_id:');
});
