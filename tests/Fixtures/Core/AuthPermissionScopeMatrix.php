<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Auth;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

/*
 * Coverage probe for the permission scope and LDAP search account hardening
 * (#9017).
 *
 * Runs the checked-in permission helpers of lib/auth.php and the checked-in
 * LdapLoginProvider against fixture permissions and a canned directory. The
 * probe runs in the Cacti\Auth namespace so the provider's helper calls reach
 * the sliced lib/auth.php functions and the stubs below rather than a database
 * or a mail server.
 *
 *   php AuthPermissionScopeMatrix.php
 */

$root = realpath(dirname(__DIR__, 3));

require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/include/global_constants.php';
require_once $root . '/lib/ldap.php';

foreach (['LoginProviderInterface', 'CredentialLoginProviderInterface', 'LoginResult', 'AbstractLoginProvider', 'LdapLoginProvider'] as $class) {
	require_once $root . '/lib/Auth/' . $class . '.php';
}

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

function __(string $text, mixed ...$args) : string {
	return $args === [] ? $text : vsprintf($text, $args);
}

function html_escape(mixed $text) : string {
	return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function array_rekey(mixed $array, string $key, mixed $key_value) : array {
	$result = [];

	foreach (is_array($array) ? $array : [] as $row) {
		$result[$row[$key]] = $row[$key_value];
	}

	return $result;
}

function db_qstr(string $value) : string {
	return "'" . addslashes($value) . "'";
}

function read_config_option(string $name, bool $force = false) : mixed {
	return $GLOBALS['fixture_config'][$name] ?? '';
}

function set_config_option(string $name, mixed $value) : void {
	$GLOBALS['fixture_config'][$name] = $value;
}

function cacti_log(string $message, bool $output = false, string $facility = 'CMDPHP') : void {
	$GLOBALS['fixture_logs'][] = [$facility, $message];
}

function admin_email(string $subject, string $message) : void {
	$GLOBALS['fixture_mail'][] = [$subject, $message];
}

// sends once per interval, recording when it last sent
function debounce_run_notification(string $id, int $frequency = 3600) : bool {
	if (isset($GLOBALS['fixture_debounce'][$id]) && $GLOBALS['fixture_debounce'][$id] > time() - $frequency) {
		return false;
	}

	$GLOBALS['fixture_debounce'][$id] = time();

	return true;
}

function is_trusted_proxy() : bool {
	return false;
}

function auth_valid_user(int $user_id) : bool {
	return true;
}

function get_allowed_trees(mixed ...$arguments) : array {
	$GLOBALS['fixture_tree_users'][] = $arguments[6] ?? 0;

	return $GLOBALS['fixture_trees'];
}

function get_simple_device_perms(int $user_id) : bool {
	return $GLOBALS['fixture_simple_perms'];
}

function get_policies(int $user_id) : array {
	return [];
}

function get_allowed_devices(string $sql_where = '', string $sql_order = 'description', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0) : array {
	$GLOBALS['fixture_device_users'][] = $user_id;

	return $GLOBALS['fixture_devices'];
}

function db_fetch_assoc(string $sql, bool $log = true, array $params = []) : array {
	$GLOBALS['fixture_sql'][]    = $sql;
	$GLOBALS['fixture_params'][] = $params;

	if (str_contains($sql, 'SELECT DISTINCT h.id, h.description')) {
		return $GLOBALS['fixture_tree_hosts'];
	}

	return $GLOBALS['fixture_rows'];
}

function get_simple_graph_perms(int $user_id) : bool {
	return $GLOBALS['fixture_simple_perms'];
}

function get_total_row_data(int $user_id, string $sql, array $params, string $class) : int {
	return 5;
}

function is_device_allowed(mixed $host_id) : bool {
	return $host_id != 13;
}

function is_tree_branch_empty(mixed $tree_id, mixed $parent) : bool {
	return false;
}

function get_tree_visible_branches(int|array $tree_id, int $user_id = 0) : array {
	if (is_array($tree_id)) {
		$GLOBALS['fixture_filled_users'][] = $user_id;

		return [20 => true];
	}

	return [0 => true];
}

function is_tree_allowed(mixed $tree_id) : bool {
	return true;
}

function db_fetch_assoc_prepared(string $sql, array $params = [], bool $log = true) : array {
	if (str_contains($sql, 'SELECT DISTINCT gt.id')) {
		$GLOBALS['fixture_filtered_trees'][] = $sql;

		return [['id' => 1]];
	}

	if (str_contains($sql, 'FROM user_auth_group_members')) {
		return [['user_id' => 3], ['user_id' => 4]];
	}

	return db_fetch_assoc($sql, $log, $params);
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	$GLOBALS['fixture_statements'][] = [preg_replace('/\s+/', ' ', $sql), $params];

	return true;
}

function kill_session_var(string $name) : void {
	unset($_SESSION[$name]);
}

final class FixtureLdap extends \Ldap {
	public function __construct(private array $searchResponse, private array $authResponse) {
	}

	public function Search() : array {
		return $this->searchResponse;
	}

	public function Authenticate() : array {
		return $this->authResponse;
	}
}

final class FixtureLdapProvider extends LdapLoginProvider {
	/** @param array<string, array> $searches */
	public function __construct(private array $searches, private array $authResponse) {
		parent::__construct([
			'id'         => 7,
			'name'       => 'Corporate <LDAP>',
			'type'       => 1,
			'enabled'    => 'on',
			'parameters' => json_encode(['server' => implode(' ', array_keys($searches)), 'mode' => 2]),
		]);
	}

	protected function buildLdap(string $server) : \Ldap {
		return new FixtureLdap($this->searches[$server], $this->authResponse);
	}
}

foreach (['get_basic_auth_username', 'get_allowed_tree_content', 'get_allowed_branches', 'get_allowed_sites', 'auth_ldap_search_account_failed', 'auth_ldap_search_account_rejected', 'auth_ldap_directory_failed', 'auth_ldap_directory_error', 'tree_visible_branches_cache', 'reset_tree_visible_branches', 'reset_group_perms', 'reset_user_perms'] as $function) {
	\cacti_fixture_source_function($root . '/lib/auth.php', $function, __NAMESPACE__);
}

\cacti_fixture_source_function($root . '/lib/database.php', 'db_in_params', __NAMESPACE__);

$GLOBALS['fixture_config']     = ['auth_method' => 1];
$GLOBALS['fixture_logs']       = [];
$GLOBALS['fixture_mail']       = [];
$GLOBALS['fixture_statements'] = [];
$GLOBALS['fixture_sql']        = [];
$GLOBALS['fixture_params']     = [];

// 1. A basic auth user missing from the map file is only reported when signing in.
$config  = [];
$mapfile = tempnam(sys_get_temp_dir(), 'cacti-basic-map-');
file_put_contents($mapfile, "alice,al\n");
$GLOBALS['fixture_config']['path_basic_mapfile'] = $mapfile;
$_SERVER['REMOTE_USER']                          = 'bob';

try {
	check(get_basic_auth_username() === 'bob', 'An unmapped basic auth user was renamed');
	check(count($GLOBALS['fixture_logs']) === 1 && str_contains($GLOBALS['fixture_logs'][0][1], 'Username bob not found in basic mapfile'), 'Signing in did not report the unmapped user');

	$_SESSION[SESS_USER_ID] = 4;
	check(get_basic_auth_username() === 'bob', 'An unmapped basic auth session user was renamed');
	check(count($GLOBALS['fixture_logs']) === 1, 'Every request of a signed in session reported the unmapped user');

	$_SERVER['REMOTE_USER'] = 'alice';
	check(get_basic_auth_username() === 'al', 'A mapped basic auth user was not renamed');
} finally {
	unlink($mapfile);
	unset($_SERVER['REMOTE_USER'], $_SESSION[SESS_USER_ID]);
	$GLOBALS['fixture_logs'] = [];
}

// 2. Tree content is only listed for trees the user may view.
$GLOBALS['fixture_trees'] = [];
$GLOBALS['fixture_rows']  = [['tree_id' => 1, 'id' => 5, 'host_id' => 0, 'site_id' => 0]];
$total                    = 0;
check(get_allowed_tree_content(1, 0, '', '', '', $total, 4) === [], 'Tree content was listed without a permitted tree');
check($GLOBALS['fixture_sql'] === [], 'Tree content was queried without a permitted tree');

$GLOBALS['fixture_trees'] = [['id' => 1, 'name' => 'Core'], ['id' => 2, 'name' => 'Edge']];
check(get_allowed_tree_content(9, 0, '', '', '', $total, 4) === [], 'The content of a tree the user may not view was listed');
check($GLOBALS['fixture_sql'] === [], 'The content of a tree the user may not view was queried');

$GLOBALS['fixture_rows'] = [
	['tree_id' => 1, 'id' => 5, 'host_id' => 12, 'site_id' => 0],
	['tree_id' => 1, 'id' => 6, 'host_id' => 13, 'site_id' => 0],
	['tree_id' => 1, 'id' => 7, 'host_id' => 0, 'site_id' => 3],
];
$content = get_allowed_tree_content(1, 0, 'gti.title LIKE "%a%"', '', '', $total, 4);
check(array_column($content, 'id') === [5, 7], 'A device the user may not view was listed on a permitted tree');
check(str_contains($GLOBALS['fixture_sql'][0], "AND gt.enabled = 'on' AND gt.id IN (?, ?)") && $GLOBALS['fixture_params'][0] === [0, 1, 1, 2], 'Tree content was not limited to enabled, permitted trees');

$GLOBALS['fixture_rows'] = [['tree_id' => 2, 'id' => 0, 'host_id' => 0, 'site_id' => 0]];
check(count(get_allowed_tree_content(0, 0, '', '', '', $total, 4)) === 1, 'The permitted tree roots were not listed');
check(str_contains(end($GLOBALS['fixture_sql']), 'AND gt.id IN (?, ?)') && end($GLOBALS['fixture_params']) === [1, 2], 'The tree roots were not limited to permitted trees');

// 3. Branches are only listed on permitted trees, and devices only when permitted and on a tree.
$GLOBALS['fixture_sql']        = [];
$GLOBALS['fixture_params']     = [];
$GLOBALS['fixture_tree_users'] = [];
$GLOBALS['fixture_trees']      = [];
$total                         = 3;
$_SESSION[SESS_USER_ID]        = 4;
check(get_allowed_branches('', 'name', '', $total) === [] && $total === 0, 'Branches were listed without a permitted tree');
check($GLOBALS['fixture_tree_users'] === [4], 'The session user\'s trees were not checked');
check($GLOBALS['fixture_sql'] === [], 'Branches were queried without a permitted tree');

$GLOBALS['fixture_trees']        = [['id' => 1, 'name' => 'Core']];
$GLOBALS['fixture_simple_perms'] = false;
$GLOBALS['fixture_devices']      = [['id' => 1, 'description' => 'one'], ['id' => 2, 'description' => 'two']];
$GLOBALS['fixture_tree_hosts']   = [['id' => 2, 'description' => 'two'], ['id' => 3, 'description' => 'three']];
$GLOBALS['fixture_rows']         = [['id' => 8, 'name' => 'Device: two']];
check(get_allowed_branches('', 'name', '', $total, 6) === $GLOBALS['fixture_rows'] && $total === 5, 'The permitted branches were not listed');
check($GLOBALS['fixture_device_users'] === [6], 'The requested user\'s devices were not checked');
check(str_ends_with(trim($GLOBALS['fixture_sql'][0]), 'WHERE gti.host_id > 0'), 'The tree device query gained a dangling condition');
check(str_contains($GLOBALS['fixture_sql'][1], 'AND h.id IN (2)'), 'Branch devices were not limited to permitted devices on a tree');
check($GLOBALS['fixture_filled_users'] === [6] && str_contains($GLOBALS['fixture_sql'][1], 'IN (0,20)'), 'The branches were not limited to those the requested user can use');

$GLOBALS['fixture_sql']        = [];
$GLOBALS['fixture_params']     = [];
$GLOBALS['fixture_tree_hosts'] = [['id' => 3, 'description' => 'three']];
get_allowed_branches('gti.title != ""', 'name', '', $total, 6);
check(str_contains($GLOBALS['fixture_sql'][0], 'WHERE gti.host_id > 0 AND (gti.title != "")'), 'The tree device query lost its filter');
check(str_contains($GLOBALS['fixture_sql'][1], 'AND 1 = 0'), 'Branch devices were listed when no permitted device is on a tree');

check(str_contains($GLOBALS['fixture_filtered_trees'][0], 'gti.title != ""'), 'The tree lookup lost its branch filter');

// 4. Sites are only listed for a signed in user, and only those holding a permitted device.
$GLOBALS['fixture_sql']          = [];
$GLOBALS['fixture_params']       = [];
$GLOBALS['fixture_device_users'] = [];
unset($_SESSION[SESS_USER_ID]);
check(get_allowed_sites() === [], 'Sites were listed without a user');

$_SESSION[SESS_USER_ID]     = '4';
$GLOBALS['fixture_devices'] = [];
$total                      = 3;
check(get_allowed_sites('', 'name', '', $total) === [] && $total === 0, 'Sites were listed without a permitted device');
check($GLOBALS['fixture_device_users'] === [4], 'The session user\'s devices were not checked');
check($GLOBALS['fixture_sql'] === [], 'Sites were queried without a permitted device');

$GLOBALS['fixture_devices'] = [['id' => 3], ['id' => '7']];
$GLOBALS['fixture_rows']    = [['id' => 2, 'name' => 'Head Office']];
check(get_allowed_sites('s.name != ""', 'name', '', $total, 0, 2) === $GLOBALS['fixture_rows'] && $total === 5, 'The permitted sites were not listed');
check(str_contains($GLOBALS['fixture_sql'][0], 'WHERE (s.name != "") AND  s.id = ? AND h.id IN (?, ?)') && $GLOBALS['fixture_params'][0] === [2, 3, 7], 'Sites were not limited to the site and permitted devices');

$GLOBALS['fixture_sql']          = [];
$GLOBALS['fixture_params']       = [];
$GLOBALS['fixture_simple_perms'] = true;
get_allowed_sites('', 'name', '', $total, 6);
check(!str_contains($GLOBALS['fixture_sql'][0], 'h.id IN'), 'Simple device permissions limited the sites by device');

$GLOBALS['fixture_sql']                   = [];
$GLOBALS['fixture_params']                = [];
$GLOBALS['fixture_config']['auth_method'] = 0;
$GLOBALS['fixture_simple_perms']          = false;
unset($_SESSION[SESS_USER_ID]);
get_allowed_sites();
check(count($GLOBALS['fixture_sql']) === 1 && !str_contains($GLOBALS['fixture_sql'][0], 'h.id IN'), 'Sites without authentication were limited by device');
$GLOBALS['fixture_config']['auth_method'] = 1;

// 5. A rejected or missing LDAP search account is a configuration error.
foreach ([1, 16, '16'] as $error) {
	check(auth_ldap_search_account_failed(['error_num' => $error, 'error_text' => 'x']), 'Search account error ' . $error . ' was not recognised');
}

foreach ([['error_num' => 0], ['error_num' => 32], ['error_num' => 49], ['error_text' => 'x'], false, null] as $response) {
	check(!auth_ldap_search_account_failed($response), 'A search response was taken for a search account error: ' . json_encode($response));
}

$GLOBALS['fixture_debounce'] = ['ldap_search_account' => time() - 7200];

$searches = [
	'ldap1' => ['error_num' => 1, 'error_text' => 'Invalid credentials'],
	'ldap2' => ['error_num' => 32, 'error_text' => 'No such object'],
];
$result = (new FixtureLdapProvider($searches, ['error_num' => 0]))->authenticate('alice', 'secret');
check(!$result->success && !$result->isCredentialFailure, 'A rejected search account counted toward the lockout');
check(str_contains($result->error, 'directory configuration error'), 'A rejected search account was reported as a failed login');
check(count($GLOBALS['fixture_logs']) === 1 && $GLOBALS['fixture_logs'][0][0] === 'AUTH' && str_starts_with($GLOBALS['fixture_logs'][0][1], 'CRITICAL: The LDAP search account for Corporate <LDAP> was rejected') && str_ends_with($GLOBALS['fixture_logs'][0][1], ': Invalid credentials'), 'A rejected search account was not logged as critical');
check(count($GLOBALS['fixture_mail']) === 1 && str_contains($GLOBALS['fixture_mail'][0][1], 'Corporate &lt;LDAP&gt;') && !str_contains($GLOBALS['fixture_mail'][0][1], '<LDAP>'), 'The administrator was not alerted, or the alert was not escaped');
check($GLOBALS['fixture_debounce']['ldap_search_account'] >= time() - 5, 'The alert time was not recorded');

// a second rejection within the hour logs again, but does not mail again
(new FixtureLdapProvider($searches, ['error_num' => 0]))->authenticate('alice', 'secret');
check(count($GLOBALS['fixture_logs']) === 2 && count($GLOBALS['fixture_mail']) === 1, 'The administrator was alerted more than once an hour');

$GLOBALS['fixture_logs'] = [];
$result                  = (new FixtureLdapProvider(['ldap1' => ['error_num' => 32, 'error_text' => 'No such object']], ['error_num' => 0]))->authenticate('alice', 'secret');
check(!$result->success && !$result->isCredentialFailure && $result->error === 'Access Denied!  Login Failed.', 'An unknown user was not refused as a failed login');
check($GLOBALS['fixture_logs'] === [], 'An unknown user was reported as a search account error');

$result = (new FixtureLdapProvider(['ldap1' => ['error_num' => 0, 'dn' => 'uid=alice,dc=example']], ['error_num' => 1]))->authenticate('alice', 'wrong');
check(!$result->success && $result->isCredentialFailure, 'An invalid user password did not count toward the lockout');

// 5b. A directory that could not be searched is a configuration error too (#7458).
foreach ([3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 18, 99, '9'] as $error) {
	check(auth_ldap_directory_failed(['error_num' => $error, 'error_text' => 'x']), 'Directory error ' . $error . ' was not recognised');
}

foreach ([['error_num' => 0], ['error_num' => 1], ['error_num' => 2], ['error_num' => 13], ['error_num' => 14], ['error_num' => 15], ['error_num' => 16], ['error_num' => 17], ['error_num' => 32], ['error_text' => 'x'], false, null] as $response) {
	check(!auth_ldap_directory_failed($response), 'A search response was taken for a directory error: ' . json_encode($response));
}

$GLOBALS['fixture_logs']                             = [];
$GLOBALS['fixture_mail']                             = [];
$GLOBALS['fixture_debounce']['ldap_directory_error'] = time() - 7200;

$searches = [
	'ldap1' => ['error_num' => 9, 'error_text' => 'Unable to Connect to Server (ldap1)'],
	'ldap2' => ['error_num' => 10, 'error_text' => 'Connection Timeout to Server (<ldap2>)'],
];
$result = (new FixtureLdapProvider($searches, ['error_num' => 0]))->authenticate('alice', 'secret');
check(!$result->success && !$result->isCredentialFailure, 'A directory error counted toward the lockout');
check(str_contains($result->error, 'directory configuration error'), 'A directory error was reported as a failed login');
check(count($GLOBALS['fixture_logs']) === 1 && $GLOBALS['fixture_logs'][0][0] === 'AUTH' && str_starts_with($GLOBALS['fixture_logs'][0][1], 'CRITICAL: The LDAP directory for Corporate <LDAP> is unreachable or misconfigured') && str_ends_with($GLOBALS['fixture_logs'][0][1], ': Connection Timeout to Server (<ldap2>)'), 'A directory error was not logged as critical');
check(count($GLOBALS['fixture_mail']) === 1 && $GLOBALS['fixture_mail'][0][0] === 'Cacti LDAP Directory Error' && str_contains($GLOBALS['fixture_mail'][0][1], 'Corporate &lt;LDAP&gt;') && str_contains($GLOBALS['fixture_mail'][0][1], '(&lt;ldap2&gt;)'), 'The administrator was not alerted of a directory error, or the alert was not escaped');
check($GLOBALS['fixture_debounce']['ldap_directory_error'] >= time() - 5, 'The directory alert time was not recorded');

// a second directory error within the hour logs again, but does not mail again
(new FixtureLdapProvider($searches, ['error_num' => 0]))->authenticate('alice', 'secret');
check(count($GLOBALS['fixture_logs']) === 2 && count($GLOBALS['fixture_mail']) === 1, 'The administrator was alerted of a directory error more than once an hour');

// a server that answered for this username keeps the ordinary failed login
$GLOBALS['fixture_logs'] = [];
$GLOBALS['fixture_mail'] = [];
$result                  = (new FixtureLdapProvider(['ldap1' => $searches['ldap1'], 'ldap2' => ['error_num' => 14, 'error_text' => 'Unable to find users DN']], ['error_num' => 0]))->authenticate('alice', 'secret');
check(!$result->success && !$result->isCredentialFailure && $result->error === 'Access Denied!  Login Failed.', 'A username one server could not find was reported as a directory error');
check($GLOBALS['fixture_logs'] === [] && $GLOBALS['fixture_mail'] === [], 'A username one server could not find alerted the administrator');

// a Login Provider without a server is a configuration error
$result = (new FixtureLdapProvider([], ['error_num' => 0]))->authenticate('alice', 'secret');
check(!$result->success && !$result->isCredentialFailure && str_contains($result->error, 'directory configuration error'), 'A Login Provider without a server was reported as a failed login');
check(count($GLOBALS['fixture_logs']) === 1 && str_ends_with($GLOBALS['fixture_logs'][0][1], ': No LDAP server is configured'), 'A Login Provider without a server was not logged as critical');

// 6. Resetting permissions also expires the cached permission rows and the visible branches of this request.
$visible = &tree_visible_branches_cache();
$visible = ['4:1' => [20 => true]];
reset_group_perms(2);
check(tree_visible_branches_cache() === [], 'Resetting a group kept the visible tree branches of this request');
check(array_column($GLOBALS['fixture_statements'], 0) === [
	'DELETE FROM user_auth_cache WHERE user_id IN (?,?)',
	'DELETE FROM user_auth_row_cache WHERE user_id IN (?,?)',
	'UPDATE user_auth SET reset_perms=FLOOR(RAND() * 4294967295) + 1 WHERE id IN (?,?)',
], 'Resetting a group did not expire its members\' cached permission rows');

$GLOBALS['fixture_statements'] = [];
$_SESSION                      = [SESS_USER_ID => 4, SESS_USER_REALMS => [1], OPTIONS_USER => [], OPTIONS_WEB => [], SESS_AUTH_NAMES => []];
$visible                       = ['4:1' => [20 => true]];
reset_user_perms(4);
check(tree_visible_branches_cache() === [], 'Resetting a user kept the visible tree branches of this request');
check($GLOBALS['fixture_statements'][1] === ['DELETE FROM user_auth_row_cache WHERE user_id = ?', [4]], 'Resetting a user did not expire the cached permission rows');
check($_SESSION === [SESS_USER_ID => 4], 'Resetting the signed in user did not reload the session permissions');

// the command line has no session
$_SESSION = [];
reset_user_perms(5);
check(count($GLOBALS['fixture_statements']) === 6, 'Resetting a user without a session did not reset the permissions');

print json_encode(['passed' => 'auth-permission-scope'], JSON_THROW_ON_ERROR) . "\n";
