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
 * #9658: Expire Inactive Accounts only skipped account 1, so it disabled the
 * Primary Admin, the guest and template accounts and, eventually, every
 * account able to manage users. Sign in did not apply the limit, a disabled
 * account kept its sessions, and re-enabling an account left its old
 * lastlogin in place. The limit is now any number of days, an account the
 * policy disables is marked and can be filtered in User Management, and a
 * user close to the limit can be warned at sign in.
 *
 * The lib/auth.php functions and the Local login provider run for real
 * against FakeMySQLPDO. The maintenance, upgrade and User Management
 * functions are loaded from their files at their own line numbers.
 */

namespace InactiveAccountExpiryTest;

use Cacti\Auth\LocalAuthLoginProvider;
use CactiSettings;
use FakeMySQLPDO;

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/lib/CactiSettings.php';

const DAY = 86400;

// poller_maintenance.php, install/upgrades/1_3_0.php and user_admin.php collaborators
function maint_debug(string $message) : void {
}

function db_install_add_column(string $table, array $column) : int {
	$GLOBALS['expiry_upgrade_columns'][] = [$table, $column];

	$columns = array_column(\db_fetch_assoc("SELECT name FROM pragma_table_info('user_auth')"), 'name');

	if (!in_array('disabled_reason', $columns, true)) {
		\db_execute("ALTER TABLE user_auth ADD disabled_reason varchar(20) NOT NULL DEFAULT ''");
	}

	return 1;
}

class CactiTableFilter {
	public string $rows_label = '';

	public function __construct(string ...$arguments) {
	}

	public function set_filter_array(array $filters) : void {
		$GLOBALS['expiry_filters'] = $filters;
	}

	public function render() : void {
	}
}

function grv(string $name) : mixed {
	return $GLOBALS['expiry_request'][$name] ?? '';
}

function set_request_var(string $name, mixed $value) : void {
	$GLOBALS['expiry_request'][$name] = $value;
}

function get_order_string_page() : string {
	return 'user_admin.php';
}

function get_order_string() : string {
	return 'ORDER BY username ASC';
}

function db_fetch_cell_prepared(string $sql, array $params = []) : int {
	return 3;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$GLOBALS['expiry_list_sql'] = $sql;

	return $GLOBALS['expiry_list_rows'];
}

function html_nav_bar(mixed ...$arguments) : string {
	return '';
}

function form_selectable_cell(mixed $value, mixed $id) : void {
	$GLOBALS['expiry_cells'][$id][] = $value;
}

function filter_value(mixed $value, mixed ...$arguments) : mixed {
	return $value;
}

function is_template_account(mixed $user_id) : bool {
	return false;
}

function form_start(mixed ...$arguments) : void {
}

function html_start_box(mixed ...$arguments) : void {
}

function html_header_sort_checkbox(mixed ...$arguments) : void {
}

function form_alternate_row(mixed ...$arguments) : void {
}

function form_checkbox_cell(mixed ...$arguments) : void {
}

function form_end_row() : void {
}

function html_end_box(mixed ...$arguments) : void {
}

function draw_actions_dropdown(mixed ...$arguments) : void {
}

function form_end() : void {
}

function db_fetch_assoc(string $sql) : array {
	return [];
}

/** Signs an account in just before the policy disables it, as a concurrent sign in would. */
class RacingPDO extends FakeMySQLPDO {
	public function prepare(string $query, array $options = []) : \PDOStatement|false {
		if (isset($GLOBALS['expiry_disable_before_stamp']) && str_contains($query, 'SET lastlogin = ?') && str_contains($query, "AND enabled = 'on'")) {
			parent::prepare("UPDATE user_auth SET enabled = '' WHERE id = ?")->execute([$GLOBALS['expiry_disable_before_stamp']]);
			unset($GLOBALS['expiry_disable_before_stamp']);
		}

		if (isset($GLOBALS['expiry_sign_in']) && str_contains($query, "SET enabled = '', disabled_reason = 'inactive'")) {
			parent::prepare('UPDATE user_auth SET lastlogin = ?')->execute([$GLOBALS['expiry_sign_in']]);
			unset($GLOBALS['expiry_sign_in']);
		}

		return parent::prepare($query, $options);
	}
}

function expiry_root() : string {
	return dirname(__DIR__, 4);
}

function expiry_setting(string $name, string $value) : void {
	$GLOBALS['config'][OPTIONS_CLI][$name] = $value;
}

/** Each account is [username, lastlogin, enabled]; every one is local. */
function expiry_seed(array $accounts) : FakeMySQLPDO {
	unset($GLOBALS['expiry_sign_in'], $GLOBALS['expiry_disable_before_stamp']);

	global $database_sessions, $database_hostname, $database_port, $database_default;

	$db = new RacingPDO();
	$db->exec("CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, password TEXT, realm INTEGER DEFAULT 0,
		enabled TEXT, lastlogin INTEGER DEFAULT -1, lastchange INTEGER DEFAULT -1, must_change_password TEXT DEFAULT '',
		lastfail INTEGER DEFAULT 0, failed_attempts INTEGER DEFAULT 0, locked TEXT DEFAULT '', reset_perms INTEGER DEFAULT 0,
		disabled_reason TEXT NOT NULL DEFAULT '', full_name TEXT DEFAULT '', email_address TEXT DEFAULT '')");
	$db->exec('CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER)');
	$db->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
	$db->exec('CREATE TABLE settings_tree (user_id INTEGER, graph_tree_item_id INTEGER, status INTEGER)');
	$db->exec('CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER)');
	$db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT)');
	$db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
	$db->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)');
	$db->exec('CREATE TABLE login_providers (id INTEGER PRIMARY KEY, user_id INTEGER)');
	$db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');

	$db->exec('CREATE TABLE user_auth_cache (user_id INTEGER, token TEXT)');
	$db->exec('CREATE TABLE user_auth_row_cache (user_id INTEGER, token TEXT)');
	$db->exec('CREATE TABLE sessions (user_id INTEGER, token TEXT)');

	foreach ($accounts as $id => $account) {
		$db->prepare('INSERT INTO user_auth (id, username, password, enabled, lastlogin) VALUES (?, ?, ?, ?, ?)')
			->execute([$id, $account[0], \compat_password_hash('secret-' . $account[0], PASSWORD_DEFAULT), $account[2] ?? 'on', $account[1]]);
	}

	$database_sessions["$database_hostname:$database_port:$database_default"] = $db;

	$defaults = [
		'secpass_expireaccount' => '90',
		'secpass_expirewarn'    => '0',
		'secpass_expirepass'    => '0',
		'admin_user'            => '1',
		'guest_user'            => '0',
		'user_template'         => '0',
		'secpass_forceold'      => '',
		'secpass_lockfailed'    => '0',
	];

	foreach ($defaults as $name => $value) {
		expiry_setting($name, $value);
	}

	return $db;
}

function expiry_column(int $id, string $column) : mixed {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$statement = $database_sessions["$database_hostname:$database_port:$database_default"]->prepare('SELECT * FROM user_auth WHERE id = ?');
	$statement->execute([$id]);
	$row = $statement->fetch(\PDO::FETCH_ASSOC);

	return $row === false ? false : $row[$column];
}

function expiry_enabled(array $ids) : array {
	$enabled = [];

	foreach ($ids as $id) {
		$enabled[$id] = expiry_column($id, 'enabled');
	}

	return $enabled;
}

function expiry_grant_user_admin(int $user_id) : void {
	\db_execute_prepared('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (?, 1)', [$user_id]);
}

function expiry_session(int $user_id) : void {
	\db_execute_prepared("INSERT INTO user_auth_cache (user_id, token) VALUES (?, 'token')", [$user_id]);
	\db_execute_prepared("INSERT INTO user_auth_row_cache (user_id, token) VALUES (?, 'token')", [$user_id]);
	\db_execute_prepared("INSERT INTO sessions (user_id, token) VALUES (?, 'token')", [$user_id]);
}

function expiry_sessions(int $user_id) : int {
	$rows = 0;

	foreach (['SELECT COUNT(*) FROM user_auth_cache WHERE user_id = ?', 'SELECT COUNT(*) FROM user_auth_row_cache WHERE user_id = ?', 'SELECT COUNT(*) FROM sessions WHERE user_id = ?'] as $sql) {
		$rows += (int) \db_fetch_cell_prepared($sql, [$user_id]);
	}

	return $rows;
}

function expiry_log() : string {
	return (string) @file_get_contents($GLOBALS['expiry_log_file']);
}

beforeAll(function () : void {
	require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';

	cacti_fixture_source_function(expiry_root() . '/poller_maintenance.php', 'secpass_check_expired', __NAMESPACE__);
	cacti_fixture_source_function(expiry_root() . '/install/upgrades/1_3_0.php', 'upgrade_user_auth_disabled_reason_1_3_0', __NAMESPACE__);
	cacti_fixture_source_function(expiry_root() . '/user_admin.php', 'create_user_filter', __NAMESPACE__);
	cacti_fixture_source_function(expiry_root() . '/user_admin.php', 'user', __NAMESPACE__);
});

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('actions', 'auth_realms', 'error', 'expiry_cells', 'expiry_disable_before_stamp', 'expiry_filters', 'expiry_list_rows', 'expiry_list_sql', 'expiry_request', 'expiry_sign_in', 'expiry_upgrade_columns', 'item_rows');
});

beforeEach(function () : void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->connectionKey = "$database_hostname:$database_port:$database_default";
	$this->previous      = $database_sessions[$this->connectionKey] ?? null;
	$this->options       = $GLOBALS['config'][OPTIONS_CLI] ?? null;
	$this->now           = time();
	$this->idle          = $this->now - 100 * DAY;

	$GLOBALS['expiry_log_file'] = tempnam(sys_get_temp_dir(), 'cacti-expiry-log-');
	expiry_seed([]);
	expiry_setting('path_cactilog', $GLOBALS['expiry_log_file']);
	expiry_setting('log_destination', '1');
	expiry_setting('log_verbosity', '3');
});

afterEach(function () : void {
	global $database_sessions;

	if ($this->previous === null) {
		unset($database_sessions[$this->connectionKey]);
	} else {
		$database_sessions[$this->connectionKey] = $this->previous;
	}

	$GLOBALS['config'][OPTIONS_CLI] = $this->options;

	@unlink($GLOBALS['expiry_log_file']);
});

function expiry_seed_logged(array $accounts) : FakeMySQLPDO {
	$db = expiry_seed($accounts);
	expiry_setting('path_cactilog', $GLOBALS['expiry_log_file']);
	expiry_setting('log_destination', '1');
	expiry_setting('log_verbosity', '3');

	return $db;
}

test('the primary admin, guest and template accounts are exempt and other idle administrators are not', function () : void {
	expiry_seed_logged([
		1  => ['admin', $this->idle],
		2  => ['primary', $this->idle],
		3  => ['guest', $this->idle],
		4  => ['template', $this->idle],
		5  => ['providertemplate', $this->idle],
		7  => ['otheradmin', $this->idle],
		8  => ['operator', $this->idle],
		9  => ['recent', $this->now - DAY],
		10 => ['newuser', -1],
		11 => ['disabled', $this->idle, ''],
	]);

	expiry_setting('admin_user', '2');
	expiry_setting('guest_user', 'guest');
	expiry_setting('user_template', '4');
	\db_execute('INSERT INTO login_providers (id, user_id) VALUES (1, 5)');
	expiry_grant_user_admin(2);
	expiry_grant_user_admin(7);

	expect(\secpass_expire_inactive_accounts(90, $this->now))->toBe([7, 8])
		->and(expiry_enabled(range(1, 11)))->toBe([1 => 'on', 2 => 'on', 3 => 'on', 4 => 'on', 5 => 'on', 6 => false, 7 => '', 8 => '', 9 => 'on', 10 => 'on', 11 => ''])
		->and(expiry_column(7, 'disabled_reason'))->toBe('inactive')
		->and(expiry_column(11, 'disabled_reason'))->toBe('')
		->and(expiry_log())->toContain('User otheradmin disabled for inactivity after 100 days without signing in')
		->and(expiry_log())->toContain('User operator disabled for inactivity after 100 days without signing in');

	// The guest setting may also hold an id
	expiry_setting('guest_user', '3');
	expect(\secpass_expire_exempt(3))->toBeTrue()
		->and(\secpass_expire_exempt(0))->toBeTrue()
		->and(\secpass_expire_exempt(8))->toBeFalse();
});

test('the last enabled account with User Management rights stays enabled', function () : void {
	expiry_seed_logged([
		1 => ['admin', $this->idle, ''],
		7 => ['older', $this->idle - DAY],
		8 => ['newer', $this->idle],
		9 => ['operator', $this->idle],
	]);

	// No Primary Admin; 7 holds the realm directly, 8 through an enabled group, 9 through a disabled one
	expiry_setting('admin_user', '0');
	expiry_grant_user_admin(7);
	\db_execute("INSERT INTO user_auth_group (id, enabled) VALUES (1, 'on'), (2, '')");
	\db_execute('INSERT INTO user_auth_group_members (group_id, user_id) VALUES (1, 8), (2, 9)');
	\db_execute('INSERT INTO user_auth_group_realm (group_id, realm_id) VALUES (1, 1), (2, 1)');

	expect(array_keys(\secpass_user_admin_ids()))->toEqualCanonicalizing([7, 8])
		->and(\secpass_expire_inactive_accounts(90, $this->now))->toBe([9, 7])
		->and(expiry_enabled([7, 8, 9]))->toBe([7 => '', 8 => 'on', 9 => ''])
		->and(expiry_log())->toContain('User newer was not disabled for inactivity because it is the last enabled account with User Management rights')
		->and(\secpass_expire_inactive_accounts(90, $this->now))->toBe([]);
});

test('a locked administrator is kept when no unlocked one would stay enabled', function () : void {
	expiry_seed([
		1  => ['admin', $this->idle, ''],
		7  => ['lockedadmin', $this->idle],
		8  => ['operator', $this->idle],
		9  => ['recentadmin', $this->now - DAY, ''],
		10 => ['ldapadmin', -1],
	]);

	// Another realm cannot stand in for the last local account
	expiry_setting('admin_user', '0');
	\db_execute("UPDATE user_auth SET locked = 'on' WHERE id = 7");
	\db_execute('UPDATE user_auth SET realm = 3 WHERE id = 10');

	foreach ([7, 9, 10] as $id) {
		expiry_grant_user_admin($id);
	}

	expect(\secpass_user_admin_ids())->toBe([7 => true])
		->and(\secpass_expire_inactive_accounts(90, $this->now))->toBe([8])
		->and(expiry_enabled([7, 8]))->toBe([7 => 'on', 8 => '']);

	// An older unlocked administrator is kept rather than a newer locked one
	\db_execute_prepared("UPDATE user_auth SET enabled = 'on', lastlogin = ? WHERE id = 8", [$this->idle - DAY]);
	expiry_grant_user_admin(8);

	expect(\secpass_expire_inactive_accounts(90, $this->now))->toBe([7])
		->and(expiry_enabled([7, 8]))->toBe([7 => '', 8 => 'on']);

	// With an unlocked administrator left, the locked idle one is disabled
	\db_execute("UPDATE user_auth SET enabled = 'on' WHERE id IN (7, 9)");

	expect(\secpass_expire_inactive_accounts(90, $this->now))->toBe([7, 8]);
});

test('an expired account loses its sessions and remember-me tokens', function () : void {
	expiry_seed([
		8 => ['operator', $this->idle],
		9 => ['recent', $this->now - DAY],
	]);
	expiry_session(8);
	expiry_session(9);

	expect(\secpass_expire_inactive_accounts(90, $this->now))->toBe([8])
		->and(expiry_sessions(8))->toBe(0)
		->and(expiry_sessions(9))->toBe(3)
		->and((int) expiry_column(8, 'reset_perms'))->toBeGreaterThan(0);
});

test('an account that signs in while the policy runs stays enabled and keeps its session', function () : void {
	expiry_seed([8 => ['operator', $this->idle]]);
	expiry_session(8);

	// The account signed in after the run read it, so the guarded update finds a newer lastlogin
	$GLOBALS['expiry_sign_in'] = $this->now;

	expect(\secpass_expire_inactive_accounts(90, $this->now, 8))->toBe([])
		->and(expiry_enabled([8]))->toBe([8 => 'on'])
		->and(expiry_sessions(8))->toBe(3);
});

test('poller maintenance gives a never signed in account a full period and accepts any number of days', function () : void {
	expiry_seed([
		1 => ['admin', $this->idle],
		7 => ['fortyday', $this->now - 40 * DAY],
		8 => ['operator', $this->idle],
		9 => ['newuser', -1],
	]);

	expiry_setting('secpass_expireaccount', '45');
	secpass_check_expired();

	expect(expiry_enabled([1, 7, 8, 9]))->toBe([1 => 'on', 7 => 'on', 8 => '', 9 => 'on'])
		->and((int) expiry_column(9, 'lastlogin'))->toBeGreaterThanOrEqual($this->now);

	expiry_setting('secpass_expireaccount', '35');
	secpass_check_expired();

	expect(expiry_enabled([7]))->toBe([7 => '']);

	expiry_setting('secpass_expireaccount', '0');
	\db_execute("UPDATE user_auth SET enabled = 'on'");
	secpass_check_expired();

	expect(expiry_enabled([7, 8]))->toBe([7 => 'on', 8 => 'on']);
});

test('re-enabling an account clears the inactivity mark and restarts its period', function () : void {
	expiry_seed([
		7 => ['active', $this->idle],
		8 => ['operator', $this->idle],
	]);

	expect(\secpass_expire_inactive_accounts(90, $this->now))->toBe([7, 8]);

	\db_execute("UPDATE user_auth SET enabled = 'on' WHERE id = 7");
	\user_enable(8);
	\user_enable(7);

	expect(expiry_enabled([7, 8]))->toBe([7 => 'on', 8 => 'on'])
		->and(expiry_column(8, 'disabled_reason'))->toBe('')
		->and((int) expiry_column(8, 'lastlogin'))->toBeGreaterThanOrEqual($this->now)
		->and((int) expiry_column(7, 'lastlogin'))->toBe($this->idle)
		->and(\secpass_expire_inactive_accounts(90, $this->now))->toBe([7]);

	// The user edit form does the same when it enables an account
	expect(file_get_contents(expiry_root() . '/user_admin.php'))
		->toContain("if (!empty(\$save['id']) && \$save['enabled'] == 'on' && (\$original_user['enabled'] ?? '') != 'on') {\n\t\t\t\$save['lastlogin']       = time();\n\t\t\t\$save['disabled_reason'] = '';");
});

test('a copied account gets its own inactivity clock and mark', function () : void {
	expiry_seed([
		7 => ['idle', $this->idle],
		8 => ['target', $this->now - DAY],
	]);

	expect(\secpass_expire_inactive_accounts(90, $this->now))->toBe([7]);

	$new = \user_copy('idle', 'fresh');

	expect(expiry_column($new, 'enabled'))->toBe('on')
		->and((int) expiry_column($new, 'lastlogin'))->toBe(-1)
		->and(expiry_column($new, 'disabled_reason'))->toBe('');

	expect((int) \user_copy('idle', 'target', 0, 0, true))->toBe(8)
		->and((int) expiry_column(8, 'lastlogin'))->toBe($this->now - DAY)
		->and(expiry_column(8, 'disabled_reason'))->toBe('')
		->and(expiry_column(8, 'enabled'))->toBe('on');
});

test('the warning names the idle days only when the account came within the warning window', function () : void {
	expiry_seed([
		1 => ['admin', $this->idle],
		7 => ['close', $this->now - 85 * DAY],
		8 => ['far', $this->now - 10 * DAY],
		9 => ['newuser', -1],
	]);

	expect(\secpass_expire_warning(7, $this->now))->toBe('');

	expiry_setting('secpass_expirewarn', '7');

	expect(\secpass_expire_warning(7, $this->now))->toBe('Your account had not been used for 85 days.  Accounts that are not used for 90 days are disabled.')
		->and(\secpass_expire_warning(8, $this->now))->toBe('')
		->and(\secpass_expire_warning(9, $this->now))->toBe('')
		->and(\secpass_expire_warning(1, $this->now))->toBe('');

	expiry_setting('secpass_expireaccount', '0');

	expect(\secpass_expire_warning(7, $this->now))->toBe('');
});

test('sign in refuses an expired account and warns one close to the limit', function () : void {
	global $error, $error_msg;

	expiry_seed([
		7 => ['close', $this->now - 85 * DAY],
		8 => ['operator', $this->idle],
	]);
	expiry_setting('secpass_expirewarn', '7');
	$_SESSION = [];
	$provider = new LocalAuthLoginProvider();

	$error  = false;
	$denied = $provider->authenticate('operator', 'secret-operator');

	expect($denied->success)->toBeFalse()
		->and($error)->toBeTrue()
		->and($error_msg)->toBe('Access Denied!  Your account was disabled because it has not been used.  Contact your Cacti administrator.')
		->and(expiry_enabled([8]))->toBe([8 => '']);

	$error   = false;
	$allowed = $provider->authenticate('close', 'secret-close');

	expect($allowed->success)->toBeTrue()
		->and(json_encode($_SESSION))->toContain('Your account had not been used for 85 days.')
		->and(expiry_enabled([7]))->toBe([7 => 'on'])
		->and((int) expiry_column(7, 'lastlogin'))->toBeGreaterThanOrEqual($this->now);

	// The period restarts before the forced password check, which may redirect
	\db_execute_prepared('UPDATE user_auth SET lastlogin = ? WHERE id = 7', [$this->now - 50 * DAY]);

	expect(\secpass_login_expiry_check(7, $this->now))->toBeTrue()
		->and((int) expiry_column(7, 'lastlogin'))->toBe($this->now);

	expiry_setting('secpass_expireaccount', '0');

	// With the policy off a disabled account is still refused
	expect(\secpass_login_expiry_check(8, $this->now))->toBeFalse()
		->and(expiry_enabled([8]))->toBe([8 => '']);

	// A remember-me sign in checks the policy through the same function
	expect(file_get_contents(expiry_root() . '/lib/auth.php'))
		->toContain("if (!auth_cookie_user_currently_allowed(\$user_info) || !secpass_login_expiry_check((int) \$user_info['id'], time())) {");
});

test('an account disabled after the policy check but before the period restarts is refused', function () : void {
	expiry_seed([8 => ['operator', $this->now - DAY]]);

	$GLOBALS['expiry_disable_before_stamp'] = 8;

	expect(\secpass_login_expiry_check(8, $this->now))->toBeFalse()
		->and((int) expiry_column(8, 'lastlogin'))->toBe($this->now - DAY);
});

test('a session is not bound to an account disabled or locked after its credential or cookie was checked', function () : void {
	expiry_seed([
		7 => ['active', $this->now - DAY],
		8 => ['operator', $this->now - DAY, ''],
		9 => ['locked', $this->now - DAY],
	]);
	\db_execute("UPDATE user_auth SET locked = 'on' WHERE id = 9");

	expect(\cacti_auth_transition(7, 'cookie_restore'))->toBeTrue()
		->and(\cacti_auth_transition(8, 'cookie_restore'))->toBeFalse()
		->and(\cacti_auth_transition(9, 'cookie_restore'))->toBeFalse()
		->and(\cacti_auth_transition(99, 'cookie_restore'))->toBeFalse();
});

test('the settings accept any whole number of days up to ten years, including the old list values', function () : void {
	global $settings, $settings_user, $themes, $graph_views, $dateformats, $datechar, $graphs_per_page, $graph_timespans, $graph_timeshifts, $graph_weekdays;

	require CACTI_PATH_INCLUDE . '/global_arrays.php';
	require CACTI_PATH_INCLUDE . '/global_settings.php';

	foreach (['secpass_expireaccount', 'secpass_expirewarn'] as $name) {
		expect($settings['authentication'][$name]['method'])->toBe('textbox');

		foreach (['0', '30', '45', '60', '90', '120', '365', '730', '3650'] as $value) {
			expect(CactiSettings::validate([$name => $value], $settings))->toBe([]);
		}

		foreach (['3651', '-1', '1.5', 'abc', '30 days'] as $value) {
			expect(CactiSettings::validate([$name => $value], $settings))->toHaveKey($name);
		}
	}

	// The settings page shows and hides the warning with the limit
	$page = file_get_contents(expiry_root() . '/settings.php');

	expect(substr_count($page, "\$('#row_secpass_expireaccount').hide();\n\t\t\t\$('#row_secpass_expirewarn').hide();"))->toBe(2)
		->and(substr_count($page, "\$('#row_secpass_expireaccount').show();\n\t\t\t\$('#row_secpass_expirewarn').show();"))->toBe(4);
});

test('the 1.3.0 upgrade adds the disabled reason column once and can be rerun', function () : void {
	$db = expiry_seed([1 => ['admin', -1]]);
	$db->exec('CREATE TABLE user_auth_old (id INTEGER PRIMARY KEY, username TEXT)');
	$db->exec('ALTER TABLE user_auth RENAME TO user_auth_new');
	$db->exec('ALTER TABLE user_auth_old RENAME TO user_auth');
	$GLOBALS['expiry_upgrade_columns'] = [];

	upgrade_user_auth_disabled_reason_1_3_0();
	upgrade_user_auth_disabled_reason_1_3_0();

	$columns = array_column($db->query("SELECT name FROM pragma_table_info('user_auth')")->fetchAll(), 'name');

	expect(array_count_values($columns)['disabled_reason'] ?? 0)->toBe(1)
		->and($GLOBALS['expiry_upgrade_columns'][0])->toBe(['user_auth', ['name' => 'disabled_reason', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '', 'after' => 'tfa_secret']]);

	// upgrade_to_1_3_0() runs it
	cacti_fixture_source_block(expiry_root() . '/install/upgrades/1_3_0.php', __NAMESPACE__, '/^(\tupgrade_user_auth_disabled_reason_1_3_0\(\);)$/m');

	expect($GLOBALS['expiry_upgrade_columns'])->toHaveCount(3);
});

test('User Management marks and filters accounts disabled for inactivity and shows the days since the last login', function (int $status, string $where) : void {
	global $auth_realms, $actions, $item_rows;

	$auth_realms            = [0 => __('Local')];
	$actions                = [];
	$item_rows              = [];
	$_SESSION[SESS_USER_ID] = 1;

	$GLOBALS['expiry_request']   = ['filter' => '', 'realm' => -1, 'group' => -1, 'login' => 0, 'status' => $status, 'rows' => 30, 'page' => 1, 'sort_column' => 'username', 'sort_direction' => 'ASC'];
	$GLOBALS['expiry_cells']     = [];
	$GLOBALS['expiry_list_rows'] = [
		['id' => 7, 'username' => 'idle', 'full_name' => '', 'realm' => 0, 'enabled' => '', 'disabled_reason' => 'inactive', 'lastlogin' => $this->now - 100 * DAY, 'policy_graphs' => 1, 'policy_hosts' => 1, 'policy_graph_templates' => 1, 'dtime' => $this->now - 100 * DAY],
		['id' => 8, 'username' => 'manual', 'full_name' => '', 'realm' => 0, 'enabled' => '', 'disabled_reason' => '', 'lastlogin' => -1, 'policy_graphs' => 1, 'policy_hosts' => 1, 'policy_graph_templates' => 1, 'dtime' => null],
		['id' => 9, 'username' => 'active', 'full_name' => '', 'realm' => 0, 'enabled' => 'on', 'disabled_reason' => '', 'lastlogin' => $this->now - 2 * DAY, 'policy_graphs' => 1, 'policy_hosts' => 1, 'policy_graph_templates' => 1, 'dtime' => $this->now - 2 * DAY],
	];

	user();

	$filter = $GLOBALS['expiry_filters']['rows'][0]['status'];

	expect($filter['array'])->toBe(['-1' => 'Any', '1' => 'Enabled', '2' => 'Disabled', '3' => 'Disabled for Inactivity'])
		->and($filter['filter'])->toBe(FILTER_VALIDATE_INT)
		->and($GLOBALS['expiry_list_sql'])->toContain('ua.disabled_reason')
		->and($GLOBALS['expiry_cells'][7][3])->toBe('No (Inactive)')
		->and($GLOBALS['expiry_cells'][8][3])->toBe('No')
		->and($GLOBALS['expiry_cells'][9][3])->toBe('Yes')
		->and($GLOBALS['expiry_cells'][7][8])->toEndWith(' (100 Days)')
		->and($GLOBALS['expiry_cells'][9][8])->toEndWith(' (2 Days)')
		->and($GLOBALS['expiry_cells'][8][8])->toBe('N/A');

	// With the policy off lastlogin does not move, so no days are shown
	expiry_setting('secpass_expireaccount', '0');
	$GLOBALS['expiry_cells'] = [];
	user();

	expect($GLOBALS['expiry_cells'][9][8])->not->toContain('Days');

	if ($where === '') {
		expect($GLOBALS['expiry_list_sql'])->not->toContain('ua.enabled =');
	} else {
		expect($GLOBALS['expiry_list_sql'])->toContain($where);
	}
})->with([
	'any'      => [-1, ''],
	'enabled'  => [1, "WHERE  ua.enabled = 'on'"],
	'disabled' => [2, "WHERE  ua.enabled = ''\n"],
	'inactive' => [3, "WHERE  ua.enabled = '' AND ua.disabled_reason = 'inactive'"],
]);

afterEach(function () : void {
	$this->restoreGlobals();
});
