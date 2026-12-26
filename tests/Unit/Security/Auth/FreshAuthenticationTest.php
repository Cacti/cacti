<?php

use Cacti\Auth\FreshAuthentication;

beforeEach(function () {
	unset($_SESSION['sess_fresh_auth'], $_SESSION['sess_mfa_challenge']);
	$_SESSION[SESS_USER_ID] = 21;
});

test('remembered, expired and fresh sessions retain distinct permissions', function () {
	expect(FreshAuthentication::isFresh(21))->toBeFalse();
	FreshAuthentication::record(21, time() - FreshAuthentication::WINDOW);
	expect(FreshAuthentication::isFresh(21))->toBeFalse();
	FreshAuthentication::record(21, time());
	expect(FreshAuthentication::isFresh(21))->toBeTrue()->and(FreshAuthentication::isFresh(22))->toBeFalse();
});

test('provider challenge requires recent evidence for the original account and realm', function (int $user, int $realm, int $offset, bool $allowed) {
	$challenge = FreshAuthentication::begin(21, 1001);
	$time      = $_SESSION['sess_mfa_challenge']['start'] + $offset;
	expect(FreshAuthentication::complete($challenge, $user, $realm, $time))->toBe($allowed)
		->and(FreshAuthentication::isFresh(21))->toBe($allowed)
		->and(FreshAuthentication::complete($challenge, $user, $realm, $time))->toBeFalse();
})->with([
	'same account and realm'          => [21, 1001, 0, true],
	'different account'               => [22, 1001, 0, false],
	'different realm'                 => [21, 1002, 0, false],
	'provider clock slightly behind'  => [21, 1001, -FreshAuthentication::CLOCK_SKEW, true],
	'sign-in before the challenge'    => [21, 1001, -FreshAuthentication::CLOCK_SKEW - 1, false],
	'provider clock slightly ahead'   => [21, 1001, FreshAuthentication::CLOCK_SKEW, true],
	'sign-in time far in the future'  => [21, 1001, FreshAuthentication::WINDOW, false],
	'no sign-in time'                 => [21, 1001, -PHP_INT_MAX, false],
]);

test('a provider time outside the challenge is recorded inside it', function () {
	$challenge = FreshAuthentication::begin(21, 1001);
	$start     = $_SESSION['sess_mfa_challenge']['start'];

	expect(FreshAuthentication::complete($challenge, 21, 1001, $start - FreshAuthentication::CLOCK_SKEW))->toBeTrue()
		->and($_SESSION['sess_fresh_auth']['time'])->toBe($start);

	$challenge = FreshAuthentication::begin(21, 1001);

	expect(FreshAuthentication::complete($challenge, 21, 1001, time() + FreshAuthentication::CLOCK_SKEW))->toBeTrue()
		->and($_SESSION['sess_fresh_auth']['time'])->toBeLessThanOrEqual(time());
});

test('Web Basic Authentication confirms only the signed-in account', function (int $user, string $username, string|false $server, bool $allowed) {
	expect(FreshAuthentication::confirmServerAuthenticated($user, $username, $server))->toBe($allowed)
		->and(FreshAuthentication::isFresh(21))->toBe($allowed);
})->with([
	'server user matches'     => [21, 'alice', 'alice', true],
	'different server user'   => [21, 'alice', 'mallory', false],
	'case differs'            => [21, 'alice', 'Alice', false],
	'no server user'          => [21, 'alice', false, false],
	'empty server user'       => [21, 'alice', '', false],
	'not the session account' => [22, 'alice', 'alice', false],
	'no account'              => [0, 'alice', 'alice', false],
]);

test('Web Basic Authentication needs a current authenticator code once one is enrolled', function () {
	$authenticator = new \Sonata\GoogleAuthenticator\GoogleAuthenticator();
	$secret        = $authenticator->generateSecret();
	$current       = $authenticator->getCode($secret);
	$wrong         = str_pad((string) (((int) $current + 500000) % 1000000), 6, '0', STR_PAD_LEFT);

	// the browser re-sends the server credential by itself, so identity alone is not enough
	expect(FreshAuthentication::confirmServerAuthenticated(21, 'alice', 'alice', $secret))->toBeFalse()
		->and(FreshAuthentication::confirmServerAuthenticated(21, 'alice', 'alice', $secret, $wrong))->toBeFalse()
		->and(FreshAuthentication::isFresh(21))->toBeFalse()
		->and(FreshAuthentication::confirmServerAuthenticated(21, 'alice', 'mallory', $secret, $current))->toBeFalse()
		->and(FreshAuthentication::confirmServerAuthenticated(21, 'alice', 'alice', $secret, $current))->toBeTrue()
		->and(FreshAuthentication::isFresh(21))->toBeTrue();
});

test('cancelled and superseded provider challenges cannot confer freshness', function () {
	$first = FreshAuthentication::begin(21, 1001);
	FreshAuthentication::begin(21, 1001);
	expect(FreshAuthentication::complete($first, 21, 1001, time()))->toBeFalse();
	$next = FreshAuthentication::begin(21, 1001);
	unset($_SESSION['sess_mfa_challenge']);
	expect(FreshAuthentication::complete($next, 21, 1001, time()))->toBeFalse()->and(FreshAuthentication::isFresh(21))->toBeFalse();
});

test('provider requests ask for an interactive challenge only when confirming MFA', function (string $provider, string $mode) {
	$probe = dirname(__DIR__, 3) . '/Fixtures/MfaProviderRequest.php';
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe) . ' ' . escapeshellarg($provider) . ' ' . escapeshellarg($mode), $output, $status);
	expect($status)->toBe(0)->and($output)->toBe(['ok']);
})->with(['oidc', 'saml'])->with(['login', 'challenge']);

test('SAML freshness requires a matching validated assertion and authentication instant', function () {
	$xml = '<p:Response xmlns:p="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:a="urn:oasis:names:tc:SAML:2.0:assertion"><a:Assertion ID="approved"><a:AuthnStatement AuthnInstant="invalid"/></a:Assertion></p:Response>';
	expect(\Cacti\Auth\SamlLoginProvider::authenticationTime(null, null))->toBe(0)
		->and(\Cacti\Auth\SamlLoginProvider::authenticationTime($xml, 'different'))->toBe(0)
		->and(\Cacti\Auth\SamlLoginProvider::authenticationTime($xml, 'approved'))->toBe(0)
		->and(\Cacti\Auth\SamlLoginProvider::authenticationTime(str_replace('invalid', '2026-01-02T00:00:00Z', $xml), 'approved'))->toBe(strtotime('2026-01-02T00:00:00Z'));
});

test('the SSO callback binds confirmation to the active account before any login transition', function (string $mode) {
	$probe = dirname(__DIR__, 3) . '/Fixtures/MfaSsoCallback.php';
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe) . ' ' . escapeshellarg($mode), $output, $status);
	expect($status)->toBe(0)->and($output)->toBe(['ok']);
})->with(['success', 'wrong-account', 'stale', 'cancelled', 'failed', 'unlinked']);

test('the MFA action gate reads the validated action for every request shape', function (string $mode, int|false $status, bool $passed, bool $confirmed, array $log) {
	$probe = dirname(__DIR__, 3) . '/Fixtures/MfaActionGate.php';
	exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 ' . escapeshellarg($probe) . ' ' . escapeshellarg($mode) . ' 2>/dev/null', $output, $code);
	$result = json_decode($output[0] ?? '', true);
	expect($code)->toBe(0)
		->and($result['status'])->toBe($status)
		->and($result['passed'])->toBe($passed)
		->and($result['confirmed'])->toBe($confirmed)
		->and($result['log'])->toBe($log);
})->with([
	'stale scalar action'       => ['scalar', 403, false, false, []],
	'stale array action'        => ['array', 403, false, false, ["WARNING: Request variable 'action' was passed as array in /auth_profile.php."]],
	'identity confirmation'     => ['confirm', false, false, true, []],
	'fresh authentication'      => ['fresh', false, true, false, []],
	'request without an action' => ['none', false, true, false, []],
]);
