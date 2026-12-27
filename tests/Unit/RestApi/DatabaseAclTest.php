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
 +-------------------------------------------------------------------------+
 */

beforeEach(function (): void {
	rest_api_test_reset();
});

describe('query results', function () {
	it('treats a failed query as no rows', function () {
		expect(rest_api_rows(false))->toBe([]);
		expect(rest_api_rows([['id' => 1]]))->toBe([['id' => 1]]);
		expect(rest_api_row(false))->toBe([]);
		expect(rest_api_row(['id' => 1]))->toBe(['id' => 1]);
	});
});

describe('row permissions', function () {
	it('restricts devices and graphs with Cacti policies unless the user has simple permissions', function () {
		expect(rest_api_acl_device_sql(901))->toContain('rest_api_test_policy');
		expect(rest_api_acl_device_sql(901))->toContain('FROM host AS h');
		expect(rest_api_acl_graph_sql(901))->toContain('rest_api_test_policy');
		expect(rest_api_acl_graph_sql(901))->toContain('FROM graph_templates_graph AS gtg');
	});

	it('asks Cacti for the tree query without ordering or a limit', function () {
		$GLOBALS['rest_api_test_tree_sql'] = 'SELECT id FROM graph_tree WHERE id IN (1, 2)';

		expect(rest_api_acl_tree_sql(902))->toBe("SELECT rest_api_trees.id\n\t\tFROM (SELECT id FROM graph_tree WHERE id IN (1, 2)) AS rest_api_trees");
		expect($GLOBALS['rest_api_test_calls'])->toContain(['get_allowed_trees', '', -1]);
	});

	it('also finds unpublished trees while writing, keeping the tree policies', function (int $user, string $cacti, string $writing) {
		$GLOBALS['rest_api_test_tree_sql'] = $cacti;

		rest_api_acl_hide_disabled(false);

		try {
			expect(rest_api_acl_tree_sql($user))->toBe($writing === 'SELECT 0' ? $writing : "SELECT rest_api_trees.id\n\t\tFROM ($writing) AS rest_api_trees");
		} finally {
			rest_api_acl_hide_disabled(true);
		}

		// reads keep Cacti's published-only query, cached apart from the one for writes
		expect(rest_api_acl_tree_sql($user))->toBe($cacti === '' ? 'SELECT 0' : "SELECT rest_api_trees.id\n\t\tFROM ($cacti) AS rest_api_trees");

		$GLOBALS['rest_api_test_tree_sql'] = 'SELECT changed';

		expect(rest_api_acl_tree_sql($user))->not->toContain('changed');
	})->with([
		'tree policies' => [903, 'SELECT id, name FROM graph_tree AS gt LEFT JOIN x WHERE (gt.enabled="on") AND (uap0.user_id IS NULL)', 'SELECT id, name FROM graph_tree AS gt LEFT JOIN x WHERE (uap0.user_id IS NULL)'],
		'no auth'       => [904, "SELECT id, name FROM graph_tree WHERE enabled='on' ", 'SELECT id, name FROM graph_tree  '],
		'no auth where' => [905, "SELECT id, name FROM graph_tree WHERE enabled='on' AND id > 0 ", 'SELECT id, name FROM graph_tree WHERE id > 0 '],
		'no trees'      => [906, '', 'SELECT 0'],
	]);

	it('removes every published-only condition Cacti\'s get_allowed_trees() writes', function () {
		$source = (string) file_get_contents($GLOBALS['config']['base_path'] . '/lib/auth.php');

		expect(preg_match('/^function get_allowed_trees\(.*?^}/ms', $source, $match))->toBe(1);

		$core = $match[0];

		// Develop emits the qualified predicate only. Verify that every occurrence is removed.
		expect($core)->toContain('(gt.enabled="on") AND ');
		expect(preg_match_all('/(?<!uag\.)\benabled\s*=\s*[\'"]on/', $core))->toBeGreaterThan(0);
		expect(preg_match_all('/(?<!uag\.)\benabled\s*=\s*[\'"]on/', rest_api_acl_tree_unpublished($core)))->toBe(0);
	});
});
