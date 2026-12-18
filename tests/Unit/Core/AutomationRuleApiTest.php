<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 |                                                                         |
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 |                                                                         |
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/lib/AutomationRuleApi.php';

function buildAutomationStore(array $overrides = []) : array {
	return array_merge([
		'getLinkedRuleIds'   => static fn () : array => [],
		'findQueryByHash'    => static fn () : int => 10,
		'findVariantByHash'  => static fn () : int => 20,
		'hasTemplateQuery'   => static fn () : bool => true,
		'findExistingRules'  => static fn () : array => [],
		'getMatchItems'      => static fn () : array => [],
		'getCriteriaItems'   => static fn () : array => [],
		'acquireLock'        => static fn () : bool => true,
		'releaseLock'        => static function () : void {
		},
		'checkTransactional' => static fn () : bool => true,
		'beginTransaction'   => static fn () : bool => true,
		'commit'             => static fn () : bool => true,
		'rollback'           => static function () : void {
		},
		'insertRule'         => static fn () : int => 101,
		'insertMatchItem'    => static fn () : bool => true,
		'insertCriteriaItem' => static fn () : bool => true,
	], $overrides);
}

test('AutomationRuleApi::plan distinguishes keep, add, conflicts, and missing associations', function () {
	$rules = [
		['graph_type' => 'CPU', 'query_hash' => 'q1', 'variant_hash' => 'v1', 'field' => 'hrProcessorLoad', 'matches' => '1'],
		['graph_type' => 'Mem', 'query_hash' => 'q2', 'variant_hash' => 'v2'],
	];

	$store = buildAutomationStore([
		'findQueryByHash'   => static fn (string $h) : int => $h === 'q1' ? 10 : 11,
		'findExistingRules' => static fn (int $q) : array => $q === 10
			? [['id' => 5, 'snmp_query_id' => 10, 'graph_type_id' => 20, 'enabled' => 'on']]
			: [],
		'getMatchItems'    => static fn () : array => [['sequence' => '1', 'operation' => '0', 'field' => 'h.host_template_id', 'operator' => (string) AUTOMATION_OP_MATCHES, 'pattern' => '7']],
		'getCriteriaItems' => static fn () : array => [['sequence' => '1', 'operation' => '0', 'field' => 'hrProcessorLoad', 'operator' => (string) AUTOMATION_OP_MATCHES, 'pattern' => '1']],
	]);

	$plan = AutomationRuleApi::plan($rules, 7, $store);
	expect($plan['ok'])->toBeTrue()
		->and($plan['keep'])->toHaveCount(1)
		->and($plan['add'])->toHaveCount(1);

	$conflictStore = buildAutomationStore([
		'findExistingRules' => static fn () : array => [['id' => 9, 'snmp_query_id' => 10, 'graph_type_id' => 20, 'enabled' => 'off']],
	]);
	expect(AutomationRuleApi::plan($rules, 7, $conflictStore)['ok'])->toBeFalse();

	$linkedStore = buildAutomationStore([
		'getLinkedRuleIds' => static fn () : array => [99],
	]);
	expect(AutomationRuleApi::plan($rules, 7, $linkedStore)['ok'])->toBeFalse();

	expect(AutomationRuleApi::plan([], 0, $store)['ok'])->toBeFalse();
	expect(AutomationRuleApi::plan([['graph_type' => '']], 7, $store)['ok'])->toBeFalse();
	expect(AutomationRuleApi::plan($rules, 7, buildAutomationStore(['findQueryByHash' => static fn () : int => 0]))['ok'])->toBeFalse();
	expect(AutomationRuleApi::plan($rules, 7, buildAutomationStore(['hasTemplateQuery' => static fn () : bool => false]))['ok'])->toBeFalse();
});

test('AutomationRuleApi::apply inserts rules transactionally and rolls back + unlocks on failure', function () {
	$rules = [
		['graph_type' => 'CPU', 'query_hash' => 'q1', 'variant_hash' => 'v1', 'field' => 'f', 'matches' => '1'],
	];

	$events = [];
	$ok     = AutomationRuleApi::apply($rules, 7, buildAutomationStore([
		'releaseLock' => static function () use (&$events) : void {
			$events[] = 'unlock';
		},
	]));
	expect($ok['ok'])->toBeTrue()
		->and($ok['added'])->toBe(1)
		->and($events)->toBe(['unlock']);

	expect(AutomationRuleApi::apply([], 7, buildAutomationStore())['ok'])->toBeFalse();
	expect(AutomationRuleApi::apply($rules, 7, buildAutomationStore(['acquireLock' => static fn () : bool => false]))['ok'])->toBeFalse();
	expect(AutomationRuleApi::apply($rules, 7, buildAutomationStore(['checkTransactional' => static fn () : bool => false]))['ok'])->toBeFalse();
	expect(AutomationRuleApi::apply($rules, 7, buildAutomationStore(['beginTransaction' => static fn () : bool => false]))['ok'])->toBeFalse();

	$events     = [];
	$failInsert = AutomationRuleApi::apply($rules, 7, buildAutomationStore([
		'insertCriteriaItem' => static fn () : bool => false,
		'rollback'           => static function () use (&$events) : void {
			$events[] = 'rollback';
		},
		'releaseLock'        => static function () use (&$events) : void {
			$events[] = 'unlock';
		},
	]));
	expect($failInsert['ok'])->toBeFalse()
		->and($events)->toBe(['rollback', 'unlock']);

	expect(AutomationRuleApi::apply($rules, 7, buildAutomationStore(['insertRule' => static fn () : int => 0]))['ok'])->toBeFalse();
	expect(AutomationRuleApi::apply($rules, 7, buildAutomationStore(['commit' => static fn () : bool => false]))['ok'])->toBeFalse();
});

test('AutomationRuleApi::plan matches the host template and criteria exactly', function () {
	$plan = AutomationRuleApi::plan([['graph_type' => 'CPU', 'query_hash' => 'q1', 'variant_hash' => 'v1', 'field' => 'f', 'matches' => '6']], 5, buildAutomationStore());

	// Contains would also select templates 15, 25 and 50.
	expect($plan['add'][0]['device']['operator'])->toBe((string) AUTOMATION_OP_MATCHES)
		->and($plan['add'][0]['criteria'][0]['operator'])->toBe((string) AUTOMATION_OP_MATCHES);
});

test('AutomationRuleApi::apply keeps a rule that another run added before the lock was granted', function () {
	$rows  = [];
	$match = [['sequence' => '1', 'operation' => '0', 'field' => 'h.host_template_id', 'operator' => (string) AUTOMATION_OP_MATCHES, 'pattern' => '7']];

	$result = AutomationRuleApi::apply([['graph_type' => 'CPU', 'query_hash' => 'q1', 'variant_hash' => 'v1']], 7, buildAutomationStore([
		'findExistingRules' => static function () use (&$rows) : array {
			return $rows;
		},
		'getMatchItems' => static fn () : array => $match,
		'acquireLock'   => static function () use (&$rows) : bool {
			$rows[] = ['id' => 5, 'snmp_query_id' => 10, 'graph_type_id' => 20, 'enabled' => 'on'];

			return true;
		},
	]));

	expect($result['ok'])->toBeTrue()
		->and($result['added'])->toBe(0)
		->and($result['kept'])->toBe(1);
});
