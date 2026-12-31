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
 * cacti_csrf_rotate() renews the remember-me cookie of the signed-in user.
 * The cookie names the realm of the account, which check_auth_cookie() then
 * matches, so the renewed cookie must carry the account's own realm.
 */

function csrf_rotate_cookie_probe(array $scenario) : array {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/Helpers/AuthCookieProbe.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	fwrite($pipes[0], json_encode($scenario));
	fclose($pipes[0]);

	$stdout = (string) stream_get_contents($pipes[1]);
	$stderr = (string) stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	if (proc_close($process) !== 0) {
		throw new RuntimeException('AuthCookieProbe.php failed: ' . $stderr);
	}

	return json_decode($stdout, true)['results'][0];
}

test('the renewed remember-me cookie carries the realm of the account', function (int $realm) : void {
	$result = csrf_rotate_cookie_probe([
		'users' => [7 => ['id' => 7, 'realm' => $realm, 'username' => 'ldap-user', 'enabled' => 'on', 'locked' => '']],
		'calls' => [['type' => 'cacti_csrf_rotate', 'session' => ['sess_user_id' => 7], 'cookie' => '7,' . $realm . ',old']],
	]);

	// the token of the old cookie is deleted before the renewed cookie is set
	expect($result['warnings'])->toBe([])
		->and($result['executed'][0]['sql'])->toContain('DELETE FROM user_auth_cache')
		->and($result['executed'][0]['params'])->toBe(['7', hash('sha512', 'old', false)])
		->and($result['cookie_calls'])->toHaveCount(2)
		->and($result['cookie_calls'][0])->toBe(['logout'])
		->and(array_slice($result['cookie_calls'][1], 0, 3))->toBe(['set', 7, $realm]);
})->with([
	'local' => [0],
	'LDAP'  => [3],
]);

test('no cookie is renewed for an account that no longer exists', function () : void {
	$result = csrf_rotate_cookie_probe([
		'users' => [],
		'calls' => [['type' => 'cacti_csrf_rotate', 'session' => ['sess_user_id' => 7], 'cookie' => '7,0,old']],
	]);

	expect($result['warnings'])->toBe([])
		->and($result['cookie_calls'])->toBe([])
		->and($result['executed'])->toBe([]);
});
