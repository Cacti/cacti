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
 * Runs the include/auth.php block that ends a guest session on a page the
 * guest may not use, against a real PHP session, and prints whether the
 * browser's session id survived it.
 *
 * Argument 1 is the save handler: 'files' (the default of a Cacti install) or
 * 'user', a SessionHandlerInterface handler with no validateId(), as the
 * database handler of include/session.php is. A session id the store does not
 * hold reads as an empty session in both.
 */

namespace CactiGuestSessionRestartProbe;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

foreach (['cacti_session_start', 'cacti_session_regenerate', 'cacti_session_destroy'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', $function, __NAMESPACE__);
}

final class MemoryHandler implements \SessionHandlerInterface {
	public static array $rows = [];

	public function open($path, $name) : bool {
		return true;
	}

	public function close() : bool {
		return true;
	}

	public function read($id) : string|false {
		return self::$rows[$id] ?? '';
	}

	public function write($id, $data) : bool {
		self::$rows[$id] = $data;

		return true;
	}

	public function destroy($id) : bool {
		unset(self::$rows[$id]);

		return true;
	}

	public function gc($max_lifetime) : int|false {
		return 0;
	}
}

const GUEST = 3;

function get_guest_account() {
	return GUEST;
}

function kill_session_var($name) {
	unset($_SESSION[$name]);
}

function cacti_log(...$args) {
}

function cacti_debug_backtrace(...$args) {
	return '';
}

$handler = $argv[1] ?? 'files';

ini_set('session.use_strict_mode', '1');
ini_set('session.use_cookies', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.save_path', sys_get_temp_dir());

if ($handler === 'user') {
	session_set_save_handler(new MemoryHandler(), false);
}

$GLOBALS['config'] = [
	'cacti_session_name' => 'Cacti',
	'cookie_options'     => ['use_strict_mode' => true],
];

/* a guest signed in on an earlier request */
session_name('Cacti');
session_start();
$_SESSION['sess_user_id'] = GUEST;
$guest_id                 = session_id();
session_write_close();

/* this request: the browser sends that id back */
$_COOKIE['Cacti'] = $guest_id;
session_start();

$resumed = ($_SESSION['sess_user_id'] ?? null) === GUEST && session_id() === $guest_id;

/* the guest asks for a page that is not a guest page */
\cacti_fixture_source_block(
	dirname(__DIR__, 3) . '/include/auth.php',
	__NAMESPACE__,
	'~\n\t(if \(!isset\(\$guest_account\) && isset\(\$_SESSION\[\'sess_user_id\'\]\)\) \{.*?\n\t\})~s'
);

$after = session_id();

/* the old id must not open a session any more */
session_write_close();
$_COOKIE['Cacti'] = $guest_id;
session_start();
$reopened = session_id();

print json_encode([
	'resumed'        => $resumed,
	'active'         => session_status() === PHP_SESSION_ACTIVE,
	'signed_out'     => !isset($_SESSION['sess_user_id']),
	'id_changed'     => $after !== '' && $after !== $guest_id,
	'old_id_reused'  => $reopened === $guest_id,
]);
