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
 * The graph pages read and save the user's graph preferences. The probe runs
 * the unchanged action blocks of graph_view.php.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function graph_view_action_probe(array $scenario) {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/GraphViewActionProbe.php', array(json_encode($scenario)));
}

test('the graph filter Save stores the thumbnail choice of the preview and the tree', function () {
	$preview = graph_view_action_probe(array('action' => 'save', 'views' => array('graph_settings'),
		'request' => array('section' => 'preview', 'thumbnails' => 'true', 'columns' => '3', 'graphs' => '20')));
	$tree    = graph_view_action_probe(array('action' => 'save', 'views' => array('graph_settings'),
		'request' => array('section' => 'tree', 'thumbnails' => 'false')));

	expect($preview['error'])->toBe('')
		->and($preview['saved'])->toBe(array('num_columns' => '3', 'preview_graphs_per_page' => '20', 'thumbnail_section_preview' => 'on'))
		->and($tree['error'])->toBe('')
		->and($tree['saved'])->toBe(array('thumbnail_section_tree_2' => ''));
});

test('the graph filter Save still refuses a thumbnail value that is not true or false', function () {
	$result = graph_view_action_probe(array('action' => 'save', 'views' => array('graph_settings'),
		'request' => array('section' => 'preview', 'thumbnails' => 'truex')));

	expect($result['error'])->toBe('thumbnails')
		->and($result['saved'])->toBe(array());
});

function tree_navigation_probe(array $scenario) {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/TreeNavigationProbe.php', array(json_encode($scenario)));
}

test('the Default Tree opens when there is no tree history', function () {
	$result = tree_navigation_probe(array('settings' => array('default_tree_id' => '5'), 'allowed' => array(5)));

	expect($result['nodes'])->toBe("var nodes = [];if (localStorage.getItem('graph_tree_history') === null) { nodes = ['tree_anchor-5_anchor']; }");
});

test('no tree is opened without a Default Tree the user may see', function () {
	$unset  = tree_navigation_probe(array('settings' => array('default_tree_id' => '0'), 'allowed' => array(5)));
	$denied = tree_navigation_probe(array('settings' => array('default_tree_id' => '5'), 'allowed' => array(1)));
	$linked = tree_navigation_probe(array('settings' => array('default_tree_id' => '5'), 'allowed' => array(5), 'request' => array('hyper' => 'true')));

	expect($unset['nodes'])->toBe('var nodes = [];')
		->and($denied['nodes'])->toBe('var nodes = [];')
		->and($linked['nodes'])->toBe('var nodes = ["tree_anchor-2_anchor"];');
});

test('the tree page tells a user without Tree View rights so', function () {
	$denied  = graph_view_action_probe(array('action' => 'tree', 'views' => array('show_preview')));
	$allowed = graph_view_action_probe(array('action' => 'tree', 'views' => array('show_tree')));

	expect($denied['output'])->toContain('YOU DO NOT HAVE RIGHTS FOR TREE VIEW')
		->and($denied['output'])->not->toContain('[header]')
		->and($allowed['output'])->toStartWith('[header]')
		->and($allowed['output'])->not->toContain('YOU DO NOT HAVE RIGHTS');
});
