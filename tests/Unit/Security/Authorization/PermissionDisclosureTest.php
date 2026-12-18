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
 * The graph pages must not name a graph, device, tree or tree item the user
 * may not view: not in the page title, the breadcrumb, the Device filter or
 * the tree search. tests/fixtures/Core/PermissionDisclosureProbe.php runs the
 * unchanged code for a user who may view graph 7, device 2 and tree 4.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function permission_disclosure_probe(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/PermissionDisclosureProbe.php', array(json_encode($scenario)));
}

test('graph.php refuses a graph the user may not view before its page header shows the title', function () {
	$denied  = permission_disclosure_probe(array('mode' => 'graph_page', 'request' => array('local_graph_id' => 1)));
	$allowed = permission_disclosure_probe(array('mode' => 'graph_page', 'request' => array('local_graph_id' => 7)));
	$missing = permission_disclosure_probe(array('mode' => 'graph_page', 'request' => array('local_graph_id' => 99)));

	expect($denied)->toMatchArray(array('headers' => array('Location: permission_denied.php'), 'events' => array()))
		->and($allowed)->toMatchArray(array('headers' => array(), 'events' => array('top_graph_header')))
		->and($missing)->toMatchArray(array('headers' => array(), 'events' => array('top_graph_header')));
});

test('the graph page title names only a graph the user may view', function () {
	expect(permission_disclosure_probe(array('mode' => 'nav_graph', 'request' => array('local_graph_id' => 1)))['output'])->toBe('Graph')
		->and(permission_disclosure_probe(array('mode' => 'nav_graph', 'request' => array('local_graph_id' => 7)))['output'])->toBe('Graph title 7');
});

test('the page title names only a tree, branch or device the user may see', function (string $node, string $page, string $title) {
	$action = $page == 'auth_profile.php' ? 'edit' : 'tree';

	expect(permission_disclosure_probe(array('mode' => 'nav_tree', 'page' => $page, 'request' => array('action' => $action, 'node' => $node)))['output'])->toBe($title);
})->with(array(
	'denied tree and device' => array('tbranch-3', 'auth_profile.php', 'User Profile (Edit)  (Leaf)'),
	'denied tree anchor'     => array('tree_anchor-1', 'graph_view.php', 'Tree Mode '),
	'unpublished tree'       => array('tree_anchor-5', 'graph_view.php', 'Tree Mode '),
	'unpublished tree item'  => array('tbranch-50', 'auth_profile.php', 'User Profile (Edit)  (Leaf)'),
	'hidden branch'          => array('tbranch-20', 'graph_view.php', 'Tree Mode  (Leaf)'),
	'allowed device'         => array('tbranch-22', 'graph_view.php', 'Tree Mode r3p_tree (valma01)'),
	'allowed branch'         => array('tbranch-21', 'graph_view.php', 'Tree Mode r3p_tree (Visible branch)'),
	'allowed tree anchor'    => array('tree_anchor-4', 'graph_view.php', 'Tree Mode r3p_tree'),
));

test('without authentication every tree item is visible, as the navigation lists empty branches too', function () {
	expect(permission_disclosure_probe(array('mode' => 'tree_item', 'auth_method' => '0', 'ids' => array(3, 20, 99)))['output'])->toBe(array(
		3  => true,
		20 => true,
		99 => false,
	));
});

test('a tree item is visible by the rules the tree navigation lists it', function () {
	expect(permission_disclosure_probe(array('mode' => 'tree_item', 'ids' => array(3, 20, 21, 22, 26, 30, 31, 99)))['output'])->toBe(array(
		3  => false,
		20 => false,
		21 => true,
		22 => true,
		26 => false,
		30 => true,
		31 => false,
		99 => false,
	));
});

test('the autocomplete Device filter does not name a device the user may not view', function () {
	$denied  = permission_disclosure_probe(array('mode' => 'host_filter', 'request' => array('host_id' => 65)))['output'];
	$allowed = permission_disclosure_probe(array('mode' => 'host_filter', 'request' => array('host_id' => 2)))['output'];

	expect($denied)->not->toContain('ascender')
		->and($denied)->toContain("<option value='-1' selected>Any</option>")
		->and($allowed)->toContain("<option value='2' selected>valma01</option>");
});

test('the tree search matches no device, branch or site the tree hides', function (array $scenario, array $nodes) {
	expect(json_decode(permission_disclosure_probe(array('mode' => 'search', 'request' => array('str' => 'match')) + $scenario)['output'], true))->toBe($nodes);
})->with(array(
	'denied device' => array(
		array('matches' => array(array('id' => 26, 'parent' => 25, 'graph_tree_id' => 4, 'local_graph_id' => 0, 'host_id' => 1, 'site_id' => 0, 'title_match' => 0, 'site_match' => 0))),
		array(),
	),
	'hidden branch' => array(
		array('matches' => array(array('id' => 20, 'parent' => 0, 'graph_tree_id' => 4, 'local_graph_id' => 0, 'host_id' => 0, 'site_id' => 0, 'title_match' => 1, 'site_match' => 0))),
		array(),
	),
	'allowed device' => array(
		array('matches' => array(array('id' => 22, 'parent' => 21, 'graph_tree_id' => 4, 'local_graph_id' => 0, 'host_id' => 2, 'site_id' => 0, 'title_match' => 0, 'site_match' => 0))),
		array('tree_anchor-4', 'tbranch-21'),
	),
	'site by a denied device' => array(
		array('matches' => array(array('id' => 30, 'parent' => 21, 'graph_tree_id' => 4, 'local_graph_id' => 0, 'host_id' => 0, 'site_id' => 1, 'title_match' => 0, 'site_match' => 0))),
		array(),
	),
	'site by an allowed device' => array(
		array('site_devices' => array(array('id' => 2, 'site_id' => 1)), 'matches' => array(array('id' => 30, 'parent' => 21, 'graph_tree_id' => 4, 'local_graph_id' => 0, 'host_id' => 0, 'site_id' => 1, 'title_match' => 0, 'site_match' => 0))),
		array('tree_anchor-4', 'tbranch-21'),
	),
	'site by its name' => array(
		array('matches' => array(array('id' => 30, 'parent' => 21, 'graph_tree_id' => 4, 'local_graph_id' => 0, 'host_id' => 0, 'site_id' => 1, 'title_match' => 0, 'site_match' => 1))),
		array('tree_anchor-4', 'tbranch-21'),
	),
	'branch with an allowed device next to a site' => array(
		array('items' => array(50 => array('parent' => 0, 'title' => 'match'), 51 => array('parent' => 50, 'site_id' => 2), 52 => array('parent' => 50, 'host_id' => 2)),
			'matches' => array(array('id' => 50, 'parent' => 0, 'graph_tree_id' => 4, 'local_graph_id' => 0, 'host_id' => 0, 'site_id' => 0, 'title_match' => 1, 'site_match' => 0))),
		array('tree_anchor-4'),
	),
	'allowed graph' => array(
		array('matches' => array(array('id' => 40, 'parent' => 21, 'graph_tree_id' => 4, 'local_graph_id' => 7, 'host_id' => 0, 'site_id' => 0, 'title_match' => 0, 'site_match' => 0))),
		array('tree_anchor-4', 'tbranch-21'),
	),
	'no tree view' => array(
		array('view' => false, 'matches' => array(array('id' => 22, 'parent' => 21, 'graph_tree_id' => 4, 'local_graph_id' => 0, 'host_id' => 2, 'site_id' => 0, 'title_match' => 0, 'site_match' => 0))),
		array(),
	),
));

test('a site matched by its devices is checked against the devices the user may view', function () {
	$result = permission_disclosure_probe(array('mode' => 'search', 'request' => array('str' => "o'k"),
		'matches' => array(array('id' => 30, 'parent' => 21, 'graph_tree_id' => 4, 'local_graph_id' => 0, 'host_id' => 0, 'site_id' => 1, 'title_match' => 0, 'site_match' => 0))));

	expect($result['device_wheres'])->toContain("h.site_id IN(1) AND (h.description LIKE '%o\\'k%' OR h.hostname LIKE '%o\\'k%')");
});

test('a user who may view every graph and device, or a site without authentication, searches without permission checks', function (array $scenario) {
	$result = permission_disclosure_probe($scenario + array('mode' => 'search', 'request' => array('str' => 'match'),
		'matches' => array(array('id' => 26, 'parent' => 25, 'graph_tree_id' => 4, 'local_graph_id' => 0, 'host_id' => 1, 'site_id' => 0, 'title_match' => 0, 'site_match' => 0))));

	expect(json_decode($result['output'], true))->toBe(array('tree_anchor-4', 'tbranch-25'))
		->and($result['device_wheres'])->toBe(array());
})->with(array(
	'simple permissions' => array(array('simple' => true)),
	'no authentication'  => array(array('auth_method' => '0')),
));

test('the tree search reads permissions once per search, however many devices and nested branches match', function () {
	$search = function (int $count) {
		$items   = array();
		$matches = array();

		// a chain of nested branches below branch 21, each matched, with an allowed device at the bottom
		for ($i = 0; $i < $count; $i++) {
			$items[1000 + $i] = array('parent' => $i == 0 ? 21 : 999 + $i);
			$matches[]        = array('id' => 1000 + $i, 'parent' => $i == 0 ? 21 : 999 + $i, 'graph_tree_id' => 4, 'local_graph_id' => 0, 'host_id' => 0, 'site_id' => 0, 'title_match' => 1, 'site_match' => 0);
			$items[5000 + $i] = array('parent' => 21, 'host_id' => 2);
			$matches[]        = array('id' => 5000 + $i, 'parent' => 21, 'graph_tree_id' => 4, 'local_graph_id' => 0, 'host_id' => 2, 'site_id' => 0, 'title_match' => 0, 'site_match' => 0);
		}

		$items[9000] = array('parent' => 999 + $count, 'host_id' => 2);

		return permission_disclosure_probe(array('mode' => 'search', 'request' => array('str' => 'match'), 'items' => $items, 'matches' => $matches));
	};

	$few  = $search(3);
	$many = $search(150);

	// the tree anchor, branch 21 and every branch of the chain that holds a matched branch
	expect(count(json_decode($many['output'], true)))->toBe(151)
		->and($many['calls'])->toBe($few['calls']);
});

test('the tree pane names no device the user may not view from the request', function () {
	expect(permission_disclosure_probe(array('mode' => 'pane_host', 'request' => array('host_id' => 65)))['output'])->toBe('')
		->and(permission_disclosure_probe(array('mode' => 'pane_host', 'request' => array('host_id' => 2)))['output'])->toBe('valma01');
});

test('the tree pane names no site the user may not view from the request', function () {
	expect(permission_disclosure_probe(array('mode' => 'pane_site', 'request' => array('site_id' => 2)))['output'])->toBe('')
		->and(permission_disclosure_probe(array('mode' => 'pane_site', 'request' => array('site_id' => 1)))['output'])->toBe('Site');
});

test('the tree pane names the branches above a device once, also in a stored parent loop', function () {
	$loop = array(
		70 => array('parent' => 71, 'title' => 'First'),
		71 => array('parent' => 70, 'title' => 'Second'),
		72 => array('parent' => 70, 'host_id' => 2),
	);

	expect(permission_disclosure_probe(array('mode' => 'pane_heading', 'id' => 22))['output'])->toBe(array('Visible branch'))
		->and(permission_disclosure_probe(array('mode' => 'pane_heading', 'id' => 72, 'items' => $loop))['output'])->toBe(array('Second', 'First'));
});

test('graph_view.php tells a user without any graph view so instead of showing a blank page', function () {
	expect(permission_disclosure_probe(array('mode' => 'no_view')))->toMatchArray(array(
		'output' => "<font class='txtErrorTextBox'>YOU DO NOT HAVE RIGHTS FOR ANY GRAPH VIEW</font>",
		'events' => array('top_graph_header', 'bottom_footer'),
	));
});

test('the Location filter lists only locations of devices the user may view', function () {
	$output = permission_disclosure_probe(array('mode' => 'location_filter'))['output'];

	expect($output)->not->toContain('Secret room')
		->and($output)->toContain("<option value='Allowed room'>Allowed room</option>");
});

test('the Location filter of a site lists nothing from a site whose devices the user may not view', function () {
	expect(permission_disclosure_probe(array('mode' => 'location_filter', 'where' => "WHERE site_id = '2'"))['output'])->not->toContain('Secret room')
		->and(permission_disclosure_probe(array('mode' => 'location_filter', 'where' => "WHERE site_id = '1'"))['output'])->toContain('Allowed room');
});

test('a user who may view every device, or a site without authentication, sees every location', function (array $scenario) {
	$result = permission_disclosure_probe($scenario + array('mode' => 'location_filter'));

	expect($result['output'])->toContain('Secret room')
		->and($result['output'])->toContain('Allowed room')
		->and($result['device_wheres'])->toBe(array());
})->with(array(
	'simple permissions' => array(array('simple' => true)),
	'no authentication'  => array(array('auth_method' => '0')),
));

test('a report item offers only the sites holding a device the user may view', function () {
	expect(permission_disclosure_probe(array('mode' => 'report_sites'))['output'])->toBe(array(-1 => 'Any', 0 => 'None', 1 => 'Site'));
});

test('a report item keeps its saved site without naming it when the user may not view it', function () {
	expect(permission_disclosure_probe(array('mode' => 'report_sites', 'site_id' => 2))['output'])->toBe(array(-1 => 'Any', 0 => 'None', 1 => 'Site', 2 => 'Restricted'))
		->and(permission_disclosure_probe(array('mode' => 'report_sites', 'site_id' => 9))['output'])->toBe(array(-1 => 'Any', 0 => 'None', 1 => 'Site', 9 => 'Deleted'));
});

test('a report item offers every site to a user who may view every device', function (array $scenario) {
	expect(permission_disclosure_probe($scenario + array('mode' => 'report_sites'))['output'])->toBe(array(-1 => 'Any', 0 => 'None', 1 => 'Site', 2 => 'Other site'));
})->with(array(
	'simple permissions' => array(array('simple' => true)),
	'no authentication'  => array(array('auth_method' => '0')),
));

/* the page, and how it shows a device name, also when the name is empty */
dataset('device header pages', array(
	'Graph Management header' => array('graphs', function ($name) {
		return "Graph Management [ $name ]";
	}),
	'graph form Device field' => array('graph_edit', function ($name) {
		return $name;
	}),
	'Data Sources header'     => array('data_sources', function ($name) {
		return "Data Sources [ $name ]";
	}),
	'data source form Device field' => array('ds_edit', function ($name) {
		return $name;
	}),
	'Troubleshooter filter'   => array('data_debug', function ($name) {
		return array('valma01' => 'valma01 ( host2 )', 'ascender' => 'ascender ( host65 )')[$name] ?? $name;
	}),
));

test('a console page names a device only when the user may view it', function (string $page, Closure $shows) {
	$name = function ($host_id) use ($page) {
		return permission_disclosure_probe(array('mode' => 'device_header', 'page' => $page, 'request' => array('host_id' => $host_id)))['output'];
	};

	expect($name(2))->toBe($shows('valma01'))
		->and($name(65))->toBe($shows('Restricted'))
		->and($name(99))->toBe($shows('Restricted'));
})->with('device header pages');

test('a console page names any device for a user who may view every device, also one hidden as disabled', function (string $page, Closure $shows, array $scenario) {
	$name = function ($host_id) use ($page, $scenario) {
		return permission_disclosure_probe($scenario + array('mode' => 'device_header', 'page' => $page, 'request' => array('host_id' => $host_id)))['output'];
	};

	/* device 65 is not in the allowed list, as when the user hides disabled devices */
	expect($name(65))->toBe($shows('ascender'))
		->and($name(2))->toBe($shows('valma01'))
		->and((string) $name(99))->toBe($shows(''));
})->with('device header pages')->with(array(
	'simple permissions' => array(array('simple' => true)),
	'no authentication'  => array(array('auth_method' => '0')),
));

test('a console page names no device without a session', function (string $page, Closure $shows) {
	expect(permission_disclosure_probe(array('mode' => 'device_header', 'page' => $page, 'no_session' => true, 'request' => array('host_id' => 65)))['output'])->toBe($shows('Restricted'));
})->with('device header pages');

test('the data source form names the device of a saved data source only when the user may view it', function () {
	$name = function ($host_id, array $scenario = array()) {
		return permission_disclosure_probe($scenario + array('mode' => 'device_header', 'page' => 'ds_edit', 'data_local_host' => $host_id))['output'];
	};

	expect($name(2))->toBe('valma01')
		->and($name(65))->toBe('Restricted')
		->and($name(65, array('simple' => true)))->toBe('ascender')
		->and($name(0))->toBeFalse();
});

test('the graph form names no device for a graph without one', function (array $scenario) {
	expect(permission_disclosure_probe($scenario + array('mode' => 'device_header', 'page' => 'graph_edit', 'request' => array('host_id' => 0)))['output'])->toBeFalse();
})->with(array(
	'restricted user'    => array(array()),
	'simple permissions' => array(array('simple' => true)),
));
