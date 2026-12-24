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
 * One browser session against a disposable installation with Token Lifetime
 * set to one minute. tests/e2e/auth-session-lifetime.sh prepares it: the
 * account has the authenticator secret passed in CACTI_AUTH_TEST_SECRET.
 */

use Sonata\GoogleAuthenticator\GoogleAuthenticator;

require_once dirname(__DIR__, 2) . '/include/vendor/GoogleAuthenticator/FixedBitNotation.php';
require_once dirname(__DIR__, 2) . '/include/vendor/GoogleAuthenticator/GoogleAuthenticatorInterface.php';
require_once dirname(__DIR__, 2) . '/include/vendor/GoogleAuthenticator/GoogleAuthenticator.php';

/**
 * Open a browser session on the installation.
 *
 * @return Closure(string, ?array<string, mixed>, string[]): array{int, string, string} Sends a
 *                                                                                      request and returns its status, redirect target and body.
 */
function auth_session_browser() : Closure {
	$url = rtrim((string) getenv('CACTI_AUTH_TEST_URL'), '/');

	expect(parse_url($url, PHP_URL_HOST))->toBeIn(['localhost', '127.0.0.1', '::1']);

	$client = curl_init();
	curl_setopt_array($client, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 15]);

	return static function (string $path, ?array $post = null, array $headers = []) use ($client, $url) : array {
		curl_setopt_array($client, [CURLOPT_URL => $url . '/' . $path, CURLOPT_HTTPHEADER => $headers, CURLOPT_HTTPGET => true]);

		if ($post !== null) {
			curl_setopt($client, CURLOPT_POSTFIELDS, http_build_query($post));
		}

		$body = curl_exec($client);

		if ($body === false) {
			throw new RuntimeException(curl_error($client));
		}

		return [curl_getinfo($client, CURLINFO_RESPONSE_CODE), (string) parse_url((string) curl_getinfo($client, CURLINFO_REDIRECT_URL), PHP_URL_PATH), $body];
	};
}

/**
 * Read the CSRF token of a page.
 *
 * @param string $html The page.
 *
 * @return string The token.
 */
function auth_session_token(string $html) : string {
	$document = new DOMDocument();
	$document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

	return (new DOMXPath($document))->evaluate('string(//input[@name="__csrf_magic"]/@value)');
}

$without_installation = !getenv('CACTI_AUTH_TEST_URL');

test('an open session is asked for the second factor again after the Token Lifetime', function () : void {
	$request = auth_session_browser();
	$enter   = static function () use ($request) : array {
		[, , $form] = $request('auth_2fa.php');

		return $request('auth_2fa.php', ['action' => 'login_2fa', 'token' => (new GoogleAuthenticator())->getCode((string) getenv('CACTI_AUTH_TEST_SECRET')), '__csrf_magic' => auth_session_token($form)]);
	};

	[, , $form] = $request('index.php');
	[$status]   = $request('index.php', ['action' => 'login', 'login_username' => getenv('CACTI_AUTH_TEST_USER'), 'login_password' => getenv('CACTI_AUTH_TEST_PASSWORD'), '__csrf_magic' => auth_session_token($form)]);

	expect($status)->toBe(302)
		->and(array_slice($request('index.php'), 0, 2))->toBe([302, '/auth_2fa.php'])
		->and($enter()[0])->toBe(302);

	$verified = time();

	expect($request('index.php')[0])->toBe(200);

	time_sleep_until($verified + 62);

	$ajax = ['X-Requested-With: XMLHttpRequest', 'Accept: application/json'];

	[$status, , $body] = $request('index.php', null, $ajax);

	expect($status)->toBe(403)
		->and(json_decode($body, true, 8, JSON_THROW_ON_ERROR)['statusText'])->toBe('2FA Verification')
		->and(array_slice($request('index.php'), 0, 2))->toBe([302, '/auth_2fa.php'])
		->and($enter()[0])->toBe(302)
		->and($request('index.php')[0])->toBe(200);
})->skip($without_installation, 'Requires a disposable Cacti HTTP installation.');

// The change password page is left out: include/global.php already refuses a
// GET of its change, and the change needs a signed-in session. The unit tests
// in tests/Unit/Security/Auth/PasswordPageRequestTest.php cover it.
test('the reset page acts on a POST with a token only', function (array $request) : void {
	$browser = auth_session_browser();

	// A POST without a token is turned away by the global check in
	// include/global.php before the page runs: back to the page, no action.
	expect($browser('auth_resetpassword.php?' . http_build_query($request))[0])->toBe(405)
		->and(array_slice($browser('auth_resetpassword.php', $request), 0, 2))->toBe([302, '/auth_resetpassword.php']);
})->with([
	'a reset request'  => [['action' => 'resetrequest', 'identity' => 'admin']],
	'a reset password' => [['action' => 'resetpassword', 'hash' => 'abc', 'password' => 'a', 'password_confirm' => 'a']],
])->skip($without_installation, 'Requires a disposable Cacti HTTP installation.');

test('a reset request is answered alike for every form of user name', function () : void {
	$request = auth_session_browser();
	$replies = [];

	foreach (['admin', 'no.body', 'DOMAIN\\nobody', "no'body"] as $identity) {
		[, , $form]          = $request('auth_resetpassword.php');
		[$status, , $body]   = $request('auth_resetpassword.php', ['action' => 'resetrequest', 'identity' => $identity, '__csrf_magic' => auth_session_token($form)]);
		$replies[$identity]  = [$status, str_contains($body, 'Reset password token was sent')];
	}

	expect(array_unique($replies, SORT_REGULAR))->toBe(['admin' => [200, true]]);
})->skip($without_installation, 'Requires a disposable Cacti HTTP installation.');
