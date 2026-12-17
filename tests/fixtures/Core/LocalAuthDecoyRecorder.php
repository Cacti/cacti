<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Auth;

/*
 * LocalAuthLoginProvider calls these functions unqualified from the Cacti\Auth
 * namespace, so these definitions take precedence over the global ones for the
 * provider only. They record the hash each verification used and then run the
 * production functions sliced from lib/auth.php.
 */
function cacti_password_verify_login(string $password, string $hash) : bool {
	$GLOBALS['verified'][] = $hash;

	return \cacti_password_verify_login($password, $hash);
}

function cacti_password_matching_form(string $password, string $hash) : ?string {
	$GLOBALS['verified'][] = $hash;

	return \cacti_password_matching_form($password, $hash);
}
