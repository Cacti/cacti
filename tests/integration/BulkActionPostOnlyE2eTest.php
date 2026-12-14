<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
require_once dirname(__DIR__) . '/Helpers/IsolatedProbe.php';

/*
 * The bulk-action handlers below ran their delete, enable, disable and
 * duplicate paths from a GET, which carries no CSRF token. Each request goes
 * through `php -S` with the real session and include/csrf.php; the handler is
 * the unchanged page function. The confirmation step without selected_items
 * only displays and is not covered here.
 */

test('a bulk action runs only from a POST carrying the session token', function (string $page) {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__) . '/fixtures/Core/BulkActionPostOnly.php', [$page]);
	$result  = $verdict['pages'][$page];
	$change  = (require dirname(__DIR__) . '/fixtures/Core/BulkActionPostOnlyPages.php')[$page]['change'];

	expect($result['get']['status'])->toBe(405)
		->and($result['get']['changes'])->toBe([])
		->and($result['tokenless']['status'])->toBe(403)
		->and($result['tokenless']['changes'])->toBe([])
		->and($result['post']['changes'])->toContain($change)
		->and($verdict['failures'])->toBe([]);
})->with(array_keys(require dirname(__DIR__) . '/fixtures/Core/BulkActionPostOnlyPages.php'));
