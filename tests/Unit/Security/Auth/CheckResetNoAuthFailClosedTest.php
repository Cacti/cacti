<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * GHSA-69vw-qxxv-p8w2: check_reset_no_authentication() runs pre-session on every
 * page load (include/auth.php). It used to "recover" the deprecated No
 * Authentication mode by wiping the admin password and handing the triggering -
 * still unauthenticated - request a full admin session, so the first visitor to
 * a legacy auth_method=0 instance became admin and locked the real admin out.
 * It must now fail closed: no session grant, no credential mutation, just an
 * error that requires an administrator to reset auth_method manually.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/*
 * check_reset_no_authentication() ends the request with exit, so it runs in a
 * child PHP process. The child loads the shipped function from lib/auth.php and
 * stubs only what it may touch: a call to any database function, or to anything
 * else the stubs do not name, is a fatal error and fails the test.
 */
$probe = static function (int $auth_method): array {
	$root   = dirname(__DIR__, 4);
	$script = tempnam(sys_get_temp_dir(), 'check-reset-probe-');

	file_put_contents($script, str_replace('__ROOT__', $root, <<<'PHP'
		<?php
		require '__ROOT__/include/global_constants.php';
		require '__ROOT__/tests/Helpers/SourceSlice.php';

		cacti_fixture_source_function('__ROOT__/lib/auth.php', 'check_reset_no_authentication', '');

		$events   = [];
		$returned = false;
		$result   = null;
		$error    = null;
		$error_msg = null;

		function __(string $text, mixed ...$args) : string {
			return $text;
		}

		function cacti_log(string $message, bool $output = false, string $type = '') : void {
			$GLOBALS['events'][] = ['log', $message, $type];
		}

		function get_client_addr() : string {
			return '203.0.113.9';
		}

		function auth_display_custom_error_message(string $message) : void {
			$GLOBALS['events'][] = ['display', $message];
		}

		$_SESSION = [];

		register_shutdown_function(static function () : void {
			echo json_encode([
				'returned' => $GLOBALS['returned'],
				'result'   => $GLOBALS['result'],
				'events'   => $GLOBALS['events'],
				'session'  => $_SESSION,
				'error'    => $GLOBALS['error'],
			]);
		});

		$result   = check_reset_no_authentication((int) $argv[1]);
		$returned = true;
		PHP
	));

	try {
		return cacti_test_isolated_probe($script, [$auth_method]);
	} finally {
		unlink($script);
	}
};

test('check_reset_no_authentication never establishes a session', function () use ($probe) {
	$verdict = $probe(AUTH_METHOD_NONE);

	// nothing was written to the session of the request that triggered it
	expect($verdict['session'])->toBe([]);
});

test('check_reset_no_authentication never mutates credentials or auto-redirects', function () use ($probe) {
	$verdict = $probe(AUTH_METHOD_NONE);

	// any database call (the old code wiped the admin password) would be an
	// undefined function in the child; the only events are the log and the page
	expect(array_column($verdict['events'], 0))->toBe(['log', 'display']);
});

test('check_reset_no_authentication fails closed with an error on auth_method None', function () use ($probe) {
	$verdict = $probe(AUTH_METHOD_NONE);

	expect($verdict['returned'])->toBeFalse()
		->and($verdict['error'])->toBeTrue()
		->and($verdict['events'][0][2])->toBe('AUTH')
		->and($verdict['events'][0][1])->toContain('auth_method is set to None')
		->and($verdict['events'][1][1])->toContain('Authentication is set to None');
});

test('check_reset_no_authentication leaves a supported auth method alone', function () use ($probe) {
	$verdict = $probe(AUTH_METHOD_CACTI);

	expect($verdict['returned'])->toBeTrue()
		->and($verdict['result'])->toBeFalse()
		->and($verdict['events'])->toBe([])
		->and($verdict['session'])->toBe([]);
});
