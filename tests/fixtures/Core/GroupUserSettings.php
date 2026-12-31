<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\GroupUserSettings;

use PDO;
use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

require_once $root . '/include/global_constants.php';

if (!defined('CACTI_WEB')) {
	define('CACTI_WEB', false);
}

if (!defined('CACTI_PATH_INCLUDE')) {
	define('CACTI_PATH_INCLUDE', $root . '/include');
}

if (!defined('CACTI_PATH_LIBRARY')) {
	define('CACTI_PATH_LIBRARY', $root . '/lib');
}

$GLOBALS['config'] = ['cacti_db_version' => '1.3.0'];
$GLOBALS['themes'] = ['modern' => 'Modern', 'dark' => 'Dark'];
$GLOBALS['passed'] = 0;
$GLOBALS['tables'] = [];
$GLOBALS['valid']  = true;

// the locales the language bootstrap knows, before the settings schema is defined
$GLOBALS['lang2locale'] = ['en-US' => [], 'de-DE' => [], 'fr-FR' => []];

// the parts of the $settings_user schema the checks below use
$GLOBALS['settings_user'] = [
	'general' => [
		'selected_theme' => ['method' => 'drop_array', 'array' => $GLOBALS['themes']],
		'user_language'  => ['method' => 'drop_language', 'array' => ['en-US' => 'English', 'de-DE' => 'Deutsch', 'fr-FR' => 'Francais']],
		'options'        => ['method' => 'checkbox_group', 'items' => ['hide_disabled' => ['friendly_name' => 'Hide Disabled Devices']]],
	],
	'tree' => [
		'default_tree_id' => ['method' => 'drop_sql'],
	],
];

function db() : PDO {
	static $db = null;

	if ($db === null) {
		$db = new PDO('sqlite::memory:');
		$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, enabled TEXT, locked TEXT, graph_settings TEXT)');
		$db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT, graph_settings TEXT)');
		$db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
		$db->exec('CREATE TABLE user_auth_realm (realm_id INTEGER, user_id INTEGER)');
		$db->exec('CREATE TABLE user_auth_group_realm (realm_id INTEGER, group_id INTEGER)');
		$db->exec('CREATE TABLE user_auth_cache (user_id INTEGER)');
		$db->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
		$db->exec('CREATE TABLE settings_user_group (group_id INTEGER, name TEXT, value TEXT)');
	}

	return $db;
}

function db_table_exists(string $table, bool $log = true, mixed $db_conn = false) : bool {
	return $GLOBALS['tables'][$table] ?? true;
}

function db_fetch_cell_prepared(string $sql, array $params = [], string $col_name = '', bool $log = true, mixed $db_conn = false) : mixed {
	$stmt = db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetchColumn();
}

function db_fetch_row_prepared(string $sql, array $params = [], bool $log = true, mixed $db_conn = false) : array {
	$stmt = db()->prepare($sql);
	$stmt->execute($params);
	$row = $stmt->fetch(PDO::FETCH_ASSOC);

	return $row === false ? [] : $row;
}

function db_fetch_assoc_prepared(string $sql, array $params = [], bool $log = true, mixed $db_conn = false) : array {
	$stmt = db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	return db()->prepare($sql)->execute($params);
}

function read_default_user_setting(string $config_name) : string {
	return 'default';
}

function read_config_option(string $config_name, bool $force = false) : mixed {
	return $config_name === 'selected_theme' ? 'modern' : '';
}

function kill_session_var(string $var_name) : void {
	unset($_SESSION[$var_name]);
}

// the per-request tree visibility cache of lib/auth.php
function reset_tree_visible_branches() : void {
}

function is_user_perms_valid(int $user_id) : bool {
	return $GLOBALS['valid'];
}

function get_guest_account() : int {
	return 0;
}

function get_client_addr() : string {
	return '192.0.2.1';
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP', int $level = 0) : void {
}

function cacti_version_compare(string $version1, string $version2, string $operator = '>') : bool {
	return true;
}

function is_valid_theme(mixed &$theme, int $set_user = 0) : bool {
	return true;
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

// cacti_auth_transition() rotates the CSRF token, which this probe does not check.
function csrf_guard() : object {
	return new class() {
		public function rotate() : void {
		}
	};
}

function check(bool $condition, string $label) : void {
	if (!$condition) {
		throw new RuntimeException('Failed: ' . $label);
	}

	$GLOBALS['passed']++;
}

// A User with their own custom-settings option, an optional stored value, and groups of [enabled, custom, value].
function seed(int $user_id, string $custom, ?string $value, array $groups, string $name = 'default_tree_id') : void {
	$db = db();

	$db->prepare("INSERT INTO user_auth (id, enabled, locked, graph_settings) VALUES (?, 'on', '', ?)")->execute([$user_id, $custom]);

	if ($value !== null) {
		$db->prepare('INSERT INTO settings_user (user_id, name, value) VALUES (?, ?, ?)')->execute([$user_id, $name, $value]);
	}

	foreach ($groups as $id => $group) {
		$group_id = $user_id * 100 + $id;

		$db->prepare('INSERT INTO user_auth_group (id, enabled, graph_settings) VALUES (?, ?, ?)')->execute([$group_id, $group[0], $group[1]]);
		$db->prepare('INSERT INTO user_auth_group_members (group_id, user_id) VALUES (?, ?)')->execute([$group_id, $user_id]);

		if ($group[2] !== null) {
			$db->prepare('INSERT INTO settings_user_group (group_id, name, value) VALUES (?, ?, ?)')->execute([$group_id, $name, $group[2]]);
		}
	}
}

foreach (['read_user_group_setting', 'is_guest_session_user', 'read_user_setting', 'get_selected_theme', 'cacti_is_theme_name'] as $function) {
	\cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
}

// read_user_i18n_setting() looks the helper up by its global name before calling it
\cacti_fixture_source_function($root . '/lib/functions.php', 'read_user_group_setting', '');
\cacti_fixture_source_function($root . '/include/global_languages.php', 'read_user_i18n_setting', __NAMESPACE__);
\cacti_fixture_source_function($root . '/include/global_languages.php', 'language_request_applies', __NAMESPACE__);

foreach (['auth_clear_session_caches', 'is_realm_allowed', 'cacti_auth_transition'] as $function) {
	\cacti_fixture_source_function($root . '/lib/auth.php', $function, __NAMESPACE__);
}

// the session caches a permission refresh must clear, including the theme and language
function cached_session(int $user_id) : void {
	$_SESSION = [
		SESS_USER_ID       => $user_id,
		SESS_USER_REALMS   => [7 => true],
		OPTIONS_USER       => ['default_tree_id' => '1'],
		'selected_theme'   => 'modern',
		SESS_USER_LANGUAGE => 'en-US',
	];
}

$mode = $argv[1] ?? 'settings';

register_shutdown_function(static function () use (&$mode) : void {
	if (!in_array($mode, ['settings', 'language-request'], true)) {
		check(!isset($_SESSION['selected_theme']), $mode . ' clears the cached theme');
		check(!isset($_SESSION[SESS_USER_LANGUAGE]), $mode . ' clears the cached language');
		check(!isset($_SESSION[OPTIONS_USER]), $mode . ' clears the cached user settings');
		check(isset($_SESSION[SESS_USER_ID]) === ($mode !== 'refresh-suspend'), $mode . ' keeps the session only for an enabled user');
	}

	print "\n" . json_encode(['mode' => $mode, 'passed' => $GLOBALS['passed']], JSON_THROW_ON_ERROR) . "\n";
});

switch ($mode) {
	case 'settings':
		seed(1, 'on', '11', [1 => ['on', '', '22']]);
		check(read_user_setting('default_tree_id', false, true, 1) === '11', 'a user who may keep custom settings keeps their own value');

		seed(2, '', '11', [1 => ['on', 'on', null], 2 => ['on', '', '22']]);
		check(read_user_setting('default_tree_id', false, true, 2) === '11', 'a group that allows custom settings lets the user keep their own value');

		seed(3, '', '11', [1 => ['on', '', '22']]);
		check(read_user_setting('default_tree_id', false, true, 3) === '22', 'the group value applies to a user who may not keep custom settings');

		seed(4, '', '11', [1 => ['', '', '22']]);
		check(read_user_setting('default_tree_id', false, true, 4) === '11', 'a disabled group supplies no value');

		seed(5, '', '11', [1 => ['', 'on', null], 2 => ['on', '', '22']]);
		check(read_user_setting('default_tree_id', false, true, 5) === '22', 'a disabled group does not allow custom settings');

		seed(6, '', null, [2 => ['on', '', '33'], 1 => ['on', '', '44']]);
		check(read_user_setting('default_tree_id', false, true, 6) === '44', 'the lowest group id applies when several groups set the value');

		seed(7, '', null, [1 => ['on', '', null]]);
		check(read_user_setting('default_tree_id', false, true, 7) === 'default', 'without a group or user value the default applies');
		check(read_user_group_setting('default_tree_id', 0) === false, 'there is no group value without a user');

		seed(12, '', '11', [1 => ['on', '', '22" onmouseover="x']]);
		check(read_user_setting('default_tree_id', false, true, 12) === '11', 'a group value that fails validation does not apply');

		seed(13, '', null, [1 => ['on', '', 'on']], 'hide_disabled');
		check(read_user_group_setting('hide_disabled', 13) === 'on', 'a checkbox in a checkbox group is validated as a checkbox');

		seed(14, '', null, [1 => ['on', '', 'value']], 'not_a_user_setting');
		check(read_user_group_setting('not_a_user_setting', 14) === false, 'a group value for an undefined setting does not apply');

		seed(15, '', null, [1 => ['on', '', 'de-DE']], 'user_language');
		$schema = $GLOBALS['settings_user'];
		unset($GLOBALS['settings_user']);
		check(read_user_group_setting('user_language', 15) === 'de-DE', 'the group language is read before the settings are defined');
		seed(18, '', null, [1 => ['on', '', 'xx-XX']], 'user_language');
		check(read_user_group_setting('user_language', 18) === false, 'an unknown group language does not apply before the settings are defined');
		$GLOBALS['settings_user'] = $schema;

		seed(8, '', 'modern', [1 => ['on', '', 'dark']], 'selected_theme');
		$_SESSION = [SESS_USER_ID => 8];
		check(get_selected_theme() === 'dark', 'the group theme applies to a user who may not keep custom settings');

		seed(9, 'on', 'dark', [1 => ['on', '', 'modern']], 'selected_theme');
		$_SESSION = [SESS_USER_ID => 9];
		check(get_selected_theme() === 'dark', 'a user who may keep custom settings keeps their own theme');

		seed(10, '', 'en-US', [1 => ['on', '', 'de-DE']], 'user_language');
		$_SESSION = [SESS_USER_ID => 10];
		check(read_user_i18n_setting('user_language') === 'de-DE', 'the group language applies to a user who may not keep custom settings');

		seed(11, 'on', 'fr-FR', [1 => ['on', '', 'de-DE']], 'user_language');
		$_SESSION = [SESS_USER_ID => 11];
		check(read_user_i18n_setting('user_language') === 'fr-FR', 'a user who may keep custom settings keeps their own language');

		break;
	case 'language-request':
		seed(30, '', null, [1 => ['on', '', 'de-DE']], 'user_language');
		$_SESSION = [SESS_USER_ID => 30];
		check(!language_request_applies(), 'the language selector does not override the group language of a user who may not keep custom settings');

		$GLOBALS['config']['i18n_force_language'] = 'fr-FR';
		check(language_request_applies(), 'a forced language still applies');
		$GLOBALS['config']['i18n_force_language'] = '';

		seed(31, 'on', 'fr-FR', [1 => ['on', '', 'de-DE']], 'user_language');
		$_SESSION = [SESS_USER_ID => 31];
		check(language_request_applies(), 'a user who may keep custom settings can change their language');

		seed(32, '', null, [1 => ['on', '', null]], 'user_language');
		$_SESSION = [SESS_USER_ID => 32];
		check(language_request_applies(), 'a group without a language leaves the selector working');

		$_SESSION = [];
		check(language_request_applies(), 'the selector works before sign-in');

		break;
	case 'sign-in':
		seed(16, '', null, []);
		$_SESSION = ['selected_theme' => 'modern', SESS_USER_LANGUAGE => 'en-US'];
		check(cacti_auth_transition(16, 'login'), 'the sign-in transition completes');
		check(!isset($_SESSION['selected_theme']) && !isset($_SESSION[SESS_USER_LANGUAGE]), 'a sign-in drops the theme and language cached before it');

		$_SESSION                   = ['selected_theme' => 'modern', SESS_USER_LANGUAGE => 'en-US'];
		$_SERVER['HTTP_USER_AGENT'] = 'probe';
		\cacti_fixture_source_block($root . '/include/auth.php', __NAMESPACE__,
			'/\tif \(!empty\(\$guest_user_id\)\) \{\n(\t\tif \(empty\(\$_SESSION\[SESS_USER_ID\]\)\) \{\n.*?\n\t\t\})/s',
			['guest_user_id' => 17]);
		check($_SESSION[SESS_USER_ID] === 17, 'the guest account is bound to the session');
		check(!isset($_SESSION['selected_theme']) && !isset($_SESSION[SESS_USER_LANGUAGE]), 'binding the guest account drops the theme and language cached before it');

		break;
	case 'refresh-reload':
		$GLOBALS['valid']                     = false;
		$GLOBALS['tables']['user_auth_cache'] = false;
		db()->exec("INSERT INTO user_auth (id, enabled, locked, graph_settings) VALUES (20, 'on', '', '')");
		db()->exec('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (7, 20)');
		cached_session(20);
		check(is_realm_allowed(7), 'the realm is read again after the refresh');

		break;
	case 'refresh-redirect':
		$GLOBALS['valid'] = false;
		db()->exec("INSERT INTO user_auth (id, enabled, locked, graph_settings) VALUES (21, 'on', '', '')");
		cached_session(21);
		is_realm_allowed(7);

		break;
	case 'refresh-suspend':
		$GLOBALS['valid'] = false;
		db()->exec("INSERT INTO user_auth (id, enabled, locked, graph_settings) VALUES (22, '', '', '')");
		cached_session(22);
		is_realm_allowed(7);

		break;
	default:
		throw new RuntimeException('Unknown mode ' . $mode);
}
