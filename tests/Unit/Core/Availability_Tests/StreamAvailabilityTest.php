<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/*
 * Stream Availability combines a polled Device's own check with its Stream
 * data: And makes it down while the data is silent, Or keeps it up while the
 * data arrives.  An unknown Stream state, no Stream Availability, and Stream
 * Devices are left to the Device's own result.
 */
test('Stream Availability combines the Device check with its Stream data', function () {
	$snmp = array('availability_method' => 2);

	$cases = array(
		'and silent'           => array('HOST_UP',   $snmp + array('stream_availability' => 1, 'stream_state' => 2), 'down', true),
		'and receiving'        => array('HOST_UP',   $snmp + array('stream_availability' => 1, 'stream_state' => 1), 'up',   false),
		'and unknown'          => array('HOST_UP',   $snmp + array('stream_availability' => 1, 'stream_state' => 0), 'up',   false),
		'and check down'       => array('HOST_DOWN', $snmp + array('stream_availability' => 1, 'stream_state' => 1), 'down', false),
		'or receiving'         => array('HOST_DOWN', $snmp + array('stream_availability' => 2, 'stream_state' => 1), 'up',   false),
		'or silent'            => array('HOST_DOWN', $snmp + array('stream_availability' => 2, 'stream_state' => 2), 'down', false),
		'or check up'          => array('HOST_UP',   $snmp + array('stream_availability' => 2, 'stream_state' => 2), 'up',   false),
		'none silent'          => array('HOST_UP',   $snmp + array('stream_availability' => 0, 'stream_state' => 2), 'up',   false),
		'columns missing'      => array('HOST_UP',   $snmp, 'up', false),
		'stream device'        => array('HOST_UP',   array('availability_method' => 7, 'stream_availability' => 1, 'stream_state' => 2), 'up', false),
		'ping and silent'      => array('HOST_UP',   array('availability_method' => 3, 'stream_availability' => 1, 'stream_state' => 2), 'down', true),
	);

	$input = array();

	foreach ($cases as $name => $case) {
		$input[$name] = array($case[0], $case[1]);
	}

	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/StreamAvailabilityProbe.php', array(json_encode($input)));

	foreach ($cases as $name => $case) {
		expect($result[$name])->toBe(array($case[2], $case[3]), $name);
	}
});

test('update_host_status() applies the Stream Availability and records why the Stream data made it down', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php');
	$start  = strpos($source, 'function update_host_status(');
	$body   = substr($source, $start, 4000);

	expect($body)->toContain('list($status, $stream_error) = host_stream_availability($status, $host);');
	expect(strpos($body, 'host_stream_availability'))->toBeLessThan(strpos($body, 'if ($status == HOST_DOWN)'));
	expect($body)->toContain("\$host['status_last_error'] = \$stream_error;");
});