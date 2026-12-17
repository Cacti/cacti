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

declare(strict_types = 1);

/*
 * The graph tree reopens the branches that lead to a selected node
 * (get_tree_path) and, for the tree search box, the branches that lead to
 * every match (get_matching_nodes). Both walk graph_tree_items upward.
 */

require_once dirname(__DIR__, 3) . '/Fixtures/Core/TemplateExchangeFixture.php';
require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';
require_once dirname(__DIR__, 4) . '/lib/html_tree.php';

beforeEach(function (): void {
	$this->conn  = new TemplateExchangePDO();
	$this->prior = template_exchange_wire($this->conn);

	$this->conn->exec('CREATE TABLE graph_tree_items (id INTEGER PRIMARY KEY, parent INTEGER, graph_tree_id INTEGER, title TEXT, host_id INTEGER DEFAULT 0, site_id INTEGER DEFAULT 0, local_graph_id INTEGER DEFAULT 0)');
	$this->conn->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, description TEXT, hostname TEXT, site_id INTEGER DEFAULT 0)');
	$this->conn->exec('CREATE TABLE sites (id INTEGER PRIMARY KEY, name TEXT)');
	$this->conn->exec('CREATE TABLE graph_templates_graph (id INTEGER PRIMARY KEY, local_graph_id INTEGER, title_cache TEXT)');

	// tree 3: root branch 1 > branch 2 > branch 4 (a device leaf lives in 4)
	$this->conn->exec("INSERT INTO graph_tree_items (id, parent, graph_tree_id, title) VALUES (1, 0, 3, 'Europe'), (2, 1, 3, 'Germany'), (4, 2, 3, 'Berlin')");

	$this->request = ['_REQUEST' => $_REQUEST, '_CACTI_REQUEST' => $GLOBALS['_CACTI_REQUEST'] ?? null];
	$_REQUEST      = [];

	unset($GLOBALS['_CACTI_REQUEST']);
});

afterEach(function (): void {
	template_exchange_restore($this->prior);

	$_REQUEST = $this->request['_REQUEST'];

	if ($this->request['_CACTI_REQUEST'] === null) {
		unset($GLOBALS['_CACTI_REQUEST']);
	} else {
		$GLOBALS['_CACTI_REQUEST'] = $this->request['_CACTI_REQUEST'];
	}
});

/**
 * Runs get_matching_nodes() for a search string and returns what it printed.
 */
function tree_search_output(string $needle): string {
	$_REQUEST['str'] = $needle;

	ob_start();

	try {
		@get_matching_nodes();
	} finally {
		$output = (string) ob_get_clean();
	}

	return $output;
}

describe('get_tree_path', function () {
	test('is empty when no node is selected', function () {
		expect(get_tree_path())->toBe([]);
	});

	test('opens the tree anchor for an anchor node', function () {
		$_REQUEST['node'] = 'tree_anchor-3';

		expect(get_tree_path())->toBe(['tree_anchor-3_anchor']);
	});

	test('lists the anchor, then the ancestors from the top down, then the branch itself', function () {
		$_REQUEST['node'] = 'tbranch-4';

		expect(get_tree_path())->toBe(['tree_anchor-3_anchor', 'tbranch-1', 'tbranch-2', 'tbranch-4']);
	});

	test('adds the site, device template and device levels of a selected device', function () {
		$_REQUEST += ['node' => 'tbranch-2', 'site_id' => '5', 'host_template_id' => '8', 'host_id' => '12'];

		expect(get_tree_path())->toContain('tree_anchor-3_anchor', 'tbranch-1')
			->toContain('tbranch-2-site-5', 'tbranch-2-site-5-ht-8', 'tbranch-2-site-5-ht-8-host-12');
	});

	test('opens the graph template group of a selected device group', function (string $hgd, array $extra) {
		$_REQUEST += ['node' => 'tbranch-2', 'hgd' => $hgd];

		expect(array_slice(get_tree_path(), 3))->toBe($extra);
	})->with([
		'graph template'       => ['gt:7', ['tbranch-2-gt-7']],
		'data query'           => ['dq:9', ['tbranch-2-dq-9']],
		'data query index'     => ['dqi:9:4', ['tbranch-2-dqi-9-4', 'tbranch-2-dq-9']],
		'unknown group prefix' => ['zz:1', []],
	]);

	test('gives only the node for a branch that is not in the database', function () {
		$_REQUEST['node'] = 'tbranch-99';

		expect(get_tree_path())->toBe([]);
	});
});

describe('get_matching_nodes', function () {
	test('lists the branches to open for a branch title that matches', function () {
		$output = tree_search_output('Berl');

		expect(json_decode($output, true))->toBe(['tree_anchor-3', 'tbranch-1', 'tbranch-2']);
	});

	test('matches a device by its description and opens the branch it sits in', function () {
		$this->conn->exec("INSERT INTO host (id, description, hostname) VALUES (20, 'core-router', '10.0.0.1')");
		$this->conn->exec("INSERT INTO graph_tree_items (id, parent, graph_tree_id, title, host_id) VALUES (30, 4, 3, '', 20)");

		expect(json_decode(tree_search_output('core-rou'), true))->toBe(['tree_anchor-3', 'tbranch-1', 'tbranch-2', 'tbranch-4']);
	});

	test('matches a graph by its title', function () {
		$this->conn->exec("INSERT INTO graph_templates_graph (id, local_graph_id, title_cache) VALUES (1, 55, 'Core - Traffic')");
		$this->conn->exec("INSERT INTO graph_tree_items (id, parent, graph_tree_id, title, local_graph_id) VALUES (31, 2, 3, '', 55)");

		expect(json_decode(tree_search_output('Traffic'), true))->toBe(['tree_anchor-3', 'tbranch-1', 'tbranch-2']);
	});

	test('prints nothing when no branch matches', function () {
		expect(tree_search_output('no-such-thing'))->toBe('');
	});

	test('treats an empty search as every branch', function () {
		expect(json_decode(tree_search_output(''), true))->toBe(['tree_anchor-3', 'tbranch-1', 'tbranch-2']);
	});

	// Each case matches one thing in branch 4 only, and has an item in branch 5 that the search must not open
	test('opens only the branches of the items the search text matches', function (array $statements, string $needle) {
		$this->conn->exec("INSERT INTO graph_tree_items (id, parent, graph_tree_id, title) VALUES (5, 1, 3, 'Spain')");

		foreach ($statements as $statement) {
			$this->conn->exec($statement);
		}

		expect(json_decode(tree_search_output($needle), true))->toBe(['tree_anchor-3', 'tbranch-1', 'tbranch-2', 'tbranch-4']);
	})->with([
		'branch title' => [[
			"INSERT INTO graph_tree_items (id, parent, graph_tree_id, title) VALUES (30, 4, 3, 'Kreuzberg'), (31, 5, 3, 'Madrid')",
		], 'Kreuzb'],
		'device description' => [[
			"INSERT INTO host (id, description, hostname) VALUES (20, 'core-router', 'a.example'), (21, 'edge-switch', 'b.example')",
			"INSERT INTO graph_tree_items (id, parent, graph_tree_id, title, host_id) VALUES (30, 4, 3, '', 20), (31, 5, 3, '', 21)",
		], 'core-rou'],
		'device hostname' => [[
			"INSERT INTO host (id, description, hostname) VALUES (20, 'router', '10.0.0.1'), (21, 'switch', '10.9.9.9')",
			"INSERT INTO graph_tree_items (id, parent, graph_tree_id, title, host_id) VALUES (30, 4, 3, '', 20), (31, 5, 3, '', 21)",
		], '10.0.0'],
		'graph title' => [[
			"INSERT INTO graph_templates_graph (id, local_graph_id, title_cache) VALUES (1, 55, 'Core - Traffic'), (2, 56, 'Other graph')",
			"INSERT INTO graph_tree_items (id, parent, graph_tree_id, title, local_graph_id) VALUES (30, 4, 3, '', 55), (31, 5, 3, '', 56)",
		], 'Traffic'],
		'site name' => [[
			"INSERT INTO sites (id, name) VALUES (7, 'Frankfurt'), (8, 'Paris')",
			"INSERT INTO graph_tree_items (id, parent, graph_tree_id, title, site_id) VALUES (30, 4, 3, '', 7), (31, 5, 3, '', 8)",
		], 'Frankf'],
		'description of a device at the site' => [[
			"INSERT INTO host (id, description, hostname, site_id) VALUES (20, 'edge-switch', 'a.example', 7), (21, 'core-router', 'b.example', 8)",
			"INSERT INTO graph_tree_items (id, parent, graph_tree_id, title, site_id) VALUES (30, 4, 3, '', 7), (31, 5, 3, '', 8)",
		], 'edge-sw'],
		'hostname of a device at the site' => [[
			"INSERT INTO host (id, description, hostname, site_id) VALUES (20, 'one', '10.1.1.1', 7), (21, 'two', '10.2.2.2', 8)",
			"INSERT INTO graph_tree_items (id, parent, graph_tree_id, title, site_id) VALUES (30, 4, 3, '', 7), (31, 5, 3, '', 8)",
		], '10.1.1'],
	]);

	test('groups the branches to open under the tree they belong to', function () {
		$this->conn->exec("INSERT INTO graph_tree_items (id, parent, graph_tree_id, title) VALUES (6, 4, 3, 'core-switch'), (50, 0, 9, 'Asia'), (51, 50, 9, 'Japan'), (52, 51, 9, 'Tokyo-core')");

		$nodes  = json_decode(tree_search_output('core'), true);
		$groups = [];

		foreach ($nodes as $node) {
			if (str_starts_with($node, 'tree_anchor-')) {
				$anchor          = $node;
				$groups[$anchor] = [];
			} else {
				$groups[$anchor][] = $node;
			}
		}

		// no node is listed twice, so the matches of one tree do not leak into the next
		expect($nodes)->toHaveCount(7)
			->and($groups)->toEqual([
				'tree_anchor-3' => ['tbranch-1', 'tbranch-2', 'tbranch-4'],
				'tree_anchor-9' => ['tbranch-50', 'tbranch-51'],
			]);
	});

	test('lists a branch shared by several matches once', function () {
		$this->conn->exec("INSERT INTO graph_tree_items (id, parent, graph_tree_id, title) VALUES (5, 1, 3, 'Spain'), (6, 4, 3, 'core-a'), (7, 4, 3, 'core-b'), (8, 2, 3, 'core-c')");

		expect(json_decode(tree_search_output('core'), true))->toBe(['tree_anchor-3', 'tbranch-1', 'tbranch-2', 'tbranch-4']);
	});
});
