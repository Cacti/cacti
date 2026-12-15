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
 * who may not keep custom User Settings (#9428). language_request_applies()
 * from include/global_languages.php and read_user_group_setting() from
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

foreach (array('/lib/functions.php' => 'read_user_group_setting', '/include/global_languages.php' => 'language_request_applies') as $file => $name) {
	if (preg_match('/^function ' . $name . '\(.*?^}\R/ms', file_get_contents($root . $file), $match) !== 1) {
		print json_encode(array('error' => "Unable to extract $name()"));
		exit;
	}

	$code .= $match[0];
}

eval($code);

$config      = array();
$lang2locale = array('de-DE' => array(), 'fr-FR' => array());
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
	));
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');
