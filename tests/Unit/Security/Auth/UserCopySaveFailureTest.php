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
 * user_copy() writes the account row and then rebuilds the account's
 * permissions, realms, settings and group memberships from the template.
 * When the account row cannot be saved there is no account to attach them
 * to, so nothing may be removed from an existing user or written for a
 * missing one.
 *
 * The save runs through the real sql_save(), which answers the id of an
 * existing row also when the statement failed. Only the connection is a
 * double.
 */

namespace UserCopySaveFailureTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'user_copy', __NAMESPACE__);

foreach (['sql_save', '_db_replace', 'db_format_qualified_identifier', 'db_is_safe_identifier', 'db_execute', 'db_execute_prepared', 'db_current_connection', 'db_affected_rows', 'db_fetch_insert_id', 'db_column_type_is_numeric', 'cacti_safe_column_name', 'db_strip_control_chars', 'db_error'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/database.php', $function, __NAMESPACE__);
}

/** A statement of UserCopyConnection, which decides whether it works. */
final class UserCopyStatement {
	private string $code = '00000';

	public function __construct(private UserCopyConnection $connection, private string $sql) {
	}

	public function execute($params = null) : bool {
		$this->code = $this->connection->run($this->sql);

		return $this->code === '00000';
	}

	public function errorCode() : string {
		return $this->code;
	}

	public function errorInfo() : array {
		return [$this->code, $this->connection->error, 'the statement failed'];
	}

	public function rowCount() : int {
		return $this->connection->changed;
	}

	public function closeCursor() : bool {
		return true;
	}
}

/** Records the statements and fails the first ones that write user_auth. */
final class UserCopyConnection {
	public array $writes = [];
	public int $failures = 0;
	public int $error    = 1290;
	public int $changed  = 2;
	public string $id    = '0';

	public function prepare(string $sql) : UserCopyStatement {
		return new UserCopyStatement($this, $sql);
	}

	public function run(string $sql) : string {
		if (strpos($sql, 'INSERT INTO `user_auth` (') === 0 && $this->failures > 0) {
			$this->failures--;

			return 'HY000';
		}

		$this->writes[] = trim(preg_replace('/\s+/', ' ', $sql));

		return '00000';
	}

	public function errorCode() : string {
		return '00000';
	}

	public function lastInsertId() : string {
		return $this->id;
	}
}

function db_table_exists($table, $log = true, $db_conn = false) : bool {
	return true;
}

function db_get_table_column_types($table, $db_conn = false) : array {
	$numeric = ['id', 'user_id', 'item_id', 'realm', 'realm_id', 'type', 'group_id', 'graph_tree_item_id', 'status', 'failed_attempts', 'lastfail', 'lastlogin', 'lastchange'];
	$columns = [];

	foreach (array_merge($numeric, ['username', 'password', 'full_name', 'email_address', 'must_change_password', 'enabled', 'locked', 'password_history', 'name', 'value']) as $column) {
		$columns[$column] = ['type' => in_array($column, $numeric, true) ? 'int(10)' : 'varchar(50)', 'null' => 'NO', 'default' => '0', 'extra' => ''];
	}

	return $columns;
}

function db_qstr($value) : string {
	return "'" . $value . "'";
}

function cacti_object_hash($object) : string {
	return 'connection';
}

function cacti_log(...$arguments) : void {
}

function cacti_debug_backtrace(...$arguments) : void {
}

function clean_up_lines($text) : string {
	return $text;
}

function usleep(int $microseconds) : void {
}

function set_error_handler(...$arguments) : void {
}

function restore_error_handler() : void {
}

function input_validate_input_number($value, $variable = '') : void {
}

function cacti_sizeof($value) : int {
	return is_countable($value) ? count($value) : 0;
}

function raise_message($id) : void {
}

function compat_password_hash(string $password, string|int $algo, array $options = []) : string {
	return 'hash';
}

function db_fetch_row_prepared($sql, $params = []) {
	return $GLOBALS['user_copy_failure_users'][$params[0]] ?? [];
}

function db_fetch_assoc_prepared($sql, $params = []) : array {
	// the template has one row in every table that is copied
	return [['user_id' => 3, 'item_id' => 1, 'type' => 1, 'realm_id' => 1, 'name' => 'n', 'value' => 'v', 'graph_tree_item_id' => 1, 'status' => 0, 'group_id' => 4]];
}

function api_plugin_hook_function($name, $data = []) {
	$GLOBALS['user_copy_connection']->writes[] = 'hook ' . $name;

	return $data;
}

function reset_user_perms($id) : void {
	$GLOBALS['user_copy_connection']->writes[] = 'reset ' . $id;
}

beforeEach(function () : void {
	global $database_sessions, $database_hostname, $database_port, $database_default, $database_last_error;

	$this->sessionKey      = "$database_hostname:$database_port:$database_default";
	$this->previousSession = $database_sessions[$this->sessionKey] ?? null;
	$this->connection      = new UserCopyConnection();

	$database_sessions[$this->sessionKey] = $this->connection;
	$GLOBALS['user_copy_connection']      = $this->connection;
	$database_last_error                  = '';

	$GLOBALS['user_copy_failure_users'] = [
		'template' => ['id' => 3, 'username' => 'template', 'realm' => 0, 'password' => 't', 'enabled' => 'on', 'email_address' => ''],
		'existing' => [
			'id'                   => 7,
			'username'             => 'existing',
			'password'             => 'x',
			'realm'                => 0,
			'full_name'            => '',
			'email_address'        => '',
			'must_change_password' => '',
			'enabled'              => 'on',
		],
	];
});

afterEach(function () : void {
	global $database_sessions, $database_last_error;

	$database_last_error = '';

	if ($this->previousSession === null) {
		unset($database_sessions[$this->sessionKey]);
	} else {
		$database_sessions[$this->sessionKey] = $this->previousSession;
	}
});

test('an existing user keeps its permissions when its row cannot be saved', function () : void {
	$this->connection->failures = 1;

	expect(user_copy('template', 'existing', 0, 0, true))->toBeFalse()
		->and($this->connection->writes)->toBe([]);
});

test('nothing is written for a new user whose row cannot be saved', function (string $id) : void {
	$this->connection->failures = 1;
	$this->connection->id       = $id;

	expect(user_copy('template', 'fresh', 0, 0, false))->toBeFalse()
		->and($this->connection->writes)->toBe([]);
})->with(['no id' => '0', 'id of an earlier insert' => '12']);

test('an existing user gets the permissions of the template once its row is saved', function (int $failures, int $changed, string $earlier) : void {
	$GLOBALS['database_last_error'] = $earlier;
	$this->connection->failures     = $failures;
	$this->connection->error        = 1213;
	$this->connection->changed      = $changed;

	expect((int) user_copy('template', 'existing', 0, 0, true))->toBe(7)
		->and($this->connection->writes[0])->toStartWith('INSERT INTO `user_auth` (')
		->and($this->connection->writes)->toContain('DELETE FROM user_auth_perms WHERE user_id = ?', 'hook copy_user', 'reset 7');
})->with([
	'row changed'                                => [0, 2, ''],
	'row already equal'                          => [0, 0, ''],
	'an earlier statement had failed'            => [0, 2, 'DB Exec Failed!'],
	'the save worked after a deadlock was retried' => [1, 2, ''],
]);
