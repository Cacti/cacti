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
 * When the template account a new user is copied from does not exist, the
 * login fails. Under Web Basic Authentication there is no sign-in form to show
 * the error, so the error page is shown instead.
 */

namespace TemplateUserMissingTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'auth_login_create_user_from_template', __NAMESPACE__);

final class ErrorPageShown extends \RuntimeException {
}

function read_config_option(string $name) : string {
	return ['auth_method' => $GLOBALS['template_missing_method'], 'user_template' => '9'][$name] ?? '';
}

function get_template_account(string $username) : int {
	return 9;
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return [];
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP') : void {
}

function __(string $text, mixed ...$args) : string {
	return vsprintf($text, $args);
}

function auth_display_custom_error_message(string $message) : void {
	throw new ErrorPageShown($message);
}

function template_missing_login(string $method) : array {
	global $error, $error_msg;

	$GLOBALS['template_missing_method'] = $method;

	$error    = false;
	$warnings = [];

	set_error_handler(function (int $severity, string $message) use (&$warnings) : bool {
		$warnings[] = $message;

		return true;
	});

	try {
		$user = auth_login_create_user_from_template('newuser', 2);
	} catch (ErrorPageShown $e) {
		$user = 'error page: ' . $e->getMessage();
	} finally {
		restore_error_handler();
	}

	return [$user, $error, $warnings];
}

test('a missing template account shows the error page under Web Basic Authentication', function () : void {
	expect(template_missing_login('2'))->toBe(['error page: Access Denied!  Template user id 9 does not exist.  Please contact your Administrator.', true, []]);
});

test('a missing template account fails the sign-in form under other methods', function () : void {
	expect(template_missing_login('1'))->toBe([[], true, []]);
});
