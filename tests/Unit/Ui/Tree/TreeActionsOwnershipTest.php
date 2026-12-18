<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* The Trees page lets any user with the Trees realm act on every tree, owned by them or not, as
 * it always has. Only a caller without that realm, who tree.php itself already turns away, is
 * limited to the trees they own. */

namespace TreeActionsOwnershipTest;

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function run(string $mode, string $action, int ...$ids) : array {
	return \cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/TreeActionsOwnershipProbe.php', array_merge(array($mode, $action), $ids));
}

test('a tree manager confirms and changes a tree created by another user', function (string $action) {
	$confirm = run('confirm', $action, 7, 8);
	$execute = run('execute', $action, 7, 8);

	expect($confirm['output'])->toContain('<li>Own tree</li>')
		->toContain('<li>Foreign tree</li>')
		->toContain(serialize(array('7', '8')))
		->and($confirm['messages'])->toBe(array())
		->and($execute['changed'])->toBe(array(7, 8))
		->and($execute['messages'])->toBe(array());
})->with(array('delete' => array('1'), 'publish' => array('2'), 'un-publish' => array('3'), 'un-lock' => array('4')));

test('a caller without the Trees realm still changes only the trees they own', function () {
	expect(run('execute:owner', '2', 7, 8)['changed'])->toBe(array(7));
});

test('no one acts on a tree that no longer exists', function (string $mode) {
	expect(run($mode, '2', 7, 99)['changed'])->toBe(array(7));
})->with(array('tree manager' => array('execute'), 'owner' => array('execute:owner'), 'administrator' => array('execute:admin')));

test('an empty selection asks the user to select a tree before the page is drawn', function () {
	$result = run('confirm', '2');

	expect($result['messages'])->toBe(array('40'))
		->and($result['location'])->toBe('Location: tree.php?header=false')
		->and($result['output'])->toBe('');
});
