<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace CopiedUserPasswordTest;

use FakeMySQLPDO;

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/lib/auth.php';
require_once dirname(__DIR__, 4) . '/lib/html_validate.php';
require_once dirname(__DIR__, 4) . '/lib/plugins.php';

function random_bytes(int $length) : string {
	throw new \Random\RandomException('test entropy source unavailable');
}

function cacti_log(mixed $message, bool $output = false, string $environ = 'CMDPHP', mixed $level = '') : bool {
	$GLOBALS['copied_user_logs'][] = [$environ, $message];

	return true;
}

beforeAll(function () {
	require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'user_copy', __NAMESPACE__);
});

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('copied_user_logs');
});

beforeEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->connectionKey = "$database_hostname:$database_port:$database_default";
	$this->previous      = $database_sessions[$this->connectionKey] ?? null;
	$this->db            = new FakeMySQLPDO();

	$database_sessions[$this->connectionKey] = $this->db;
	$this->db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, realm INTEGER,
		password TEXT, must_change_password TEXT, enabled TEXT, full_name TEXT, email_address TEXT,
		reset_perms INTEGER NOT NULL DEFAULT 0)');
	$this->db->exec("INSERT INTO user_auth (id, username, realm, password, must_change_password, enabled, full_name, email_address) VALUES (1, 'template', 0, 'template-marker', '', 'on', '', '')");

	foreach (['user_auth_perms', 'user_auth_realm', 'settings_user', 'settings_tree', 'user_auth_group_members', 'user_auth_cache', 'user_auth_row_cache'] as $table) {
		$this->db->exec("CREATE TABLE $table (user_id INTEGER, group_id INTEGER)");
	}
});

afterEach(function () {
	global $database_sessions;

	// the column cache is keyed by connection object id; leave nothing for the next connection to inherit
	db_column_type_cache_reset();

	if ($this->previous === null) {
		unset($database_sessions[$this->connectionKey]);
	} else {
		$database_sessions[$this->connectionKey] = $this->previous;
	}
});

it('stores a default password hash and inherits the template reset policy for a new copy', function (string $policy) {
	$templatePassword = 'template-password-fixture';
	$this->db->prepare('UPDATE user_auth SET password = ?, must_change_password = ? WHERE id = 1')
		->execute([compat_password_hash($templatePassword, PASSWORD_DEFAULT), $policy]);

	\user_copy('template', 'new-user');

	$row = $this->db->query("SELECT password, must_change_password FROM user_auth WHERE username = 'new-user'")->fetch();
	expect(password_get_info($row['password'])['algo'])->toBe(PASSWORD_DEFAULT)
		->and(compat_password_verify($templatePassword, $row['password']))->toBeFalse()
		->and($row['must_change_password'])->toBe($policy);
})->with(['', 'on']);

it('preserves an existing password and reset policy when applying a template', function () {
	$this->db->exec("INSERT INTO user_auth (id, username, realm, password, must_change_password, enabled, full_name, email_address) VALUES (2, 'existing', 0, 'existing-marker', 'on', 'on', '', '')");

	expect(\user_copy('template', 'existing', 0, 0, true))->not->toBeFalse();
	$row = $this->db->query('SELECT password, must_change_password, reset_perms FROM user_auth WHERE id = 2')->fetch();
	expect($row['password'])->toBe('existing-marker')
		->and($row['must_change_password'])->toBe('on')
		->and((int) $row['reset_perms'])->toBeGreaterThan(0);
});

it('declines an existing destination without permission to overwrite', function () {
	$this->db->exec("INSERT INTO user_auth (id, username, realm, password, must_change_password, enabled, full_name, email_address) VALUES (2, 'existing', 0, 'existing-marker', 'on', 'on', '', '')");

	expect(\user_copy('template', 'existing'))->toBeFalse();
	$row = $this->db->query('SELECT password, must_change_password FROM user_auth WHERE id = 2')->fetch();
	expect($row['password'])->toBe('existing-marker')
		->and($row['must_change_password'])->toBe('on');
});

it('honors an explicit password and reset policy for new and existing accounts', function (bool $overwrite) {
	if ($overwrite) {
		$this->db->exec("INSERT INTO user_auth (id, username, realm, password, must_change_password, enabled, full_name, email_address) VALUES (2, 'destination', 0, 'existing-marker', 'on', 'on', '', '')");
	}

	$this->db->exec("UPDATE user_auth SET must_change_password = 'on' WHERE id = 1");
	$password = compat_password_hash('copy-test-input', PASSWORD_DEFAULT);
	\user_copy('template', 'destination', 0, 0, $overwrite, ['password' => $password, 'must_change_password' => '']);

	$row = $this->db->query("SELECT password, must_change_password FROM user_auth WHERE username = 'destination'")->fetch();
	expect($row['password'])->toBe($password)
		->and($row['must_change_password'])->toBe('');
})->with([false, true]);

it('leaves the user unsaved if the placeholder cannot be generated', function () {
	$GLOBALS['copied_user_logs'] = [];
	expect(user_copy('template', 'new-user'))->toBeFalse()
		->and((int) $this->db->query("SELECT COUNT(*) FROM user_auth WHERE username = 'new-user'")->fetchColumn())->toBe(0)
		->and($GLOBALS['copied_user_logs'])->toHaveCount(1)
		->and($GLOBALS['copied_user_logs'][0][0])->toBe('AUTH');
});

it('can use an explicit password when the entropy source is unavailable', function () {
	$GLOBALS['copied_user_logs'] = [];

	$password = compat_password_hash('copy-test-input', PASSWORD_DEFAULT);
	user_copy('template', 'new-user', 0, 0, false, ['password' => $password]);

	expect($this->db->query("SELECT password FROM user_auth WHERE username = 'new-user'")->fetchColumn())->toBe($password)
		->and($GLOBALS['copied_user_logs'])->toBe([]);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
