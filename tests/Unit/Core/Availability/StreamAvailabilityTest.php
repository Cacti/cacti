<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/*
 * Stream Availability combines a polled Device's own check with its Stream
 * data: And makes it down while the data is silent, Or keeps it up while the
 * data arrives.  An unknown or stale Stream state, no Stream Availability, and
 * Stream Devices are left to the Device's own result.  The probe runs the
 * checked-in host_stream_availability() and update_host_status() against a
 * held host row.
 */
function stream_availability_probe() : array {
	static $result = null;

	if ($result === null) {
		$snmp  = ['availability_method' => 2, 'stream_state_time' => 1000];
		$input = [
			'and silent'      => ['HOST_UP',   $snmp + ['stream_availability' => 1, 'stream_state' => 2]],
			'and receiving'   => ['HOST_UP',   $snmp + ['stream_availability' => 1, 'stream_state' => 1]],
			'and unknown'     => ['HOST_UP',   $snmp + ['stream_availability' => 1, 'stream_state' => 0]],
			'and check down'  => ['HOST_DOWN', $snmp + ['stream_availability' => 1, 'stream_state' => 1]],
			'or receiving'    => ['HOST_DOWN', $snmp + ['stream_availability' => 2, 'stream_state' => 1]],
			'or silent'       => ['HOST_DOWN', $snmp + ['stream_availability' => 2, 'stream_state' => 2]],
			'or check up'     => ['HOST_UP',   $snmp + ['stream_availability' => 2, 'stream_state' => 2]],
			'none silent'     => ['HOST_UP',   $snmp + ['stream_availability' => 0, 'stream_state' => 2]],
			'and stale'       => ['HOST_UP',   ['stream_state_time' => 879] + $snmp + ['stream_availability' => 1, 'stream_state' => 2]],
			'or stale'        => ['HOST_DOWN', ['stream_state_time' => 879] + $snmp + ['stream_availability' => 2, 'stream_state' => 1]],
			'and at max age'  => ['HOST_UP',   ['stream_state_time' => 880] + $snmp + ['stream_availability' => 1, 'stream_state' => 2]],
			'never refreshed' => ['HOST_UP',   ['availability_method' => 2, 'stream_availability' => 1, 'stream_state' => 2]],
			'columns missing' => ['HOST_UP',   ['availability_method' => 2]],
			'stream device'   => ['HOST_UP',   ['availability_method' => 7, 'stream_availability' => 1, 'stream_state' => 2, 'stream_state_time' => 1000]],
			'ping and silent' => ['HOST_UP',   ['availability_method' => 3, 'stream_availability' => 1, 'stream_state' => 2, 'stream_state_time' => 1000]],
		];

		$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/StreamAvailabilityProbe.php', [json_encode($input)], true);
	}

	return $result;
}

test('Stream Availability combines the Device check with its Stream data while the Stream state is fresh', function (): void {
	expect(stream_availability_probe()['cases'])->toBe([
		'and silent'      => ['down', true,  false],
		'and receiving'   => ['up',   false, false],
		'and unknown'     => ['up',   false, false],
		'and check down'  => ['down', false, false],
		'or receiving'    => ['up',   false, true],
		'or silent'       => ['down', false, false],
		'or check up'     => ['up',   false, false],
		'none silent'     => ['up',   false, false],
		'and stale'       => ['up',   false, false],
		'or stale'        => ['down', false, false],
		'and at max age'  => ['down', true,  false],
		'never refreshed' => ['up',   false, false],
		'columns missing' => ['up',   false, false],
		'stream device'   => ['up',   false, false],
		'ping and silent' => ['down', true,  false],
	]);
});

test('update_host_status() downs an And Device after the Ping Failure Count while its Stream data is silent, and recovers it', function (): void {
	$reason = 'No Stream data has arrived within the Stream timeout';
	$flows  = stream_availability_probe()['flows'];

	// [status, status_event_count, failed_polls, status_last_error]
	expect($flows['and'])->toBe([
		[3, 1, 1, $reason],
		[1, 0, 2, $reason],
		[2, 1, 2, $reason],
		[3, 0, 2, $reason],
	]);

	// what each poll combined to, which cmd.php logs
	expect($flows['and_returned'])->toBe([1, 1, 3, 3]);

	expect(array_values(preg_grep('/HOST EVENT/', $flows['and_log'])))->toBe([
		'Device[5] ERROR: HOST EVENT: Device is DOWN Message: ' . $reason,
		'Device[5] NOTICE: HOST EVENT: Device Returned FROM DOWN State: ',
	]);
});

test('update_host_status() keeps an Or Device up while its Stream data arrives, without a response time of its own', function (): void {
	$flows = stream_availability_probe()['flows'];

	expect($flows['or'])->toBe([
		[3, 0, 0, ''],
		[3, 1, 1, 'ICMP Ping Success'],
	]);

	// [min_time, cur_time, total_polls]: the failed check's 0 is not recorded as a response time
	expect($flows['or_times'])->toEqual([9.99999, 0, 1]);

	// [avg_time, total_polls]: the 1.00 ms Ping is the only measured response, not averaged with the Stream-only Up
	expect($flows['or_avg'])->toEqual([1.0, 2]);
});

test('cmd.php logs the status the Device\'s own check and its Stream data combine to', function (): void {
	expect(stream_availability_probe()['flows']['cmd_log'])->toBe([
		"Device[5] STATUS: Device 'leaf5' is Down, as no Stream data arrives.",
		"Device[5] STATUS: Device 'leaf5' is UP, as its Stream data arrives.",
	]);
});

test('cmd.php logs the combined status for Devices that only have their up/down status checked', function (): void {
	expect(stream_availability_probe()['flows']['validation_log'])->toBe([
		"Device[5] STATUS: Device 'leaf5' is Down, as no Stream data arrives.",
		"Device[5] STATUS: Device 'leaf5' is UP, as its Stream data arrives.",
	]);
});

test('update_host_status() ignores a Stream state the plugin stopped refreshing, and leaves Stream Devices alone', function (): void {
	$flows = stream_availability_probe()['flows'];

	expect($flows['stale'])->toBe([[3, 0, 0, ''], [3, 0, 0, '']]);
	expect($flows['stream_device'])->toBe([[3, 0, 0, '']]);

	// a Device deleted since it was polled is left as its own check found it
	expect($flows['missing'])->toBe(3);
});

test('the upgrade adds the Stream Availability columns after availability_method', function (): void {
	expect(stream_availability_probe()['columns'])->toBe([
		'host.stream_availability after availability_method',
		'host.stream_state after stream_availability',
		'host.stream_state_time after stream_state',
	]);
});
