<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The language selector must not override the User Group language of a member
 * who may not keep custom User Settings (#9428). language_request_applies(),
 * read_user_i18n_setting() and the language-selection block from
 * include/global_languages.php and read_user_group_setting() from
 * lib/functions.php run in a child process, in the global namespace that the
 * function_exists() check uses, against an in-memory SQLite database.
 */

$root = dirname(__DIR__, 4);

test('the language selector does not override the User Group language (#9428)', function () use ($root) {
	$code = <<<'PHP'
$root = $argv[1];

function db() {
	static $db = null;

	if ($db === null) {
		$db = new PDO('sqlite::memory:');
		$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, graph_settings TEXT)');
		$db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT, graph_settings TEXT)');
		$db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
		$db->exec('CREATE TABLE settings_user_group (group_id INTEGER, name TEXT, value TEXT)');
		$db->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
	}

	return $db;
}
function db_table_exists($table, $log = true, $db_conn = false) { return true; }
function db_fetch_cell_prepared($sql, $params = array(), $col_name = '', $log = true, $db_conn = false) {
	$stmt = db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetchColumn();
}
function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	$stmt = db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
function db_fetch_row_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	$stmt = db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetch(PDO::FETCH_ASSOC);
}
function isempty_request_var($name) { return empty($_REQUEST[$name]); }
function get_request_var($name) { return $_REQUEST[$name]; }
function apply_locale($language) { return $language; }
function set_user_setting($name, $value, $user = -1) { $GLOBALS['saved'][$name] = $value; }
function cacti_sizeof($a) { return is_array($a) ? count($a) : 0; }

require_once $root . '/lib/user_setting_validation.php';

function seed($user_id, $user_custom, $group_language) {
	db()->prepare('INSERT INTO user_auth (id, graph_settings) VALUES (?, ?)')->execute(array($user_id, $user_custom));
	db()->prepare("INSERT INTO user_auth_group (id, enabled, graph_settings) VALUES (?, 'on', '')")->execute(array($user_id));
	db()->prepare('INSERT INTO user_auth_group_members (group_id, user_id) VALUES (?, ?)')->execute(array($user_id, $user_id));

	if ($group_language !== null) {
		db()->prepare("INSERT INTO settings_user_group (group_id, name, value) VALUES (?, 'user_language', ?)")->execute(array($user_id, $group_language));
	}
}

$code = '';

foreach (array(
	array('/lib/functions.php', 'read_user_group_setting'),
	array('/include/global_languages.php', 'language_request_applies'),
	array('/include/global_languages.php', 'read_user_i18n_setting'),
) as list($file, $name)) {
	if (preg_match('/^function ' . $name . '\(.*?^}\R/ms', file_get_contents($root . $file), $match) !== 1) {
		print json_encode(array('error' => "Unable to extract $name()"));
		exit;
	}

	$code .= $match[0];
}

eval($code);

$config      = array();
$lang2locale = array('de-DE' => array('language' => 'German'), 'fr-FR' => array('language' => 'French'));
$result      = array();

seed(1, '', 'de-DE');
$_SESSION = array('sess_user_id' => 1);
$result['group_language'] = language_request_applies();

$config['i18n_force_language'] = 'fr-FR';
$result['forced'] = language_request_applies();
$config = array();

seed(2, 'on', 'de-DE');
$_SESSION = array('sess_user_id' => 2);
$result['custom'] = language_request_applies();

seed(3, '', null);
$_SESSION = array('sess_user_id' => 3);
$result['no_group_language'] = language_request_applies();

$_SESSION = array();
$result['signed_out'] = language_request_applies();

/* run the language-selection block of include/global_languages.php itself */
if (preg_match('/^\/\* determine whether or not we can support the language \*\/\R(.*?)^\/\* define the path to the language file \*\//ms', file_get_contents($root . '/include/global_languages.php'), $match) !== 1) {
	print json_encode(array('error' => 'Unable to extract the language selection'));
	exit;
}

$select = $match[1];

foreach (array('group' => 1, 'custom' => 2) as $key => $user_id) {
	$saved    = array();
	$_REQUEST = array('language' => 'fr-FR');
	$_SESSION = array('sess_user_id' => $user_id);

	eval($select);

	$result['select_' . $key] = array(
		'session' => isset($_SESSION['sess_user_language']) ? $_SESSION['sess_user_language'] : null,
		'saved'   => $saved,
	);
}

print json_encode($result);
PHP;

	$cmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' ' . escapeshellarg($root);
	$res = json_decode((string) shell_exec($cmd), true);

	expect($res)->toBe(array(
		'group_language'    => false,
		'forced'            => true,
		'custom'            => true,
		'no_group_language' => true,
		'signed_out'        => true,
		'select_group'      => array('session' => 'de-DE', 'saved' => array()),
		'select_custom'     => array('session' => 'fr-FR', 'saved' => array('user_language' => 'fr-FR')),
	));
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');
