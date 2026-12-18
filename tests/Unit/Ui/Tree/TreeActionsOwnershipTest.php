<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* The Trees page acts only on trees the user may change. The confirmation lists only those
 * trees, and the user is told when a selected tree was left out, instead of an action that
 * silently does nothing. */

namespace TreeActionsOwnershipTest;

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function run(string $mode, string $action, int ...$ids) : array {
	return \cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/TreeActionsOwnershipProbe.php', array_merge(array($mode, $action), $ids));
}

test('the confirmation lists only the trees the user may change and says one was left out', function () {
	$result = run('confirm', '2', 7, 8);

	expect($result['output'])->toContain('<li>Own tree</li>')
		->not->toContain('Foreign tree')
		->toContain(serialize(array('7')))
		->and($result['messages'])->toBe(array('tree_idor'));
});

test('a selection of only trees the user may not change returns to the list before the page is drawn', function () {
	$result = run('confirm', '1', 8);

	expect($result['messages'])->toBe(array('tree_idor'))
		->and($result['location'])->toBe('Location: tree.php?header=false')
		->and($result['output'])->toBe('');
});

test('an action posted for an unowned tree changes only the owned tree and reports the rest', function () {
	$result = run('execute', '2', 7, 8);

	expect($result['changed'])->toBe(array(7))
		->and($result['messages'])->toBe(array('tree_idor'));
});

test('an action on owned trees raises no permission message', function () {
	$result = run('execute', '4', 7);

	expect($result['changed'])->toBe(array(7))
		->and($result['messages'])->toBe(array());
});

test('an empty selection still asks the user to select a tree', function () {
	$result = run('confirm', '2');

	expect($result['messages'])->toBe(array('40'))
		->and($result['location'])->toBe('Location: tree.php?header=false')
		->and($result['output'])->toBe('');
});
