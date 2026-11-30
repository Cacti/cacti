<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

function run_auth_probe_php(string $code) : array {
	$runner = sys_get_temp_dir() . '/cacti-auth-probe-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';
	file_put_contents($runner, "<?php\n" . $code);

	$output   = array();
	$exitCode = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' 2>&1', $output, $exitCode);
	unlink($runner);

	$raw = implode("\n", $output);
	expect($exitCode)->toBe(0, $raw);

	$decoded = json_decode($raw, true);
	expect($decoded)->toBeArray($raw);

	return $decoded;
}

test('ldap_login_process and domains_login_process increment lockout on LDAP DN search failure (#7458)', function () : void {
	$authFile = var_export(dirname(__DIR__, 3) . '/lib/auth.php', true);

	$result = run_auth_probe_php(<<<PHP
\$GLOBALS['lockouts'] = array();
function __(\$text, ...\$args) { return \$text; }
function get_nfilter_request_var(\$name) { return \$name === 'login_password' ? 'secret' : ''; }
function get_filter_request_var(\$name) { return 1001; }
function get_auth_realms(\$login = false) { return array(1001 => 'AD'); }
function get_client_addr() { return '192.0.2.10'; }
function cacti_log(\$msg, \$out = false, \$fac = '') {}
function auth_checkclear_lockout(\$u, \$r) {}
function auth_process_lockout_check(\$u, \$r) { return false; }
function auth_process_lockout(\$u, \$r) { \$GLOBALS['lockouts'][] = array(\$u, \$r); }
function cacti_ldap_search_dn(\$u) { return array('error_num' => 3, 'error_text' => 'Unable to find user'); }
function domains_ldap_search_dn(\$u, \$r) { return array('error_num' => 3, 'error_text' => 'Unable to find user'); }

\$src = file_get_contents($authFile);
preg_match('/^function ldap_login_process\\(.*?^\\}\\R/ms', \$src, \$m1);
preg_match('/^function domains_login_process\\(.*?^\\}\\R/ms', \$src, \$m2);
eval(\$m1[0] . "\n" . \$m2[0]);

\$error = false;
\$error_msg = '';
ldap_login_process('alice');

\$error = false;
\$error_msg = '';
domains_login_process('bob');

echo json_encode(\$GLOBALS['lockouts']);
PHP);

	expect($result)->toBe([
		['alice', 3],
		['bob', 1001],
	]);
});

test('reset_group_perms and reset_user_perms purge user_auth_row_cache and work from CLI (#8779, #8780)', function () : void {
	$authFile = var_export(dirname(__DIR__, 3) . '/lib/auth.php', true);

	$result = run_auth_probe_php(<<<PHP
\$GLOBALS['queries'] = array();
\$GLOBALS['killed']  = array();
function cacti_sizeof(\$v) { return is_array(\$v) ? count(\$v) : 0; }
function array_rekey(\$arr, \$k, \$v) { return array(10 => 10, 11 => 11); }
function db_fetch_assoc_prepared(\$sql, \$params = array()) { return array(array('user_id' => 10), array('user_id' => 11)); }
function db_execute_prepared(\$sql, \$params = array()) { \$GLOBALS['queries'][] = array(preg_replace('/\\s+/', ' ', trim(\$sql)), \$params); return true; }
function kill_session_var(\$name) { \$GLOBALS['killed'][] = \$name; }

\$src = file_get_contents($authFile);
preg_match('/^function reset_group_perms\\(.*?^\\}\\R/ms', \$src, \$m1);
preg_match('/^function reset_user_perms\\(.*?^\\}\\R/ms', \$src, \$m2);
eval(\$m1[0] . "\n" . \$m2[0]);

unset(\$_SESSION);
reset_user_perms(7);
reset_group_perms(5);

echo json_encode(array('queries' => \$GLOBALS['queries'], 'killed' => \$GLOBALS['killed']));
PHP);

	expect($result['killed'])->toBe([])
		->and($result['queries'])->toHaveCount(6)
		->and($result['queries'][0][0])->toBe('DELETE FROM user_auth_cache WHERE user_id = ?')
		->and($result['queries'][1][0])->toBe('DELETE FROM user_auth_row_cache WHERE user_id = ?')
		->and($result['queries'][3][0])->toBe('DELETE FROM user_auth_cache WHERE user_id IN (?,?)')
		->and($result['queries'][4][0])->toBe('DELETE FROM user_auth_row_cache WHERE user_id IN (?,?)');

	$addPerms = file_get_contents(dirname(__DIR__, 3) . '/cli/add_perms.php');
	expect($addPerms)->not->toBeFalse()
		->and($addPerms)->toContain('reset_user_perms($id);');
});

test('user_group_copy carries source permissions and realms atomically (#8778)', function () : void {
	$groupAdminFile = var_export(dirname(__DIR__, 3) . '/user_group_admin.php', true);

	$result = run_auth_probe_php(<<<PHP
\$pdo = new PDO('sqlite::memory:');
\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
\$pdo->exec("CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', graph_settings TEXT DEFAULT NULL, login_opts INTEGER NOT NULL DEFAULT 1, show_tree TEXT DEFAULT 'on', show_list TEXT DEFAULT 'on', show_preview TEXT NOT NULL DEFAULT 'on', policy_graphs INTEGER NOT NULL DEFAULT 1, policy_trees INTEGER NOT NULL DEFAULT 1, policy_hosts INTEGER NOT NULL DEFAULT 1, policy_graph_templates INTEGER NOT NULL DEFAULT 1, enabled TEXT NOT NULL DEFAULT 'on')");
\$pdo->exec('CREATE TABLE user_auth_group_perms (group_id INTEGER NOT NULL, item_id INTEGER NOT NULL, type INTEGER NOT NULL)');
\$pdo->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER NOT NULL, realm_id INTEGER NOT NULL)');
\$pdo->exec("INSERT INTO user_auth_group (id, name, policy_graphs, policy_hosts) VALUES (3, 'Operators', 1, 2)");
\$pdo->exec('INSERT INTO user_auth_group_perms VALUES (3, 10, 1), (3, 20, 3)');
\$pdo->exec('INSERT INTO user_auth_group_realm VALUES (3, 7), (3, 8)');

\$GLOBALS['pdo']      = \$pdo;
\$GLOBALS['affected'] = 0;
\$GLOBALS['fail_on']  = '';

function db_qstr(\$v) { return \$GLOBALS['pdo']->quote(\$v); }
function db_begin_transaction() { return \$GLOBALS['pdo']->beginTransaction(); }
function db_commit_transaction() { return \$GLOBALS['pdo']->commit(); }
function db_rollback_transaction() { return \$GLOBALS['pdo']->rollBack(); }
function db_affected_rows() { return \$GLOBALS['affected']; }
function db_fetch_insert_id() { return \$GLOBALS['pdo']->lastInsertId(); }
function db_execute_prepared(\$sql, \$params = array()) {
	if (\$GLOBALS['fail_on'] !== '' && str_contains(\$sql, \$GLOBALS['fail_on'])) {
		return false;
	}
	\$stmt = \$GLOBALS['pdo']->prepare(\$sql);
	\$ok   = \$stmt->execute(\$params);
	\$GLOBALS['affected'] = \$stmt->rowCount();
	return \$ok;
}

\$src = file_get_contents($groupAdminFile);
preg_match('/^function user_group_copy\\(.*?^\\}\\R/ms', \$src, \$m);
eval(\$m[0]);

\$okCopy      = user_group_copy(3, 'Copy');
\$missingCopy = user_group_copy(999, 'Missing');
\$GLOBALS['fail_on'] = 'user_auth_group_realm';
\$failedCopy  = user_group_copy(3, 'RolledBack');

\$newId  = (int) \$pdo->query("SELECT id FROM user_auth_group WHERE name = 'Copy 1'")->fetchColumn();
\$perms  = \$pdo->query("SELECT item_id, type FROM user_auth_group_perms WHERE group_id = \$newId ORDER BY item_id")->fetchAll(PDO::FETCH_ASSOC);
\$realms = \$pdo->query("SELECT realm_id FROM user_auth_group_realm WHERE group_id = \$newId ORDER BY realm_id")->fetchAll(PDO::FETCH_COLUMN);
\$total  = (int) \$pdo->query('SELECT COUNT(*) FROM user_auth_group')->fetchColumn();

echo json_encode(array(
	'okCopy'      => \$okCopy,
	'missingCopy' => \$missingCopy,
	'failedCopy'  => \$failedCopy,
	'perms'       => \$perms,
	'realms'      => \$realms,
	'totalGroups' => \$total,
));
PHP);

	expect($result['okCopy'])->toBeTrue()
		->and($result['missingCopy'])->toBeFalse()
		->and($result['failedCopy'])->toBeFalse()
		->and($result['totalGroups'])->toBe(2)
		->and($result['perms'])->toBe([
			['item_id' => 10, 'type' => 1],
			['item_id' => 20, 'type' => 3],
		])
		->and($result['realms'])->toBe([7, 8]);
});

test('user_admin.php checkpass reports failed password rules instead of ok (#8985)', function () : void {
	$userAdminFile = var_export(dirname(__DIR__, 3) . '/user_admin.php', true);

	$result = run_auth_probe_php(<<<PHP
\$src = file_get_contents($userAdminFile);
preg_match("/case 'checkpass':\\n(.*?^\\t+\\}$)/ms", \$src, \$m);
\$block = \$m[1];

function get_nfilter_request_var(\$n) { return \$GLOBALS['pw']; }
function secpass_check_pass(\$p) { return \$p === 'weak' ? 'Password too weak' : 'ok'; }

\$GLOBALS['pw'] = 'weak';
ob_start();
eval(\$block);
\$weakOut = ob_get_clean();

\$GLOBALS['pw'] = 'Str0ng!Pass';
ob_start();
eval(\$block);
\$strongOut = ob_get_clean();

echo json_encode(array('weak' => \$weakOut, 'strong' => \$strongOut));
PHP);

	expect($result['weak'])->toBe('Password too weak')
		->and($result['strong'])->toBe('ok');
});
