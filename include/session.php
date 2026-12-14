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
if (CACTI_CLI) {
	return;
}

function cacti_db_session_check() : void {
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

function cacti_db_session_open(string $savePath = '', string $sessionName = '') : bool {
	// Cacti database is already active
	cacti_db_session_check();

	return true;
}

function cacti_db_session_close() : bool {
	// Cacti database is not closed by sessions
	return true;
}

/**
 * cacti_db_session_owner - the user id of the row this request read for a session id
 *
 * @param string         $id    The session id
 * @param false|int|null $owner The user id of the row a read found, false when
 *                              it found none, or null to ask
 *
 * @return false|int The user id of the row last read or written, false without one
 */
function cacti_db_session_owner(string $id, false|int|null $owner = null) : false|int {
	static $owners = [];

	if ($owner !== null) {
		$owners[$id] = $owner;
	}

	return $owners[$id] ?? false;
}

function cacti_db_session_read(string $id) : string {
	db_execute_prepared('UPDATE IGNORE sessions
		SET access = ?
		WHERE id = ?',
		[time(), $id]);

	$row = db_fetch_row_prepared('SELECT data, user_id
		FROM sessions
		WHERE id = ?',
		[$id]);

	if (!is_array($row) || !isset($row['data'])) {
		cacti_db_session_owner($id, false);

		return '';
	}

	cacti_db_session_owner($id, (int) $row['user_id']);

	return (string) $row['data'];
}

function cacti_db_session_write(string $id, string $data) : bool {
	$access = time();

	cacti_db_session_check();

	if (!isset($_SESSION[SESS_USER_ID])) {
		session_decode($data);
	}

	if (isset($_SESSION[SESS_USER_ID])) {
		$user_id = $_SESSION[SESS_USER_ID];
	} else {
		$user_id = 0;
	}

	$client_addr = get_client_addr();
	$user_agent  = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown';

	$owner = cacti_db_session_owner($id);

	if ($owner !== false) {
		// A row this request read is only updated, and only while it still
		// belongs to the same user.  If it has been deleted since, by a
		// sign-out elsewhere or a revocation, it must stay deleted, and a
		// row another request has stored under the id since is not ours.
		if ($user_id > 0 || $data !== '') {
			db_execute_prepared('UPDATE sessions
				SET data = ?,
				user_id = ?,
				access = ?,
				user_agent = ?,
				transactions = transactions + 1
				WHERE id = ?
				AND user_id = ?',
				[$data, $user_id, $access, $user_agent, $id, $owner]);

			cacti_db_session_owner($id, $user_id);
		}
	} elseif ($user_id > 0) {
		db_execute_prepared('INSERT INTO sessions
			(id, remote_addr, access, data, user_id, user_agent)
			VALUES (?, ?, ?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE
				data = VALUES(data),
				user_id = VALUES(user_id),
				access = VALUES(access),
				user_agent = VALUES(user_agent),
				transactions = transactions + 1',
			[$id, $client_addr, $access, $data, $user_id, $user_agent]);
	} elseif ($data !== '') {
		// Store a session that holds data before sign-in as well.  The sign-in
		// page keeps its CSRF token in the session, and the login POST is
		// refused if that token was never stored.  The row now exists before
		// sign-in, so both branches set user_id: the revocations that delete
		// a user's sessions by user_id must find it.
		db_execute_prepared('INSERT INTO sessions
			(id, remote_addr, access, data, user_agent)
			VALUES (?, ?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE
				data = VALUES(data),
				user_id = 0,
				access = VALUES(access),
				user_agent = VALUES(user_agent),
				transactions = transactions + 1',
			[$id, $client_addr, $access, $data, $user_agent]);
	}

	return true;
}

function cacti_db_session_destroy(string $id) : bool {
	db_execute_prepared('DELETE FROM sessions
		WHERE id = ?',
		[$id]);

	return true;
}

/**
 * cacti_db_session_clean - removes the sessions not accessed within the lifetime
 *
 * @param mixed $max The session lifetime in seconds, 4 hours when not numeric
 *
 * @return int|false The number of sessions removed, or false when the delete failed
 */
function cacti_db_session_clean(mixed $max) : int|false {
	if (!is_numeric($max)) {
		$old = time() - 14400;
	} else {
		$old = time() - intval($max);
	}

	if (!db_execute_prepared('DELETE FROM sessions
		WHERE access < ?',
		[$old])) {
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
class Cacti_DB_Session_Handler implements SessionHandlerInterface, SessionIdInterface, SessionUpdateTimestampHandlerInterface {
	public function open(string $path, string $name): bool {
		return cacti_db_session_open($path, $name);
	}

	public function close(): bool {
		return cacti_db_session_close();
	}

	public function read(string $id): string|false {
		return cacti_db_session_read($id);
	}

	public function write(string $id, string $data): bool {
		return cacti_db_session_write($id, $data);
	}

	public function destroy(string $id): bool {
		return cacti_db_session_destroy($id);
	}

	public function gc(int $max_lifetime): int|false {
		return cacti_db_session_clean($max_lifetime);
	}

	/**
	 * create_sid - makes a new session id with the configured session settings
	 * (required from PHP 9.0).
	 */
	public function create_sid(): string {
		$id = session_create_id();

		// session_create_id() returns false when it cannot make an id
		if ($id === false) {
			$id = bin2hex(random_bytes(16));
		}

		return $id;
	}

	/**
	 * validateId - used by session.use_strict_mode: an id is valid only when
	 * the sessions table holds it (required from PHP 9.0).
	 */
	public function validateId(string $id): bool {
		return db_fetch_cell_prepared('SELECT id
			FROM sessions
			WHERE id = ?',
			[$id]) !== false;
	}

	/**
	 * updateTimestamp - called instead of write() when the session data did
	 * not change; keeps the access time and the transaction count as write()
	 * does.
	 */
	public function updateTimestamp(string $id, string $data): bool {
		db_execute_prepared('UPDATE sessions
			SET access = ?, transactions = transactions + 1
			WHERE id = ?',
			[time(), $id]);

		return true;
	}
}

// register database session handling
session_set_save_handler(new Cacti_DB_Session_Handler(), false);

register_shutdown_function('session_write_close');
