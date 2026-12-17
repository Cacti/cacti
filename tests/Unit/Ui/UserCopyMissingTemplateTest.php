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
 * The Copy action of User Management names its template by id.  When that
 * user has been removed since the dialog was opened, the action must report
 * a failed save and return to the list, not end the request with an error.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

test('copying from a template user that no longer exists fails cleanly', function () : void {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/Fixtures/UserCopyMissingTemplateProbe.php', ['missing']);

	expect($verdict['error'])->toBeNull()
		->and($verdict['copies'])->toBe([])
		->and($verdict['messages'])->toBe([2])
		->and($verdict['redirect'])->toBe('Location: user_admin.php');
});

test('copying from an existing template user still copies', function () : void {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/Fixtures/UserCopyMissingTemplateProbe.php', ['present']);

	expect($verdict['error'])->toBeNull()
		->and($verdict['copies'])->toBe([['template', 'copied']])
		->and($verdict['messages'])->toBe([1]);
});
