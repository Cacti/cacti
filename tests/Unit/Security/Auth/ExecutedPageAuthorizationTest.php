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
 * and which realm it needs. Both must follow the file that runs, also when
 * SCRIPT_NAME names another page. Each case runs the real include/auth.php in its own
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

test('login is required by the page that runs, whatever page SCRIPT_NAME names', function (string $file, string $named) : void {
	$output = executed_page_auth_output($file, '/cacti/' . $named, ['signed_out' => true, 'auth_text' => true]);

	expect($output)->toContain('You must be logged in to access this area of Cacti.')
		->and($output)->not->toContain('PROBE_ALLOWED_REACHED');
})->with(['settings.php', 'plugins/monitor/monitor.php'])->with(EXECUTED_PAGE_NO_LOGIN);

test('the pages that need no login stay exempt', function (string $page) : void {
	$output = executed_page_auth_output($page, '/cacti/' . $page, ['signed_out' => true, 'auth_text' => true]);

	expect($output)->toBe('PROBE_ALLOWED_REACHED');
})->with(EXECUTED_PAGE_NO_LOGIN);

test('the realm of the page that runs is required, whatever page SCRIPT_NAME names', function (string $named) : void {
	$output = executed_page_auth_output('settings.php', '/cacti/' . $named, ['deny_user' => true]);

	expect($output)->toContain('You are not permitted to access this section of Cacti.')
		->and($output)->not->toContain('PROBE_ALLOWED_REACHED');
})->with([
	'the same page'              => ['settings.php'],
	'a page the user may open'   => ['index.php'],
	'a page that needs no realm' => ['about.php'],
]);

test('a user with the realm of the page that runs is let in', function (string $file, string $named) : void {
	expect(executed_page_auth_output($file, '/cacti/' . $named))->toBe('PROBE_ALLOWED_REACHED');
})->with([
	'core page'                             => ['settings.php', 'settings.php'],
	'core page when another page is named'  => ['settings.php', 'unregistered.php'],
	'plugin page'                           => ['plugins/monitor/monitor.php', 'plugins/monitor/monitor.php'],
]);
