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
 * Token Lifetime in an open session. include/auth.php asks for the second
 * factor again once the verification is older than the setting, and
 * auth_2fa.php reaches the same answer for the same session, or the two would
 * redirect to each other without end.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

const SECOND_FACTOR_FORM = 'Location: /cacti/auth_2fa.php';
const SECOND_FACTOR_DAY  = 86400;

/**
 * Send one request of a signed-in user through the second factor check.
 *
 * @param array<string, mixed> $scenario The scenario of SecondFactorGateProbe.php.
 *
 * @return array<string, mixed> What the request received and the session holds.
 */
function second_factor_gate(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/SecondFactorGateProbe.php', [json_encode($scenario, JSON_THROW_ON_ERROR)]);
}

/**
 * Send one request to auth_2fa.php.
 *
 * @param string               $mode    The mode of AuthSecondFactorProbe.php.
 * @param array<string, mixed> $options The lifetime, session time and User-Agent.
 *
 * @return array<string, mixed> What the page decided, sent and stored.
 */
function second_factor_page(string $mode, array $options = []) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/AuthSecondFactorProbe.php', [$mode, ':memory:', '1', json_encode($options, JSON_THROW_ON_ERROR)]);
}

describe('an open session', function () : void {
	test('is asked for the second factor again after the Token Lifetime', function (array $scenario) : void {
		expect(second_factor_gate($scenario))->toMatchArray(['location' => SECOND_FACTOR_FORM, 'continues' => false, 'verified_ago' => null, 'body' => '']);
	})->with([
		'default lifetime, one minute over' => [['verified_ago' => SECOND_FACTOR_DAY + 60]],
		'one week, one minute over'         => [['verified_ago' => 7 * SECOND_FACTOR_DAY + 60, 'lifetime' => '10080']],
		'lifetime lowered afterwards'       => [['verified_ago' => 2 * SECOND_FACTOR_DAY, 'lifetime' => '1440']],
		'setting without a usable value'    => [['verified_ago' => 3660, 'lifetime' => '']],
		'never verified'                    => [[]],
		'enrolled after the session began'  => [['verified' => true]],
	]);

	test('continues within the Token Lifetime and keeps its time', function (array $scenario) : void {
		$result = second_factor_gate($scenario);

		expect($result)->toMatchArray(['location' => '', 'continues' => true, 'body' => ''])
			->and($result['verified_ago'])->toBeGreaterThanOrEqual($scenario['verified_ago'])->toBeLessThan($scenario['verified_ago'] + 30);
	})->with([
		'just verified'                  => [['verified_ago' => 0]],
		'default lifetime, nearly over'  => [['verified_ago' => SECOND_FACTOR_DAY - 60]],
		'one week, nearly over'          => [['verified_ago' => 7 * SECOND_FACTOR_DAY - 60, 'lifetime' => '10080']],
		'setting without a usable value' => [['verified_ago' => 3540, 'lifetime' => '']],
	]);

	test('continues when no second factor applies to it', function (array $scenario, bool $renewed) : void {
		$result = second_factor_gate($scenario);

		expect($result)->toMatchArray(['location' => '', 'continues' => true, 'body' => ''])
			->and($result['verified_ago'] < 30)->toBe($renewed);
	})->with([
		'not enrolled'        => [['verified_ago' => 2 * SECOND_FACTOR_DAY, 'tfa_enabled' => ''], true],
		// auth_2fa.php reads this value as not enrolled too
		'a flag of 0'                       => [['verified_ago' => 2 * SECOND_FACTOR_DAY, 'tfa_enabled' => '0'], true],
		'switched off by the administrator' => [['verified_ago' => 2 * SECOND_FACTOR_DAY, 'enabled' => ''], false],
	]);
});

describe('a background request after the Token Lifetime', function () : void {
	// Following the redirect would put the token form inside the open page.
	test('is refused in the format its caller reads', function (array $scenario, int $code) : void {
		$result = second_factor_gate($scenario + ['verified_ago' => 2 * SECOND_FACTOR_DAY]);

		expect($result)->toMatchArray(['location' => '', 'continues' => false, 'code' => $code, 'verified_ago' => null])
			->and($result['body'])->toContain('You must verify your second factor');

		if (!isset($scenario['auth_text'])) {
			expect(json_decode($result['body'], true, 8, JSON_THROW_ON_ERROR))->toMatchArray(['status' => '403', 'statusText' => '2FA Verification']);
		}
	})->with([
		'graph_json.php'    => [['auth_json' => true], 200],
		'graph_image.php'   => [['auth_text' => true], 200],
		'AJAX JSON request' => [['ajax' => 'application/json, text/javascript, */*; q=0.01'], 403],
	]);

	test('for a page part reloads the page, which leads to the token form', function () : void {
		$result = second_factor_gate(['verified_ago' => 2 * SECOND_FACTOR_DAY, 'ajax' => 'text/html, */*; q=0.01']);

		expect($result)->toMatchArray(['location' => '', 'continues' => false, 'code' => 200])
			->and($result['body'])->toContain('cactiRedirect')->not->toContain('<form');
	});
});

test('the check and the token page agree on every session, so they cannot loop', function (int $age, string $lifetime) : void {
	$gate = second_factor_gate(['verified_ago' => $age, 'lifetime' => $lifetime]);
	$page = second_factor_page('visit', ['verified' => time() - $age, 'lifetime' => $lifetime]);

	expect($page['authenticated'])->toBe($gate['continues']);
})->with([0, 3540, 3660, SECOND_FACTOR_DAY - 60, SECOND_FACTOR_DAY + 60, 8 * SECOND_FACTOR_DAY])->with(['1440', '10080', '0', '']);

describe('the remembered second factor cookie', function () : void {
	test('lasts as long as the verification it carries', function (string $lifetime, int $seconds) : void {
		$before = time();
		$result = second_factor_page('valid', ['lifetime' => $lifetime]);

		expect($result['authenticated'])->toBeTrue()
			->and($result['cookies'])->toHaveCount(1)
			->and($result['cookies'][0][2])->toBeGreaterThanOrEqual($before + $seconds)->toBeLessThan($before + $seconds + 30);
	})->with(['one day' => ['1440', 86400], 'one week' => ['10080', 604800], 'zero' => ['0', 3600], 'empty' => ['', 3600]]);

	test('is not sent for a wrong code', function () : void {
		expect(second_factor_page('invalid')['cookies'])->toBe([]);
	});

	test('is refused once it is older than the lifetime', function (int $age, bool $accepted) : void {
		expect(second_factor_page('cookie', ['cookie_time' => time() - $age])['authenticated'])->toBe($accepted);
	})->with(['nearly over' => [3540, true], 'over' => [3660, false]]);

	test('works for a client that sends no User-Agent header', function (string $mode) : void {
		expect(second_factor_page($mode, ['agent' => null]))->toMatchArray(['authenticated' => true, 'warnings' => []]);
	})->with(['entering a code' => ['valid'], 'returning with the cookie' => ['cookie']]);
});

describe('the User Log', function () : void {
	// 0 is Failed and 2 is Success - Token; 3 would be shown as a password change
	test('records a code for the account that entered it', function (string $mode, int $result) : void {
		expect(second_factor_page($mode)['user_log'])->toBe([['fixture1', 1, $result]]);
	})->with(['accepted' => ['valid', 2], 'wrong' => ['invalid', 0], 'locked account' => ['locked', 0], 'throttled' => ['throttled', 0]]);
});
