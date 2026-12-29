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
 * include/auth.php decides from the page name whether a request needs a login
 * and which realm it needs. Both must follow the file that ran, not a trailing
 * name in SCRIPT_NAME. Each case runs the real include/auth.php in its own
 * process against an in-memory database.
 */

/**
 * @param array<string, mixed> $scenario
 *
 * @return string What the page printed.
 */
function executed_page_auth_output(string $file, string $script_name, array $scenario = []) : string {
	$root     = dirname(__DIR__, 4);
	$scenario = $scenario + [
		'root'            => $root,
		'script_filename' => $root . '/' . $file,
		'script_name'     => $script_name,
		'monitor_status'  => 1,
	];

	$process = proc_open(
		[PHP_BINARY, $root . '/tests/fixtures/Core/DisabledPluginAuthProbe.php', base64_encode(json_encode($scenario, JSON_THROW_ON_ERROR))],
		[['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
		$pipes,
		$root
	);

	expect($process)->toBeResource();

	fclose($pipes[0]);
	$output = (string) stream_get_contents($pipes[1]);
	$errors = (string) stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($process))->toBe(0, $errors);

	return $output;
}

const EXECUTED_PAGE_NO_LOGIN = ['logout.php', 'auth_changepassword.php', 'auth_resetpassword.php', 'login_sso.php'];

test('a signed-out request for a protected page is asked to log in', function (string $file) : void {
	$output = executed_page_auth_output($file, '/cacti/' . $file, ['signed_out' => true, 'auth_text' => true]);

	expect($output)->toContain('You must be logged in to access this area of Cacti.')
		->and($output)->not->toContain('PROBE_ALLOWED_REACHED');
})->with(['settings.php', 'plugins/monitor/monitor.php']);

test('a trailing name does not exempt a protected page from login', function (string $file, string $name) : void {
	$output = executed_page_auth_output($file, '/cacti/' . $file . '/' . $name, ['signed_out' => true, 'auth_text' => true]);

	expect($output)->toContain('You must be logged in to access this area of Cacti.')
		->and($output)->not->toContain('PROBE_ALLOWED_REACHED');
})->with(['settings.php', 'plugins/monitor/monitor.php'])->with(EXECUTED_PAGE_NO_LOGIN);

test('the pages that need no login stay exempt', function (string $page) : void {
	$output = executed_page_auth_output($page, '/cacti/' . $page, ['signed_out' => true, 'auth_text' => true]);

	expect($output)->toBe('PROBE_ALLOWED_REACHED');
})->with(EXECUTED_PAGE_NO_LOGIN);

test('the realm of the executed page is required', function (string $trailing) : void {
	$output = executed_page_auth_output('settings.php', '/cacti/settings.php' . $trailing, ['deny_user' => true]);

	expect($output)->toContain('You are not permitted to access this section of Cacti.')
		->and($output)->not->toContain('PROBE_ALLOWED_REACHED');
})->with([
	'no trailing name'              => [''],
	'name of a page the user has'   => ['/index.php'],
	'name of a page with no realm'  => ['/about.php'],
]);

test('a user with the realm of the executed page is let in', function (string $file, string $script_name) : void {
	expect(executed_page_auth_output($file, $script_name))->toBe('PROBE_ALLOWED_REACHED');
})->with([
	'core page'                      => ['settings.php', '/cacti/settings.php'],
	'core page with trailing name'   => ['settings.php', '/cacti/settings.php/extra.php'],
	'plugin page'                    => ['plugins/monitor/monitor.php', '/cacti/plugins/monitor/monitor.php'],
]);
