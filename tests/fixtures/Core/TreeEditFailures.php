<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The tree page reports a missing create parent with 404 and a stale copy or
 * move with 409. Each refusal leaves the stored tree unchanged. A request
 * to delete several trees keeps every tree that cannot be removed whole while it
 * still removes the others and reports the failure.
 *
 * Each checked-in block of tree.php runs unchanged at its own line numbers
 * against the SQLite tree fixture, so the page's own statements are measured.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/bootstrap-unit.php';
require_once dirname(__DIR__, 2) . '/Helpers/TreeSqliteFixture.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';

$page   = dirname(__DIR__, 3) . '/tree.php';
$source = file($page);
$checks = 0;

function check(bool $condition, string $label) : void {
	global $checks;

	if (!$condition) {
		throw new RuntimeException('Failed: ' . $label);
	}

	$checks++;
}

/** Run the block of tree.php that starts at the first line containing $start and ends at its closing brace. */
function run_page_block(array $source, string $page, string $start, string $prefix = '') : void {
	foreach ($source as $index => $line) {
		if (str_contains($line, $start)) {
			// the block is the statement's own line up to the brace at the same indent
			$indent = substr($line, 0, strlen($line) - strlen(ltrim($line)));

			for ($end = $index + 1; $end < count($source) && rtrim($source[$end]) !== $indent . '}'; $end++);

			cacti_fixture_map_fragment($page, $index + 1, $end + 1, $prefix);

			return;
		}
	}

	throw new RuntimeException('Cannot locate ' . $start . ' in tree.php');
}

function tree_rows() : array {
	return TreeSqliteFixture::$pdo->query('SELECT id, parent, position, graph_tree_id, title FROM graph_tree_items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
}

function request(array $values) : void {
	global $_CACTI_REQUEST;

	$_REQUEST       = $_POST = $values;
	$_CACTI_REQUEST = [];
}

try {
	$_SESSION = [SESS_USER_ID => 1];
	TreeSqliteFixture::reset();
	// the editing user may modify every tree: allow by default, no explicit rows
	TreeSqliteFixture::user(1);
	TreeSqliteFixture::$pdo->exec("INSERT INTO graph_tree (id, name, sort_type) VALUES (1, 'Main', 1), (2, 'Kept', 1), (3, 'Removed', 1)");
	TreeSqliteFixture::items([
		['id' => 1, 'parent' => 0, 'position' => 1, 'graph_tree_id' => 1, 'title' => 'Branch'],
		['id' => 2, 'parent' => 0, 'position' => 1, 'graph_tree_id' => 2, 'title' => 'Held'],
		['id' => 3, 'parent' => 0, 'position' => 2, 'graph_tree_id' => 1, 'title' => 'Other'],
	]);

	$blocks = [
		'copy'   => ['if (!api_tree_copy_node(', ['tree_id' => '1', 'id' => 'tbranch:1', 'parent' => 'tbranch:3', 'position' => '0'], ['id' => 'tbranch:99']],
		'create' => ['if (!api_tree_create_node(', ['tree_id' => '1', 'id' => '#', 'position' => '0', 'text' => 'Created'], ['id' => 'tbranch:99']],
		'move'   => ['if (!api_tree_move_node(', ['tree_id' => '1', 'id' => 'tbranch:3', 'parent' => '#', 'position' => '0'], ['parent' => 'tbranch:99']],
	];

	foreach ($blocks as $name => [$start, $accepted, $refused]) {
		$before = tree_rows();

		// a missing create parent returns 404, a stale source or move returns 409
		http_response_code(200);
		request($refused + $accepted);
		ob_start();
		run_page_block($source, $page, $start);
		ob_end_clean();
		check(http_response_code() === ($name === 'create' ? 404 : 409), $name . ' of a stale node returns the expected error');
		check(tree_rows() === $before, $name . ' of a stale node leaves the tree unchanged');

		// an edit that applies keeps the page's normal status
		http_response_code(200);
		request($accepted);
		ob_start();
		run_page_block($source, $page, $start);
		ob_end_clean();
		check(http_response_code() === 200, $name . ' of a valid node does not answer 409');
	}

	check(array_column(tree_rows(), 'title') === ['Branch', 'Held', 'Other', 'Branch', 'Created'], 'the valid copy and create each stored one branch and the move none');

	// A negative position is refused without setting a more specific HTTP error.
	$before = tree_rows();
	http_response_code(200);
	request(['position' => '-1'] + $blocks['create'][1]);
	run_page_block($source, $page, $blocks['create'][0]);
	check(http_response_code() === 409, 'an invalid create position returns a conflict');
	check(tree_rows() === $before, 'an invalid create position leaves the tree unchanged');

	// Tree 2 cannot be emptied, so deleting trees 2 and 3 removes only tree 3.
	TreeSqliteFixture::$pdo->exec("CREATE TRIGGER keep_items BEFORE DELETE ON graph_tree_items WHEN OLD.graph_tree_id = 2
		BEGIN SELECT RAISE(ABORT, 'tree is in use'); END");
	check(empty($_SESSION[SESS_MESSAGES]), 'no message is pending before the delete');
	run_page_block($source, $page, 'foreach ($tree_params as $tree_id) {', '$tree_params = [2, 3];');

	$trees = TreeSqliteFixture::$pdo->query('SELECT id FROM graph_tree ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
	check(array_map('intval', $trees) === [1, 2], 'only the tree that could be removed is gone');
	check(array_map('intval', array_column(TreeSqliteFixture::$pdo->query('SELECT id FROM graph_tree_items WHERE graph_tree_id = 2')->fetchAll(PDO::FETCH_ASSOC), 'id')) === [2], 'the tree that could not be removed keeps its items');
	check(($_SESSION[SESS_MESSAGES][2]['level'] ?? null) === MESSAGE_LEVEL_ERROR && count($_SESSION[SESS_MESSAGES]) === 1, 'the failed delete is reported once, as an error');
	check(!TreeSqliteFixture::$pdo->inTransaction(), 'no transaction is left open');

	print json_encode(['assertions' => $checks, 'passed' => true], JSON_THROW_ON_ERROR) . "\n";
} finally {
	TreeSqliteFixture::restore();
}
