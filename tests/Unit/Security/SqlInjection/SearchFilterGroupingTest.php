<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A search filter of OR'ed terms is joined to permission clauses with AND,
 * so it must be parenthesized or the permission clauses bind to its last term.
 */

$root = dirname(__DIR__, 4);

test('the tree device search groups its OR terms', function () use ($root) {
	$source = file_get_contents($root . '/tree.php');

	expect($source)->toContain("\$sql_where .= '(h.hostname LIKE ? OR h.description LIKE ?)';")
		->and($source)->not->toContain("\$sql_where .= 'h.hostname LIKE ? OR h.description LIKE ?';");
});

test('the graph item autocomplete groups its OR terms', function () use ($root) {
	$source = file_get_contents($root . '/lib/auth.php');

	expect($source)->toContain("'(name_cache LIKE ? OR data_source_name LIKE ?)'")
		->and($source)->not->toContain("'name_cache LIKE ? OR data_source_name LIKE ?'");
});
