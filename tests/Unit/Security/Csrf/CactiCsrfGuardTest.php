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

use Cacti\Csrf\SessionSecretStore;
use Cacti\Csrf\TokenManager;

require_once CACTI_PATH_LIBRARY . '/csrf.php';

mutates(CactiCsrfGuard::class);

/*
 * Build a guard over a real token manager backed by the process $_SESSION.
 * The secret store reads and writes $_SESSION directly, so no session handler
 * is needed; seeding the superglobal is enough.
 */
function csrf_test_guard() : CactiCsrfGuard {
	$_SESSION = [];

	return new CactiCsrfGuard(new TokenManager(new SessionSecretStore()), true);
}

test('a freshly issued token validates', function () {
	$guard = csrf_test_guard();

	expect($guard->validate($guard->token()))->toBeTrue();
});

test('a mutated token does not validate', function () {
	$guard = csrf_test_guard();
	$token = $guard->token();

	expect($guard->validate($token . 'x'))->toBeFalse();
	expect($guard->validate(strrev($token)))->toBeFalse();
});

/*
 * Every token() call returns a freshly masked encoding to mitigate BREACH.
 * The hidden form field and the JS global therefore hold different strings on
 * the same page render, and both must validate.  This looks like a bug and is
 * not one.
 */
test('two issued tokens differ and both validate', function () {
	$guard = csrf_test_guard();

	$first  = $guard->token();
	$second = $guard->token();

	expect($first)->not->toBe($second);
	expect($guard->validate($first))->toBeTrue();
	expect($guard->validate($second))->toBeTrue();
});

test('empty and malformed values are rejected', function () {
	$guard = csrf_test_guard();
	$guard->token();

	expect($guard->validate(''))->toBeFalse();
	expect($guard->validate('not-a-token'))->toBeFalse();
});

test('a disabled guard issues nothing and validates nothing', function () {
	$guard = new CactiCsrfGuard(null, false);

	expect($guard->isEnabled())->toBeFalse();
	expect($guard->token())->toBe('');
	expect($guard->validate('anything'))->toBeFalse();
});

test('a guard built without a manager is disabled even when asked to be enabled', function () {
	$guard = new CactiCsrfGuard(null, true);

	expect($guard->isEnabled())->toBeFalse()
		->and($guard->token())->toBe('');
});

test('a guard with a manager but disabled issues nothing and validates nothing', function () {
	$_SESSION = [];

	$manager = new TokenManager(new SessionSecretStore());
	$guard   = new CactiCsrfGuard($manager, false);
	$token   = $manager->issue(CactiCsrfGuard::INTENTION_GLOBAL);

	expect($guard->isEnabled())->toBeFalse()
		->and($guard->token())->toBe('')
		->and($guard->validate($token))->toBeFalse();
});

test('tokens are issued for the global intention', function () {
	$_SESSION = [];

	$manager = new TokenManager(new SessionSecretStore());
	$guard   = new CactiCsrfGuard($manager, true);

	expect($manager->isValid('cacti', $guard->token()))->toBeTrue()
		->and(CactiCsrfGuard::INTENTION_GLOBAL)->toBe('cacti')
		->and(CactiCsrfGuard::INPUT_NAME)->toBe('__csrf_magic');
});

test('rotation invalidates tokens issued before it and the guard keeps working', function () {
	$guard  = csrf_test_guard();
	$before = $guard->token();

	$guard->rotate();

	expect($guard->validate($before))->toBeFalse()
		->and($guard->validate($guard->token()))->toBeTrue();
});

test('rotating a disabled guard does nothing', function () {
	$_SESSION = [];

	$guard = new CactiCsrfGuard(new TokenManager(new SessionSecretStore()), false);
	$guard->rotate();

	expect($_SESSION)->toBe([]);
});

test('a token from another session does not validate', function () {
	$token = csrf_test_guard()->token();

	expect(csrf_test_guard()->validate($token))->toBeFalse();
});

test('the guard constants keep their types and values', function () {
	$class = new ReflectionClass(CactiCsrfGuard::class);

	expect((string) $class->getReflectionConstant('INTENTION_GLOBAL')->getType())->toBe('string')
		->and((string) $class->getReflectionConstant('INPUT_NAME')->getType())->toBe('string')
		->and(CactiCsrfGuard::INTENTION_GLOBAL)->toBe('cacti')
		->and(CactiCsrfGuard::INPUT_NAME)->toBe('__csrf_magic');
});
