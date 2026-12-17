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
 * A report item may use only the graphs, devices, graph templates and trees
 * the user may view, and the report pages name no other: not in the item
 * list, the item form or the classic theme's full lists.
 * tests/fixtures/Core/ReportItemPermissionsProbe.php runs the unchanged code.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function report_item_probe(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/ReportItemPermissionsProbe.php', array(json_encode($scenario)));
}

function report_item_save(array $request, array $offered = array()) : array {
	return report_item_probe(array('mode' => 'save', 'offered' => $offered, 'request' => $request + array(
		'save_component_report_item' => '1',
		'report_id'                  => '3',
		'id'                         => '0',
		'item_type'                  => '1',
		'local_graph_id'             => '7',
		'tree_id'                    => '4',
		'host_id'                    => '-1',
		'graph_template_id'          => '-1',
	)));
}

test('a report item is saved only with objects the user may view', function (array $request, array $errors) {
	$result = report_item_save($request);

	expect($result['errors'])->toBe($errors)
		->and($result['saved'] === null)->toBe($errors !== array());
})->with(array(
	'allowed graph'          => array(array(), array()),
	'denied graph'           => array(array('local_graph_id' => '1'), array('local_graph_id')),
	'denied graph, zero padded type' => array(array('item_type' => '01', 'local_graph_id' => '1'), array('local_graph_id')),
	'allowed device'         => array(array('item_type' => '5', 'local_graph_id' => '0', 'host_id' => '2'), array()),
	'denied device'          => array(array('item_type' => '5', 'local_graph_id' => '0', 'host_id' => '65'), array('host_id')),
	'device with a denied graph template filter' => array(array('item_type' => '5', 'local_graph_id' => '0', 'host_id' => '2', 'graph_template_id' => '9'), array()),
	'allowed graph of a denied device and graph template' => array(array('host_id' => '65', 'graph_template_id' => '9', 'tree_id' => '1', 'branch_id' => '7'), array()),
	'denied tree'            => array(array('item_type' => '3', 'local_graph_id' => '0', 'tree_id' => '1'), array('tree_id')),
	'visible branch'         => array(array('item_type' => '3', 'local_graph_id' => '0', 'branch_id' => '5'), array()),
	'hidden branch'          => array(array('item_type' => '3', 'local_graph_id' => '0', 'branch_id' => '6'), array('branch_id')),
	'denied tree branch'     => array(array('item_type' => '3', 'local_graph_id' => '0', 'branch_id' => '7'), array('branch_id')),
	'other tree branch'      => array(array('item_type' => '3', 'local_graph_id' => '0', 'branch_id' => '10'), array('branch_id')),
));

/* Branch 6 is not in the tree view, as an empty branch is not; get_allowed_branches() still offers it to an unrestricted user. */
test('a branch that only the branch list offers is saved', function (array $request, array $offered, array $errors) {
	$result = report_item_save(array('item_type' => '3', 'local_graph_id' => '0') + $request, $offered);

	expect($result['errors'])->toBe($errors)
		->and($result['saved'] === null)->toBe($errors !== array());
})->with(array(
	'offered'          => array(array('branch_id' => '6'), array(4, 6), array()),
	'not offered'      => array(array('branch_id' => '6'), array(), array('branch_id')),
	'another offered'  => array(array('branch_id' => '6'), array(4, 5), array('branch_id')),
	'of another tree'  => array(array('branch_id' => '10'), array(4, 10), array('branch_id')),
	'a deleted branch' => array(array('branch_id' => '98'), array(4, 98), array('branch_id')),
));

test('the item list shows Restricted for objects the user may not view', function () {
	$output = report_item_probe(array('mode' => 'list', 'items' => array(
		array('id' => 1, 'sequence' => 1, 'item_type' => 1, 'local_graph_id' => 1, 'host_id' => 0, 'graph_template_id' => 0, 'tree_id' => 0, 'branch_id' => 0, 'graph_name_regexp' => '', 'tree_cascade' => '', 'timespan' => 0, 'align' => 0, 'font_size' => 0),
		array('id' => 2, 'sequence' => 2, 'item_type' => 5, 'local_graph_id' => 0, 'host_id' => 65, 'graph_template_id' => 9, 'tree_id' => 0, 'branch_id' => 0, 'graph_name_regexp' => '', 'tree_cascade' => '', 'timespan' => 0, 'align' => 0, 'font_size' => 0),
		array('id' => 3, 'sequence' => 3, 'item_type' => 3, 'local_graph_id' => 0, 'host_id' => 0, 'graph_template_id' => 0, 'tree_id' => 1, 'branch_id' => 5, 'graph_name_regexp' => '', 'tree_cascade' => '', 'timespan' => 0, 'align' => 0, 'font_size' => 0),
		array('id' => 4, 'sequence' => 4, 'item_type' => 1, 'local_graph_id' => 7, 'host_id' => 0, 'graph_template_id' => 0, 'tree_id' => 0, 'branch_id' => 0, 'graph_name_regexp' => '', 'tree_cascade' => '', 'timespan' => 0, 'align' => 0, 'font_size' => 0),
		array('id' => 5, 'sequence' => 5, 'item_type' => 3, 'local_graph_id' => 0, 'host_id' => 0, 'graph_template_id' => 0, 'tree_id' => 4, 'branch_id' => 5, 'graph_name_regexp' => '', 'tree_cascade' => '', 'timespan' => 0, 'align' => 0, 'font_size' => 0),
		array('id' => 6, 'sequence' => 6, 'item_type' => 3, 'local_graph_id' => 0, 'host_id' => 0, 'graph_template_id' => 0, 'tree_id' => 4, 'branch_id' => 6, 'graph_name_regexp' => '', 'tree_cascade' => '', 'timespan' => 0, 'align' => 0, 'font_size' => 0),
		array('id' => 7, 'sequence' => 7, 'item_type' => 3, 'local_graph_id' => 0, 'host_id' => 0, 'graph_template_id' => 0, 'tree_id' => 4, 'branch_id' => 7, 'graph_name_regexp' => '', 'tree_cascade' => '', 'timespan' => 0, 'align' => 0, 'font_size' => 0),
		array('id' => 8, 'sequence' => 8, 'item_type' => 3, 'local_graph_id' => 0, 'host_id' => 0, 'graph_template_id' => 0, 'tree_id' => 4, 'branch_id' => 10, 'graph_name_regexp' => '', 'tree_cascade' => '', 'timespan' => 0, 'align' => 0, 'font_size' => 0),
	)))['result'];

	expect($output)->toContain('Graph: Restricted')
		->and($output)->toContain('Device: Restricted, Graph Template: Restricted')
		->and($output)->toContain('Tree: Restricted, Branch: Restricted</td>')
		->and($output)->toContain('Graph: valma01 - Polling Time')
		->and($output)->toContain('Tree: r3p_tree, Branch: Branch')
		->and(substr_count($output, 'Tree: r3p_tree, Branch: Restricted'))->toBe(3)
		->and($output)->not->toContain('Secret Branch')
		->and($output)->not->toContain('Local Linux')
		->and($output)->not->toContain('ascender')
		->and($output)->not->toContain('Secret Template')
		->and($output)->not->toContain('Default Tree');
});

test('the item list shows Deleted for objects that are gone', function () {
	$output = report_item_probe(array('mode' => 'list', 'items' => array(
		array('id' => 1, 'sequence' => 1, 'item_type' => 1, 'local_graph_id' => 99, 'host_id' => 0, 'graph_template_id' => 0, 'tree_id' => 0, 'branch_id' => 0, 'graph_name_regexp' => '', 'tree_cascade' => '', 'timespan' => 0, 'align' => 0, 'font_size' => 0),
		array('id' => 2, 'sequence' => 2, 'item_type' => 5, 'local_graph_id' => 0, 'host_id' => 99, 'graph_template_id' => 98, 'tree_id' => 0, 'branch_id' => 0, 'graph_name_regexp' => '', 'tree_cascade' => '', 'timespan' => 0, 'align' => 0, 'font_size' => 0),
		array('id' => 3, 'sequence' => 3, 'item_type' => 3, 'local_graph_id' => 0, 'host_id' => 0, 'graph_template_id' => 0, 'tree_id' => 99, 'branch_id' => 98, 'graph_name_regexp' => '', 'tree_cascade' => '', 'timespan' => 0, 'align' => 0, 'font_size' => 0),
		array('id' => 4, 'sequence' => 4, 'item_type' => 3, 'local_graph_id' => 0, 'host_id' => 0, 'graph_template_id' => 0, 'tree_id' => 4, 'branch_id' => 98, 'graph_name_regexp' => '', 'tree_cascade' => '', 'timespan' => 0, 'align' => 0, 'font_size' => 0),
	)))['result'];

	expect($output)->toContain('Graph: Deleted')
		->and($output)->toContain('Device: Deleted, Graph Template: Deleted')
		->and($output)->toContain('Tree: Deleted, Branch: Deleted')
		->and($output)->toContain('Tree: r3p_tree, Branch: Deleted')
		->and($output)->not->toContain('Restricted');
});

test('the item form keeps the saved tree and branch', function (array $item, array $trees, array $branches) {
	expect(report_item_probe(array('mode' => 'keep', 'item' => $item + array('id' => 1, 'item_type' => 3)))['result'])
		->toBe(array(array(4 => 'r3p_tree') + $trees, array(5 => 'Branch') + $branches));
})->with(array(
	'both in the lists'   => array(array('tree_id' => 4, 'branch_id' => 5), array(), array()),
	'the whole tree'      => array(array('tree_id' => 4, 'branch_id' => 0), array(), array()),
	'a restricted branch' => array(array('tree_id' => 4, 'branch_id' => 6), array(), array(6 => 'Restricted')),
	'a deleted branch'    => array(array('tree_id' => 4, 'branch_id' => 98), array(), array(98 => 'Deleted')),
	'a restricted tree'   => array(array('tree_id' => 1, 'branch_id' => 7), array(1 => 'Restricted'), array(7 => 'Restricted')),
	'a deleted tree'      => array(array('tree_id' => 99, 'branch_id' => 98), array(99 => 'Deleted'), array(98 => 'Deleted')),
	'a new item'          => array(array('id' => 0, 'tree_id' => 1, 'branch_id' => 7), array(), array()),
	'an item of a graph'  => array(array('item_type' => 1, 'tree_id' => 1, 'branch_id' => 7), array(), array()),
));

test('the branch list of another tree is sent with the item form', function (int $tree_id, array $options) {
	$dom = new DOMDocument();
	$dom->loadHTML(report_item_probe(array('mode' => 'reload', 'tree_id' => $tree_id))['result']);

	$select = $dom->getElementsByTagName('select')->item(0);
	$found  = array();

	foreach ($select->getElementsByTagName('option') as $option) {
		$found[$option->getAttribute('value')] = $option->textContent;
	}

	/* a browser sends a field only when it has a name */
	expect($select->getAttribute('name'))->toBe('branch_id')
		->and($select->getAttribute('id'))->toBe('branch_id')
		->and($found)->toBe($options);
})->with(array(
	'one tree'              => array(4, array(0 => 'All', 5 => 'Branch')),
	'a tree without branch' => array(3, array(0 => 'All')),
	'no tree'               => array(0, array(0 => 'All', 5 => 'Branch', 10 => 'Other Branch')),
));

test('the item form names only objects the user may view', function () {
	expect(report_item_probe(array('mode' => 'prefill', 'item' => array('host_id' => 65, 'graph_template_id' => 9, 'local_graph_id' => 1)))['result'])
		->toBe(array('Restricted', 'Restricted', 'Restricted'))
		->and(report_item_probe(array('mode' => 'prefill', 'item' => array('host_id' => 2, 'graph_template_id' => 3, 'local_graph_id' => 7)))['result'])
		->toBe(array('valma01', 'Polling Time', 'valma01 - Polling Time'));
});

test('the classic theme lists only the devices, graph templates and graphs the user may view', function () {
	expect(report_item_probe(array('mode' => 'choices', 'theme' => 'classic'))['result'])->toBe(array(
		'host_id'           => 'SELECT id, description as name FROM host WHERE id IN (-1,2) ORDER BY name',
		'graph_template_id' => 'SELECT id, name FROM graph_templates WHERE id IN (-1,3) ORDER BY name',
		'local_graph_id'    => 'SELECT local_graph_id AS id, title_cache AS name FROM graph_templates_graph WHERE local_graph_id IN (-1,7) ORDER BY title_cache',
	))->and(report_item_probe(array('mode' => 'choices'))['result']['host_id'])->toBe('SELECT id, description as name FROM host WHERE id IN (-1) ORDER BY name');
});
