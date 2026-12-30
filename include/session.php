<?php
/*
  +-------------------------------------------------------------------------+
  | Copyright (C) 2004-2026 The Cacti Group                                 |
  |                                                                         |
  | This program is free software; you can redistribute it and/or           |
  | modify it under the terms of the GNU General Public License             |
  | as published by the Free Software Foundation; either version 2          |
  | of the License, or (at your option) any later version.                  |
  |                                                                         |
  | This program is distributed in the hope that it will be useful,         |
  | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
  | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
  | GNU General Public License for more details.                            |
  +-------------------------------------------------------------------------+
  | Cacti: The Complete RRDTool-based Graphing Solution                     |
  +-------------------------------------------------------------------------+
  | This code is designed, written, and maintained by the Cacti Group. See  |
  | about.php and/or the AUTHORS file for specific developer information.   |
  +-------------------------------------------------------------------------+
  | http://www.cacti.net/                                                   |
  +-------------------------------------------------------------------------+
*/

/*
 * Have Cacti use the database for PHP session storage.
 * This allows for easier distribution of Web UI.
 */

// Don't run from the database if using the command line
if (php_sapi_name() == 'cli') {
	return;
}

/**
 * Handles the cacti DB session check. Used as part of Cacti's include functionality.
 *
 * @return void No value is returned.
 */
function cacti_db_session_check() {
	if (!db_column_exists('sessions', 'user_id')) {
		db_execute('ALTER TABLE sessions
			ADD COLUMN user_id int unsigned NOT NULL default "0",
			ADD COLUMN start_time timestamp NOT NULL default current_timestamp,
			ADD COLUMN transactions int unsigned NOT NULL default "1"');
	}

	if (!db_column_exists('sessions', 'user_agent')) {
		db_execute('ALTER TABLE sessions
			ADD COLUMN user_agent VARCHAR(128) NOT NULL default "" AFTER user_id');
	}
}

/**
 * Handles the cacti DB session open. Used as part of Cacti's include functionality.
 *
 * @param string $savePath The savepath.
 * @param string $sessionName The sessionname.
 *
 * @return bool True on success, false otherwise.
 */
function cacti_db_session_open($savePath = '', $sessionName = '') {
	// Cacti database is already active
	cacti_db_session_check();

	return true;
}

/**
 * Handles the cacti DB session close. Used as part of Cacti's include functionality.
 *
 * @return bool True on success, false otherwise.
 */
function cacti_db_session_close() {
	// Cacti database is not closed by sessions
	return true;
}

/**
 * The user id of the row this request read for a session id.
 *
 * @param string         $id    The session id.
 * @param int|false|null $owner The user id of the row a read found, false when it found none, or null to ask.
 *
 * @return int|false The user id of the row last read, false without one.
 */
function cacti_db_session_owner($id, $owner = null) {
	static $owners = array();

	if ($owner !== null) {
		$owners[$id] = $owner;
	}

	return isset($owners[$id]) ? $owners[$id] : false;
}

/**
 * Handles the cacti DB session read. Used as part of Cacti's include functionality.
 *
 * @param string $id The ID.
 *
 * @return string The resulting string.
 */
function cacti_db_session_read($id) {
	$now         = time();
	$maxlifetime = max(1, (int) ini_get('session.gc_maxlifetime'));
	$cutoff      = $now - $maxlifetime;

	$row = db_fetch_row_prepared('SELECT data, access, user_id
		FROM sessions
		WHERE id = ?',
		array($id));

	cacti_db_session_owner($id, false);

	if (!cacti_sizeof($row)) {
		return '';
	}

	if ((int) $row['access'] < $cutoff) {
		db_execute_prepared('DELETE FROM sessions
			WHERE id = ?',
			array($id));

		return '';
	}

	cacti_db_session_owner($id, isset($row['user_id']) ? (int) $row['user_id'] : 0);

	db_execute_prepared('UPDATE IGNORE sessions
		SET access = ?
		WHERE id = ?',
		array($now, $id));

	$session = isset($row['data']) ? $row['data'] : '';

	// work with PHP 7.1
	if (empty($session)) {
		$session = '';
	}

	return $session;
}

/**
 * Handles the cacti DB session write. Used as part of Cacti's include functionality.
 *
 * @param string $id The ID.
 * @param string $data The data.
 *
 * @return bool True on success, false otherwise.
 */
function cacti_db_session_write($id, $data) {
	$access = time();

	cacti_db_session_check();

	if (!isset($_SESSION['sess_user_id'])) {
		session_decode($data);
	}

	if (isset($_SESSION['sess_user_id'])) {
		$user_id = $_SESSION['sess_user_id'];
	} else {
		$user_id = 0;
	}

	$client_addr = get_client_addr();
	$user_agent  = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT']:'Unknown';

	$owner = cacti_db_session_owner($id);

	if ($owner !== false) {
		/* A row this request read is only updated, and only while it still
		   belongs to the same user.  If it has been deleted since, by a
		   sign-out elsewhere or a revocation, it must stay deleted, and a
		   row another request has stored under the id since is not ours. */
		if ($user_id > 0 || strpos($data, 'sess_user_id') !== false) {
			db_execute_prepared('UPDATE sessions
				SET data = ?,
				access = ?,
				user_agent = ?,
				transactions = transactions + 1
				WHERE id = ?
				AND user_id = ?',
				array($data, $access, $user_agent, $id, $owner));
		} elseif ($owner > 0) {
			/* The session gave up its user during the request without being
			   destroyed, as the Change Password page does before it sends the
			   browser to sign out.  A session without a user has no row, so
			   the row must not keep the signed-in data. */
			db_execute_prepared('DELETE FROM sessions
				WHERE id = ?
				AND user_id = ?',
				array($id, $owner));
		}
	} elseif ($user_id > 0) {
		db_execute_prepared('INSERT INTO sessions
			(id, remote_addr, access, data, user_id, user_agent)
			VALUES (?, ?, ?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE
				data = VALUES(data),
				access = VALUES(access),
				user_agent = VALUES(user_agent),
				transactions = transactions + 1',
			array($id, $client_addr, $access, $data, $user_id, $user_agent));
	} elseif (strpos($data, 'sess_user_id') !== false) {
		db_execute_prepared('INSERT INTO sessions
			(id, remote_addr, access, data, user_agent)
			VALUES (?, ?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE
				data = VALUES(data),
				access = VALUES(access),
				user_agent = VALUES(user_agent),
				transactions = transactions + 1',
			array($id, $client_addr, $access, $data, $user_agent));
	}

	return true;
}

/**
 * Handles the cacti DB session destroy. Used as part of Cacti's include functionality.
 *
 * @param string $id The ID.
 *
 * @return bool True on success, false otherwise.
 */
function cacti_db_session_destroy($id) {
	db_execute_prepared('DELETE FROM sessions
		WHERE id = ?',
		array($id));

	return true;
}

/**
 * Handles the cacti DB session clean. Used as part of Cacti's include functionality.
 *
 * @param mixed $max The max.
 *
 * @return int|false The number of sessions removed, or false when the query fails.
 */
function cacti_db_session_clean($max) {
	$old = time() - $max;

	if (!db_execute_prepared('DELETE FROM sessions
		WHERE access < ?',
		array($old))) {
		return false;
	}

	$deleted = db_affected_rows();

	return is_numeric($deleted) ? (int) $deleted : 0;
}

/**
 * Database session handler implementing SessionHandlerInterface.
 *
 * As of PHP 8.4, passing individual callbacks to session_set_save_handler()
 * is deprecated in favor of an object implementing SessionHandlerInterface.
 * The methods delegate to the cacti_db_session_* functions so that the
 * existing behavior is preserved.
 */
class Cacti_DB_Session_Handler implements SessionHandlerInterface {
	public function open($path, $name): bool {
		return cacti_db_session_open($path, $name);
	}

	public function close(): bool {
		return cacti_db_session_close();
	}

	public function read($id): string|false {
		return cacti_db_session_read($id);
	}

	public function write($id, $data): bool {
		return cacti_db_session_write($id, $data);
	}

	public function destroy($id): bool {
		return cacti_db_session_destroy($id);
	}

	public function gc($max_lifetime): int|false {
		return cacti_db_session_clean($max_lifetime);
	}
}

// register database session handling
session_set_save_handler(new Cacti_DB_Session_Handler(), false);

register_shutdown_function('session_write_close');

