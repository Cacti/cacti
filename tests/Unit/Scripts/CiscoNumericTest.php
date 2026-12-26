<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
global $config;
$config['base_path'] = dirname(__DIR__, 3);
require_once dirname(__DIR__, 3) . '/lib/snmp.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 2) . '/Helpers/CiscoNumericFixture.php';
cacti_fixture_source_function(dirname(__DIR__, 3) . '/scripts/ss_cisco_health.php', 'cisco_health_missing_response', 'CactiTests\\CiscoNumeric');
cacti_fixture_source_function(dirname(__DIR__, 3) . '/scripts/ss_cisco_health.php', 'cisco_health_snmp_get_raw', 'CactiTests\\CiscoNumeric');

test('native numeric SNMP bypasses display hints and restores retrieval and warning handlers', function () {
	$state             = \CactiTests\CiscoNumeric\State::class;
	$state::$method    = SNMP_METHOD_PHP;
	$state::$retrieval = 0;
	$state::$warning   = '';
	$state::$logs      = [];
	$handler           = static fn () =>true;
	set_error_handler($handler);

	try {
		expect(\CactiTests\CiscoNumeric\cisco_health_snmp_get_raw('test','test','.1.2.3','2', numeric_value: true))->toBe('-95');
		expect($state::$retrieval)->toBe(0);
		$previous = set_error_handler($handler);
		restore_error_handler();
		expect($previous)->toBe($handler);

		foreach (['No Such Object available on this agent at this OID'=>'No Such Object', 'No Such Instance currently exists at this OID'=>'No Such Instance', 'Error in packet: (noSuchName)'=>'No Such Name', 'No response from test'=>'U', 'Authentication failure'=>'U'] as $warning=>$expected) {
			$state::$warning = $warning;
			expect(\CactiTests\CiscoNumeric\cisco_health_snmp_get_raw('test','test','.1.2.3','2', numeric_value: true))->toBe($expected);
			expect($state::$retrieval)->toBe(0);
		}
		expect($state::$logs)->toHaveCount(2)
			->and($state::$logs[0])->toContain('No response from the device')
			->and($state::$logs[1])->toContain('Authentication failure');
	} finally {
		restore_error_handler();
		$state::$warning = '';
	}
});

test('binary numeric SNMP disables MIB formatting only for numeric callers', function () {
	$state           = \CactiTests\CiscoNumeric\State::class;
	$state::$method  = SNMP_METHOD_PHP + 1;
	$state::$command = '';
	$state::$args    = [];
	$state::$value   = '-95';
	expect(\CactiTests\CiscoNumeric\cisco_health_snmp_get_raw('test','test','.1.2.3','2', numeric_value: true))->toBe('-95');

	if ($state::$command !== '') {
		expect($state::$command)->toContain("-m '' -OU");
	} else {
		expect(array_slice($state::$args,0,3))->toBe(['-m', '', '-OU']);
	}
	$state::$command = '';
	$state::$args    = [];
	\CactiTests\CiscoNumeric\cisco_health_snmp_get_raw('test','test','.1.2.3','2');
	expect($state::$command)->not->toContain('-OU');
	expect($state::$args)->not->toContain('-OU');
});

test('native SNMPv1 preserves a zero and converts millisecond timeouts once', function () {
	$state          = \CactiTests\CiscoNumeric\State::class;
	$state::$method = SNMP_METHOD_PHP;
	$value          = \CactiTests\CiscoNumeric\cisco_health_snmp_get_raw('router', 'fixture', '.1.2.3', '1', timeout_ms: 125, retries: 2, numeric_value: true);

	expect($value)->toBe('0')
		->and($state::$args)->toBe(['router', '.1.2.3', 125000, 2])
		->and($state::$retrieval)->toBe(0);
});

test('native SNMPv3 forwards the selected protocols and instance', function ($auth, $privacy, $level, $protocol) {
	$state          = \CactiTests\CiscoNumeric\State::class;
	$state::$method = SNMP_METHOD_PHP;
	$value          = \CactiTests\CiscoNumeric\cisco_health_snmp_get_raw('router', '', '.1.2.3', '3', 'user',
		$auth, 'SHA-256', $privacy, 'AES', timeout_ms: 125, retries: 2, numeric_value: true);

	expect($value)->toBe('-95')
		->and($state::$args)->toBe(['router', $level, 'SHA256', $protocol, '.1.2.3', 125000, 2])
		->and($state::$retrieval)->toBe(0);
})->with([
	['', '', 'noAuthNoPriv', ''],
	['fixture', '', 'authNoPriv', ''],
	['fixture', 'fixture', 'authPriv', 'AES'],
]);
