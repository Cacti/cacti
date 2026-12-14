<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Regression #9658: Expire Inactive Accounts only skipped account 1, so it
 * disabled the configured Primary Admin, the guest and template accounts and,
 * eventually, every account able to manage users. Sign in did not apply the
 * limit, and re-enabling an account left its old lastlogin in place.
 *
 * The functions are loaded from lib/auth.php and poller_maintenance.php into
 * this namespace, whose db_*() functions run their SQL against SQLite.
 */

namespace InactiveAccountExpiryTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

const DAY = 86400;

function db() {
	return $GLOBALS['expiry_db'];
}

function db_query_run($sql, $params) {
	$statement = db()->prepare($sql);
	$statement->execute($params);

	return $statement;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	/* SQLite has no DATE_SUB(); the seeded tokens are all recent */
	return db_query_run(str_replace('AND last_update >= DATE_SUB(NOW(), INTERVAL 90 DAY)', '', $sql), $params)->fetchColumn();
}

function db_fetch_row_prepared($sql, $params = array()) {
	return db_query_run($sql, $params)->fetch(\PDO::FETCH_ASSOC) ?: array();
}

function db_fetch_assoc($sql) {
	return db_query_run($sql, array())->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	$rows = db_query_run($sql, $params)->fetchAll(\PDO::FETCH_ASSOC);

	/* lets a test sign an account in between reading and disabling it */
	if (isset($GLOBALS['expiry_after_read'])) {
		($GLOBALS['expiry_after_read'])();
	}

	return $rows;
}

function db_execute_prepared($sql, $params = array()) {
	/* the sign in record is not part of these tests */
	if (strpos($sql, 'INSERT IGNORE INTO user_log') !== false) {
		return true;
	}

	/* lets a test disable an account between the policy check and the restart of its period */
	if (isset($GLOBALS['expiry_before_stamp']) && strpos($sql, 'SET lastlogin = ?') !== false && strpos($sql, "AND enabled = 'on'") !== false) {
		db()->exec($GLOBALS['expiry_before_stamp']);
		unset($GLOBALS['expiry_before_stamp']);
	}

	$GLOBALS['expiry_affected'] = db_query_run($sql, $params)->rowCount();

	return true;
}

function db_affected_rows() {
	return $GLOBALS['expiry_affected'];
}

function db_table_exists($table) {
	return true;
}

function get_guest_account() {
	return 0;
}

function get_client_addr() {
	return '192.0.2.1';
}

function set_auth_cookie($user) {
	$GLOBALS['expiry_cookie'] = $user['id'];
}

function db_column_exists($table, $column) {
	return false;
}

function read_config_option($name) {
	return $GLOBALS['expiry_settings'][$name] ?? '';
}

function get_template_account($user) {
	return $GLOBALS['expiry_plugin_template'] ?? read_config_option('user_template');
}

function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['expiry_logs'][] = $message;
}

function maint_debug($message) {
}

function kill_session_var($name) {
}

function input_validate_input_number($value) {
}

function reset_user_perms($user_id) {
	$GLOBALS['expiry_resets'][] = $user_id;
}

function __($text) {
	return $text;
}

function get_nfilter_request_var($name) {
	return $GLOBALS['expiry_password'];
}

function auth_checkclear_lockout($username, $realm) {
}

function auth_process_lockout_check($username, $realm) {
	return false;
}

function compat_password_verify($password, $hash) {
	return $password === $hash;
}

$root = dirname(__DIR__, 4);

foreach (array('cacti_auth_transition', 'secpass_login_expiry_check', 'check_auth_cookie', 'is_template_account', 'secpass_expire_exempt', 'secpass_user_admin_ids', 'secpass_expire_inactive_accounts', 'user_enable', 'secpass_login_process') as $function) {
	cacti_fixture_source_function($root . '/lib/auth.php', $function, __NAMESPACE__);
}

/* declared as "function secpass_check_expired () {", which cacti_fixture_source_function() does not match */
cacti_fixture_source_block($root . '/poller_maintenance.php', __NAMESPACE__, '~^(function secpass_check_expired \(\) \{.*?^\})~ms');

/* each account is array(username, lastlogin, enabled); every one is local */
function seed(array $accounts) {
	$db = new \PDO('sqlite::memory:');
	$db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
	$db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, password TEXT, realm INTEGER, enabled TEXT, lastlogin INTEGER, lastchange INTEGER DEFAULT -1, must_change_password TEXT DEFAULT \'\', password_change TEXT DEFAULT \'\', locked TEXT DEFAULT \'\')');
	$db->exec('CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER)');
	$db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT)');
	$db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
	$db->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)');
	$db->exec('CREATE TABLE user_domains (domain_id INTEGER PRIMARY KEY, user_id INTEGER)');

	$db->exec('CREATE TABLE user_auth_cache (user_id INTEGER, token TEXT, hostname TEXT, last_update TEXT)');
	$db->exec('CREATE TABLE user_auth_row_cache (user_id INTEGER, token TEXT)');
	$db->exec('CREATE TABLE sessions (user_id INTEGER, token TEXT)');

	foreach ($accounts as $id => $account) {
		$db->prepare('INSERT INTO user_auth (id, username, password, realm, enabled, lastlogin) VALUES (?, ?, ?, 0, ?, ?)')
			->execute(array($id, $account[0], 'secret-' . $account[0], $account[2] ?? 'on', $account[1]));
	}

	$GLOBALS['expiry_db']       = $db;
	$GLOBALS['expiry_logs']     = array();
	$GLOBALS['expiry_resets']   = array();
	$GLOBALS['expiry_settings'] = array('secpass_expireaccount' => '90', 'secpass_expirepass' => '0', 'admin_user' => '1', 'guest_user' => '0', 'user_template' => '0');
	unset($GLOBALS['expiry_plugin_template'], $GLOBALS['expiry_after_read'], $GLOBALS['expiry_before_stamp']);

	return $db;
}

function enabled(array $ids) {
	$enabled = array();

	foreach ($ids as $id) {
		$enabled[$id] = db_fetch_cell_prepared('SELECT enabled FROM user_auth WHERE id = ?', array($id));
	}

	return $enabled;
}

function grant_user_admin($user_id) {
	db()->prepare('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (?, 1)')->execute(array($user_id));
}

beforeEach(function () {
	$this->now  = time();
	$this->idle = $this->now - 100 * DAY;
});

test('the primary admin, guest and template accounts are exempt and other idle administrators are not', function () {
	seed(array(
		1  => array('admin', $this->idle),
		2  => array('primary', $this->idle),
		3  => array('guest', $this->idle),
		4  => array('template', $this->idle),
		5  => array('domaintemplate', $this->idle),
		6  => array('plugintemplate', $this->idle),
		7  => array('otheradmin', $this->idle),
		8  => array('operator', $this->idle),
		9  => array('recent', $this->now - DAY),
		10 => array('newuser', -1),
	));

	$GLOBALS['expiry_settings']['admin_user']    = '2';
	$GLOBALS['expiry_settings']['guest_user']    = 'guest';
	$GLOBALS['expiry_settings']['user_template'] = '4';
	$GLOBALS['expiry_plugin_template']           = 6;
	db()->exec('INSERT INTO user_domains (domain_id, user_id) VALUES (1, 5)');
	grant_user_admin(2);
	grant_user_admin(7);

	expect(secpass_expire_inactive_accounts(90, $this->now))->toBe(array(7, 8))
		->and(enabled(range(1, 10)))->toBe(array(1 => 'on', 2 => 'on', 3 => 'on', 4 => 'on', 5 => 'on', 6 => 'on', 7 => '', 8 => '', 9 => 'on', 10 => 'on'))
		->and($GLOBALS['expiry_logs'])->toBe(array(
			'NOTE: User otheradmin disabled for inactivity after 100 days without signing in',
			'NOTE: User operator disabled for inactivity after 100 days without signing in',
		));
});

test('a guest account named by id and an unset primary admin are handled', function () {
	seed(array(
		1 => array('admin', $this->idle),
		3 => array('guest', $this->idle),
		8 => array('operator', $this->idle),
	));

	$GLOBALS['expiry_settings']['admin_user'] = '';
	$GLOBALS['expiry_settings']['guest_user'] = '3';

	expect(secpass_expire_inactive_accounts(90, $this->now))->toBe(array(8))
		->and(secpass_expire_exempt(0))->toBeTrue()
		->and(secpass_expire_exempt(3))->toBeTrue()
		->and(secpass_expire_exempt(8))->toBeFalse();
});

test('the last enabled account with User Management rights stays enabled', function () {
	seed(array(
		1 => array('admin', $this->idle, ''),
		7 => array('older', $this->idle - DAY),
		8 => array('newer', $this->idle),
		9 => array('operator', $this->idle),
	));

	/* no Primary Admin; 7 holds the realm directly, 8 through an enabled group */
	$GLOBALS['expiry_settings']['admin_user'] = '0';
	grant_user_admin(7);
	db()->exec("INSERT INTO user_auth_group (id, enabled) VALUES (1, 'on'), (2, '')");
	db()->exec('INSERT INTO user_auth_group_members (group_id, user_id) VALUES (1, 8), (2, 9)');
	db()->exec('INSERT INTO user_auth_group_realm (group_id, realm_id) VALUES (1, 1), (2, 1)');

	expect(array_keys(secpass_user_admin_ids()))->toEqualCanonicalizing(array(7, 8))
		->and(secpass_expire_inactive_accounts(90, $this->now))->toBe(array(9, 7))
		->and(enabled(array(7, 8, 9)))->toBe(array(7 => '', 8 => 'on', 9 => ''))
		->and($GLOBALS['expiry_logs'][0])->toBe('NOTE: User newer was not disabled for inactivity because it is the last enabled account with User Management rights');

	/* an account of another realm cannot stand in for the last one, nor can a locked one */
	db()->exec("INSERT INTO user_auth (id, username, password, realm, enabled, lastlogin) VALUES (20, 'ldapadmin', '', 3, 'on', -1)");
	db()->exec("INSERT INTO user_auth (id, username, password, realm, enabled, lastlogin, locked) VALUES (21, 'lockedadmin', '', 0, 'on', -1, 'on')");
	grant_user_admin(20);
	grant_user_admin(21);

	expect(secpass_user_admin_ids())->toEqualCanonicalizing(array(8 => false, 21 => true));

	/* the kept account is still the last one on the next run */
	expect(secpass_expire_inactive_accounts(90, $this->now))->toBe(array());
});

test('a locked administrator is kept when no unlocked one would stay enabled', function () {
	seed(array(
		1 => array('admin', $this->idle, ''),
		7 => array('lockedadmin', $this->idle),
		8 => array('operator', $this->idle),
		9 => array('recentadmin', $this->now - DAY, ''),
	));

	$GLOBALS['expiry_settings']['admin_user'] = '0';
	db()->exec("UPDATE user_auth SET locked = 'on' WHERE id = 7");
	grant_user_admin(7);
	grant_user_admin(9);

	expect(secpass_expire_inactive_accounts(90, $this->now))->toBe(array(8))
		->and(enabled(array(7, 8)))->toBe(array(7 => 'on', 8 => ''));

	/* an older unlocked administrator is kept rather than a newer locked one */
	db()->prepare("UPDATE user_auth SET enabled = 'on', lastlogin = ? WHERE id = 8")->execute(array($this->idle - DAY));
	grant_user_admin(8);

	expect(secpass_expire_inactive_accounts(90, $this->now))->toBe(array(7))
		->and(enabled(array(7, 8)))->toBe(array(7 => '', 8 => 'on'));

	/* with an unlocked administrator left, the locked idle one is disabled */
	db()->exec("UPDATE user_auth SET enabled = 'on' WHERE id = 7");
	db()->exec("UPDATE user_auth SET enabled = 'on' WHERE id = 9");

	expect(secpass_expire_inactive_accounts(90, $this->now))->toBe(array(7, 8));
});

test('an account that signs in while the policy runs stays enabled', function () {
	seed(array(8 => array('operator', $this->idle)));

	$now = $this->now;
	$GLOBALS['expiry_after_read'] = function () use ($now) {
		db()->prepare('UPDATE user_auth SET lastlogin = ? WHERE id = 8')->execute(array($now));
	};

	expect(secpass_expire_inactive_accounts(90, $this->now))->toBe(array())
		->and(enabled(array(8)))->toBe(array(8 => 'on'));
});

function revocable_rows($user_id) {
	$rows = array();

	$counts = array(
		'user_auth_cache'     => 'SELECT COUNT(*) FROM user_auth_cache WHERE user_id = ?',
		'user_auth_row_cache' => 'SELECT COUNT(*) FROM user_auth_row_cache WHERE user_id = ?',
		'sessions'            => 'SELECT COUNT(*) FROM sessions WHERE user_id = ?',
	);

	foreach ($counts as $table => $sql) {
		$rows[$table] = (int) db_fetch_cell_prepared($sql, array($user_id));
	}

	return $rows;
}

function seed_session($user_id) {
	db()->prepare("INSERT INTO user_auth_cache (user_id, token) VALUES (?, 'token')")->execute(array($user_id));
	db()->prepare("INSERT INTO user_auth_row_cache (user_id, token) VALUES (?, 'token')")->execute(array($user_id));
	db()->prepare("INSERT INTO sessions (user_id, token) VALUES (?, 'token')")->execute(array($user_id));
}

test('an expired account loses its remember-me tokens and open sessions', function () {
	seed(array(
		8 => array('operator', $this->idle),
		9 => array('recent', $this->now - DAY),
	));
	seed_session(8);
	seed_session(9);

	expect(secpass_expire_inactive_accounts(90, $this->now))->toBe(array(8))
		->and(revocable_rows(8))->toBe(array('user_auth_cache' => 0, 'user_auth_row_cache' => 0, 'sessions' => 0))
		->and(revocable_rows(9))->toBe(array('user_auth_cache' => 1, 'user_auth_row_cache' => 1, 'sessions' => 1))
		->and($GLOBALS['expiry_resets'])->toBe(array(8));
});

test('an account that signs in while the policy runs keeps its session', function () {
	seed(array(8 => array('operator', $this->idle)));
	seed_session(8);

	$now = $this->now;
	$GLOBALS['expiry_after_read'] = function () use ($now) {
		db()->prepare('UPDATE user_auth SET lastlogin = ? WHERE id = 8')->execute(array($now));
	};

	expect(secpass_expire_inactive_accounts(90, $this->now))->toBe(array())
		->and(revocable_rows(8))->toBe(array('user_auth_cache' => 1, 'user_auth_row_cache' => 1, 'sessions' => 1))
		->and($GLOBALS['expiry_resets'])->toBe(array());
});

test('poller maintenance gives a never signed in account a full period and disables idle ones', function () {
	seed(array(
		1 => array('admin', $this->idle),
		8 => array('operator', $this->idle),
		9 => array('newuser', -1),
	));

	secpass_check_expired();

	expect(enabled(array(1, 8, 9)))->toBe(array(1 => 'on', 8 => '', 9 => 'on'))
		->and((int) db_fetch_cell_prepared('SELECT lastlogin FROM user_auth WHERE id = 9'))->toBeGreaterThanOrEqual($this->now);

	$GLOBALS['expiry_settings']['secpass_expireaccount'] = '0';
	db()->exec("UPDATE user_auth SET enabled = 'on'");
	secpass_check_expired();

	expect(enabled(array(8)))->toBe(array(8 => 'on'));
});

test('sign in refuses an expired account and stamps an exempt one', function () {
	global $error, $error_msg;

	seed(array(
		2 => array('primary', $this->idle),
		8 => array('operator', $this->idle),
	));
	$GLOBALS['expiry_settings']['admin_user'] = '2';

	$error = false;
	$GLOBALS['expiry_password'] = 'secret-operator';

	expect(secpass_login_process('operator'))->toBe(array())
		->and($error)->toBeTrue()
		->and($error_msg)->toBe('Access Denied!  Your account was disabled because it has not been used.  Contact your Cacti administrator.')
		->and(enabled(array(8)))->toBe(array(8 => ''));

	$error = false;
	$GLOBALS['expiry_password'] = 'secret-primary';

	expect(secpass_login_process('primary')['id'])->toEqual(2)
		->and($error)->toBeFalse()
		->and((int) db_fetch_cell_prepared('SELECT lastlogin FROM user_auth WHERE id = 2'))->toBeGreaterThanOrEqual($this->now);
});

test('a remember-me sign in restarts the period, or disables an account past the limit', function () {
	seed(array(
		7 => array('recent', $this->now - 10 * DAY),
		8 => array('operator', $this->idle),
	));
	$GLOBALS['expiry_settings']['auth_cache_enabled'] = 'on';

	foreach (array(7, 8) as $id) {
		db()->prepare("INSERT INTO user_auth_cache (user_id, token, hostname, last_update) VALUES (?, ?, '192.0.2.1', '')")->execute(array($id, hash('sha512', 'token-' . $id)));
	}

	$_COOKIE['cacti_remembers'] = '7,token-7';
	expect(check_auth_cookie())->toEqual(7)
		->and((int) db_fetch_cell_prepared('SELECT lastlogin FROM user_auth WHERE id = 7'))->toBeGreaterThanOrEqual($this->now);

	$_COOKIE['cacti_remembers'] = '8,token-8';
	expect(check_auth_cookie())->toBeFalse()
		->and(enabled(array(8)))->toBe(array(8 => ''))
		->and((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM user_auth_cache WHERE user_id = 8'))->toBe(0);

	unset($_COOKIE['cacti_remembers']);
});

test('an account disabled after the policy check but before the period restarts is refused', function () {
	global $error, $error_msg;

	seed(array(8 => array('operator', $this->now - DAY)));

	$GLOBALS['expiry_before_stamp'] = "UPDATE user_auth SET enabled = '' WHERE id = 8";

	expect(secpass_login_expiry_check(8, $this->now))->toBeFalse()
		->and((int) db_fetch_cell_prepared('SELECT lastlogin FROM user_auth WHERE id = 8'))->toBe($this->now - DAY);

	/* the sign in form refuses it */
	db()->exec("UPDATE user_auth SET enabled = 'on'");
	$GLOBALS['expiry_before_stamp'] = "UPDATE user_auth SET enabled = '' WHERE id = 8";
	$GLOBALS['expiry_password']     = 'secret-operator';
	$error                          = false;

	expect(secpass_login_process('operator'))->toBe(array())
		->and($error)->toBeTrue()
		->and($error_msg)->toBe('Access Denied!  Your account was disabled because it has not been used.  Contact your Cacti administrator.');
});

test('a session is not bound to an account disabled or locked after its cookie was checked', function () {
	seed(array(
		7 => array('active', $this->now - DAY),
		8 => array('operator', $this->now - DAY, ''),
		9 => array('locked', $this->now - DAY),
	));
	db()->exec("UPDATE user_auth SET locked = 'on' WHERE id = 9");

	expect(cacti_auth_transition(7, 'cookie_restore'))->toBeTrue()
		->and(cacti_auth_transition(8, 'cookie_restore'))->toBeFalse()
		->and(cacti_auth_transition(9, 'cookie_restore'))->toBeFalse()
		->and(cacti_auth_transition(99, 'cookie_restore'))->toBeFalse();
});

test('re-enabling an account restarts its inactivity period', function () {
	seed(array(
		7 => array('active', $this->idle),
		8 => array('operator', $this->idle, ''),
	));

	user_enable(8);
	user_enable(7);

	expect(enabled(array(7, 8)))->toBe(array(7 => 'on', 8 => 'on'))
		->and((int) db_fetch_cell_prepared('SELECT lastlogin FROM user_auth WHERE id = 8'))->toBeGreaterThanOrEqual($this->now)
		->and((int) db_fetch_cell_prepared('SELECT lastlogin FROM user_auth WHERE id = 7'))->toBe($this->idle)
		->and(secpass_expire_inactive_accounts(90, $this->now))->toBe(array(7));
});

test('the user edit form restarts the inactivity period only when it enables an account', function () {
	require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

	$run = function ($enabled) {
		return cacti_test_isolated_probe(dirname(__DIR__, 4) . '/tests/fixtures/Core/UserSaveValidationProbe.php', array(json_encode(array(
			'page'     => 'user',
			'function' => 'form_save',
			'request'  => array('save_component_user' => '1', 'id' => '3', 'realm' => '0', 'username' => 'taken', 'password' => '', 'password_confirm' => '', 'enabled' => 'on', 'password_change' => 'on', 'login_opts' => '1'),
			'users'    => array(array('id' => 3, 'username' => 'taken', 'realm' => 0, 'password' => 'hash:Old-Passw0rd', 'password_history' => '-1', 'enabled' => $enabled, 'locked' => '')),
		))));
	};

	$reenabled = $run('');
	$edited    = $run('on');

	expect($reenabled['saved']['row']['enabled'])->toBe('on')
		->and($reenabled['saved']['row']['lastlogin'])->toBeGreaterThanOrEqual(time() - 60)
		->and($edited['saved']['row'])->not->toHaveKey('lastlogin');
});
