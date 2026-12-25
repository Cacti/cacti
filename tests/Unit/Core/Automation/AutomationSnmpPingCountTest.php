<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function automation_snmp_ping_probe(int $method, bool $answers, string $sysName) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/automation_snmp_ping_probe.php', [json_encode(compact('method', 'answers', 'sysName'), JSON_THROW_ON_ERROR)]);
}

test('a discovered device that answers is counted once as up and once as SNMP', function (int $method, string $sysName) : void {
	$result = automation_snmp_ping_probe($method, true, $sysName);

	expect($result['up'])->toBe(1)
		->and($result['snmp'])->toBe(1)
		->and($result['summary'])->toContain('1 IPs Responded to Ping, 1 Responded to SNMP');
})->with([
	'SNMP as the ping method'                => [2, 'router'],
	'SNMP as the ping method, empty sysName' => [2, ''],
	'another ping method'                    => [1, 'router'],
	'another ping method, empty sysName'     => [1, ''],
]);

test('a silent device is not counted when SNMP is the ping method', function () : void {
	$result = automation_snmp_ping_probe(2, false, '');

	expect($result['up'])->toBe(0)
		->and($result['snmp'])->toBe(0);
});
