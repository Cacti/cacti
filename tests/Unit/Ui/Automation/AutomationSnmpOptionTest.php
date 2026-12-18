<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

$probe = dirname(__DIR__, 3) . '/fixtures/automation_snmp_option_probe.php';

test('duplicating an SNMP option copies every item setting, including the bulk walk size', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['duplicate-existing']);
	expect($result['options'])->toBe([['id' => 3, 'name' => 'Lab'], ['id' => 4, 'name' => 'Lab (1)']])
		->and($result['items'])->toBe([
			['snmp_id' => 3, 'max_oids' => 20, 'bulk_walk_size' => 40],
			['snmp_id' => 4, 'max_oids' => 20, 'bulk_walk_size' => 40],
		])
		->and($result['messages'])->toBe(['option_duplicated']);
});

test('duplicating a missing SNMP option creates nothing', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['duplicate-missing']);
	expect($result['options'])->toBe([['id' => 3, 'name' => 'Lab']])
		->and($result['messages'])->toBe(['missing_options']);
});

test('the SNMP item form keeps its parent option for a new item', function (string $mode) use ($probe): void {
	$result = cacti_test_isolated_probe($probe, [$mode]);
	expect($result['hidden']['id'])->toBe('3')
		->and($result['header'])->toBe('SNMP Options [new]')
		->and($result['injected']['snmp_id'])->toBe(3)
		->and($result['injected']['sequence'])->toBe(2);
})->with(['edit-new', 'edit-zero']);

test('the SNMP item form loads an existing item', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['edit-existing']);
	expect($result['hidden']['id'])->toBe('3')
		->and($result['header'])->toBe('SNMP Options [edit: Lab]')
		->and($result['injected']['bulk_walk_size'])->toBe(40);
});

test('the SNMP item form draws nothing for an SNMP option that does not exist', function (string $mode) use ($probe): void {
	$result = cacti_test_isolated_probe($probe, [$mode]);
	expect($result['hidden'])->toBe([])
		->and($result['header'])->toBe('')
		->and($result['injected'])->toBeNull();
})->with(['edit-missing', 'edit-noid']);
