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
require_once dirname(__DIR__, 4) . '/lib/api_automation_aggregate.php';

it('keeps aggregate automation disabled by default', function () {
	expect(automation_aggregate_settings([]))->toMatchArray([
		'automation_enabled'          => '', 'automation_pattern' => '', 'automation_max_members' => 1000,
		'automation_host_template_id' => 0,
	]);
});

it('accepts delimited PCRE data source patterns and valid member limits', function () {
	$settings = automation_aggregate_settings([
		'automation_enabled'          => 'on', 'automation_pattern' => '/QoS.*(Gold|Silver)/i',
		'automation_host_template_id' => '4', 'automation_max_members' => '5000',
	]);
	expect($settings['automation_host_template_id'])->toBe(4)
		->and($settings['automation_max_members'])->toBe(5000)
		->and(preg_match($settings['automation_pattern'], 'router QoS Gold'))->toBe(1);
});

it('rejects invalid aggregate automation settings', function (array $settings) {
	expect(fn () => automation_aggregate_settings($settings))->toThrow(InvalidArgumentException::class);
})->with([
	'empty enabled pattern' => [['automation_enabled' => 'on']],
	'malformed pattern'     => [['automation_pattern' => '/[/']],
	'undelimited pattern'   => [['automation_pattern' => 'QoS']],
	'array pattern'         => [['automation_pattern' => ['QoS']]],
	'array title'           => [['automation_title' => ['bad']]],
	'empty title'           => [['automation_title' => '']],
	'oversized pattern'     => [['automation_pattern' => '/' . str_repeat('x', 511) . '/']],
	'oversized title'       => [['automation_title' => str_repeat('x', 256)]],
	'negative template'     => [['automation_host_template_id' => -1]],
	'invalid template'      => [['automation_host_template_id' => '4 OR 1=1']],
	'zero members'          => [['automation_max_members' => 0]],
	'too many members'      => [['automation_max_members' => 5001]],
]);

it('expands aggregate titles without interpreting replacement values twice', function () {
	$rule = ['automation_title' => '|host_description| / |host_hostname| / |host_id| / |aggregate_template_name|', 'name' => 'QoS'];
	$host = ['description' => 'Router |host_id|', 'hostname' => 'router.example', 'id' => 42];
	expect(automation_aggregate_title($rule, $host))->toBe('Router |host_id| / router.example / 42 / QoS');
});

it('bounds generated aggregate titles without splitting UTF-8 characters', function () {
	$title = automation_aggregate_title(['automation_title' => '|host_description|', 'name' => 'QoS'],
		['id' => 1, 'hostname' => 'router', 'description' => str_repeat('é', 200)]);
	expect(strlen($title))->toBeLessThanOrEqual(255)->and(mb_check_encoding($title, 'UTF-8'))->toBeTrue();
});

it('drops automation ownership when its template or aggregate graph is removed', function () {
	$root = dirname(__DIR__, 4);

	expect(file_get_contents($root . '/aggregate_templates.php'))
		->toContain("DELETE FROM automation_aggregate_graphs WHERE ' . array_to_sql_or(\$selected_items, 'aggregate_template_id')");
	expect(substr_count(file_get_contents($root . '/lib/aggregate.php'), 'DELETE FROM automation_aggregate_graphs'))->toBe(2);
});

it('drops automation ownership when its device is removed', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/api_device.php');
	$single = substr($source, strpos($source, 'function api_device_remove('), strpos($source, 'function api_device_purge_from_remote(') - strpos($source, 'function api_device_remove('));
	$batch  = substr($source, strpos($source, 'function api_device_remove_multi('));

	expect($single)->toContain("'DELETE FROM automation_aggregate_graphs WHERE host_id = ?', [\$device_id]")
		->and($batch)->toContain('"DELETE FROM automation_aggregate_graphs WHERE host_id IN ($device_in)", $device_params');
});

it('reconciles automated aggregates after every data query reindex', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/data_query.php');

	// Each reindex path that runs graph automation must also reconcile aggregates for the device.
	expect(preg_match_all('/automation_execute_data_query\(\$host_id, \$snmp_query_id\);\s+automation_reconcile_device_aggregates\(\$host_id\);/', $source))
		->toBe(substr_count($source, 'automation_execute_data_query('))
		->and(substr_count($source, 'automation_execute_data_query('))->toBe(3);
});

it('bounds runaway aggregate patterns and restores caller PCRE settings', function () {
	$backtrack = ini_get('pcre.backtrack_limit');
	$recursion = ini_get('pcre.recursion_limit');

	try {
		ini_set('pcre.backtrack_limit', '1000000');
		ini_set('pcre.recursion_limit', '100000');
		$subject = str_repeat('a', 15) . '!';
		expect(preg_match('/(*LIMIT_MATCH=999999)^(a+)+$/', $subject))->toBe(0);

		// The lower match limit must win even if the pattern requests more.
		expect(automation_aggregate_match('/(*LIMIT_MATCH=999999)^(a+)+$/', $subject))->toBeFalse()
			->and(preg_last_error())->toBe(PREG_BACKTRACK_LIMIT_ERROR)
			->and(ini_get('pcre.backtrack_limit'))->toBe('1000000')
			->and(ini_get('pcre.recursion_limit'))->toBe('100000');
		expect(automation_aggregate_match('/[/', 'valid'))->toBeFalse()
			->and(ini_get('pcre.backtrack_limit'))->toBe('1000000');
		expect(automation_aggregate_match('/^valid$/', 'valid'))->toBe(1);
	} finally {
		ini_set('pcre.backtrack_limit', $backtrack);
		ini_set('pcre.recursion_limit', $recursion);
	}
});

it('preserves PCRE delimiters and modifiers for aggregate matches', function (string $pattern) {
	expect(automation_aggregate_match($pattern, 'router QoS Gold'))->toBe(1)
		->and(automation_aggregate_match($pattern, 'unrelated'))->toBe(0);
})->with(['/qos.*gold/i', '#qos.*gold#i', '{qos.*gold}i', '*qos.+gold*i']);

it('preserves stricter caller limits', function () {
	$previous = ini_set('pcre.backtrack_limit', '5');

	try {
		expect(automation_aggregate_match('/^(a+)+$/', str_repeat('a', 20) . '!'))->toBeFalse()
			->and(ini_get('pcre.backtrack_limit'))->toBe('5');
	} finally {
		ini_set('pcre.backtrack_limit', $previous);
	}
});

it('leaves a managed aggregate alone once template propagation is turned off', function () {
	require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AggregateAutomationDetachProbe.php');

	expect($result['states'])->toBe(['created', 'unchanged', 'updated', 'detached', 'detached'])
		->and($result['builds'])->toBe([500, 500])
		->and($result['aggregates'])->toBe(1)
		->and($result['mapping'])->toBe([['local_graph_id' => 500]]);
});

it('selects the graph rules of a data query with SQL that ANSI_QUOTES accepts', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/api_automation.php');

	expect(preg_match('/^function automation_execute_data_query\(.*?^}$/ms', $source, $function))->toBe(1);

	// with ANSI_QUOTES, "on" names a column, and no rule would be found
	expect($function[0])->toContain("agr.enabled = 'on'")
		->and($function[0])->not->toMatch('/enabled\s*=\s*"/');
});
