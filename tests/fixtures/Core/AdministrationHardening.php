<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\AdministrationHardening;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

/*
 * Coverage probe for the account administration hardening (#9017).
 *
 * Runs the checked-in user_group_copy() and the unchanged copy action of
 * user_group_admin.php, the permission grant loop of cli/add_perms.php, the
 * disabled guest session check of include/auth.php and the log path check of
 * settings.php against a fixture database and request.
 *
 *   php AdministrationHardening.php
 */

$root = realpath(dirname(__DIR__, 3));

require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/include/global_constants.php';

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

function gnrv(string $name) : mixed {
	return $GLOBALS['fixture_request'][$name] ?? '';
}

function cacti_count(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function raise_message(mixed $id) : void {
	$GLOBALS['fixture_messages'][] = $id;
}

function read_config_option(string $name, bool $force = false) : mixed {
	return $GLOBALS['fixture_config'][$name] ?? '';
}

function get_guest_account() : int {
	return $GLOBALS['fixture_guest'];
}

function kill_session_var(string $name) : void {
	unset($_SESSION[$name]);
}

function cacti_session_destroy() : void {
	$GLOBALS['fixture_session'][] = 'destroy';
}

function cacti_session_start() : void {
	$GLOBALS['fixture_session'][] = 'start';
}

function reset_user_perms(int $user_id) : void {
	$GLOBALS['fixture_log'][] = 'reset ' . $user_id;
}

function db_qstr(string $value) : string {
	return "'" . addslashes($value) . "'";
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	if ($sql === 'SELECT id FROM user_auth WHERE id = ?') {
		return in_array($params[0], $GLOBALS['fixture_users'], true) ? $params[0] : false;
	}

	check(str_contains($sql, "AND enabled != 'on'"), 'The disabled guest lookup did not require a disabled account');

	return $GLOBALS['fixture_disabled_guest'];
}

function db_begin_transaction() : bool {
	$GLOBALS['fixture_log'][] = 'begin';

	return $GLOBALS['fixture_begin'];
}

function db_commit_transaction() : bool {
	$GLOBALS['fixture_log'][] = 'commit';

	return true;
}

function db_rollback_transaction() : bool {
	$GLOBALS['fixture_log'][] = 'rollback';

	return true;
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	$sql = preg_replace('/\s+/', ' ', $sql);

	foreach (['user_auth_perms', 'INTO user_auth_group (', 'INTO user_auth_group_perms', 'INTO user_auth_group_realm'] as $table) {
		if (str_contains($sql, $table)) {
			$GLOBALS['fixture_log'][]       = $table . ' ' . json_encode($params);
			$GLOBALS['fixture_affected']    = $table === 'INTO user_auth_group (' && in_array($params[0], $GLOBALS['fixture_groups'], true) ? 1 : 0;
			$GLOBALS['fixture_last_insert'] = $sql;

			return $GLOBALS['fixture_fail'] !== $table;
		}
	}

	throw new \RuntimeException('Unexpected statement ' . $sql);
}

function db_affected_rows() : int {
	return $GLOBALS['fixture_affected'];
}

function db_fetch_insert_id() : int {
	return 40;
}

/**
 * Copy the selected groups and return the statements it ran.
 */
function copy_groups(array $ids, bool $begin = true, string $fail = '') : array {
	$GLOBALS['fixture_log']      = [];
	$GLOBALS['fixture_messages'] = [];
	$GLOBALS['fixture_begin']    = $begin;
	$GLOBALS['fixture_fail']     = $fail;
	$results                     = [];

	foreach ($ids as $id) {
		$results[] = user_group_copy($id, 'Copy of');
	}

	return [$results, $GLOBALS['fixture_log']];
}

$GLOBALS['fixture_groups'] = [5, 6];
$GLOBALS['fixture_fail']   = '';

// 1. A group copy keeps its exclusions: copy the group, its permissions and realms, or nothing.
\cacti_fixture_source_function($root . '/user_group_admin.php', 'user_group_copy', __NAMESPACE__);

[$results, $log] = copy_groups([5], false);
check($results === [false] && $log === ['begin'], 'A group was copied outside a transaction');

[$results, $log] = copy_groups([99]);
check($results === [false] && $log === ['begin', 'INTO user_auth_group ( [99]', 'rollback'], 'Copying a missing group was not rolled back: ' . json_encode($log));

[$results, $log] = copy_groups([5], true, 'INTO user_auth_group (');
check($results === [false] && $log === ['begin', 'INTO user_auth_group ( [5]', 'rollback'], 'A failed group insert was not rolled back');

[$results, $log] = copy_groups([5], true, 'INTO user_auth_group_perms');
check($results === [false] && $log === ['begin', 'INTO user_auth_group ( [5]', 'INTO user_auth_group_perms [40,5]', 'rollback'], 'A failed permission copy was not rolled back: ' . json_encode($log));

[$results, $log] = copy_groups([5], true, 'INTO user_auth_group_realm');
check($results === [false] && end($log) === 'rollback', 'A failed realm copy was not rolled back');

[$results, $log] = copy_groups([5, 6]);
check($results === [true, true], 'A group copy failed');
check($log === [
	'begin', 'INTO user_auth_group ( [5]', 'INTO user_auth_group_perms [40,5]', 'INTO user_auth_group_realm [40,5]', 'commit',
	'begin', 'INTO user_auth_group ( [6]', 'INTO user_auth_group_perms [40,6]', 'INTO user_auth_group_realm [40,6]', 'commit',
], 'A group copy did not copy its permissions and realms: ' . json_encode($log));
check(str_contains($GLOBALS['fixture_last_insert'], 'SELECT ?, realm_id FROM user_auth_group_realm WHERE group_id = ?'), 'The realms were not copied from the source group');

// the copy action reports each group it could not copy
$GLOBALS['fixture_request'] = ['group_prefix' => 'Copy of'];
$GLOBALS['fixture_log']     = [];
\cacti_fixture_source_block(
	$root . '/user_group_admin.php',
	__NAMESPACE__,
	"/^\\t\\t\\t\\} elseif \\(gnrv\\('drp_action'\\) == '2'\\) \\{ \\/\\/ copy\\n(\\t\\t\\t\\tfor .*?\\n\\t\\t\\t\\t\\}\\n)/ms",
	['selected_items' => [5, 99, 6]]
);
check($GLOBALS['fixture_messages'] === [2], 'The copy action did not report the group it could not copy');
check(count(array_keys($GLOBALS['fixture_log'], 'commit', true)) === 2, 'The copy action did not copy the other groups');

// 2. cli/add_perms.php expires the cached permissions of every user it grants an item to.
$GLOBALS['fixture_log'] = [];
\cacti_fixture_source_block(
	$root . '/cli/add_perms.php',
	__NAMESPACE__,
	'/^(\\tforeach \\(\\$userIds as \\$id\\) \\{\\n.*?\\n\\t\\}\\n)/ms',
	['userIds' => ['3', '4'], 'itemId' => 12, 'itemType' => 3]
);
check($GLOBALS['fixture_log'] === ['user_auth_perms ["3",12,3]', 'reset 3', 'user_auth_perms ["4",12,3]', 'reset 4'], 'add_perms did not reset each user\'s permissions: ' . json_encode($GLOBALS['fixture_log']));

// cli/add_perms.php grants the item to an existing --user-id.
$GLOBALS['fixture_users'] = [7];
$userIdBlock              = \cacti_fixture_source_block(
	$root . '/cli/add_perms.php',
	__NAMESPACE__,
	'/^(\\tif \\(\\$userId > 0\\) \\{\\n.*?\\n\\t\\}\\n)/ms',
	['userId' => 7, 'userIds' => []]
);
check($userIdBlock['userIds'] === [7], 'add_perms did not accept an existing user id: ' . json_encode($userIdBlock['userIds']));

// 3. A session bound to the guest account ends once the guest account is disabled.
$guestCheck = "/^(if \\(!empty\\(\\\$_SESSION\\[SESS_USER_ID\\]\\) && read_config_option\\('guest_user'\\) != ''.*?\\n\\}\\n)/ms";

foreach ([
	'disabled guest session'   => [9, 0, 9, 'guest', []],
	'disabled guest by id'     => [9, 0, 9, '9', []],
	'other user session'       => [4, 0, 9, 'guest', [SESS_USER_ID => 4]],
	'enabled guest session'    => [9, 9, 0, 'guest', [SESS_USER_ID => 9]],
	'guest access not enabled' => [9, 0, 9, '', [SESS_USER_ID => 9]],
] as $case => [$user, $guest, $disabled, $setting, $session]) {
	$_SESSION                           = [SESS_USER_ID => $user];
	$GLOBALS['fixture_guest']           = $guest;
	$GLOBALS['fixture_disabled_guest']  = $disabled;
	$GLOBALS['fixture_config']          = ['guest_user' => $setting];
	$GLOBALS['fixture_session']         = [];
	\cacti_fixture_source_block($root . '/include/auth.php', __NAMESPACE__, $guestCheck);
	check($_SESSION === $session, $case . ': left session ' . json_encode($_SESSION));
	check($GLOBALS['fixture_session'] === ($session === [] ? ['destroy', 'start'] : []), $case . ': the session was not restarted');
}

// 4. A log path setting must also be a valid path name.
\cacti_fixture_source_function($root . '/lib/functions.php', 'is_valid_pathname', __NAMESPACE__);
$pathCheck = "/^(\\t\\t\\t\\t\\\$continue = true;\\n\\n\\t\\t\\t\\tif \\(\\\$field_name == 'path_cactilog'.*?\\n\\t\\t\\t\\tif \\(\\\$continue && gnrv.*?\\n\\t\\t\\t\\t\\}\\n)/ms";

foreach ([
	['path_cactilog', '/var/log/cacti/cacti.log', true, []],
	['path_cactilog', '/var/log/cacti/cacti.txt', false, [9 => 9]],
	['path_cactilog', '/var/log/cacti/../../etc/cron.d/x.log', false, [36 => 36]],
	['path_stderrlog', '/var/log/cacti/$(id).log', false, [36 => 36]],
	['path_rrdtool', '/usr/bin/rrdtool;id', false, [36 => 36]],
	['path_rrdtool', '', true, []],
] as [$field, $value, $saved, $errors]) {
	$GLOBALS['fixture_request'] = [$field => $value];
	$_SESSION                   = [];
	$vars                       = \cacti_fixture_source_block($root . '/settings.php', __NAMESPACE__, $pathCheck, ['field_name' => $field, 'errors' => []]);
	check($vars['continue'] === $saved && $vars['errors'] === $errors, $field . ' ' . $value . ': continue ' . var_export($vars['continue'], true) . ', errors ' . json_encode($vars['errors']));
	check(($_SESSION['sess_error_fields'] ?? []) === ($saved ? [] : [$field => $field]), $field . ' ' . $value . ': the field was not marked in error');
}

print json_encode(['passed' => 'administration-hardening'], JSON_THROW_ON_ERROR) . "\n";
