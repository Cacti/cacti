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
 * Runs real PHP sessions through the unchanged read, write and destroy
 * handlers of include/session.php, one web request after another, and prints
 * what the sessions table holds after each scenario.  An array stands in for
 * the table and applies the handlers' statements the way MySQL does.  With
 * SIGNIN_DB_HOST, SIGNIN_DB_PORT, SIGNIN_DB_USER and SIGNIN_DB_PASSWORD set
 * to a disposable MariaDB server, the statements run there instead, on the
 * table of cacti.sql in a database of the probe's own.  The account needs
 * CREATE DATABASE.
 *
 * A page can give up the user of its session without destroying the session:
 * the Change Password page does, and so does a request of a disabled account
 * or of a session ended by Logout Everywhere.  A session without a user has
 * no row, so the row it had must not keep the signed-in data.
 *
 *   php SessionSignedOutRowProbe.php
 */

namespace CactiSessionSignedOutRowProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

final class Table {
	public static ?\PDO $database = null;

	/** @var array<string, array<string, mixed>> */
	public static array $rows = array();

	/** @var string[] */
	public static array $statements = array();

	/**
	 * Returns the user and the write count of the row of a session id.
	 *
	 * @param string $id The session id.
	 *
	 * @return array The row, empty without one.
	 */
	public static function row($id) : array {
		if (self::$database === null) {
			return self::$rows[$id] ?? array();
		}

		$query = self::$database->prepare('SELECT user_id, transactions FROM sessions WHERE id = ?');
		$query->execute(array($id));

		return $query->fetch(\PDO::FETCH_ASSOC) ?: array();
	}

	public static function count() : int {
		if (self::$database === null) {
			return count(self::$rows);
		}

		return (int) self::$database->query('SELECT COUNT(*) FROM sessions')->fetchColumn();
	}

	/**
	 * Stores the row of a session id as another user would have since.
	 *
	 * @param string $id   The session id.
	 * @param int    $user The other user.
	 *
	 * @return void
	 */
	public static function give($id, $user) : void {
		$data = 'sess_user_id|i:' . $user . ';';

		if (self::$database === null) {
			self::$rows[$id] = array('user_id' => $user, 'data' => $data) + self::$rows[$id];
		} else {
			self::$database->prepare('UPDATE sessions SET user_id = ?, data = ? WHERE id = ?')->execute(array($user, $data, $id));
		}
	}

	public static function clear() : void {
		self::$rows       = array();
		self::$statements = array();

		if (self::$database !== null) {
			self::$database->exec('DELETE FROM sessions');
		}
	}
}

if (getenv('SIGNIN_DB_HOST')) {
	Table::$database = new \PDO('mysql:host=' . getenv('SIGNIN_DB_HOST') . ';port=' . (getenv('SIGNIN_DB_PORT') ?: '3306') . ';charset=utf8mb4', getenv('SIGNIN_DB_USER') ?: 'root', getenv('SIGNIN_DB_PASSWORD') ?: '', array(\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION));

	$name = 'cacti_signin_' . bin2hex(random_bytes(8));

	Table::$database->exec("CREATE DATABASE `$name`"); // NOSONAR the name is a fixed prefix and random hex digits made on the line above, not input

	register_shutdown_function(static function () use ($name) : void {
		Table::$database->exec("DROP DATABASE `$name`"); // NOSONAR the name is a fixed prefix and random hex digits made on the line above, not input
	});

	Table::$database->exec("USE `$name`"); // NOSONAR the name is a fixed prefix and random hex digits made on the line above, not input

	/* the installation table, so the probe has no schema of its own */
	if (!preg_match('/CREATE TABLE `sessions` \(.*?;\n/s', file_get_contents(dirname(__DIR__, 3) . '/cacti.sql'), $match)) {
		throw new \RuntimeException('Missing installation table sessions');
	}

	Table::$database->exec($match[0]);
}

function cacti_db_session_check() {
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function get_client_addr() {
	return '192.0.2.10';
}

function db_fetch_row_prepared($sql, $params = array()) {
	if (Table::$database === null) {
		return Table::$rows[$params[0]] ?? array();
	}

	$query = Table::$database->prepare($sql);
	$query->execute($params);

	return $query->fetch(\PDO::FETCH_ASSOC) ?: array();
}

/* Names each statement of the handlers, refuses any other, and applies it:
 * to the MariaDB table as it is, or to the array the way MySQL would. */
function db_execute_prepared($sql, $params = array()) {
	$text = preg_replace('/\s+/', ' ', trim($sql));

	if ($text === 'DELETE FROM sessions WHERE id = ?') {
		$kind = 'delete';
	} elseif ($text === 'DELETE FROM sessions WHERE id = ? AND user_id = ?') {
		$kind = 'delete of the user';
	} elseif ($text === 'UPDATE IGNORE sessions SET access = ? WHERE id = ?') {
		$kind = 'access';
	} elseif ($text === 'UPDATE sessions SET data = ?, access = ?, user_agent = ?, transactions = transactions + 1 WHERE id = ? AND user_id = ?') {
		$kind = 'update';
	} elseif (preg_match('/^INSERT INTO sessions \(([^)]*)\) VALUES \([?, ]+\) ON DUPLICATE KEY UPDATE data = VALUES\(data\), access = VALUES\(access\), user_agent = VALUES\(user_agent\), transactions = transactions \+ 1$/', $text, $match)) {
		$kind = 'insert';
	} else {
		throw new \RuntimeException('Unexpected statement: ' . $text);
	}

	if ($kind !== 'access') {
		Table::$statements[] = $kind;
	}

	if (Table::$database !== null) {
		return Table::$database->prepare($sql)->execute($params);
	}

	$rows = &Table::$rows;

	if ($kind === 'delete') {
		unset($rows[$params[0]]);
	} elseif ($kind === 'delete of the user') {
		if (isset($rows[$params[0]]) && (int) $rows[$params[0]]['user_id'] === (int) $params[1]) {
			unset($rows[$params[0]]);
		}
	} elseif ($kind === 'access') {
		if (isset($rows[$params[1]])) {
			$rows[$params[1]]['access'] = $params[0];
		}
	} elseif ($kind === 'update') {
		list($data, $access, $user_agent, $id, $owner) = $params;

		if (isset($rows[$id]) && (int) $rows[$id]['user_id'] === (int) $owner) {
			$rows[$id] = array('data' => $data, 'access' => $access, 'transactions' => $rows[$id]['transactions'] + 1) + $rows[$id];
		}
	} else {
		$row = array_combine(array_map('trim', explode(',', $match[1])), $params);

		if (isset($rows[$row['id']])) {
			$rows[$row['id']] = array('data' => $row['data'], 'access' => $row['access'], 'transactions' => $rows[$row['id']]['transactions'] + 1) + $rows[$row['id']];
		} else {
			$rows[$row['id']] = $row + array('user_id' => 0, 'transactions' => 1);
		}
	}

	return true;
}

foreach (array('cacti_db_session_owner', 'cacti_db_session_read', 'cacti_db_session_write', 'cacti_db_session_destroy') as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/include/session.php', $function, __NAMESPACE__);
}

/* the methods of Cacti_DB_Session_Handler that a request uses */
final class Handler implements \SessionHandlerInterface {
	public function open($path, $name) : bool {
		return true;
	}

	public function close() : bool {
		return true;
	}

	public function read($id) : string|false {
		return cacti_db_session_read($id);
	}

	public function write($id, $data) : bool {
		return cacti_db_session_write($id, $data);
	}

	public function destroy($id) : bool {
		return cacti_db_session_destroy($id);
	}

	public function gc($max_lifetime) : int|false {
		return 0;
	}
}

ini_set('session.use_strict_mode', '1');
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');

session_set_save_handler(new Handler(), false);

/**
 * Runs one web request of the browser that holds a session id.
 *
 * @param string   $id   The session id the browser sends.
 * @param callable $page What the page does with the session.
 *
 * @return string The session id the browser holds after the request.
 */
function request($id, callable $page) {
	session_id($id); // NOSONAR a fixed session id for the test, so two requests of the probe share or do not share a session
	session_start();

	$page();

	$id = session_id();

	if (session_status() === PHP_SESSION_ACTIVE) {
		session_write_close();
	}

	$_SESSION = array();

	return $id;
}

/**
 * Signs a user in the way auth_login.php does: under a new session id.
 *
 * @param string $id   The session id of the sign-in form.
 * @param int    $user The user.
 *
 * @return string The session id of the signed-in session.
 */
function sign_in($id, $user) {
	return request($id, function () use ($user) {
		session_regenerate_id(true);

		$_SESSION['sess_user_id']   = $user;
		$_SESSION['sess_auth_time'] = 1;
	});
}

/**
 * Reports the row of a session id and the user its next request resumes as.
 *
 * @param string $id The session id.
 *
 * @return array The report.
 */
function state($id) {
	$row  = Table::row($id);
	$user = 0;

	request($id, function () use (&$user) {
		$user = $_SESSION['sess_user_id'] ?? 0;
	});

	return array(
		'row'          => isset($row['user_id']),
		'row_user'     => (int) ($row['user_id'] ?? 0),
		'transactions' => (int) ($row['transactions'] ?? 0),
		'resumes_as'   => (int) $user,
		'rows'         => Table::count(),
	);
}

/**
 * Runs a scenario against an empty table.
 *
 * @param callable $scenario The scenario, which returns its report.
 *
 * @return array The report with the statements that changed the table.
 */
function scenario(callable $scenario) {
	Table::clear();

	$report = $scenario();

	return $report + array('statements' => Table::$statements);
}

/* what the Change Password page does to the session once the new password is saved */
$password_changed = function () {
	unset($_SESSION['sess_change_password'], $_SESSION['sess_user_id']);

	$_SESSION['sess_messages'] = array('password_success' => array('message' => 'Password successfully updated'));
};

$report = array();

/* a new installation: the default password must be changed before anything else */
$report['forced_change'] = scenario(function () use ($password_changed) {
	$id = sign_in('form', 1);

	request($id, function () {
		$_SESSION['sess_change_password'] = true;
	});

	request($id, $password_changed);

	return state($id);
});

/* an installed site: a user changes the password from the user menu */
$report['own_change'] = scenario(function () use ($password_changed) {
	$id = sign_in('form', 7);

	request($id, $password_changed);

	return state($id);
});

/* a request of a disabled account, or of a session ended by Logout Everywhere */
$report['user_withdrawn'] = scenario(function () {
	$id = sign_in('form', 7);

	request($id, function () {
		unset($_SESSION['sess_user_id']);
	});

	return state($id);
});

/* the row another user has stored under the same id since is not removed */
$report['other_user'] = scenario(function () {
	$id = sign_in('form', 7);

	request($id, function () use ($id) {
		Table::give($id, 9);

		unset($_SESSION['sess_user_id']);
	});

	return state($id);
});

/* a second session of the same user keeps its row */
$report['other_session'] = scenario(function () use ($password_changed) {
	$one = sign_in('form', 7);
	$two = sign_in('other', 7);

	request($one, $password_changed);

	return state($two);
});

/* sign-in moves the session to a new id and stores it there */
$report['sign_in'] = scenario(function () {
	$id = sign_in('form', 7);

	return array('new_id' => $id !== 'form', 'old' => Table::row('form') !== array()) + state($id);
});

/* a refused form token moves a signed-in session to a new id and keeps the user */
$report['refused_token'] = scenario(function () {
	$id  = sign_in('form', 7);
	$new = request($id, function () {
		session_regenerate_id(true);
	});

	return array('new_id' => $new !== $id, 'old' => Table::row($id) !== array()) + state($new);
});

/* a request of the same session that is still running when the password changes */
$report['held_request'] = scenario(function () use ($password_changed) {
	$id = sign_in('form', 7);

	session_id($id); // NOSONAR a fixed session id for the test, so two requests of the probe share or do not share a session
	session_start();

	$held_session = $_SESSION;
	$held_data    = session_encode();

	session_abort();

	request($id, $password_changed);

	/* the held request ends now and writes the session it started with */
	$_SESSION = $held_session;

	(new Handler())->write($id, $held_data);

	$_SESSION = array();

	return state($id);
});

/* a session that never had a user has no row and removes none */
$report['anonymous'] = scenario(function () {
	request('visitor', function () {
		$_SESSION['sess_messages'] = array('note' => array('message' => 'A message'));
	});

	return state('visitor');
});

/* a signed-in session that keeps its user is updated in place */
$report['signed_in'] = scenario(function () {
	$id = sign_in('form', 7);

	request($id, function () {
		$_SESSION['page'] = 2;
	});

	return state($id);
});

$report['backend'] = Table::$database === null ? 'array' : 'MariaDB';

print json_encode($report) . PHP_EOL;
