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
 * The guest account is never restored from a remember-me cookie. The cookie
 * carries the account id as text, so the check must compare it as a number.
 */

/**
 * Check one remember-me cookie for account 7 in a separate process.
 *
 * @param string $cookie The cookie value.
 * @param int    $guest  The configured guest account id.
 *
 * @return mixed The value check_auth_cookie() returned.
 */
function guest_cookie_result(string $cookie, int $guest) : mixed {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/Helpers/AuthCookieProbe.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
	$user    = ['id' => 7, 'realm' => 0, 'username' => 'visitor', 'enabled' => 'on', 'locked' => ''];

	fwrite($pipes[0], (string) json_encode([
		'config'    => ['auth_cache_enabled' => 'on', 'guest_user' => $guest],
		'realms'    => 1,
		'users'     => [7 => $user],
		'usernames' => ['visitor' => '7'],
		'cache'     => [['user_id' => 7, 'token' => hash('sha512', 'token')]],
		'calls'     => [['type' => 'check_auth_cookie', 'cookie' => $cookie]],
	]));
	fclose($pipes[0]);

	$output = (string) stream_get_contents($pipes[1]);

	fclose($pipes[1]);
	fclose($pipes[2]);
	proc_close($process);

	return json_decode($output, true, 512, JSON_THROW_ON_ERROR)['results'][0]['return'];
}

test('a cookie for the guest account is refused in every cookie format', function (string $cookie) {
	expect(guest_cookie_result($cookie, 7))->toBeFalse();
})->with(['7,0,token', '7,token', 'visitor,token']);

test('a cookie for another account is still accepted', function () {
	expect(guest_cookie_result('7,0,token', 3))->toBe(7);
});
