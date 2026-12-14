<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

$managersSource = file_get_contents(__DIR__ . '/../../../../managers.php');

test('snmp notification fallback output is html escaped', function () use ($managersSource) {
	expect($managersSource)->toContain("print '<td>' . html_escape(\$item['notification']) . '</td>';");
});

test('both confirmation forms read the action as a number', function () use ($managersSource) {
	expect(substr_count($managersSource, "name='drp_action' value='\" . get_filter_request_var('drp_action') . \"'>"))->toBe(2)
		->and($managersSource)->not->toMatch("/value='\" \. get_(?:nfilter_)?request_var\('drp_action'\)/");
});

require_once __DIR__ . '/../../../Helpers/IsolatedProbe.php';

test('notification confirmation posts back plain selections unchanged', function () {
	$verdict = cacti_test_isolated_probe(__DIR__ . '/../../../fixtures/Core/ManagersNotificationConfirmationProbe.php', array('plain'));

	expect($verdict['refused'])->toBeNull()
		->and($verdict['inputs'])->toBe(1)
		->and($verdict['action'])->toBe('2')
		->and($verdict['value'])->toBe(serialize(array('IF-MIB' => array('linkDown' => 1, 'linkUp' => 1))));
});

test('notification confirmation keeps quoted names inside the hidden input', function () {
	$verdict = cacti_test_isolated_probe(__DIR__ . '/../../../fixtures/Core/ManagersNotificationConfirmationProbe.php', array('quoted'));

	expect($verdict['inputs'])->toBe(1)
		->and($verdict['elements'])->toBe(0)
		->and($verdict['value'])->toBe($verdict['expected']);
});

test('notification confirmation refuses an action that is not a number', function () {
	$verdict = cacti_test_isolated_probe(__DIR__ . '/../../../fixtures/Core/ManagersNotificationConfirmationProbe.php', array('action-quoted'));

	expect($verdict['refused'])->toBe('drp_action')
		->and($verdict['inputs'])->toBe(0)
		->and($verdict['action'])->toBeNull()
		->and($verdict['event_attributes'])->toBe(0);
});
