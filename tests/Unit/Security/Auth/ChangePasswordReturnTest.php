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
 * The change password page sends an account whose password Cacti does not
 * manage back to the page it came from, or to the return page saved when it
 * first arrived. tests/fixtures/Core/ChangePasswordReturnProbe.php runs the
 * unchanged block in its own process and prints the Location it sends.
 */

/**
 * Run the probe and return the headers it recorded.
 *
 * @param string $referer The HTTP_REFERER of the request.
 * @param string $saved   The saved return page, if any.
 *
 * @return array The recorded headers.
 */
function change_password_return_probe(string $referer, string $saved = '') : array {
	$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/fixtures/Core/ChangePasswordReturnProbe.php')
		. ' ' . escapeshellarg($referer) . ($saved === '' ? '' : ' ' . escapeshellarg($saved)) . ' 2>&1';
	$output  = array();

	exec($command, $output, $status);

	expect($status)->toBe(0, implode("\n", $output));

	return json_decode(implode("\n", $output), true) ?? array(implode("\n", $output));
}

test('an account Cacti cannot change returns to the saved return page, not the change password page', function () {
	expect(change_password_return_probe('http://cacti.test/cacti/auth_changepassword.php'))
		->toBe(array('Location: /cacti/index.php'))
		->and(change_password_return_probe('http://cacti.test/cacti/auth_changepassword.php', '/cacti/plugins/thold/thold.php'))
		->toBe(array('Location: /cacti/plugins/thold/thold.php'));
});

test('an account Cacti cannot change returns to the page it came from', function () {
	expect(change_password_return_probe('http://cacti.test/cacti/host.php?id=4'))
		->toBe(array('Location: /cacti/host.php?id=4'));
});
