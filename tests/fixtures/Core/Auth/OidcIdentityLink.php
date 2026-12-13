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
 * Drives login_sso_complete() for an OpenID Connect sign-in against an
 * in-memory identity table: a first sign-in links the account and reaches the
 * session transition, and a subject already linked to another account is
 * refused before the transition. It then checks linkIdentity() directly.
 *
 * Usage: php OidcIdentityLink.php [all|conflict|unlinkable]
 *
 * This runs in its own process because Pest files stub the database helpers
 * in the Cacti\Auth namespace, which would shadow the real ones here.
 */

namespace Cacti\Auth;

use LogicException;
use RuntimeException;

$root = dirname(__DIR__, 4);
// Publishes Xdebug evidence to the changed-line gate, or to the request gate.
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/bootstrap-unit.php';
require $root . '/tests/Helpers/FakeMySQLPDO.php';
require $root . '/tests/Helpers/SourceSlice.php';

/**
 * Return the signed-in account row the callback looks up by username and realm.
 *
 * @param string $query  The lookup query.
 * @param array  $params The username and realm.
 *
 * @return array The account row, or [] for any other account.
 */
function db_fetch_row_prepared(string $query, array $params) : array {
	return $params === ['alice', 1001] ? ['id' => 21, 'username' => 'alice', 'enabled' => 'on', 'locked' => ''] : [];
}

/**
 * Grant the fixture account access to the console.
 *
 * @param array $user The account row.
 *
 * @return bool Always true.
 */
function auth_user_has_access(array $user) : bool {
	return true;
}

/**
 * Record a refusal. In the default mode it stops the callback; in a refusal
 * mode it returns, so login_sso_complete() reaches its own exit.
 *
 * @param string $message The error shown to the user.
 */
function auth_display_custom_error_message(string $message) : void {
	if ($GLOBALS['oidc_fixture_mode'] === 'all') {
		throw new LogicException('denied');
	}

	$GLOBALS['oidc_fixture_denied'] = true;
}

/**
 * Stop the callback where it would start the authenticated session.
 *
 * @param int    $userId The account being signed in.
 * @param string $reason The transition reason.
 *
 * @return never
 */
function cacti_auth_transition(int $userId, string $reason) : never {
	throw new LogicException('transition');
}

/**
 * Record log lines instead of writing them to the Cacti log.
 *
 * @param string $message The log message.
 * @param mixed  ...$rest The remaining cacti_log() arguments.
 */
function cacti_log(string $message, mixed ...$rest) : void {
	$GLOBALS['oidc_fixture_log'][] = $message;
}

$database = new \FakeMySQLPDO();
$database->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
$database->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, realm INTEGER)');
$database->exec('CREATE TABLE user_auth_identity (provider_id INTEGER, issuer TEXT, subject TEXT, user_id INTEGER, created TEXT, PRIMARY KEY (provider_id, issuer, subject), UNIQUE (provider_id, issuer, user_id))');
$database->exec("INSERT INTO user_auth VALUES (21, 'alice', 1001), (22, 'bob', 1001)");
$database_sessions["$database_hostname:$database_port:$database_default"] = $database;

cacti_fixture_source_function($root . '/login_sso.php', 'login_sso_complete', __NAMESPACE__);

$provider = new class(['id' => 1, 'name' => 'fixture', 'type' => PROVIDER_TYPE_OPENID, 'enabled' => 'on']) extends OpenIdLoginProvider {
	/**
	 * Return the verified assertion for alice's identity at the fixture issuer.
	 *
	 * @return LoginResult The successful result.
	 */
	public function complete() : LoginResult {
		return LoginResult::fromVerifiedAssertion('alice', $GLOBALS['oidc_fixture_claims'], false, time(), '');
	}
};

/**
 * Run the callback and report where it stopped.
 *
 * @param OpenIdLoginProvider $provider The provider handling the callback.
 *
 * @return string 'transition' when the session would start, 'denied' when refused.
 */
function oidc_fixture_callback(OpenIdLoginProvider $provider) : string {
	try {
		login_sso_complete($provider, 1001);
	} catch (LogicException $e) {
		return $e->getMessage();
	}

	throw new RuntimeException('The callback returned without a decision.');
}

$GLOBALS['oidc_fixture_mode']   = $argv[1] ?? 'all';
$assertions                     = 0;
$GLOBALS['oidc_fixture_claims'] = ['issuer' => 'https://idp.example.test', 'subject' => 'alice-subject'];

// The refusal modes let login_sso_complete() exit as it does in production
// and check the outcome at shutdown.
if ($GLOBALS['oidc_fixture_mode'] !== 'all') {
	$expected = $GLOBALS['oidc_fixture_mode'] === 'conflict' ? 'linked to a different identity' : 'could not be linked';

	if ($GLOBALS['oidc_fixture_mode'] === 'conflict') {
		// The subject is linked to bob, so alice's account cannot take it.
		$database->exec("INSERT INTO user_auth_identity (provider_id, issuer, subject, user_id) VALUES (1, 'https://idp.example.test', 'alice-subject', 22)");
	} else {
		// An identity that cannot be stored passes the conflict check but not the link.
		$GLOBALS['oidc_fixture_claims']['issuer'] = 'https://idp.example.test/' . str_repeat('i', 240);
	}

	register_shutdown_function(static function () use ($expected) : void {
		if (empty($GLOBALS['oidc_fixture_denied']) || !str_contains(implode("\n", $GLOBALS['oidc_fixture_log'] ?? []), $expected)) {
			fwrite(STDERR, 'The sign-in was not refused with: ' . $expected . "\n");

			exit(1);
		}

		print json_encode(['passed' => 1]);
	});

	login_sso_complete($provider, 1001);

	throw new RuntimeException('The callback continued after a refusal.');
}

if (oidc_fixture_callback($provider) !== 'transition' || (int) $database->query('SELECT user_id FROM user_auth_identity')->fetchColumn() !== 21) {
	throw new RuntimeException('A first OpenID Connect sign-in must link the account and continue.');
}
$assertions++;

$database->exec('DELETE FROM user_auth_identity');
$plain = new OpenIdLoginProvider(['id' => 1, 'name' => 'fixture', 'type' => PROVIDER_TYPE_OPENID, 'enabled' => 'on']);
$alice = ['issuer' => 'https://idp.example.test', 'subject' => 'alice-subject'];

$checks = [
	'a first link succeeds'                           => $plain->linkIdentity(21, $alice)                                        === true,
	'linking the same pair again succeeds'            => $plain->linkIdentity(21, $alice)                                        === true,
	'a linked subject cannot move to another account' => $plain->linkIdentity(22, $alice)                                        === false,
	'a linked account cannot take a second subject'   => $plain->linkIdentity(21, ['subject' => 'second-subject'] + $alice)      === false,
	'the linked pair is not a conflict'               => $plain->identityConflicts(21, $alice)                                   === false,
	'the subject is a conflict for another account'   => $plain->identityConflicts(22, $alice)                                   === true,
	'another subject is a conflict for the account'   => $plain->identityConflicts(21, ['subject' => 'second-subject'] + $alice) === true,
];

// A link whose account was removed is replaced by the account now signing in.
$database->exec("INSERT INTO user_auth_identity (provider_id, issuer, subject, user_id) VALUES (1, 'https://idp.example.test', 'orphan-subject', 99)");
$checks['a link left by a removed account is replaced'] = $plain->linkIdentity(22, ['subject' => 'orphan-subject'] + $alice) === true;

// Deleting the provider removes its links and leaves another provider's alone.
$database->exec('CREATE TABLE login_providers (id INTEGER PRIMARY KEY)');
$database->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, auto_assignments TEXT)');
$database->exec("INSERT INTO user_auth_identity (provider_id, issuer, subject, user_id) VALUES (2, 'https://idp.example.test', 'other-provider', 30)");
OpenIdLoginProvider::deleteById(1);
$checks['deleting a provider removes only its links'] = $database->query('SELECT provider_id FROM user_auth_identity')->fetchAll(\PDO::FETCH_COLUMN) === [2];

foreach ($checks as $expectation => $held) {
	if (!$held) {
		throw new RuntimeException('linkIdentity(): ' . $expectation . '.');
	}
	$assertions++;
}

print json_encode(['passed' => $assertions]);
