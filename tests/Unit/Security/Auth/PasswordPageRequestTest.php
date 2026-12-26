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
 * One request to the password reset page or the change password page.
 * tests/Fixtures/Core/PasswordPageProbe.php runs the unchanged page in its own
 * process, so these tests see what it answers, stores and mails.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

const RESET_PAGE       = 'auth_resetpassword.php';
const CHANGE_PAGE      = 'auth_changepassword.php';
const RESET_REPLY      = 'Reset password token was sent. Check your mailbox';
const NEW_PASSWORD     = ['password' => 'brand new', 'password_confirm' => 'brand new'];
const RESET_SUBMISSION = ['action' => 'resetpassword', 'hash' => 'abc123'] + NEW_PASSWORD;
const CHANGE_REQUEST   = ['action' => 'changepassword', 'current_password' => 'current one'] + NEW_PASSWORD;

/**
 * Send one request to a password page.
 *
 * @param string               $page    The page to run.
 * @param array<string, mixed> $request The request variables.
 * @param array<string, mixed> $options Other keys of the probe scenario.
 *
 * @return array<string, mixed> What the page answered and stored.
 */
function password_page(string $page, array $request, array $options = []) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/PasswordPageProbe.php',
		[json_encode(['page' => $page, 'request' => $request] + $options, JSON_THROW_ON_ERROR)]);
}

/**
 * The limits a page puts on its visible text and password fields.
 *
 * @param string $html The printed form.
 *
 * @return array<string, string> The maxlength attribute by field name, '' without a limit.
 */
function password_page_limits(string $html) : array {
	$document = new DOMDocument();
	$document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
	$limits = [];

	foreach ((new DOMXPath($document))->query('//input[@name and (@type="password" or @type="text")]') as $input) {
		$limits[$input->getAttribute('name')] = $input->getAttribute('maxlength');
	}

	return $limits;
}

dataset('password actions', [
	'reset request'   => [RESET_PAGE, ['action' => 'resetrequest', 'identity' => 'john.doe']],
	'reset password'  => [RESET_PAGE, RESET_SUBMISSION],
	'change password' => [CHANGE_PAGE, CHANGE_REQUEST],
]);

describe('POST only', function () : void {
	test('a password action changes nothing unless it is posted', function (string $page, array $request, string $method) : void {
		expect(password_page($page, $request, ['method' => $method]))
			->toMatchArray(['status' => 405, 'hashes' => ['abc123'], 'mails' => [], 'changed' => false, 'user_log' => [], 'throttled' => []]);
	})->with('password actions')->with(['GET', 'HEAD', 'PUT']);

	test('a password action changes nothing without a valid token', function (string $page, array $request) : void {
		expect(password_page($page, $request, ['token' => false]))
			->toMatchArray(['status' => 403, 'hashes' => ['abc123'], 'mails' => [], 'changed' => false, 'user_log' => [], 'throttled' => []]);
	})->with('password actions');

	test('an account without a password is not changed by a link', function () : void {
		$user = ['users' => [[7, 'john.doe', '', [], 'john@example.org']]];

		expect(password_page(CHANGE_PAGE, ['action' => 'changepassword'] + NEW_PASSWORD, $user + ['method' => 'GET']))
			->toMatchArray(['status' => 405, 'changed' => false])
			->and(password_page(CHANGE_PAGE, ['action' => 'changepassword'] + NEW_PASSWORD, $user)['changed'])->toBeTrue();
	});

	test('the mailed link still opens the form with a GET', function () : void {
		expect(password_page(RESET_PAGE, ['action' => 'formreset', 'hash' => 'abc123'], ['method' => 'GET']))
			->toMatchArray(['status' => 200, 'action' => 'formreset', 'message' => '']);
	});
});

describe('reset request', function () : void {
	test('an account is mailed a link whatever characters its user name has', function (string $username) : void {
		$result = password_page(RESET_PAGE, ['action' => 'resetrequest', 'identity' => $username], ['users' => [[7, $username, 'current one', [], 'john@example.org']]]);

		expect($result)->toMatchArray(['validation_error' => null, 'message' => RESET_REPLY, 'mails' => ['john@example.org'], 'hashes' => ['freshhash'], 'warnings' => []]);
	})->with(['john', 'john.doe', 'john_doe', 'john-doe', 'DOMAIN\\john', 'john@site', 'John Doe']);

	test('an account is found by its e-mail address', function () : void {
		expect(password_page(RESET_PAGE, ['action' => 'resetrequest', 'identity' => 'john@example.org']))
			->toMatchArray(['message' => RESET_REPLY, 'mails' => ['john@example.org']]);
	});

	test('the reply does not tell whether the account exists', function (mixed $identity) : void {
		$known   = password_page(RESET_PAGE, ['action' => 'resetrequest', 'identity' => 'john.doe']);
		$unknown = password_page(RESET_PAGE, ['action' => 'resetrequest', 'identity' => $identity]);
		$reply   = ['status', 'fatal', 'validation_error', 'action', 'message', 'return', 'raised', 'body'];

		expect(array_intersect_key($unknown, array_flip($reply)))->toBe(array_intersect_key($known, array_flip($reply)))
			->and($unknown['mails'])->toBe([])
			->and($unknown['hashes'])->toBe(['abc123']);
	})->with([
		'plain name'     => ['nobody'],
		'dotted name'    => ['no.body'],
		'e-mail address' => ['nobody@example.org'],
		'markup'         => ['<b>nobody</b>'],
		'empty'          => [''],
		'a list'         => [['john.doe']],
	]);

	test('an account whose name User Management would refuse is not looked up', function () : void {
		expect(password_page(RESET_PAGE, ['action' => 'resetrequest', 'identity' => "o'brien"], ['users' => [[7, "o'brien", 'current one', [], 'john@example.org']]]))
			->toMatchArray(['message' => RESET_REPLY, 'mails' => [], 'hashes' => ['abc123']]);
	});

	test('a request is counted for throttling before the account is looked up', function () : void {
		expect(password_page(RESET_PAGE, ['action' => 'resetrequest', 'identity' => 'no.body'])['throttled'])->toBe([['reset', 'no.body']]);
	});
});

describe('new password', function () : void {
	test('a refused password is explained and the form stays open', function (array $fields, array $config, string $message) : void {
		expect(password_page(RESET_PAGE, $fields + RESET_SUBMISSION, ['config' => $config]))
			->toMatchArray(['action' => 'formreset', 'message' => $message, 'changed' => false, 'hashes' => ['abc123'], 'return' => '/cacti/index.php', 'warnings' => []]);
	})->with([
		'used before'     => [['password' => 'used before', 'password_confirm' => 'used before'], ['secpass_history' => '3'], 'You cannot use a previously entered password!'],
		'too short'       => [[], ['secpass_minlen' => '20'], 'Password must be at least 20 characters!'],
		'not the same'    => [['password_confirm' => 'other'], [], 'Your new passwords do not match, please retype.'],
		'the current one' => [['password' => 'current one', 'password_confirm' => 'current one'], [], 'Your new password cannot be the same as the old password. Please try again.'],
		'empty'           => [['password' => '', 'password_confirm' => ''], [], 'Please enter your new Cacti password.'],
		'lists'           => [['password' => ['x'], 'password_confirm' => ['x']], [], 'Please enter your new Cacti password.'],
	]);

	test('only a link that was sent opens the form or stores a password', function (mixed $hash, string $action) : void {
		expect(password_page(RESET_PAGE, ['hash' => $hash, 'action' => $action] + RESET_SUBMISSION))
			->toMatchArray(['fatal' => null, 'validation_error' => null, 'action' => 'formidentity', 'message' => 'Incorrect resetlink hash', 'changed' => false, 'warnings' => []]);
	})->with(['unknown or expired' => ['def456'], 'other characters' => ['bad-hash!'], 'a line break' => ["abc123\n"], 'empty' => [''], 'a list' => [['abc123']]])->with(['formreset', 'resetpassword']);

	test('a stored password is logged for the account it belongs to', function (string $page, array $request) : void {
		expect(password_page($page, $request))->toMatchArray(['status' => 302, 'changed' => true, 'raised' => ['password_success'], 'user_log' => [['john.doe', 7, 3]]]);
	})->with([
		'reset'  => [RESET_PAGE, RESET_SUBMISSION],
		'change' => [CHANGE_PAGE, CHANGE_REQUEST],
	]);
});

test('a message reaches the footer as text, which escapes it', function (string $page) : void {
	$source = (string) file_get_contents(dirname(__DIR__, 4) . '/' . $page);

	expect(preg_match_all('/\$errorMessage\s*=\s*(.*);/', $source, $values))->toBeGreaterThan(4)
		->and(array_filter($values[1], static fn (string $value) : bool => str_contains($value, '<')))->toBe([]);
})->with([RESET_PAGE, CHANGE_PAGE]);

describe('field lengths', function () : void {
	// A browser drops the characters past maxlength without a message, so a
	// limit on one form that another lacks refuses a correct password.
	test('no form limits the length of a password', function (string $page, array $request, array $fields) : void {
		$limits = password_page_limits(password_page($page, $request, ['method' => 'GET', 'form' => true])['body']);

		expect(array_intersect_key($limits, array_flip($fields)))->toBe(array_fill_keys($fields, ''));
	})->with([
		'reset'  => [RESET_PAGE, ['action' => 'formreset', 'hash' => 'abc123'], ['password', 'password_confirm']],
		'change' => [CHANGE_PAGE, [], ['current_password', 'password', 'password_confirm']],
	]);

	test('the sign-in form takes a whole password and a whole user name', function () : void {
		$source = preg_replace('/<\?php.*?\?>/', '', (string) file_get_contents(dirname(__DIR__, 4) . '/auth_login.php'));

		expect(preg_match_all('/<input type=\'(?:text|password)\'.*?name=\'login_(?:username|password)\'.*?>/', $source, $inputs))->toBe(2);

		$limits = password_page_limits(implode('', $inputs[0]));

		// user_auth.username holds 50 characters
		expect($limits)->toBe(['login_username' => '50', 'login_password' => '']);
	});

	test('the reset form takes the longest e-mail address Cacti stores', function () : void {
		$schema = (string) file_get_contents(dirname(__DIR__, 4) . '/cacti.sql');

		expect(preg_match('/CREATE TABLE `user_auth` \(.*?`email_address` varchar\((\d+)\)/s', $schema, $column))->toBe(1)
			->and(password_page_limits(password_page(RESET_PAGE, [], ['method' => 'GET', 'form' => true])['body']))->toBe(['identity' => $column[1]]);
	});
});

describe('change password with a second factor', function () : void {
	test('an account that has not entered its token is sent to enter it', function (array $verified, array $request, string $method) : void {
		$result = password_page(CHANGE_PAGE, $request, ['method' => $method, 'tfa_enabled' => 'on', 'session' => ['sess_user_id' => 7] + $verified]);

		expect($result)->toMatchArray(['second_factor' => [false, false], 'changed' => false, 'user_log' => [], 'raised' => [], 'fatal' => null, 'warnings' => []]);
	})->with([
		'never entered'    => [[]],
		'entered long ago' => [['sess_user_2fa' => 1]],
		'no time recorded' => [['sess_user_2fa' => true]],
	])->with([
		'the form'   => [[], 'GET'],
		'the change' => [CHANGE_REQUEST, 'POST'],
	]);

	test('an account that entered its token, or has none, may change the password', function (string $flag, array $verified) : void {
		expect(password_page(CHANGE_PAGE, CHANGE_REQUEST, ['tfa_enabled' => $flag, 'session' => ['sess_user_id' => 7] + $verified])['changed'])->toBeTrue();
	})->with([
		'entered'          => ['on', ['sess_user_2fa' => PHP_INT_MAX]],
		'not enrolled'     => ['', []],
		'not enrolled (0)' => ['0', []],
	]);

	test('the switch of the administrator decides', function () : void {
		expect(password_page(CHANGE_PAGE, CHANGE_REQUEST, ['tfa_enabled' => 'on', 'config' => ['secpass_2fa_enabled' => '']])['changed'])->toBeTrue();
	});
});

test('a current password that a form had cut is accepted whole', function (string $typed, bool $accepted) : void {
	$result = password_page(CHANGE_PAGE, ['current_password' => $typed] + CHANGE_REQUEST, ['users' => [[7, 'john.doe', str_repeat('a', 25), [], 'john@example.org']]]);

	expect($result['changed'])->toBe($accepted);
})->with([
	'the whole password' => [str_repeat('a', 25) . 'the rest', true],
	'its first 25'       => [str_repeat('a', 25), true],
	'too short'          => [str_repeat('a', 24), false],
	'another start'      => ['b' . str_repeat('a', 24) . 'the rest', false],
]);

test('a user whose password had been cut may set the whole one', function () : void {
	$whole = str_repeat('a', 25) . 'the rest';

	expect(password_page(CHANGE_PAGE, ['action' => 'changepassword', 'current_password' => $whole, 'password' => $whole, 'password_confirm' => $whole],
		['config' => ['secpass_history' => '3'], 'users' => [[7, 'john.doe', str_repeat('a', 25), [], 'john@example.org']]])['changed'])->toBeTrue();
});
