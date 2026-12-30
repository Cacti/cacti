<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace CactiUserSettingAndMessageScopeFixture;

use Throwable;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Coverage probe for four behaviours of lib/functions.php:
 *
 * - user_setting_exists() answers for the user and setting asked about, and
 *   not for the first one it was asked about in the request;
 * - a user setting saved for another account does not change what the session
 *   user reads;
 * - raise_message() adds to a message list that a plugin stored as plain text;
 * - sanitize_uri() takes no action from a list in the request.
 *
 * Each function is the checked-in one with its original line numbers; the
 * database, the session and the request are stubs. The probe prints a verdict
 * per behaviour as JSON.
 *
 *   php UserSettingAndMessageScope.php
 */

$root = dirname(__DIR__, 3);

require_once $root . '/include/global_constants.php';

/* the settings_user table, one row per user, name and value */
$GLOBALS['settings_user_rows'] = array();

function db_table_exists($table, $log = true, $db_conn = false) {
	return !isset($GLOBALS['no_settings_user_table']);
}

function db_fetch_cell_prepared($sql, $params = array()) {
	[$name, $user] = $params;

	return isset($GLOBALS['settings_user_rows'][$user][$name]) ? 1 : 0;
}

function db_fetch_row_prepared($sql, $params = array()) {
	[$name, $user] = $params;

	return isset($GLOBALS['settings_user_rows'][$user][$name]) ? array('value' => $GLOBALS['settings_user_rows'][$user][$name]) : array();
}

function db_execute_prepared($sql, $params = array()) {
	[$user, $name, $value] = $params;

	$GLOBALS['settings_user_rows'][$user][$name] = $value;

	return true;
}

function db_fetch_cell($sql) {
	return '';
}

function read_user_group_setting($name, $user) {
	return false;
}

function read_default_user_setting($name) {
	return 'default';
}

function read_config_option($name, $force = false) {
	return 'on';
}

function cacti_sizeof($value) {
	return is_array($value) || $value instanceof \Countable ? count($value) : 0;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
}

function cacti_debug_backtrace($entry = '', $html = false, $record = true, $skip = 0, $depth = 0) {
	return '';
}

function cacti_session_start($regenerate = false) {
}

function cacti_session_close() {
}

function debug_log_return($type) {
	return '';
}

function __($text) {
	return $text;
}

function __esc($text) {
	return $text;
}

function get_nfilter_request_var($name) {
	return $GLOBALS['request'][$name] ?? '';
}

foreach (array('get_guest_account', 'is_guest_session_user', 'set_user_setting', 'user_setting_exists', 'read_user_setting', 'get_message_level', 'get_format_message_instance', 'get_message_max_type', 'raise_message_html', 'display_output_messages', 'clear_messages', 'kill_session_var', 'sanitize_uri', 'is_urlencoded') as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
}

/**
 * Run a scenario; an error is reported by its class so the verdict stays JSON.
 */
function attempt(callable $scenario) {
	try {
		return $scenario();
	} catch (Throwable $e) {
		return get_class($e);
	}
}

$verdict = array();

/* a setting is asked about for one user and later for another, and is saved in between */
$verdict['exists'] = attempt(function () {
	$GLOBALS['settings_user_rows'] = array(7 => array('language' => 'en'));

	$answers   = array();
	$answers[] = user_setting_exists('language', 7);
	$answers[] = user_setting_exists('language', 8);
	$answers[] = user_setting_exists('theme', 7);

	$GLOBALS['settings_user_rows'][7]['theme'] = 'dark';
	$GLOBALS['settings_user_rows'][8]['language'] = 'de';

	$answers[] = user_setting_exists('theme', 7);
	$answers[] = user_setting_exists('language', 8);

	return $answers;
});

/* before the table exists nobody has a setting */
$verdict['no table'] = attempt(function () {
	$GLOBALS['no_settings_user_table'] = true;
	$GLOBALS['settings_user_rows']     = array(7 => array('language' => 'en'));

	$answer = user_setting_exists('language', 7);

	unset($GLOBALS['no_settings_user_table']);

	return $answer;
});

/* the session user is 7; another account is edited by an administrator */
$verdict['session'] = attempt(function () {
	$GLOBALS['settings_user_rows'] = array(7 => array('graph_rows' => 'mine'), 9 => array());
	$_SESSION                      = array('sess_user_id' => 7);

	$reads   = array();
	$reads[] = read_user_setting('graph_rows');

	set_user_setting('graph_rows', 'theirs', 9);

	$reads[] = read_user_setting('graph_rows');
	$reads[] = read_user_setting('graph_rows', false, false, 9);
	$reads[] = read_user_setting('graph_rows');

	set_user_setting('graph_rows', 'changed', 7);

	$reads[] = read_user_setting('graph_rows');

	return $reads;
});

/* a message raised while a plugin has stored text for the whole list, or for one entry */
$verdict['messages'] = attempt(function () {
	global $messages;

	$messages = array('plugin_saved' => 'Saved by a plugin');

	$result = array();

	foreach (array('whole list' => 'Stored by a plugin', 'empty text' => '', 'no list' => null, 'list' => array('first' => array('message' => 'First', 'level' => MESSAGE_LEVEL_WARN))) as $name => $stored) {
		$result[$name] = attempt(function () use ($stored) {
			$_SESSION = array();

			if ($stored !== null) {
				$_SESSION['sess_messages'] = $stored;
			}

			raise_message_html('saved', 'Saved', MESSAGE_LEVEL_INFO);

			return array(
				'stored' => $_SESSION['sess_messages'],
				'level'  => get_message_max_type(),
				'shown'  => json_decode(display_output_messages(), true),
			);
		});
	}

	$result['predefined text'] = attempt(function () {
		$_SESSION = array();
		raise_message_html('plugin_saved');

		return array('stored' => $_SESSION['sess_messages'], 'level' => get_message_max_type());
	});

	return $result;
});

/* addresses, and a list given as the action */
$verdict['uri'] = attempt(function () {
	$result = array();

	foreach (array(
		'plain' => '/cacti/graph_view.php?action=tree&id=2',
		'text'  => 'host.php?action=edit&id=5',
		'bare'  => '/cacti/graph_view.php?id=2',
	) as $name => $uri) {
		$GLOBALS['request'] = array('action' => 'preview');
		$result[$name]      = sanitize_uri($uri);
	}

	foreach (array('list' => array('a', 'b'), 'empty list' => array(), 'text' => 'tree') as $name => $action) {
		$GLOBALS['request'] = array('action' => $action);
		$result['action ' . $name] = sanitize_uri('/cacti/graph_view.php');
	}

	return $result;
});

print json_encode($verdict, JSON_THROW_ON_ERROR);
