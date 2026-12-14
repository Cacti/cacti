<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Issue #9375: the device lookups used by cli/add_device.php.
 *
 * getHostsByDescription() joined host_template, so devices without a template
 * were never found, and duplicate descriptions or addresses resolved to the
 * last device instead of the lowest id. Soft-deleted devices must not own a
 * description or an address either: the update in cli/add_device.php only
 * touches rows with deleted = ''.
 *
 * The lookups run in a separate process against an in-memory host table, so
 * the database function stubs never collide with lib/database.php.
 */

/**
 * Runs the host lookup probe in a clean PHP process.
 *
 * @return array Decoded probe verdict.
 */
function automation_run_host_lookup_probe() {
	$script  = dirname(__DIR__, 3) . '/fixtures/automation_host_lookup_probe.php';
	$process = proc_open(array(PHP_BINARY, $script), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);

	if (!is_resource($process)) {
		throw new RuntimeException('Unable to start automation host lookup probe');
	}

	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	if (proc_close($process) !== 0) {
		throw new RuntimeException('Automation host lookup probe failed: ' . trim($stderr));
	}

	$verdict = json_decode($stdout, true);

	if (!is_array($verdict)) {
		throw new RuntimeException('Automation host lookup probe returned invalid JSON');
	}

	return $verdict;
}

test('device description lookup does not drop devices without a template (#9375)', function () {
	$verdict = automation_run_host_lookup_probe();

	expect($verdict['queries'][0][0])->not->toContain('host_template AS ht')
		->and($verdict['descriptions'])->toHaveKey('plain');
});

test('device description lookup filters on the device template id (#9375)', function () {
	$verdict = automation_run_host_lookup_probe();

	expect($verdict['queries'][1][0])->toContain('h.host_template_id IN (?)')
		->and($verdict['queries'][1][1])->toBe(array(3))
		->and($verdict['descriptions_template'])->toBe(array('core' => '6', 'edge' => '9'));
});

test('duplicate descriptions resolve to the lowest active device id (#9375)', function () {
	$verdict = automation_run_host_lookup_probe();

	// edge: 4 and 9 are both active, the lowest wins; core: 2 is soft-deleted, so 6 owns it
	expect($verdict['descriptions'])->toBe(array('core' => '6', 'edge' => '4', 'plain' => '5'));
});

test('duplicate addresses resolve to the lowest active device id (#9375)', function () {
	$verdict = automation_run_host_lookup_probe();

	// 192.0.2.2: device 2 is soft-deleted, so 6 owns the address
	expect($verdict['addresses'])->toBe(array('192.0.2.1' => '4', '192.0.2.2' => '6', '192.0.2.3' => '5'));
});
