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
 * The automation rule item editor takes the rule id and rule type from the request.
 * An unknown rule type or a rule that does not exist used to leave the item table
 * unset and run a malformed sequence query. tests/fixtures/Core/GlobalItemEditProbe.php
 * runs the unchanged global_item_edit().
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function automation_rule_item_edit(int $rule_id, int $rule_type) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/GlobalItemEditProbe.php',
		array(json_encode(array('rule_id' => $rule_id, 'rule_type' => $rule_type))));
}

test('a new item of an existing rule reads the rule once and gets its sequence from the item table of the rule type', function (int $rule_id, int $rule_type, string $sequence) {
	expect(automation_rule_item_edit($rule_id, $rule_type))->toBe(array('result' => true, 'sequence' => $sequence, 'rule_reads' => 1, 'warnings' => array()));
})->with(array(
	'graph match' => array(5, 1, 'automation_match_rule_items WHERE rule_id=5 AND rule_type=1'),
	'graph action' => array(5, 2, 'automation_graph_rule_items WHERE rule_id=5'),
	'tree match' => array(6, 3, 'automation_match_rule_items WHERE rule_id=6 AND rule_type=3'),
	'tree action' => array(6, 4, 'automation_tree_rule_items WHERE rule_id=6'),
));

test('an unknown rule type or a missing rule draws no editor and runs no query', function (int $rule_id, int $rule_type) {
	expect(automation_rule_item_edit($rule_id, $rule_type))->toMatchArray(array('result' => false, 'sequence' => null, 'warnings' => array()));
})->with(array(
	'negative type' => array(5, -1),
	'unknown type' => array(5, 9),
	'missing graph rule' => array(404, 1),
	'missing tree rule' => array(404, 4),
	'graph rule as a tree rule' => array(5, 3),
));
