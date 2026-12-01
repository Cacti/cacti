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

/*
 * #9017: automation rule and action items name a host, template or data
 * query column that is interpolated into the rule SQL. Every save path must
 * require an anchored identifier and refuse the host SNMP credential columns,
 * which would otherwise let a rule match on, or display, SNMP secrets.
 */

namespace AutomationRuleFieldValidationTest;

$root   = dirname(__DIR__, 4);
$source = file_get_contents($root . '/lib/api_automation.php');

foreach (['cacti_automation_is_sensitive_host_field', 'cacti_automation_is_field_identifier'] as $helper) {
	if (preg_match('/function ' . $helper . '\(.*?^}\R/ms', $source, $matches) !== 1) {
		throw new \RuntimeException('Unable to extract ' . $helper . '() from lib/api_automation.php.');
	}

	eval('namespace AutomationRuleFieldValidationTest;' . $matches[0]);
}

/**
 * Returns the source between a save branch marker and the next save branch.
 *
 * @param string $file   Page source.
 * @param string $marker Request variable that selects the save branch.
 *
 * @return string Branch source.
 */
function save_branch(string $file, string $marker) : string {
	$start = strpos($file, "isrv('" . $marker . "')");

	expect($start)->not->toBeFalse();

	$end = strpos($file, '} elseif (isrv(', $start + 1);
	$end = $end === false ? strpos($file, '} else {', $start + 1) : $end;

	return substr($file, $start, $end - $start);
}

test('sensitive host SNMP credential columns are recognised with or without an alias', function () : void {
	foreach (['snmp_community', 'snmp_username', 'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_engine_id'] as $column) {
		expect(cacti_automation_is_sensitive_host_field($column))->toBeTrue()
			->and(cacti_automation_is_sensitive_host_field('h.' . $column))->toBeTrue()
			->and(cacti_automation_is_sensitive_host_field(' HT.' . strtoupper($column) . ' '))->toBeTrue();
	}

	expect(cacti_automation_is_sensitive_host_field('h.description'))->toBeFalse()
		->and(cacti_automation_is_sensitive_host_field('snmp_version'))->toBeFalse()
		->and(cacti_automation_is_sensitive_host_field(''))->toBeFalse()
		->and(cacti_automation_is_sensitive_host_field(null))->toBeFalse();
});

test('field identifiers allow only a known alias prefix and a plain column name', function () : void {
	foreach (['description', 'h.hostname', 'ht.name', 'gt.name', 'gl.snmp_index', 'gtg.title_cache', 'ifName'] as $field) {
		expect(cacti_automation_is_field_identifier($field))->toBeTrue();
	}

	foreach (['', 'h.', 'x.description', 'h.h.description', "description' OR 1=1 -- ", 'description)', 'h.desc ription', "ifName\n"] as $field) {
		expect(cacti_automation_is_field_identifier($field))->toBeFalse();
	}
});

test('every automation rule item save path validates the field name', function () use ($root) : void {
	$graph = file_get_contents($root . '/automation_graph_rules.php');
	$tree  = file_get_contents($root . '/automation_tree_rules.php');

	$branches = [
		save_branch($graph, 'save_component_automation_graph_rule_item'),
		save_branch($graph, 'save_component_automation_match_item'),
		save_branch($tree, 'save_component_automation_match_item'),
		save_branch($tree, 'save_component_automation_tree_rule_item'),
	];

	foreach ($branches as $branch) {
		expect($branch)->toContain('cacti_automation_is_field_identifier($save[\'field\'])')
			->and($branch)->toContain('cacti_automation_is_sensitive_host_field($save[\'field\'])')
			->and($branch)->not->toContain('db_qstr($field_name)');
	}
});
