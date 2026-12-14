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
 * Runs the unchanged user, group and domain save functions of user_admin.php,
 * user_group_admin.php and user_domains.php against fixture rows, and prints the row each one
 * saved, the messages it raised and the fields it marked in error.
 *
 *   php UserSaveValidationProbe.php '{"page":"user","function":"form_save","request":{...}}'
 */

namespace CactiUserSaveValidationProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

define('MESSAGE_LEVEL_ERROR', 3);

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['probe'] = array(
	'request'  => $scenario['request'],
	'users'    => $scenario['users'] ?? array(),
	'groups'   => $scenario['groups'] ?? array(),
	'options'  => $scenario['options'] ?? array(),
	'saved'    => null,
	'tables'   => array(),
	'copied'   => null,
	'messages' => array(),
	'revoked'  => array(),
);

$_SESSION = array('sess_user_id' => 1);

foreach (array('form_input_validate', 'is_error_message', 'cacti_sizeof') as $function) {
	\cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
}

\cacti_fixture_source_function($root . '/lib/auth.php', 'secpass_check_pass', __NAMESPACE__);
$pages = array('user' => 'user_admin.php', 'group' => 'user_group_admin.php', 'domain' => 'user_domains.php');

\cacti_fixture_source_function($root . '/' . $pages[$scenario['page']], $scenario['function'], __NAMESPACE__);

if ($scenario['page'] == 'domain') {
	\cacti_fixture_source_function($root . '/user_domains.php', 'user_domains_validate_name', __NAMESPACE__);
	\cacti_fixture_source_function($root . '/user_domains.php', 'user_domains_validate_port', __NAMESPACE__);
}

function __($text, ...$args) {
	return count($args) ? vsprintf($text, $args) : $text;
}

function csrf_require_post() {
}

function isset_request_var($name) {
	return isset($GLOBALS['probe']['request'][$name]);
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['probe']['request'][$name] ?? $default;
}

function get_filter_request_var($name) {
	return get_nfilter_request_var($name);
}

function get_request_var($name) {
	return get_nfilter_request_var($name);
}

function read_config_option($name) {
	return $GLOBALS['probe']['options'][$name] ?? '';
}

function probe_user($id) {
	foreach ($GLOBALS['probe']['users'] as $user) {
		if ($user['id'] == $id) {
			return $user;
		}
	}

	return array();
}

function db_fetch_row_prepared($sql, $params = array()) {
	if (strpos($sql, 'FROM user_auth_group') !== false) {
		foreach ($GLOBALS['probe']['groups'] as $group) {
			if ($group['name'] == $params[0] && $group['id'] != $params[1]) {
				return $group;
			}
		}

		return array();
	}

	if (strpos($sql, 'username = ? AND id != ?') !== false) {
		foreach ($GLOBALS['probe']['users'] as $user) {
			if ($user['realm'] == $params[0] && $user['username'] == $params[1] && $user['id'] != $params[2]) {
				return $user;
			}
		}

		return array();
	}

	return probe_user($params[0]);
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	$rows = array();

	foreach ($GLOBALS['probe']['users'] as $user) {
		if ($user['username'] == $params[0] && $user['realm'] == $params[1]) {
			$rows[] = $user;
		}
	}

	return $rows;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	$user = probe_user($params[0]);

	if (preg_match('/SELECT (\w+)/', $sql, $match) && isset($user[$match[1]])) {
		return $user[$match[1]];
	}

	return '';
}

function db_execute_prepared($sql, $params = array()) {
	return true;
}

function compat_password_hash($password, $algo) {
	return 'hash:' . $password;
}

function is_template_account($id) {
	return false;
}

function api_plugin_hook_function($name, $data = '') {
	return $data;
}

function sql_save($save, $table) {
	$GLOBALS['probe']['saved']   = array('table' => $table, 'row' => $save);
	$GLOBALS['probe']['tables'][] = $table;

	return 99;
}

function form_secret_value($name, $stored) {
	return $stored;
}

function user_copy($template, $username, $template_realm, $realm, $overwrite_settings, $overwrite = array()) {
	$GLOBALS['probe']['copied'] = $username;

	return $username == 'copyfail' ? false : 99;
}

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['probe']['messages'][] = $message === '' ? $id : $message;
}

function log_user_action($username, $action) {
}

function reset_group_perms($id) {
}

function reset_user_perms($id) {
}

function header($header) {
}

function auth_revoke_user_sessions($user_id) {
	$GLOBALS['probe']['revoked'][] = $user_id;
}

function sanitize_unserialize_selected_items($items) {
	return array_map('intval', explode(',', $items));
}

function cacti_count($value) {
	return count($value);
}

function user_group_copy($id, $prefix) {
	$GLOBALS['probe']['copied'] = $prefix;

	return $prefix != 'copyfail';
}

register_shutdown_function(static function () : void {
	print json_encode(array(
		'saved'    => $GLOBALS['probe']['saved'],
		'tables'   => $GLOBALS['probe']['tables'],
		'copied'   => $GLOBALS['probe']['copied'],
		'messages' => $GLOBALS['probe']['messages'],
		'revoked'  => $GLOBALS['probe']['revoked'],
		'errors'   => array_values($_SESSION['sess_error_fields'] ?? array()),
	));
});

$function = __NAMESPACE__ . '\\' . $scenario['function'];
$function();
