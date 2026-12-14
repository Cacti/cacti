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

function user_setting_defaults_probe(array $scenario) {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/UserSettingDefaultsProbe.php', array(json_encode($scenario)));
}

test('the tree page uses the declared tree widths when the user has none', function () {
	$result = graph_view_action_probe(array('action' => 'tree', 'views' => array('show_tree'),
		'declared' => array('min_tree_width' => '170', 'max_tree_width' => '320')));

	expect($result['output'])->toContain('minTreeWidth = 170;')
		->and($result['output'])->toContain('maxTreeWidth = 320;');
});

test('the preview uses the defaults the profile shows when the user has none', function () {
	$defaults = user_setting_defaults_probe(array('mode' => 'preview'));
	$stored   = user_setting_defaults_probe(array('mode' => 'preview', 'stored' => array('preview_graphs_per_page' => '8', 'thumbnail_section_preview' => '')));

	expect($defaults)->toBe(array('graphs' => 20, 'thumbnails' => 'true'))
		->and($stored)->toBe(array('graphs' => 8, 'thumbnails' => 'false'));
});

test('the zoom reads the user\'s Allow Graph to extend to Future choice', function () {
	$default = user_setting_defaults_probe(array('mode' => 'future'));
	$off     = user_setting_defaults_probe(array('mode' => 'future', 'stored' => array('allow_graph_dates_in_future' => '')));

	expect($default)->toBe(array('lib/html_graph.php' => 'on', 'lib/html_tree.php' => 'on'))
		->and($off)->toBe(array('lib/html_graph.php' => '', 'lib/html_tree.php' => ''));
});

test('every graph of the preview without thumbnails closes its wrapper div', function () {
	$markup = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/GraphAreaProbe.php')['markup'];

	expect(substr_count($markup, '<div'))->toBe(4)
		->and(substr_count($markup, '</div>'))->toBe(4);
});
