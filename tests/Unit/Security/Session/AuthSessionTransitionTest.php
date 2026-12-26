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
 * Nothing regenerated the session id when a session became authenticated.
 * auth_login.php, the remember-me restore and the basic-auth branch each set
 * the session user id straight onto whatever id the request arrived with, so
 * an id planted before the login stayed valid after it.
 *
 * 1.2.x closed this under GHSA-273r-qr93-wgcp with cacti_auth_transition().
 * The helper never reached this branch, so these tests pin both the helper and
 * the three call sites that have to use it.
 */

$authSource      = file_get_contents(dirname(__DIR__, 4) . '/lib/auth.php');
$includeSource   = file_get_contents(dirname(__DIR__, 4) . '/include/auth.php');
$loginSource     = file_get_contents(dirname(__DIR__, 4) . '/auth_login.php');

// --- the helper ---

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/lib/auth.php';

/** Session keys cacti_auth_transition() must drop, as they are named in the session. */
function auth_transition_cache_keys(): array {
	return [
		SESS_USER_REALMS,
		SESS_AUTH_NAMES,
		SESS_TREE_PERMS,
		SESS_SIMPLE_PERMS,
		SESS_SIMPLE_TEMPLATE_PERMS,
		SESS_USER_PERMS_KEY,
		SESS_USER_2FA,
		OPTIONS_USER,
		OPTIONS_WEB,
	];
}

beforeEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$db = new FakeMySQLPDO();
	$db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, locked TEXT, enabled TEXT)');
	$db->exec("INSERT INTO user_auth (id, locked, enabled) VALUES (1, '', 'on'), (2, 'on', 'on'), (3, '', ''), (4, 'on', '')");

	// CactiTestCase restores the connection and the session this replaces
	$database_sessions["$database_hostname:$database_port:$database_default"] = $db;

	// what the request held before it signed in, for whichever identity it was
	$_SESSION = ['marker' => 'kept'];

	foreach (auth_transition_cache_keys() as $key) {
		$_SESSION[$key] = 'cached for the previous identity';
	}

	$_SESSION['sess_fresh_auth']    = time();
	$_SESSION['sess_mfa_challenge'] = 'pending';
});

test('the transition helper issues a new session id', function () {
	$options = [];

	foreach (['session.use_cookies' => '0', 'session.cache_limiter' => ''] as $name => $value) {
		$options[$name] = ini_set($name, $value);
	}

	$path = session_save_path();
	session_save_path(sys_get_temp_dir());
	session_id('cactiauthtransition' . bin2hex(random_bytes(8)));

	try {
		expect(session_start())->toBeTrue();

		$before = session_id();

		expect(cacti_auth_transition(1, 'login'))->toBeTrue()
			->and(session_status())->toBe(PHP_SESSION_ACTIVE)
			->and(session_id())->not->toBe($before)
			->and(session_id())->not->toBe('');
	} finally {
		if (session_status() === PHP_SESSION_ACTIVE) {
			$id = session_id();
			session_destroy();
			@unlink(sys_get_temp_dir() . '/sess_' . $id);
		}

		session_save_path($path);

		foreach ($options as $name => $value) {
			ini_set($name, $value);
		}
	}
});

test('a failed session regeneration blocks the transition', function () use ($authSource) {
	// session_regenerate_id() cannot be made to fail from a test, so the
	// block-on-failure branch is only visible in the source: it has to log and
	// return false before the cached permissions are dropped.
	$failure = strpos($authSource, 'if (!session_regenerate_id(true)) {');

	expect($failure)->not->toBeFalse()
		->and($authSource)->toContain('SECURITY: auth transition blocked because session regeneration failed')
		->and(strpos($authSource, 'return false;', $failure))
		->toBeLessThan(strpos($authSource, 'kill_session_var(SESS_USER_REALMS);', $failure));
});

test('the transition helper fails closed for a missing, locked or disabled account', function (int $user_id) {
	$before = $_SESSION;

	expect(cacti_auth_transition($user_id, 'login'))->toBeFalse()
		// nothing was dropped or rotated: the request keeps exactly what it had
		->and($_SESSION)->toBe($before);
})->with([
	'locked'              => 2,
	'disabled'            => 3,
	'locked and disabled' => 4,
	'absent'              => 99,
]);

test('the transition helper lets an enabled, unlocked account in', function () {
	expect(cacti_auth_transition(1, 'login'))->toBeTrue();
});

test('the transition helper drops the cached permissions', function (string $cache) {
	expect(cacti_auth_transition(1, 'login'))->toBeTrue()
		->and($_SESSION)->not->toHaveKey(constant($cache))
		// only the identity-bound state goes
		->and($_SESSION['marker'])->toBe('kept');
})->with([
	'SESS_USER_REALMS',
	'SESS_AUTH_NAMES',
	'SESS_TREE_PERMS',
	'SESS_SIMPLE_PERMS',
	'SESS_SIMPLE_TEMPLATE_PERMS',
	'SESS_USER_PERMS_KEY',
	'SESS_USER_2FA',
	'OPTIONS_USER',
	'OPTIONS_WEB',
]);

test('the transition helper drops the fresh-auth and mfa state', function () {
	expect(cacti_auth_transition(1, 'login'))->toBeTrue()
		->and($_SESSION)->not->toHaveKey('sess_fresh_auth')
		->and($_SESSION)->not->toHaveKey('sess_mfa_challenge');
});

// --- the call sites ---

test('the remember-me restore transitions before trusting the cookie', function () use ($includeSource) {
	expect($includeSource)->toContain("cacti_auth_transition((int) \$cookie_user, 'cookie_restore')");
	expect($includeSource)->not->toContain("if (\$cookie_user !== false) {\n\t\t\t\$_SESSION[SESS_USER_ID]");
});

test('remember-me authentication rejects locked users before rotation and clears a raced cookie', function () use ($authSource, $includeSource) {
	expect($authSource)->toContain("(\$user_info['locked'] ?? '') == 'on'")
		->and($authSource)->toContain('if (!auth_cookie_user_currently_allowed($user_info) || !secpass_login_expiry_check(')
		->and($includeSource)->toContainInOrder("cacti_auth_transition((int) \$cookie_user, 'cookie_restore')", 'set_auth_cookie($cookie_row);')
		->and($includeSource)->toContain("} else {\n\t\t\t\t// The account may have been locked after cookie validation.\n\t\t\t\tclear_auth_cookie();");
});

test('basic auth transitions before setting the session user', function () use ($includeSource) {
	expect($includeSource)->toContain("cacti_auth_transition((int) \$current_user['id'], 'basic_auth')");
});

test('password login transitions before setting the session user', function () use ($loginSource) {
	expect($loginSource)->toContainInOrder("cacti_auth_transition((int) \$user['id'], 'login')", 'set_auth_cookie($user);');
});

// --- the sweep: no site may set the session user without transitioning ---

test('every authenticated transition is covered', function () use ($includeSource, $loginSource) {
	$uncovered = [];

	foreach (['include/auth.php' => $includeSource, 'auth_login.php' => $loginSource] as $name => $source) {
		$lines = explode("\n", $source);

		foreach ($lines as $i => $line) {
			// an assignment, not a == or === comparison
			if (!preg_match('/\$_SESSION\[SESS_USER_ID\]\s*=(?!=)/', $line)) {
				continue;
			}

			// the guest account is not a privilege gain and is exempt
			$window = implode("\n", array_slice($lines, max(0, $i - 20), 21));

			if (str_contains($window, 'guest_user_id')) {
				continue;
			}

			if (!str_contains($window, 'cacti_auth_transition')) {
				$uncovered[] = $name . ':' . ($i + 1) . ' ' . trim($line);
			}
		}
	}

	expect($uncovered)->toBe([]);
});
