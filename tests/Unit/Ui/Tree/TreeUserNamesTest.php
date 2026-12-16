<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* The tree list and the lock banner print stored user names. Both pages show a name as the
 * text that was stored, whatever characters it holds (issue #8980). */

namespace TreeUserNamesTest;

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/** Run the real tree() and tree_edit() in their own process, with fake database rows. */
function pages() {
	static $pages = null;

	return $pages ??= \cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/TreeUserNames.php');
}

test('the tree list shows the owner and last editor names as text', function () {
	expect(pages()['list'])
		->toContain('owner &lt;i&gt;a&lt;/i&gt;')
		->toContain('editor &lt;i&gt;b&lt;/i&gt;')
		->not->toContain('<i>');
});

test('the lock banner shows the name of the user holding the lock as text', function () {
	expect(pages()['banner'])
		->toContain('locked for Editing on 2026-11-25 10:00:00 by editor &lt;i&gt;b&lt;/i&gt;.')
		->not->toContain('<i>');
});
