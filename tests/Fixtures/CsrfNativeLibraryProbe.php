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
 * Changed-line coverage evidence for the CSRF library, run without Composer.
 * Every scenario asserts its outcome; any mismatch exits non-zero.
 *
 * Modes, selected by argv[1]:
 *   library         - lib/Csrf and CactiCsrfGuard
 *   auth-transition - cacti_auth_transition() rotating the session secret
 */

namespace Cacti\Tests\CsrfNativeLibraryProbe;

use Cacti\Csrf\Base64Url;
use Cacti\Csrf\Clock;
use Cacti\Csrf\InvalidTokenLifetime;
use Cacti\Csrf\SessionSecretStore;
use Cacti\Csrf\SystemClock;
use Cacti\Csrf\TokenFormat;
use Cacti\Csrf\TokenManager;

$root = dirname(__DIR__, 2);

require $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/lib/csrf.php';

$mode = $argv[1] ?? '';

function check(bool $condition, string $what) : void {
	if (!$condition) {
		fwrite(STDERR, 'FAIL: ' . $what . PHP_EOL);

		exit(1);
	}
}

function clock() : Clock {
	return new class() implements Clock {
		public int $now = 2_000_000_000;

		public function now() : int {
			return $this->now;
		}
	};
}

if ($mode === 'library') {
	session_start();

	check(Base64Url::decode(Base64Url::encode("\xfb\xff")) === "\xfb\xff", 'base64url round trip');
	check(Base64Url::decode('A') === null && Base64Url::decode('a+b') === null, 'base64url rejects bad input');
	check((new SystemClock())->now() > 0, 'system clock');

	try {
		new TokenManager(new SessionSecretStore(), 0);
		check(false, 'zero maximum age refused');
	} catch (InvalidTokenLifetime) {
	}

	$_SESSION[SessionSecretStore::SECRET_KEY]        = '!!';
	$_SESSION[SessionSecretStore::PRE_UPGRADE_KEY]   = ['cacti' => 'AEXyxw4I0mea587gJxpo6xQq8Gf5by7a9FncKvRDLCs', 'empty' => ''];

	$clock   = clock();
	$manager = new TokenManager(new SessionSecretStore(), 7200, $clock);
	check((new TokenManager(new SessionSecretStore()))->maxAge() === null, 'no maximum age by default');
	$guard   = new \CactiCsrfGuard($manager, true, 'secret', 7200);
	$token   = $guard->token();

	check($guard->isEnabled() && $guard->validate($token), 'native token validates');
	check(!$guard->validate(substr($token, 0, -2)), 'truncated token refused');
	check(!$guard->validate('ct1.+'), 'undecodable token refused');
	check(!$manager->isValid('other', $token), 'other intent refused');
	check($manager->maxAge() === 7200, 'maximum age reported');
	check((new SessionSecretStore())->preUpgradeValue('empty', $clock->now, 7200) === null, 'empty pre-upgrade value ignored');
	check($guard->validate('457.IvDW6QvALinnbSa5LP6SZVhkhxO9u5-gtYKf3zt0D7k.Y7WOkHO3GmDXAEPYGcalAhIc93yLw87RjcX56lkNONgbtriKQLZ8basuVQ'), 'pre-upgrade token validates');
	check(!$guard->validate('3f..AAAA'), 'pre-upgrade token with empty key refused');
	check(TokenFormat::detect('nothing') === TokenFormat::Unknown, 'unknown format');

	$time  = (string) time();
	$inner = hash_hmac('sha1', $time . ':' . session_id(), 'secret');
	check($guard->validate('sid:' . hash_hmac('sha1', $inner, 'secret') . ',' . $time), 'csrf-magic token validates');
	check(!$guard->validate('sid:' . hash_hmac('sha1', $inner, 'secret') . ',' . (time() - 7200)), 'expired csrf-magic token refused');
	check(!$guard->validate('sid:bad'), 'malformed csrf-magic token refused');
	check(!(new \CactiCsrfGuard($manager, true))->validate('sid:x,1'), 'csrf-magic needs a secret');

	$clock->now -= TokenManager::CLOCK_SKEW + 1;
	check(!$guard->validate($token), 'token from the future refused');
	$clock->now += TokenManager::CLOCK_SKEW + 1 + 7200;
	check(!$guard->validate($token), 'expired token refused');

	$before = $guard->token();
	check(!isset($_SESSION[SessionSecretStore::PRE_UPGRADE_KEY]), 'window closed');
	$guard->rotate();
	check(!$guard->validate($before) && $guard->validate($guard->token()), 'rotation');

	$_SESSION[SessionSecretStore::PRE_UPGRADE_KEY]   = ['cacti' => 'x'];
	$_SESSION[SessionSecretStore::UPGRADE_UNTIL_KEY] = 'x';
	check((new SessionSecretStore())->preUpgradeValue('cacti', $clock->now, 7200) === null, 'malformed deadline closes the window');

	$guard->setScriptUrl('/cacti/include/js/csrf.js');
	$guard->setNonce('n');
	$html = $guard->rewriteBuffer("<html><head></head><body><form method='post'></form></body></html>");
	check(str_contains($html, "name='__csrf_magic'") && str_contains($html, 'nonce="n"'), 'page decorated');
	check(str_ends_with($guard->rewriteBuffer('<p>'), 'CsrfMagic.end();</script>'), 'end hook appended');

	ini_set('pcre.jit', '0');
	ini_set('pcre.backtrack_limit', '1');
	check(str_contains($guard->rewriteBuffer("<html><form method='post'>"), "<form method='post'><script"), 'regex failure leaves forms unchanged');
	ini_restore('pcre.backtrack_limit');
	ini_restore('pcre.jit');

	$plain = new \CactiCsrfGuard($manager, true);
	check($plain->rewriteBuffer('{}') === '{}', 'non-HTML untouched');
	check(!str_contains($plain->rewriteBuffer("<html><form method='post'>"), 'CsrfMagic'), 'no script URL, no script');

	$disabled = new \CactiCsrfGuard(null, true);
	$disabled->rotate();
	check($disabled->token() === '' && !$disabled->validate($token) && $disabled->rewriteBuffer('<html>') === '<html>', 'disabled guard');

	session_write_close();
	print "PASS: csrf library\n";

	exit(0);
}

if ($mode === 'auth-transition') {
	\cacti_fixture_source_function($root . '/lib/auth.php', 'cacti_auth_transition', __NAMESPACE__);

	define('SESS_USER_REALMS', 'r');
	define('SESS_AUTH_NAMES', 'a');
	define('SESS_TREE_PERMS', 't');
	define('SESS_SIMPLE_PERMS', 's');
	define('SESS_SIMPLE_TEMPLATE_PERMS', 'st');
	define('SESS_USER_PERMS_KEY', 'k');
	define('SESS_USER_2FA', '2');
	define('SESS_USER_LANGUAGE', 'sess_user_language');
	define('OPTIONS_USER', 'ou');
	define('OPTIONS_WEB', 'ow');
	define('POLLER_VERBOSITY_MEDIUM', 3);

	function db_fetch_row_prepared(string $sql, array $params = []) : array {
		return ['locked' => '', 'enabled' => 'on'];
	}

	function kill_session_var(string $name) : void {
		unset($_SESSION[$name]);
	}

	function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP', int $level = 0) : void {
	}

	function csrf_guard() : \CactiCsrfGuard {
		static $guard = null;

		return $guard ??= new \CactiCsrfGuard(new TokenManager(new SessionSecretStore()), true);
	}

	session_start();

	$before = csrf_guard()->token();

	check(cacti_auth_transition(1, 'login'), 'transition completes');
	check(!csrf_guard()->validate($before), 'pre-login token refused');
	check(csrf_guard()->validate(csrf_guard()->token()), 'post-login token accepted');

	session_write_close();
	print "PASS: csrf auth transition\n";

	exit(0);
}

fwrite(STDERR, 'unknown mode' . PHP_EOL);

exit(2);
