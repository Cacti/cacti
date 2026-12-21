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
 * The mail authorization page, oauth2.php, when the provider refuses, answers
 * with something else or cannot be reached. The administrator gets a short
 * message, the log gets the reason, and neither gets the client secret.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';
require_once dirname(__DIR__, 4) . '/lib/auth.php';
require_once dirname(__DIR__, 4) . '/lib/CactiOAuth.php';

covers(CactiOAuth::class);
mutates(CactiOAuth::class);

const OAUTH_FAILED   = 'The OAuth2 provider did not authorize Cacti. The Cacti log has the reason.';
const OAUTH_CALLBACK = ['code' => 'the-code', 'state' => 'the-state'];

/**
 * Send one request to oauth2.php.
 *
 * @param array<string, mixed> $scenario The scenario of OAuthCallbackProbe.php.
 *
 * @return array<string, mixed> What the page sent, logged and kept.
 */
function oauth_page(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/OAuthCallbackProbe.php', [json_encode($scenario, JSON_THROW_ON_ERROR)]);
}

describe('a working provider', function () : void {
	test('is sent the administrator with a fresh state', function () : void {
		$result = oauth_page(['request' => []]);

		expect($result['location'])->toStartWith('Location: https://accounts.google.com/')->toContain('state=' . $result['state'])
			->and($result['state'])->not->toBe('the-state')
			->and($result)->toMatchArray(['fatal' => null, 'body' => '', 'log' => [], 'warnings' => []]);
	});

	test('returns the refresh token once', function () : void {
		$result = oauth_page(['request' => OAUTH_CALLBACK, 'reply' => [200, '{"access_token":"a","refresh_token":"<fresh>","expires_in":3600}']]);

		expect($result['body'])->toContain('Refresh Token: &lt;fresh&gt;')
			->and($result)->toMatchArray(['fatal' => null, 'state' => null, 'location' => '', 'log' => [], 'warnings' => []]);
	});
});

describe('a failing provider', function () : void {
	test('is reported without its answer and logged with it', function (array $scenario, string $reason) : void {
		$result = oauth_page($scenario + ['request' => OAUTH_CALLBACK]);

		expect($result)->toMatchArray(['fatal' => null, 'body' => OAUTH_FAILED, 'location' => '', 'warnings' => []])
			->and($result['log'])->toHaveCount(1)
			->and($result['log'][0])->toStartWith('ERROR: ')->toContain($reason);
	})->with([
		'code refused'           => [['reply' => [400, '{"error":"invalid_grant","error_description":"Malformed auth code."}']], 'IdentityProviderException'],
		'answer without token'   => [['reply' => [200, '{}']], 'access_token'],
		'answer that is HTML'    => [['reply' => [502, '<h1>Bad gateway</h1>']], 'UnexpectedValueException'],
		'no client secret saved' => [['secret' => null, 'throw' => 'Connection timed out'], 'Connection timed out'],
		'provider unreachable'   => [['throw' => 'Connection timed out'], 'Connection timed out'],
		'provider not set up'    => [['request' => [], 'construct' => 'Required options not defined'], 'Required options not defined'],
		'no authorization URL'   => [['request' => [], 'authorize' => 'No endpoint'], 'No endpoint'],
		'a code sent as a list'  => [['request' => ['code' => ['x'], 'state' => 'the-state'], 'reply' => [400, '{"error":"invalid_request"}']], 'IdentityProviderException'],
	]);

	test('is logged without the secret and the code when its answer repeats them', function (array $scenario) : void {
		$log = oauth_page($scenario + ['request' => OAUTH_CALLBACK, 'secret' => 'a secret/+'])['log'];

		expect($log)->toHaveCount(1)
			->and($log[0])->toContain('[removed]')->not->toContain('the-code')->not->toContain('a secret/+')->not->toContain('a+secret');
	})->with([
		'code in the description' => [['provider' => 'azure', 'reply' => [400, '{"error":"invalid_grant","error_description":"The code the-code has expired."}']]],
		'both in the message'     => [['throw' => 'POST client_secret=a+secret%2F%2B&code=the-code timed out']],
		'creating the provider'   => [['request' => [], 'construct' => 'bad option a secret/+']],
		'building the URL'        => [['request' => [], 'authorize' => 'bad option a secret/+']],
	]);

	test('ends the attempt, so its state cannot be used again', function () : void {
		expect(oauth_page(['request' => OAUTH_CALLBACK, 'throw' => 'x'])['state'])->toBeNull();
	});
});

describe('a declined authorization', function () : void {
	test('is reported instead of asking the provider again', function (mixed $error, string $logged) : void {
		expect(oauth_page(['request' => ['error' => $error, 'state' => 'the-state']]))
			->toMatchArray(['fatal' => null, 'location' => '', 'body' => OAUTH_FAILED, 'state' => null, 'log' => ['ERROR: OAuth2 authorization failed: ' . $logged], 'warnings' => []]);
	})->with([
		'declined'     => ['access_denied', 'access_denied'],
		'line breaks'  => ["x\nERROR: y", 'xERROR: y'],
		'a long value' => [str_repeat('e', 500), str_repeat('e', 100)],
		'a list'       => [['access_denied'], ''],
	]);
});

test('a callback without the state of this session is refused before the provider is asked', function (array $request, string $state) : void {
	expect(oauth_page(['request' => $request, 'state' => $state, 'throw' => 'the provider was asked']))
		->toMatchArray(['fatal' => null, 'location' => '', 'body' => 'Invalid state', 'state' => null, 'log' => [], 'warnings' => []]);
})->with([
	'another state'        => [['code' => 'the-code', 'state' => 'other'], 'the-state'],
	'no state'             => [['code' => 'the-code'], 'the-state'],
	'state sent as a list' => [['code' => 'the-code', 'state' => ['the-state']], 'the-state'],
	'nothing started'      => [['code' => 'the-code', 'state' => 'the-state'], ''],
	'a declined request'   => [['error' => 'access_denied', 'state' => 'other'], 'the-state'],
]);

describe('the logged reason', function () : void {
	test('names the error without the values Cacti sent', function (string $message, string $logged) : void {
		expect(CactiOAuth::describeFailure(new RuntimeException($message), ['a secret/+', 'the-code', '']))->toBe('RuntimeException: ' . $logged);
	})->with([
		'plain'             => ['timed out', 'timed out'],
		'secret'            => ['sent a secret/+ twice a secret/+', 'sent [removed] twice [removed]'],
		'secret in a query' => ['POST client_secret=a%20secret%2F%2B&code=the-code', 'POST client_secret=[removed]&code=[removed]'],
		'secret in a form'  => ['client_secret=a+secret%2F%2B', 'client_secret=[removed]'],
		'line breaks'       => ["one\r\ntwo", 'onetwo'],
		'escaped for JSON'  => ['{"client_secret":"a secret\/+"}', '{client_secret:[removed]}'],
		'split by a break'  => ["a sec\nret/+", '[removed]'],
		'lower-case codes'  => ['client_secret=a%20secret%2f%2b', 'client_secret=[removed]'],
	]);

	test('names a library error by its short class name', function () : void {
		$failure = new League\OAuth2\Client\Provider\Exception\IdentityProviderException('refused', 400, '');

		expect(CactiOAuth::describeFailure($failure, []))->toBe('IdentityProviderException: refused');
	});

	test('hides a secret that itself holds a character the log drops', function () : void {
		expect(CactiOAuth::describeFailure(new RuntimeException('sent q"uo\\te'), ['q"uo\\te']))->toBe('RuntimeException: sent [removed]');
	});

	test('is cut to a length that fits a log line', function () : void {
		expect(CactiOAuth::describeFailure(new RuntimeException(str_repeat('x', 5000)), []))->toBe('RuntimeException: ' . str_repeat('x', 482));
	});

	test('hides a secret that the cut would have split', function () : void {
		$message = str_repeat('x', 478) . 'a secret/+';

		expect(CactiOAuth::describeFailure(new RuntimeException($message), ['a secret/+']))->not->toContain('a se');
	});
});
