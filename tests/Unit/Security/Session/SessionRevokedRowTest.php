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
 * A database session row that is deleted while one of its requests is still
 * running, as sign-out and every revocation do, must stay deleted when that
 * request ends and writes its session.  The unchanged read and write handlers
 * from include/session.php run against an array standing in for the sessions
 * table.
 */

namespace CactiSessionRevokedRowFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$GLOBALS['session_rows'] = array();

function cacti_db_session_check() {
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function get_client_addr() {
	return '192.0.2.10';
}

function db_fetch_row_prepared($sql, $params = array()) {
	return isset($GLOBALS['session_rows'][$params[0]]) ? $GLOBALS['session_rows'][$params[0]] : array();
}

// Applies the statements the handlers issue the way MySQL does: an update
// touches a row only while it exists and matches, an upsert creates it.
function db_execute_prepared($sql, $params = array()) {
	$rows = &$GLOBALS['session_rows'];
	$sql  = trim($sql);

	if (strpos($sql, 'DELETE FROM sessions') === 0) {
		unset($rows[$params[0]]);
	} elseif (strpos($sql, 'UPDATE IGNORE sessions') === 0) {
		if (isset($rows[$params[1]])) {
			$rows[$params[1]]['access'] = $params[0];
		}
	} elseif (preg_match('/^UPDATE sessions\s+SET data = \?,\s+access = \?,\s+user_agent = \?,\s+transactions = transactions \+ 1\s+WHERE id = \?\s+AND user_id = \?$/', $sql)) {
		list($data, $access, $user_agent, $id, $owner) = $params;

		if (isset($rows[$id]) && (int) $rows[$id]['user_id'] === (int) $owner) {
			$rows[$id] = array('data' => $data, 'access' => $access, 'transactions' => $rows[$id]['transactions'] + 1) + $rows[$id];
		}
	} elseif (preg_match('/^INSERT INTO sessions\s+\(([^)]*)\)/', $sql, $match)) {
		$row = array_combine(array_map('trim', explode(',', $match[1])), $params);

		if (isset($rows[$row['id']])) {
			$rows[$row['id']] = array('data' => $row['data'], 'access' => $row['access'], 'transactions' => $rows[$row['id']]['transactions'] + 1) + $rows[$row['id']];
		} else {
			$rows[$row['id']] = $row + array('user_id' => 0, 'transactions' => 1);
		}
	} else {
		throw new \RuntimeException('Unexpected statement: ' . $sql);
	}

	return true;
}

foreach (array('cacti_db_session_owner', 'cacti_db_session_read', 'cacti_db_session_write') as $function) {
	if (!function_exists(__NAMESPACE__ . '\\' . $function)) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/include/session.php', $function, __NAMESPACE__);
	}
}

beforeEach(function () {
	$GLOBALS['session_rows']  = array();
	$_SESSION['sess_user_id'] = 7;
});

afterEach(function () {
	unset($_SESSION['sess_user_id']);
});

test('a signed-in session is stored and read back', function () {
	expect(cacti_db_session_read('fresh'))->toBe('')
		->and(cacti_db_session_write('fresh', 'sess_user_id|i:7;'))->toBeTrue()
		->and(cacti_db_session_read('fresh'))->toBe('sess_user_id|i:7;')
		->and((int) $GLOBALS['session_rows']['fresh']['user_id'])->toBe(7);
});

test('a later request of the same session updates its row', function () {
	cacti_db_session_write('kept', 'sess_user_id|i:7;');
	cacti_db_session_read('kept');
	cacti_db_session_write('kept', 'sess_user_id|i:7;page|i:2;');

	expect($GLOBALS['session_rows']['kept']['data'])->toBe('sess_user_id|i:7;page|i:2;')
		->and($GLOBALS['session_rows']['kept']['transactions'])->toBe(2);
});

test('a session deleted during the request is not stored again when the request ends', function () {
	cacti_db_session_write('revoked', 'sess_user_id|i:7;');
	cacti_db_session_read('revoked');

	unset($GLOBALS['session_rows']['revoked']);

	expect(cacti_db_session_write('revoked', 'sess_user_id|i:7;'))->toBeTrue()
		->and($GLOBALS['session_rows'])->not->toHaveKey('revoked');
});

test('a request of a deleted session does not take over a row stored under the same id since', function () {
	cacti_db_session_write('reused', 'sess_user_id|i:7;');
	cacti_db_session_read('reused');

	$GLOBALS['session_rows']['reused'] = array('data' => 'other', 'user_id' => 0) + $GLOBALS['session_rows']['reused'];

	cacti_db_session_write('reused', 'sess_user_id|i:7;');

	expect($GLOBALS['session_rows']['reused']['data'])->toBe('other')
		->and($GLOBALS['session_rows']['reused']['user_id'])->toBe(0);
});

test('a request that starts after the deletion finds no row and may store one', function () {
	cacti_db_session_write('again', 'sess_user_id|i:7;');
	cacti_db_session_read('again');
	unset($GLOBALS['session_rows']['again']);

	expect(cacti_db_session_read('again'))->toBe('');

	cacti_db_session_write('again', 'sess_user_id|i:7;');

	expect($GLOBALS['session_rows'])->toHaveKey('again');
});
