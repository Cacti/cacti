<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the checked-in form_save() of user_admin.php against the disposable
 * cacti_dq_test MariaDB database (CACTI_DQ_DB_*) and prints which sessions and
 * remember-me tokens survive an account save.
 *
 *   php UserPasswordSessionProbe.php SCENARIO
 *
 * The real lib/database.php, sql_save(), form_input_validate() and
 * is_error_message() do the work; only the request, message, audit and mail
 * boundaries are replaced.
 */

namespace {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);

		exit;
	}

	$root = dirname(__DIR__, 2);

	require_once $root . '/tests/Helpers/FixtureCoverage.php';
	require_once $root . '/tests/Helpers/SourceSlice.php';
	require_once $root . '/include/global_constants.php';

	foreach (['cacti_sizeof', 'cacti_count', 'cacti_object_hash', 'clean_up_lines', 'array_rekey'] as $function) {
		cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
	}

	require_once $root . '/lib/database.php';

	// lib/database.php reports through these global helpers.
	function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') {
		return true;
	}

	function cacti_debug_backtrace(...$args) {
	}

	function read_config_option($name, $force = false) {
		return '';
	}

	function raise_message($message_id, $message = '', $message_level = 0) {
		$GLOBALS['fixture_messages'][] = $message_id;

		return true;
	}
}

namespace Cacti\Test\UserPasswordSessions {
	use PDO;
	use RuntimeException;

	$scenarios = ['invalid-username', 'save-failure', 'unchanged', 'other-user', 'own-password'];
	$scenario  = $argv[1] ?? '';

	if (!in_array($scenario, $scenarios, true)) {
		fwrite(STDERR, 'Usage: UserPasswordSessionProbe.php ' . implode('|', $scenarios) . "\n");

		exit(2);
	}

	$database_default = getenv('CACTI_DQ_DB_NAME') ?: 'cacti_dq_test';

	if (!preg_match('/^cacti_dq_test(?:_[a-z0-9]+)?$/D', $database_default)) {
		throw new RuntimeException('Use a disposable cacti_dq_test database');
	}

	$database_hostname = getenv('CACTI_DQ_DB_HOST') ?: '127.0.0.1';
	$database_port     = getenv('CACTI_DQ_DB_PORT') ?: '3306';
	$pdo               = new PDO("mysql:host=$database_hostname;port=$database_port;dbname=$database_default;charset=utf8mb4",
		getenv('CACTI_DQ_DB_USER') ?: 'root', getenv('CACTI_DQ_DB_PASSWORD') ?: '',
		[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

	$GLOBALS['database_default']  = $database_default;
	$GLOBALS['database_hostname'] = $database_hostname;
	$GLOBALS['database_port']     = $database_port;
	$GLOBALS['database_sessions'] = ["$database_hostname:$database_port:$database_default" => $pdo];

	// Rebuild the account tables from the production schema.
	$schema = file_get_contents($root . '/cacti.sql');

	foreach (['user_auth', 'user_auth_cache', 'user_auth_row_cache', 'sessions'] as $table) {
		if (!preg_match('/CREATE TABLE `' . $table . '` \(.*?;\n/s', $schema, $match)) {
			throw new RuntimeException('Missing production schema for ' . $table);
		}

		$pdo->exec('DROP TABLE IF EXISTS ' . $table);
		$pdo->exec($match[0]);
	}

	$old_hash = password_hash('old password', PASSWORD_DEFAULT);
	$insert   = $pdo->prepare("INSERT INTO user_auth (id, username, password, realm, enabled, password_history) VALUES (?, ?, ?, 0, 'on', '')");

	foreach ([[1, 'admin'], [10, 'target']] as [$id, $name]) {
		$insert->execute([$id, $name, $old_hash]);
	}

	$pdo->exec("INSERT INTO sessions (id, user_id) VALUES ('admin-current', 1), ('admin-other', 1), ('target-one', 10), ('target-two', 10)");
	$pdo->exec("INSERT INTO user_auth_cache (user_id, token) VALUES (1, 'admin-token'), (10, 'target-token')");

	// The administrator is signed in on the admin-current session.
	session_id('admin-current');
	$_SESSION = [SESS_USER_ID => 1];

	$target  = $scenario === 'own-password' ? 1 : 10;
	$request = [
		'save_component_user' => '1',
		'id'                  => $target,
		'username'            => $target === 1 ? 'admin' : 'target',
		'realm'               => 0,
		'enabled'             => 'on',
		'login_opts'          => 1,
		'password'            => 'new password',
		'password_confirm'    => 'new password',
	];

	if ($scenario === 'unchanged') {
		$request['password'] = $request['password_confirm'] = '';
	} elseif ($scenario === 'invalid-username') {
		$request['username'] = 'not<valid>';
	}

	$GLOBALS['fixture_request']  = $request;
	$GLOBALS['fixture_messages'] = [];
	$GLOBALS['fixture_scenario'] = $scenario;

	function gnrv($name, $default = '') {
		return $GLOBALS['fixture_request'][$name] ?? $default;
	}

	function get_nfilter_request_var($name, $default = '') {
		return gnrv($name, $default);
	}

	function gfrv($name, $default = 0) {
		return (int) gnrv($name, $default);
	}

	// form_save() first refuses a request that is not a POST; these cases model an accepted POST
	function csrf_require_post() : void {
	}

	function isrv($name) {
		return isset($GLOBALS['fixture_request'][$name]);
	}

	function __(...$args) {
		return vsprintf(array_shift($args), $args);
	}

	function _($text) {
		return $text;
	}

	function secpass_check_pass($password) {
		return 'ok';
	}

	function compat_password_hash($password, $algorithm) {
		return password_hash($password, $algorithm);
	}

	function is_template_account($id) {
		return false;
	}

	// A plugin that hands back a column user_auth does not have makes sql_save() fail.
	function api_plugin_hook_function($name, $save = null) {
		if ($GLOBALS['fixture_scenario'] === 'save-failure') {
			$save['fixture_missing_column'] = 1;
		}

		return $save;
	}

	function log_user_action($username, $action) {
	}

	function header($location) {
		$GLOBALS['fixture_location'] = $location;
	}

	\cacti_fixture_source_function($root . '/lib/functions.php', 'is_error_message', __NAMESPACE__);
	\cacti_fixture_source_function($root . '/lib/functions.php', 'form_input_validate', __NAMESPACE__);
	\cacti_fixture_source_function($root . '/user_admin.php', 'form_save', __NAMESPACE__);

	form_save();

	$column  = static fn (string $sql) : array => $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
	$verdict = [
		'scenario' => $scenario,
		'changed'  => !password_verify('old password', $pdo->query("SELECT password FROM user_auth WHERE id = $target")->fetchColumn()),
		'sessions' => $column('SELECT id FROM sessions ORDER BY id'),
		'tokens'   => $column('SELECT token FROM user_auth_cache ORDER BY token'),
	];

	$everything = [
		'changed'  => false,
		'sessions' => ['admin-current', 'admin-other', 'target-one', 'target-two'],
		'tokens'   => ['admin-token', 'target-token'],
	];

	$expected = match ($scenario) {
		// a rejected save changes no password and signs nobody out
		'invalid-username', 'save-failure', 'unchanged' => $everything,
		// the edited account loses every session and remember-me token
		'other-user' => ['changed' => true, 'sessions' => ['admin-current', 'admin-other'], 'tokens' => ['admin-token']],
		// an administrator changing their own password keeps the current session only
		'own-password' => ['changed' => true, 'sessions' => ['admin-current', 'target-one', 'target-two'], 'tokens' => ['target-token']],
	};

	foreach ($expected as $key => $value) {
		if ($verdict[$key] !== $value) {
			throw new RuntimeException($scenario . ': ' . $key . ' is ' . json_encode($verdict[$key]) . ', expected ' . json_encode($value));
		}
	}

	print json_encode($verdict, JSON_THROW_ON_ERROR) . "\n";
}
