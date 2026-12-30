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
 * the table and applies the handlers' statements the way MySQL does.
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
	/** @var array<string, array<string, mixed>> */
	public static array $rows = array();

	/** @var string[] */
	public static array $statements = array();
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
	return Table::$rows[$params[0]] ?? array();
}

function db_execute_prepared($sql, $params = array()) {
	$sql = preg_replace('/\s+/', ' ', trim($sql));

	if ($sql === 'DELETE FROM sessions WHERE id = ?') {
		Table::$statements[] = 'delete';

		unset(Table::$rows[$params[0]]);
	} elseif ($sql === 'DELETE FROM sessions WHERE id = ? AND user_id = ?') {
		Table::$statements[] = 'delete of the user';

		if (isset(Table::$rows[$params[0]]) && (int) Table::$rows[$params[0]]['user_id'] === (int) $params[1]) {
			unset(Table::$rows[$params[0]]);
		}
	} elseif ($sql === 'UPDATE IGNORE sessions SET access = ? WHERE id = ?') {
		if (isset(Table::$rows[$params[1]])) {
			Table::$rows[$params[1]]['access'] = $params[0];
		}
	} elseif ($sql === 'UPDATE sessions SET data = ?, access = ?, user_agent = ?, transactions = transactions + 1 WHERE id = ? AND user_id = ?') {
		Table::$statements[] = 'update';

		list($data, $access, $user_agent, $id, $owner) = $params;

		if (isset(Table::$rows[$id]) && (int) Table::$rows[$id]['user_id'] === (int) $owner) {
			Table::$rows[$id] = array('data' => $data, 'access' => $access, 'transactions' => Table::$rows[$id]['transactions'] + 1) + Table::$rows[$id];
		}
	} elseif (preg_match('/^INSERT INTO sessions \(([^)]*)\) VALUES \([?, ]+\) ON DUPLICATE KEY UPDATE data = VALUES\(data\), access = VALUES\(access\), user_agent = VALUES\(user_agent\), transactions = transactions \+ 1$/', $sql, $match)) {
		Table::$statements[] = 'insert';

		$row = array_combine(array_map('trim', explode(',', $match[1])), $params);

		if (isset(Table::$rows[$row['id']])) {
			Table::$rows[$row['id']] = array('data' => $row['data'], 'access' => $row['access'], 'transactions' => Table::$rows[$row['id']]['transactions'] + 1) + Table::$rows[$row['id']];
		} else {
			Table::$rows[$row['id']] = $row + array('user_id' => 0, 'transactions' => 1);
		}
	} else {
		throw new \RuntimeException('Unexpected statement: ' . $sql);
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
	session_id($id);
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
	$row  = Table::$rows[$id] ?? array();
	$user = 0;

	request($id, function () use (&$user) {
		$user = $_SESSION['sess_user_id'] ?? 0;
	});

	return array(
		'row'          => isset($row['user_id']),
		'row_user'     => (int) ($row['user_id'] ?? 0),
		'transactions' => (int) ($row['transactions'] ?? 0),
		'resumes_as'   => (int) $user,
		'rows'         => count(Table::$rows),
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
	Table::$rows       = array();
	Table::$statements = array();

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
		Table::$rows[$id] = array('user_id' => 9, 'data' => 'sess_user_id|i:9;') + Table::$rows[$id];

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

	return array('new_id' => $id !== 'form', 'old' => isset(Table::$rows['form'])) + state($id);
});

/* a refused form token moves a signed-in session to a new id and keeps the user */
$report['refused_token'] = scenario(function () {
	$id  = sign_in('form', 7);
	$new = request($id, function () {
		session_regenerate_id(true);
	});

	return array('new_id' => $new !== $id, 'old' => isset(Table::$rows[$id])) + state($new);
});

/* a request of the same session that is still running when the password changes */
$report['held_request'] = scenario(function () use ($password_changed) {
	$id = sign_in('form', 7);

	session_id($id);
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

print json_encode($report) . PHP_EOL;
