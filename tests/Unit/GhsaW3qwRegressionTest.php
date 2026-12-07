<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * GHSA-w3qw-762w-6g9v regression.
 *
 * The GET guard in include/global.php refuses state-changing actions that
 * arrive without a CSRF token. It compared the submitted action against a
 * denylist with ==. An array-form action[] value is never loosely equal to
 * any of the scalar names, so every comparison missed and the guard let the
 * request through; set_default_action() then normalised the array back to a
 * scalar for the page's own dispatch. The fix fails closed on a non-scalar
 * action before the denylist is consulted.
 *
 * This is a behavioural test: it executes the real guard block sliced out of
 * include/global.php and asserts the reject/allow decision for each input,
 * rather than scanning the source for the fix. The only instrumentation is
 * replacing the terminal exit with a throw and stubbing the environment
 * helpers the block calls, so the control flow can be observed from CLI.
 */

/* Slice the guard block verbatim from the shipped source. */
function ghsa_w3qw_guard_source(): string {
	$source = file_get_contents(__DIR__ . '/../../include/global.php');
	expect($source)->not->toBeFalse();

	$start = strpos($source, "if (isset_request_var('action')) {");
	$end   = strpos($source, "if (isset(\$_COOKIE['CactiTimeZone'])) {", $start);
	expect($start)->not->toBeFalse();
	expect($end)->not->toBeFalse();

	$block = rtrim(substr($source, $start, $end - $start));

	/* Instrumentation only: the guard terminates the request with exit; turn
	 * that into an observable signal and neutralise the HTTP side effects. */
	$block = str_replace('exit;', "throw new \\RuntimeException('GHSA_W3QW_GUARD_REJECT');", $block);

	return $block;
}

/*
 * Run the real guard with a given request action and POST state.
 * Returns true when the guard rejected the request (the fail-closed path),
 * false when it let the request proceed.
 */
function ghsa_w3qw_run_guard($action, bool $hasCsrf): bool {
	static $built = false;

	if (!$built) {
		$block = ghsa_w3qw_guard_source();

		$harness = <<<'PHP'
namespace GhsaW3qwHarness;

/* Stubbed HTTP side effects (no-ops under CLI). */
function header($h) {}
function http_response_code($c = null) { return 405; }

/* Stubbed Cacti request/env helpers backed by test globals. */
function isset_request_var($name) { return array_key_exists($name, $GLOBALS['__ghsa_w3qw_req']); }
function get_nfilter_request_var($name) { return $GLOBALS['__ghsa_w3qw_req'][$name]; }
function get_client_addr() { return '127.0.0.1'; }
function cacti_log(...$args) {}

function run() {
__GUARD_BLOCK__
}
PHP;

		$harness = str_replace('__GUARD_BLOCK__', $block, $harness);
		eval($harness);
		$built = true;
	}

	$GLOBALS['__ghsa_w3qw_req'] = array('action' => $action);
	$_POST = $hasCsrf ? array('__csrf_magic' => 'sid:abc') : array();

	try {
		\GhsaW3qwHarness\run();
	} catch (\RuntimeException $e) {
		if ($e->getMessage() === 'GHSA_W3QW_GUARD_REJECT') {
			return true;
		}
		throw $e;
	}

	return false;
}

test('GHSA-w3qw: an array-form action is rejected by the GET guard', function () {
	/* The vulnerability: ?action[]=save arrives as ['save']. Before the fix
	 * this slipped through; the guard must now fail closed. */
	expect(ghsa_w3qw_run_guard(array('save'), false))->toBeTrue();
});

test('GHSA-w3qw: a nested array action is also rejected', function () {
	expect(ghsa_w3qw_run_guard(array(array('save')), false))->toBeTrue();
});

test('GHSA-w3qw: a scalar denylisted action without a token is still rejected', function () {
	/* Control: the guard already worked for scalar actions. */
	expect(ghsa_w3qw_run_guard('save', false))->toBeTrue();
});

test('GHSA-w3qw: a scalar denylisted action with a CSRF token proceeds', function () {
	/* A legitimate POST carrying the token must not be blocked. */
	expect(ghsa_w3qw_run_guard('save', true))->toBeFalse();
});

test('GHSA-w3qw: a benign non-denylisted scalar action proceeds', function () {
	/* Read-only/unlisted actions render a page and change nothing. */
	expect(ghsa_w3qw_run_guard('edit', false))->toBeFalse();
});
