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
 * in-memory account and identity table: a first sign-in links the account and
 * reaches the session transition, and a subject already linked to another
 * account, a disabled or locked account, or a name that only exists outside
 * the provider's realm is refused before any link is written. It then checks
 * linkIdentity() directly.
 *
 * A new account provisioned from the template is linked as soon as it is
 * created, and an identity that is not linked to the account cannot answer a
 * step-up challenge. Finally, Link Accounts Created Before Identity Linking
 * covers only the accounts recorded when it was turned on, and user_remove()
 * and deleting the provider forget them.
 *
 * Usage: php OidcIdentityLink.php [all|conflict|unlinkable|disabled|locked|local|provision|provision-unlinkable|provision-copy-failed|provision-linked-race]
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
	$GLOBALS['oidc_fixture_log'][]  = $message;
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
 * Stop the callback where a completed step-up would leave the page.
 *
 * @param mixed ...$args The cacti_redirect() arguments.
 *
 * @return never
 */
function cacti_redirect(mixed ...$args) : never {
	throw new LogicException('redirect');
}

/**
 * Create the provisioned account as an enabled-less copy of the template, so
 * the sign-in is refused after the account exists. The copy also grants a
 * realm, which removing the account must clear.
 *
 * These modes run the competing sign-in's steps one after the other at the
 * point it would interleave; they do not exercise database locking.
 *
 * In provision-copy-failed mode a concurrent first sign-in creates the account
 * first, links it, and the copy fails as user_copy() does for an existing name.
 * In provision-linked-race mode a concurrent sign-in links the new account to
 * another subject before this request can.
 *
 * @param string $template  The template username.
 * @param string $username  The new username.
 * @param int    $from      The template realm.
 * @param int    $realm     The new account's realm.
 * @param bool   $overwrite Whether to overwrite.
 * @param array  $data      The profile fields.
 *
 * @return int|false The new account id, or false when the copy failed.
 */
function user_copy(string $template, string $username, int $from, int $realm, bool $overwrite, array $data) : int|false {
	$database = $GLOBALS['oidc_fixture_database'];

	if ($GLOBALS['oidc_fixture_mode'] === 'provision-copy-failed') {
		$database->prepare('INSERT INTO user_auth (id, username, realm) VALUES (25, ?, ?)')->execute([$username, $realm]);
		$database->exec("INSERT INTO user_auth_identity (provider_id, issuer, subject, user_id) VALUES (1, 'https://idp.example.test', 'other-subject', 25)");

		return false;
	}

	$database->prepare("INSERT INTO user_auth (id, username, realm, enabled) VALUES (24, ?, ?, '')")->execute([$username, $realm]);
	$database->exec('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (7, 24)');

	if ($GLOBALS['oidc_fixture_mode'] === 'provision-linked-race') {
		$database->exec("INSERT INTO user_auth_identity (provider_id, issuer, subject, user_id) VALUES (1, 'https://idp.example.test', 'other-subject', 24)");
	}

	return 24;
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

/**
 * The fixture database, able to fail the next commit the way a lost
 * connection or a lock wait timeout that already rolled back would.
 */
final class OidcFixturePDO extends \FakeMySQLPDO {
	/** @var bool Whether commit() and rollBack() fail. */
	public bool $failCommit = false;

	/**
	 * Commit, or fail when asked to.
	 *
	 * @return bool True when committed.
	 */
	public function commit() : bool {
		if ($this->failCommit) {
			throw new \PDOException('There is no active transaction');
		}

		return parent::commit();
	}

	/**
	 * Roll back, then fail when asked to, as a second rollback would.
	 *
	 * @return bool True when rolled back.
	 */
	public function rollBack() : bool {
		parent::rollBack();

		if ($this->failCommit) {
			throw new \PDOException('There is no active transaction');
		}

		return true;
	}
}

$database = new OidcFixturePDO();
$database->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
$database->exec("CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, realm INTEGER, enabled TEXT DEFAULT 'on', locked TEXT DEFAULT '')");
$database->exec('CREATE TABLE user_auth_identity (provider_id INTEGER, issuer TEXT, subject TEXT, user_id INTEGER, created TEXT, PRIMARY KEY (provider_id, issuer, subject), UNIQUE (provider_id, issuer, user_id))');
$database->exec('CREATE TABLE user_auth_identity_legacy (provider_id INTEGER, user_id INTEGER, PRIMARY KEY (provider_id, user_id))');
$database->exec('CREATE TABLE login_providers (id INTEGER PRIMARY KEY, user_id INTEGER)');
$database->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, auto_assignments TEXT)');
$database->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)');

// The rest of the tables user_remove() clears.
foreach (['user_auth_realm', 'user_auth_cache', 'user_auth_perms', 'user_auth_row_cache', 'user_auth_group_members', 'settings_user', 'settings_tree', 'user_layouts', 'sessions'] as $table) {
	$database->exec("CREATE TABLE $table (user_id INTEGER, realm_id INTEGER, group_id INTEGER)");
}
$database->exec("INSERT INTO user_auth (id, username, realm) VALUES (21, 'alice', 1001), (22, 'bob', 1001), (23, 'carol', 0), (99, 'template', 0)");
$database_sessions["$database_hostname:$database_port:$database_default"] = $database;
$GLOBALS['oidc_fixture_database']                                         = $database;

cacti_fixture_source_function($root . '/login_sso.php', 'login_sso_complete', __NAMESPACE__);

// Only the provisioning mode has a User Template to copy.
$provider = new class(['id' => 1, 'name' => 'fixture', 'type' => PROVIDER_TYPE_OPENID, 'enabled' => 'on', 'user_id' => str_starts_with($argv[1] ?? '', 'provision') ? 99 : 0]) extends OpenIdLoginProvider {
	/**
	 * Return the verified assertion for alice's identity at the fixture issuer.
	 *
	 * @return LoginResult The successful result.
	 */
	public function complete() : LoginResult {
		return LoginResult::fromVerifiedAssertion($GLOBALS['oidc_fixture_username'], $GLOBALS['oidc_fixture_claims'], false, time(), $GLOBALS['oidc_fixture_challenge'] ?? '');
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

$GLOBALS['oidc_fixture_mode']     = $argv[1] ?? 'all';
$assertions                       = 0;
$GLOBALS['oidc_fixture_username'] = 'alice';
$GLOBALS['oidc_fixture_claims']   = ['issuer' => 'https://idp.example.test', 'subject' => 'alice-subject'];

// The refusal modes let login_sso_complete() exit as it does in production
// and check the outcome at shutdown.
if ($GLOBALS['oidc_fixture_mode'] !== 'all') {
	$refusals = [
		'conflict'   => 'linked to a different identity',
		'unlinkable' => 'could not be linked',
		'disabled'   => 'User account disabled',
		'locked'     => 'User account locked',
		'local'      => 'has no template and no existing account',
		'provision'  => 'User account disabled',
		// The new account is refused at once when its identity cannot be stored.
		'provision-unlinkable' => 'could not be linked',
		// A copy that fails changes no account, even one a concurrent sign-in made.
		'provision-copy-failed' => 'could not be created',
		// An account another identity linked first is never removed.
		'provision-linked-race' => 'could not be linked',
	];
	$expected = $refusals[$GLOBALS['oidc_fixture_mode']] ?? throw new RuntimeException('Unknown mode.');
	// Only the conflict mode starts with a link, which must be left alone.
	$links = 0;

	if ($GLOBALS['oidc_fixture_mode'] === 'conflict') {
		// The subject is linked to bob, so alice's account cannot take it.
		$database->exec("INSERT INTO user_auth_identity (provider_id, issuer, subject, user_id) VALUES (1, 'https://idp.example.test', 'alice-subject', 22)");
		$links = 1;
	} elseif ($GLOBALS['oidc_fixture_mode'] === 'unlinkable') {
		// An identity that cannot be stored passes the conflict check but not the link.
		$GLOBALS['oidc_fixture_claims']['issuer'] = 'https://idp.example.test/' . str_repeat('i', 240);
	} elseif ($GLOBALS['oidc_fixture_mode'] === 'local') {
		// carol has only a local account, which the provider must not take over.
		$GLOBALS['oidc_fixture_username'] = 'carol';
	} elseif ($GLOBALS['oidc_fixture_mode'] === 'provision') {
		// dave's new account is refused, but stays linked to the identity it
		// was made for, so no other identity can claim it later.
		$GLOBALS['oidc_fixture_username'] = 'dave';
		$GLOBALS['oidc_fixture_claims']   = ['issuer' => 'https://idp.example.test', 'subject' => 'dave-subject', 'link' => OpenIdLoginProvider::LINK_NEW];
		$links                            = 1;
	} elseif (in_array($GLOBALS['oidc_fixture_mode'], ['provision-copy-failed', 'provision-linked-race'], true)) {
		$GLOBALS['oidc_fixture_username'] = 'dave';
		$GLOBALS['oidc_fixture_claims']   = ['issuer' => 'https://idp.example.test', 'subject' => 'dave-subject', 'link' => OpenIdLoginProvider::LINK_NEW];
		$links                            = 1;
	} elseif ($GLOBALS['oidc_fixture_mode'] === 'provision-unlinkable') {
		$GLOBALS['oidc_fixture_username'] = 'dave';
		$GLOBALS['oidc_fixture_claims']   = ['issuer' => 'https://idp.example.test/' . str_repeat('i', 240), 'subject' => 'dave-subject', 'link' => OpenIdLoginProvider::LINK_NEW];
	} else {
		// alice's never-linked account passes no further than the account checks.
		$database->exec('UPDATE user_auth SET ' . ($GLOBALS['oidc_fixture_mode'] === 'locked' ? "locked = 'on'" : "enabled = ''") . ' WHERE id = 21');
	}

	register_shutdown_function(static function () use ($expected, $database, $links) : void {
		$written = (int) $database->query('SELECT COUNT(*) FROM user_auth_identity')->fetchColumn();
		// A new account that could not be linked is removed with its realms, not
		// left unlinked; an account linked to anyone stays.
		$daves     = (int) $database->query("SELECT COUNT(*) FROM user_auth WHERE username = 'dave'")->fetchColumn();
		$realms    = (int) $database->query('SELECT COUNT(*) FROM user_auth_realm WHERE user_id = 24')->fetchColumn();
		$accountOk = match ($GLOBALS['oidc_fixture_mode']) {
			'provision-unlinkable'                           => $daves === 0 && $realms === 0,
			'provision-copy-failed', 'provision-linked-race' => $daves === 1,
			default                                          => true,
		};

		if (empty($GLOBALS['oidc_fixture_denied']) || !str_contains(implode("\n", $GLOBALS['oidc_fixture_log'] ?? []), $expected) || $written !== $links || !$accountOk) {
			fwrite(STDERR, 'The sign-in was not refused with "' . $expected . '" before linking.' . "\n");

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

// A step-up challenge for alice's session is answered only by the identity
// already linked to her account.
$_SESSION[SESS_USER_ID] = 21;

foreach ([OpenIdLoginProvider::LINK_KEPT => 'redirect', OpenIdLoginProvider::LINK_LEGACY => 'refused'] as $link => $expected) {
	$GLOBALS['oidc_fixture_challenge'] = FreshAuthentication::begin(21, 1001);
	$GLOBALS['oidc_fixture_claims']    = ['issuer' => 'https://idp.example.test', 'subject' => 'alice-subject', 'link' => $link];

	ob_start();

	try {
		login_sso_complete($provider, 1001);
		$outcome = str_contains((string) ob_get_contents(), 'Unable to confirm your identity') ? 'refused' : 'returned';
	} catch (LogicException $e) {
		$outcome = $e->getMessage();
	}

	ob_end_clean();

	if ($outcome !== $expected) {
		throw new RuntimeException('A step-up with a ' . $link . ' identity must end ' . $expected . ', not ' . $outcome . '.');
	}
	$assertions++;
}

unset($GLOBALS['oidc_fixture_challenge'], $_SESSION[SESS_USER_ID]);
$GLOBALS['oidc_fixture_claims'] = ['issuer' => 'https://idp.example.test', 'subject' => 'alice-subject'];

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
$database->exec("INSERT INTO user_auth_identity (provider_id, issuer, subject, user_id) VALUES (2, 'https://idp.example.test', 'other-provider', 30)");
OpenIdLoginProvider::deleteById(1);
$checks['deleting a provider removes only its links'] = $database->query('SELECT provider_id FROM user_auth_identity')->fetchAll(\PDO::FETCH_COLUMN) === [2];

// Link Accounts Created Before Identity Linking covers the accounts recorded
// when it was turned on. Removing an account forgets it, so a new account that
// reuses the id is not covered; deleting the provider forgets all of them.
$database->exec('DELETE FROM user_auth_identity');
$database->exec('INSERT INTO user_auth_identity_legacy VALUES (2, 22)');

// user_remove() runs as written; only its template and guest checks are stubbed.
eval('namespace CactiOidcUserRemove; function is_template_account(mixed $id) : bool { return false; } function get_guest_account() : int { return 0; }');
cacti_fixture_source_function($root . '/lib/auth.php', 'user_remove', 'CactiOidcUserRemove');
cacti_fixture_source_function($root . '/lib/auth.php', 'user_remove_rows', 'CactiOidcUserRemove');

$window   = OpenIdLoginProvider::legacyLinkWindow(true, []);
$legacy   = new class(['id' => 1, 'name' => 'fixture', 'type' => PROVIDER_TYPE_OPENID, 'enabled' => 'on', 'parameters' => json_encode($window)]) extends OpenIdLoginProvider {
	/**
	 * Decide how a sign-in claiming a username would reach its account.
	 *
	 * @param string $username The username claim.
	 *
	 * @return string|null The LINK_* reason, or null when refused.
	 */
	public function linkFor(string $username) : ?string {
		return $this->existingAccountLink('https://idp.example.test', $username);
	}
};
$recorded = static fn (int $provider) : array => array_map('intval', $database->query("SELECT user_id FROM user_auth_identity_legacy WHERE provider_id = $provider ORDER BY user_id")->fetchAll(\PDO::FETCH_COLUMN));
$realm    = array_map('intval', $database->query('SELECT id FROM user_auth WHERE realm = 1001 ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));

$checks['turning it on records the accounts of the realm'] = OpenIdLoginProvider::recordLegacyAccounts(1, ['link_legacy' => ''], $window) && in_array(22, $realm, true) && $recorded(1) === $realm;
$checks['a recorded account is linked automatically']      = $legacy->linkFor('bob')                                                                                                    === OpenIdLoginProvider::LINK_LEGACY;

\CactiOidcUserRemove\user_remove(22);
$database->exec("INSERT INTO user_auth (id, username, realm) VALUES (22, 'mallory', 1001)");

$checks['removing the account forgets it']             = !in_array(22, $recorded(1), true) && $recorded(2) === [];
$checks['an account reusing its id is not linked']     = $legacy->linkFor('mallory')                       === null && str_contains(implode("\n", $GLOBALS['oidc_fixture_log'] ?? []), "account 'mallory' of provider 'fixture' is not linked automatically because it did not exist when automatic linking was turned on");
$checks['re-saving the window records no new account'] = OpenIdLoginProvider::recordLegacyAccounts(1, $window, $window) && !in_array(22, $recorded(1), true);

$database->exec('INSERT INTO user_auth_identity_legacy VALUES (2, 30)');
OpenIdLoginProvider::deleteById(1);
$checks['deleting the provider forgets only its accounts'] = $recorded(1) === [] && $recorded(2) === [30];

// removeUnlinkedAccount() keeps an account any identity is linked to, and
// removes an unlinked one with the rows its template copy created.
$database->exec("INSERT INTO user_auth (id, username, realm) VALUES (40, 'linked', 1001), (41, 'fresh', 1001)");
$database->exec("INSERT INTO user_auth_identity (provider_id, issuer, subject, user_id) VALUES (3, 'https://idp.example.test', 'linked-subject', 40)");
$database->exec('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (7, 40), (7, 41)');
$accounts = static fn () : array => array_map('intval', $database->query('SELECT id FROM user_auth WHERE id IN (40, 41) ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));

$checks['a linked account is never removed']           = OpenIdLoginProvider::removeUnlinkedAccount(40) === false && $accounts() === [40, 41];
$checks['an unlinked new account is removed entirely'] = OpenIdLoginProvider::removeUnlinkedAccount(41) === true && $accounts() === [40]
	&& (int) $database->query('SELECT COUNT(*) FROM user_auth_realm WHERE user_id = 41')->fetchColumn()    === 0
	&& (int) $database->query('SELECT COUNT(*) FROM user_auth_realm WHERE user_id = 40')->fetchColumn()    === 1;
$checks['a missing account removes nothing'] = OpenIdLoginProvider::removeUnlinkedAccount(999)          === false && OpenIdLoginProvider::removeUnlinkedAccount(0) === false && !$database->inTransaction();

// A commit that fails leaves the account and its rows in place.
$database->exec("INSERT INTO user_auth (id, username, realm) VALUES (42, 'uncommitted', 1001)");
$database->exec('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (7, 42)');
$database->failCommit = true;
$removed              = OpenIdLoginProvider::removeUnlinkedAccount(42);
$database->failCommit = false;

$checks['a failed commit removes nothing'] = $removed                                                === false && !$database->inTransaction()
	&& (int) $database->query('SELECT COUNT(*) FROM user_auth WHERE id = 42')->fetchColumn()            === 1
	&& (int) $database->query('SELECT COUNT(*) FROM user_auth_realm WHERE user_id = 42')->fetchColumn() === 1;

foreach ($checks as $expectation => $held) {
	if (!$held) {
		throw new RuntimeException('linkIdentity(): ' . $expectation . '.');
	}
	$assertions++;
}

print json_encode(['passed' => $assertions]);
