<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * db_in_clause() and db_like_escape() came from develop (issue#9106) so
 * plugins can call them on both branches.  The cases match the develop tests;
 * tests/integration/DbPluginHelpersMariaDbTest.php checks the LIKE escaping
 * against MariaDB.
 */

require_once dirname(__DIR__, 3) . '/lib/database.php';

test('db_in_clause builds a numeric IN predicate', function () {
	expect(db_in_clause('gl.graph_template_id', '5,6'))->toBe('(gl.graph_template_id IN (5,6))')
		->and(db_in_clause('id', [3, '3', ' 4 ']))->toBe('(id IN (3,4))')
		->and(db_in_clause('id', 0))->toBe('(id IN (0))');
});

test('db_in_clause drops non-numeric values instead of coercing them to 0', function () {
	expect(db_in_clause('id', ['1) UNION SELECT', 'abc', '7']))->toBe('(id IN (7))');
});

test('db_in_clause produces IN (NULL), never IN (), for an empty list', function () {
	expect(db_in_clause('id', ''))->toBe('(id IN (NULL))')
		->and(db_in_clause('id', null))->toBe('(id IN (NULL))')
		->and(db_in_clause('id', ['abc']))->toBe('(id IN (NULL))')
		->and(db_in_clause('id', [], false))->toBe('(id IN (NULL))');
});

test('db_in_clause quotes values in string mode', function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$saved = [$database_sessions, $database_hostname, $database_port, $database_default];

	[$database_hostname, $database_port, $database_default] = ['unit_test_host', '0', 'unit_test_db'];
	$database_sessions['unit_test_host:0:unit_test_db'] = new PDO('sqlite::memory:');

	try {
		expect(db_in_clause('name', ['a', "O'Brien"], false))->toBe("(name IN ('a','O''Brien'))");
	} finally {
		[$database_sessions, $database_hostname, $database_port, $database_default] = $saved;
	}
});

test('db_like_escape escapes percent, underscore and backslash for LIKE', function () {
	expect(db_like_escape('100%'))->toBe('100\\%')
		->and(db_like_escape('a_b'))->toBe('a\\_b')
		->and(db_like_escape('c\\d'))->toBe('c\\\\d')
		->and(db_like_escape('\\%'))->toBe('\\\\\\%');
});

test('db_like_escape leaves ordinary text alone and returns a string', function () {
	expect(db_like_escape('router-01.example.net'))->toBe('router-01.example.net')
		->and(db_like_escape(''))->toBe('')
		->and(db_like_escape(12345))->toBe('12345')
		->and(db_like_escape(null))->toBe('');
});
