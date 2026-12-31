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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

/**
 * Session handler that stores nothing. API calls authenticate with a key on
 * every request, so they must never create a Cacti session or cookie.
 */
final class Api_Null_Session implements SessionHandlerInterface {
	/**
	 * Open the session store.
	 *
	 * @param string $path Save path (unused).
	 * @param string $name Session name (unused).
	 *
	 * @return bool
	 */
	public function open(string $path, string $name) : bool {
		return true;
	}

	/**
	 * Close the session store.
	 *
	 * @return bool
	 */
	public function close() : bool {
		return true;
	}

	/**
	 * Read a session; there is never any data.
	 *
	 * @param string $id Session id (unused).
	 *
	 * @return string
	 */
	public function read(string $id) : string {
		return '';
	}

	/**
	 * Write a session; the data is discarded.
	 *
	 * @param string $id   Session id (unused).
	 * @param string $data Session data (unused).
	 *
	 * @return bool
	 */
	public function write(string $id, string $data) : bool {
		return true;
	}

	/**
	 * Destroy a session.
	 *
	 * @param string $id Session id (unused).
	 *
	 * @return bool
	 */
	public function destroy(string $id) : bool {
		return true;
	}

	/**
	 * Garbage collection; nothing is stored, so nothing is removed.
	 *
	 * @param int $max_lifetime Maximum lifetime (unused).
	 *
	 * @return int Number of sessions removed.
	 */
	public function gc(int $max_lifetime) : int {
		return 0;
	}
}

ini_set('session.use_cookies', '0');
ini_set('session.use_trans_sid', '0');
ini_set('session.gc_probability', '0');
session_cache_limiter('');
session_set_save_handler(new Api_Null_Session(), true);
