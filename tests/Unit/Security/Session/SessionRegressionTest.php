<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Consolidated session-handling regression tests.
 *
 * Combines the previously separate per-advisory test files for:
 * GHSA-273r-qr93-wgcp, GHSA-6rvg-2vm8-5wrf, and GHSA-rx6j-2pxr-p6gj.
 *
 * Each test below keeps its original GHSA identifier in its description
 * so the advisory it guards against remains traceable.
 */

namespace SessionRegressionTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function session_call($name, $args = array()) {
	$GLOBALS['session_calls'][] = array($name, $args, $_SESSION['sess_user_id'] ?? null);
}

function cacti_session_start(...$args) {
	session_call('start', $args);
}

function cacti_session_regenerate() {
	session_call('regenerate');
}

function cacti_session_destroy() {
	session_call('destroy');

	$_SESSION = array();
}

function cacti_auth_transition(...$args) {
	session_call('transition', $args);

	return $GLOBALS['session_transition'];
}

function __($text) {
	return $text;
}

function db_execute_prepared($sql, $params = array()) {
	return true;
}

/**
 * Run the part of auth_login.php that opens the session of a user who signed in.
 *
 * @param bool $transition The answer of cacti_auth_transition()
 *
 * @return array The variables the block leaves
 */
function session_form_login($transition) {
	$GLOBALS['session_calls']      = array();
	$GLOBALS['session_transition'] = $transition;

	// what an earlier visitor of this browser could have left
	$_SESSION = array();

	return \cacti_fixture_source_block(
		__DIR__ . '/../../../../auth_login.php',
		__NAMESPACE__,
		'#(/\* avoid session fixation \*/.*?)/\* a locked account falls through#s',
		array('user' => array('id' => 7), 'auth_method' => 1, 'error' => false, 'error_msg' => '', 'username' => 'user', 'client_addr' => '192.0.2.10')
	);
}

$authLoginSource   = file_get_contents(__DIR__ . '/../../../../auth_login.php');
$includeAuthSource = file_get_contents(__DIR__ . '/../../../../include/auth.php');
$libAuthSource     = file_get_contents(__DIR__ . '/../../../../lib/auth.php');

// GHSA-273r: session fixation across login / cookie-restore / basic-auth transitions.
test('GHSA-273r: cacti_auth_transition rotates the session id', function () use ($libAuthSource) {
	// The shared auth-transition helper must call session_regenerate_id(true)
	// so every entry point that goes through it gets a fresh session id.
	$start = strpos($libAuthSource, 'function cacti_auth_transition(');
	expect($start)->not->toBeFalse();

	$body = substr($libAuthSource, $start, 4000);
	expect($body)->toContain('session_regenerate_id(true);');
});

test('GHSA-273r: form login starts a new session, sets the user and then routes through cacti_auth_transition', function () use ($authLoginSource) {
	$result = session_form_login(true);

	expect($GLOBALS['session_calls'])->toBe(array(
		array('start', array(true), null),
		array('transition', array(7, 'login'), 7),
	))
		->and($result['error'])->toBeFalse()
		->and($_SESSION['sess_user_id'])->toBe(7);

	// the page sets the user nowhere else
	expect(substr_count($authLoginSource, "\$_SESSION['sess_user_id'] ="))->toBe(1);
});

test('GHSA-273r: a sign-in that cacti_auth_transition refuses leaves no session', function () use ($authLoginSource) {
	$result = session_form_login(false);

	expect(array_column($GLOBALS['session_calls'], 0))->toBe(array('start', 'transition', 'destroy', 'start', 'regenerate'))
		->and($result['error'])->toBeTrue()
		->and($_SESSION)->toBe(array());

	// the redirect and the remember-me cookie are behind the check of $error
	$refusal = strpos($authLoginSource, '/* a locked account falls through');
	$tail    = substr($authLoginSource, $refusal, 1800);

	expect($tail)->toMatch('/^[^\n]*\n\s*if \(!\$error\) \{.*set_auth_cookie\(\$user\);.*auth_login_redirect\(/s');
});

test('GHSA-273r: cookie-restore path routes through cacti_auth_transition', function () use ($includeAuthSource) {
	// Without this guard, an attacker who pre-seeded the session cookie
	// inherits the authenticated session when the remember-me cookie restores.
	$transitionPos = strpos($includeAuthSource, "cacti_auth_transition((int)\$cookie_user, 'cookie_restore')");
	$assignPos     = strpos($includeAuthSource, "\$_SESSION['sess_user_id'] = \$cookie_user");

	expect($transitionPos)->not->toBeFalse();
	expect($assignPos)->not->toBeFalse();
	expect($transitionPos)->toBeLessThan($assignPos);
});

test('GHSA-273r: basic-auth path routes through cacti_auth_transition', function () use ($includeAuthSource) {
	$transitionPos = strpos($includeAuthSource, "cacti_auth_transition((int)\$current_user['id'], 'basic_auth')");
	$assignPos     = strpos($includeAuthSource, "\$_SESSION['sess_user_id'] = \$current_user['id']");

	expect($transitionPos)->not->toBeFalse();
	expect($assignPos)->not->toBeFalse();
	expect($transitionPos)->toBeLessThan($assignPos);
});

// GHSA-6rvg: guest session must be fully wiped before a real session reuses it.
test('GHSA-6rvg: guest session wipe is gated by get_guest_account comparison', function () use ($includeAuthSource) {
	// The wipe block only runs when the current session belongs to the
	// guest account; otherwise a regular user session would be killed.
	expect($includeAuthSource)->toContain("if (get_guest_account() === \$_SESSION['sess_user_id']) {");
});

test('GHSA-6rvg: guest wipe chain is kill -> destroy -> start -> regenerate', function () use ($includeAuthSource) {
	// Locate the exact guest-gated block and confirm the calls appear in
	// the required order inside it. The destroy ends the session, so the
	// new id is made after the session is started again.
	$gate = "if (get_guest_account() === \$_SESSION['sess_user_id']) {";
	$pos  = strpos($includeAuthSource, $gate);
	expect($pos)->not->toBeFalse();

	$block = substr($includeAuthSource, $pos, 400);
	expect($block)->toContain("kill_session_var('sess_user_id')");
	expect($block)->toContain('cacti_session_destroy();');
	expect($block)->toContain('cacti_session_start();');
	expect($block)->toContain('cacti_session_regenerate();');

	$killPos       = strpos($block, "kill_session_var('sess_user_id')");
	$destroyPos    = strpos($block, 'cacti_session_destroy();');
	$startPos      = strpos($block, 'cacti_session_start();');
	$regeneratePos = strpos($block, 'cacti_session_regenerate();');

	expect($killPos)->toBeLessThan($destroyPos);
	expect($destroyPos)->toBeLessThan($startPos);
	expect($startPos)->toBeLessThan($regeneratePos);
});

test('GHSA-6rvg: guest wipe only fires when no guest_account flag is set', function () use ($includeAuthSource) {
	// The outer guard ensures the wipe does not trigger on pages that
	// legitimately run as the guest account.
	expect($includeAuthSource)->toContain("if (!isset(\$guest_account) && isset(\$_SESSION['sess_user_id'])) {");
});

// GHSA-rx6j: guest-to-auth transition must destroy and restart the session so the
// guest cookie cannot be reused post-login.
test('GHSA-rx6j: guest-to-auth transition destroys then restarts the session', function () use ($includeAuthSource) {
	expect($includeAuthSource)->toContain('cacti_session_destroy();');
	expect($includeAuthSource)->toContain('cacti_session_start();');

	$destroyPos = strpos($includeAuthSource, 'cacti_session_destroy();');
	$restartPos = strpos($includeAuthSource, 'cacti_session_start();');
	expect($destroyPos)->not->toBeFalse();
	expect($restartPos)->not->toBeFalse();
	expect($destroyPos)->toBeLessThan($restartPos);
});

test('GHSA-rx6j: sess_user_id is killed before destroy', function () use ($includeAuthSource) {
	$killPos    = strpos($includeAuthSource, "kill_session_var('sess_user_id')");
	$destroyPos = strpos($includeAuthSource, 'cacti_session_destroy();');

	expect($killPos)->not->toBeFalse();
	expect($destroyPos)->not->toBeFalse();
	expect($killPos)->toBeLessThan($destroyPos);
});
