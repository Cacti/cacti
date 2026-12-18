<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Stand-ins, in the namespace the poller.php functions of tests/fixtures/Core/Poller/PollerRunLock.php
 * run in, for the answers of a host where a live stand-in cannot be signalled: a process of
 * another account (EPERM), one that ends just before its signal (ESRCH), or no posix extension.
 * Every other pid gets the real answer. */

namespace PollerRunLockFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

function cacti_process_signalable($pid, $permission_denied_is_alive = true) {
	unset($GLOBALS['errno']);

	if (in_array((int) $pid, $GLOBALS['eperm'], true)) {
		$GLOBALS['errno'] = 1;

		return $permission_denied_is_alive;
	}

	/* alive at the first check, gone by the one that asks whether it may be signalled */
	if (in_array((int) $pid, $GLOBALS['ending'], true) && !$permission_denied_is_alive) {
		$GLOBALS['errno'] = 3;

		return false;
	}

	return \cacti_process_signalable($pid, $permission_denied_is_alive);
}

function cacti_process_kill($pid, $signal = 15, $environ = 'POLLER') {
	unset($GLOBALS['errno']);

	if (in_array((int) $pid, $GLOBALS['eperm'], true)) {
		$GLOBALS['errno'] = 1;

		return false;
	}

	if (in_array((int) $pid, $GLOBALS['esrch'], true)) {
		$GLOBALS['errno'] = 3;

		return false;
	}

	return \cacti_process_kill($pid, $signal, $environ);
}

function posix_get_last_error() {
	return $GLOBALS['errno'] ?? \posix_get_last_error();
}

function function_exists($name) {
	return !($GLOBALS['noposix'] && $name === 'posix_kill') && \function_exists($name);
}
