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
 * A guest session that asks for a page the guest may not use is ended, and
 * the browser continues with a new session id. The probe runs the block of
 * include/auth.php against a real PHP session, once with the files handler
 * and once with a handler that, like the database handler, has no
 * validateId() and so accepts the old id again.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('an ended guest session continues under a new session id', function (string $handler) : void {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/GuestSessionRestartProbe.php', [$handler]);

	expect($verdict['resumed'])->toBeTrue()
		->and($verdict['active'])->toBeTrue()
		->and($verdict['signed_out'])->toBeTrue()
		->and($verdict['id_changed'])->toBeTrue();

	if ($handler == 'files') {
		expect($verdict['old_id_reused'])->toBeFalse();
	}
})->with([
	'files handler'              => ['files'],
	'handler without validateId' => ['user'],
]);
