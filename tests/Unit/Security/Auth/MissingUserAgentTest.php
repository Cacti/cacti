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
 * A client may send no User-Agent header. A sign-in then keeps an empty one in
 * the session and raises no warning.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('a session restored from a remember-me cookie needs no User-Agent header', function () : void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/ForcedPasswordChangeProbe.php',
		[json_encode(['cookie_user' => 7, 'users' => [[7, 0, '', 'on']], 'no_agent' => true], JSON_THROW_ON_ERROR)]);

	expect($result)->toMatchArray(['user' => 7, 'agent' => '', 'warnings' => []]);
});

test('a password sign-in needs no User-Agent header', function () : void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/LoginThrottleProbe.php', ['login-success', '192.0.2.10', 'secret', 'memory', 'alice', '', 'no-agent']);

	expect($result)->toMatchArray(['session_user' => 7, 'redirected' => true, 'warnings' => []]);
});

// include/auth.php stores it for Basic Authentication and the guest account too
test('a page that reads the header has a value for a missing one', function (string $page, int $reads) : void {
	$source = (string) file_get_contents(dirname(__DIR__, 4) . '/' . $page);

	expect(substr_count($source, "\$_SERVER['HTTP_USER_AGENT']"))->toBe($reads)
		->and(substr_count($source, "\$_SERVER['HTTP_USER_AGENT'] ?? ''"))->toBe($reads);
})->with([['auth_login.php', 1], ['auth_2fa.php', 2], ['include/auth.php', 3]]);
