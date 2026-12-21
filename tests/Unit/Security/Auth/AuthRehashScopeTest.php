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
 * The local-login password rehash must be scoped to realm 0 and must only run
 * when the primary login succeeded. The old code wrote the password column with
 * no realm predicate (overwriting other realms' rows for the same username) and
 * re-verified the password a second time, which also repopulated $user for a
 * correct password on a locked account.
 */

use Cacti\Auth\LocalAuthLoginProvider;

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/lib/auth.php';

/** An old, cheap bcrypt hash that the configured algorithm wants to replace. */
function rehash_scope_old_hash(string $password): string {
	return password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
}

function rehash_scope_stored(FakeMySQLPDO $db, int $id): string {
	$statement = $db->prepare('SELECT password FROM user_auth WHERE id = ?');
	$statement->execute([$id]);

	return (string) $statement->fetchColumn();
}

beforeEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default, $error, $error_msg;

	$this->saveGlobals('error', 'error_msg');

	$this->key      = "$database_hostname:$database_port:$database_default";
	$this->previous = $database_sessions[$this->key] ?? null;
	$this->db       = new FakeMySQLPDO();
	$this->db->exec("CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, password TEXT, realm INTEGER DEFAULT 0,
		enabled TEXT, lastlogin INTEGER DEFAULT -1, lastchange INTEGER DEFAULT -1, must_change_password TEXT DEFAULT '',
		password_change TEXT DEFAULT 'on', lastfail INTEGER DEFAULT 0, failed_attempts INTEGER DEFAULT 0,
		locked TEXT DEFAULT '', reset_perms INTEGER DEFAULT 0, disabled_reason TEXT NOT NULL DEFAULT '')");
	$this->db->exec('CREATE TABLE user_auth_cache (user_id INTEGER, token TEXT)');

	// db_check_password_length() asks MySQL's information_schema how wide the
	// password column is before it rewrites a hash; give sqlite that answer.
	$this->db->exec("ATTACH DATABASE ':memory:' AS information_schema");
	$this->db->exec('CREATE TABLE information_schema.columns (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT, CHARACTER_MAXIMUM_LENGTH INTEGER)');
	$this->db->exec("INSERT INTO information_schema.columns VALUES ('cacti', 'user_auth', 'password', 256)");
	$this->db->sqliteCreateFunction('SCHEMA', static fn () : string => 'cacti', 0);

	// realm 0 is the local account; realm 3 is a same-named account of another realm
	$insert = $this->db->prepare('INSERT INTO user_auth (id, username, password, realm, enabled, locked) VALUES (?, ?, ?, ?, ?, ?)');
	$insert->execute([1, 'rehash', rehash_scope_old_hash('local-secret'), 0, 'on', '']);
	$insert->execute([2, 'rehash', rehash_scope_old_hash('other-realm-secret'), 3, 'on', '']);

	$this->otherRealmHash = rehash_scope_stored($this->db, 2);
	$this->oldLocalHash   = rehash_scope_stored($this->db, 1);

	$database_sessions[$this->key] = $this->db;

	// Without an unlock time here, a test that loaded include/global_settings.php
	// earlier in the same process would supply its default and clear the lock.
	foreach (['secpass_expireaccount' => '0', 'secpass_forceold' => '', 'secpass_lockfailed' => '3', 'secpass_unlocktime' => '0'] as $name => $value) {
		$GLOBALS['config'][OPTIONS_CLI][$name] = $value;
	}

	$error = false;

	expect(compat_password_needs_rehash($this->oldLocalHash, PASSWORD_DEFAULT))->toBeTrue();
});

afterEach(function () {
	global $database_sessions;

	if ($this->previous === null) {
		unset($database_sessions[$this->key]);
	} else {
		$database_sessions[$this->key] = $this->previous;
	}

	$this->restoreGlobals();
});

test('the rehash update is scoped to realm 0', function () {
	$result = (new LocalAuthLoginProvider())->authenticate('rehash', 'local-secret');

	expect($result->success)->toBeTrue();

	$rehashed = rehash_scope_stored($this->db, 1);

	// the local row now carries a current hash of the same password
	expect($rehashed)->not->toBe($this->oldLocalHash)
		->and(compat_password_needs_rehash($rehashed, PASSWORD_DEFAULT))->toBeFalse()
		->and(compat_password_verify('local-secret', $rehashed))->toBeTrue()
		// the same-named account of another realm is left alone
		->and(rehash_scope_stored($this->db, 2))->toBe($this->otherRealmHash);
});

test('rehash only runs after a successful login, without a second verify', function (string $case) {
	global $error;

	if ($case === 'wrong password') {
		$password = 'not-the-password';
	} else {
		$password = 'local-secret';

		if ($case === 'locked account') {
			$this->db->exec("UPDATE user_auth SET locked = 'on' WHERE id = 1");
		} else {
			$this->db->exec("UPDATE user_auth SET enabled = '' WHERE id = 1");
		}
	}

	$result = (new LocalAuthLoginProvider())->authenticate('rehash', $password);

	// a refused login neither signs in nor rewrites any stored hash
	expect($result->success)->toBeFalse()
		->and($error)->toBeTrue()
		->and(rehash_scope_stored($this->db, 1))->toBe($this->oldLocalHash)
		->and(rehash_scope_stored($this->db, 2))->toBe($this->otherRealmHash);
})->with(['wrong password', 'locked account', 'disabled account']);

test('the rehash does not verify the password a second time or re-read the hash', function () {
	// Neither is visible in a result: a second verify of a password already
	// accepted cannot change the outcome, and a re-read returns the same hash.
	// Only the source shows the helper no longer does either.
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/Auth/LocalAuthLoginProvider.php');
	$start  = strpos($source, 'function rehashIfNeeded(');

	expect($start)->not->toBeFalse();

	$body = substr($source, $start);

	expect($body)->not->toContain('compat_password_verify(')
		->and($body)->not->toContain("db_fetch_cell_prepared('SELECT password");
});
