<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\DbSessionWrite;

/*
 * Drives the database session handler's write and read functions from
 * include/session.php, unchanged, against an in-memory sessions table.
 * The sign-in page keeps its CSRF token in the session before anyone has
 * signed in, so a session holding data must be stored and read back even
 * without a user id; a session holding nothing must not create a row.
 *
 * Prints a JSON verdict and throws when a check fails.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';

// The sessions table: id => row.
$GLOBALS['sessions_table'] = [];

function cacti_db_session_check() : void {
}

function get_client_addr() : string {
	return '192.0.2.10';
}

// Applies the handler's INSERT ... ON DUPLICATE KEY UPDATE the way MySQL does:
// a new id takes the inserted columns, an existing row only the UPDATE list.
function db_execute_prepared(string $sql, array $params = []) : bool {
	if (str_starts_with(ltrim($sql), 'UPDATE IGNORE sessions')) {
		if (isset($GLOBALS['sessions_table'][$params[1]])) {
			$GLOBALS['sessions_table'][$params[1]]['access'] = $params[0];
		}

		return true;
	}

	// An UPDATE touches the row only while it exists.
	if (preg_match('/^UPDATE sessions\s+SET (.*?)\s+WHERE id = \?\s+AND user_id = \?$/s', trim($sql), $match)) {
		$owner = array_pop($params);
		$id    = array_pop($params);

		if (isset($GLOBALS['sessions_table'][$id]) && (int) $GLOBALS['sessions_table'][$id]['user_id'] === (int) $owner) {
			foreach (array_map('trim', explode(',', $match[1])) as $assignment) {
				[$column, $value] = array_map('trim', explode('=', $assignment, 2));

				if ($value === '?') {
					$GLOBALS['sessions_table'][$id][$column] = array_shift($params);
				} elseif ($value === $column . ' + 1') {
					$GLOBALS['sessions_table'][$id][$column]++;
				} else {
					throw new \RuntimeException('Unexpected assignment: ' . $assignment);
				}
			}
		}

		return true;
	}

	if (!preg_match('/INSERT INTO sessions\s*\(([^)]*)\)\s*VALUES\s*\([^)]*\)\s*ON DUPLICATE KEY UPDATE(.*)$/s', $sql, $match)) {
		throw new \RuntimeException('Unexpected query: ' . $sql);
	}

	$row = array_combine(array_map('trim', explode(',', $match[1])), $params);
	$id  = $row['id'];

	if (!isset($GLOBALS['sessions_table'][$id])) {
		$GLOBALS['sessions_table'][$id] = $row + ['user_id' => 0, 'transactions' => 1];

		return true;
	}

	foreach (array_map('trim', explode(',', $match[2])) as $assignment) {
		[$column, $value] = array_map('trim', explode('=', $assignment, 2));

		if (preg_match('/^VALUES\((\w+)\)$/', $value, $source)) {
			$GLOBALS['sessions_table'][$id][$column] = $row[$source[1]];
		} elseif (is_numeric($value)) {
			$GLOBALS['sessions_table'][$id][$column] = (int) $value;
		} elseif ($value === $column . ' + 1') {
			$GLOBALS['sessions_table'][$id][$column]++;
		} else {
			throw new \RuntimeException('Unexpected assignment: ' . $assignment);
		}
	}

	return true;
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	$row = $GLOBALS['sessions_table'][$params[0]] ?? null;

	return $row === null ? [] : ['data' => $row['data'], 'user_id' => $row['user_id']];
}

function check(bool $test, string $message) : void {
	if (!$test) {
		throw new \RuntimeException($message);
	}
}

foreach (['cacti_db_session_owner', 'cacti_db_session_read', 'cacti_db_session_write'] as $function) {
	\cacti_fixture_source_function($root . '/include/session.php', $function, __NAMESPACE__);
}

// The handler runs inside an active session, where it decodes the data it is
// given; a throwaway file session provides one without touching the table.
ini_set('session.use_cookies', '0');
ini_set('session.save_path', sys_get_temp_dir());
session_start();
$_SESSION = [];

// What the sign-in page leaves in the session: no user id yet, a CSRF token.
$anonymous = 'cacti_cwd|s:4:"/app";sess_user_language|s:0:"";_csrf|a:1:{s:5:"cacti";s:43:"ATQk7-cipt_DzES00JH6zuDGuzlhMzWlxKSNhNo9i8M";}';

check(cacti_db_session_write('anonymous', $anonymous), 'writing an anonymous session failed');
check(isset($GLOBALS['sessions_table']['anonymous']), 'a session holding a CSRF token was not stored before sign-in');
check(cacti_db_session_read('anonymous') === $anonymous, 'the stored sign-in session did not read back unchanged');
check((int) $GLOBALS['sessions_table']['anonymous']['user_id'] === 0, 'an anonymous session was stored with a user id');

check(cacti_db_session_write('empty', ''), 'writing an empty session failed');
check(!isset($GLOBALS['sessions_table']['empty']), 'a session holding nothing was stored');
check(cacti_db_session_read('empty') === '', 'an unknown session did not read as empty');

// After sign-in the same session id is written with the user id.
$_SESSION[SESS_USER_ID] = 7;
$signed_in              = $anonymous . 'sess_user_id|i:7;';

check(cacti_db_session_write('anonymous', $signed_in), 'writing a signed-in session failed');
check((int) $GLOBALS['sessions_table']['anonymous']['user_id'] === 7, 'a signed-in session was not stored with its user id');
check(cacti_db_session_read('anonymous') === $signed_in, 'the signed-in session did not read back unchanged');

// When the user id leaves the session without the session being destroyed,
// the row must no longer carry it.
unset($_SESSION[SESS_USER_ID]);

check(cacti_db_session_write('anonymous', $anonymous), 'writing a session that lost its user id failed');
check((int) $GLOBALS['sessions_table']['anonymous']['user_id'] === 0, 'a session without a user id kept the previous user id');

// A session whose row is deleted while one of its requests is still running
// (a sign-out elsewhere, a revocation) stays deleted when that request ends.
$_SESSION[SESS_USER_ID] = 7;

check(cacti_db_session_write('revoked', $signed_in), 'writing a new signed-in session failed');
check(cacti_db_session_read('revoked') === $signed_in, 'the signed-in session was not stored');

unset($GLOBALS['sessions_table']['revoked']);

check(cacti_db_session_write('revoked', $signed_in), 'writing a revoked session failed');
check(!isset($GLOBALS['sessions_table']['revoked']), 'a session deleted during the request was stored again when the request ended');

// Nor does that request take over a sign-in session that a later request
// without a valid session started under the same id.
check(cacti_db_session_read('revoked') === '', 'a deleted session did not read as empty');
check(cacti_db_session_write('revoked', $signed_in), 'writing a session under a freed id failed');
check(cacti_db_session_read('revoked') === $signed_in, 'a signed-in session could not be stored under a freed id');

$GLOBALS['sessions_table']['revoked'] = ['data' => $anonymous, 'user_id' => 0] + $GLOBALS['sessions_table']['revoked'];

check(cacti_db_session_write('revoked', $signed_in), 'writing over a replaced session failed');
check((int) $GLOBALS['sessions_table']['revoked']['user_id'] === 0 && $GLOBALS['sessions_table']['revoked']['data'] === $anonymous,
	'a request of a deleted session signed in the session that replaced it');

unset($GLOBALS['sessions_table']['revoked']);

// The same holds for a sign-in session that was deleted before sign-in.
unset($_SESSION[SESS_USER_ID]);

check(cacti_db_session_read('anonymous') === $anonymous, 'the sign-in session was not stored');

unset($GLOBALS['sessions_table']['anonymous']);

check(cacti_db_session_write('anonymous', $anonymous), 'writing a deleted sign-in session failed');
check(!isset($GLOBALS['sessions_table']['anonymous']), 'a sign-in session deleted during the request was stored again');

// A request that then starts over with the same id finds no row and may store one.
check(cacti_db_session_read('anonymous') === '', 'a deleted session did not read as empty');
check(cacti_db_session_write('anonymous', $anonymous), 'writing a session under a freed id failed');
check(isset($GLOBALS['sessions_table']['anonymous']), 'a session read as missing could not be stored');

session_abort();

print json_encode(['sessions' => array_keys($GLOBALS['sessions_table'])], JSON_THROW_ON_ERROR) . PHP_EOL;
