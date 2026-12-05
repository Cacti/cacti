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

// The sessions table: id => [data, user_id].
$GLOBALS['sessions_table'] = [];

function cacti_db_session_check() : void {
}

function get_client_addr() : string {
	return '192.0.2.10';
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	if (str_starts_with(ltrim($sql), 'INSERT INTO sessions')) {
		$user_id = str_contains($sql, 'user_id') ? (int) $params[4] : 0;

		$GLOBALS['sessions_table'][$params[0]] = ['data' => $params[3], 'user_id' => $user_id];
	}

	return true;
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return $GLOBALS['sessions_table'][$params[0]]['data'] ?? false;
}

function check(bool $test, string $message) : void {
	if (!$test) {
		throw new \RuntimeException($message);
	}
}

foreach (['cacti_db_session_read', 'cacti_db_session_write'] as $function) {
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
check($GLOBALS['sessions_table']['anonymous']['user_id'] === 0, 'an anonymous session was stored with a user id');

check(cacti_db_session_write('empty', ''), 'writing an empty session failed');
check(!isset($GLOBALS['sessions_table']['empty']), 'a session holding nothing was stored');
check(cacti_db_session_read('empty') === '', 'an unknown session did not read as empty');

// After sign-in the same session id is written with the user id.
$_SESSION[SESS_USER_ID] = 7;
$signed_in              = $anonymous . 'sess_user_id|i:7;';

check(cacti_db_session_write('anonymous', $signed_in), 'writing a signed-in session failed');
check($GLOBALS['sessions_table']['anonymous']['user_id'] === 7, 'a signed-in session was not stored with its user id');
check(cacti_db_session_read('anonymous') === $signed_in, 'the signed-in session did not read back unchanged');

session_abort();

print json_encode(['sessions' => array_keys($GLOBALS['sessions_table'])], JSON_THROW_ON_ERROR) . PHP_EOL;
