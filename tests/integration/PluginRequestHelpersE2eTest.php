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
 * Issue #9106: the plugin request helpers through a real Cacti. The test
 * plugin in tests/fixtures/plugins/reqprobe is installed with
 * cli/plugin_manage.php, Cacti is served by `php -S` against the configured
 * disposable database, and an administrator and a user who holds only the
 * plugin's view realm sign in through the login form.
 *
 * Requires CACTI_PLUGIN_REQUEST_E2E=1, an include/config.php for a database
 * seeded from cacti.sql, and no existing plugins/reqprobe directory.
 */

const REQPROBE_E2E_ENABLED = 'CACTI_PLUGIN_REQUEST_E2E';

function reqprobe_e2e_root() : string {
	return dirname(__DIR__, 2);
}

function reqprobe_e2e_db() : PDO {
	static $db = null;

	if ($db === null) {
		$settings = (static function () : array {
			include reqprobe_e2e_root() . '/include/config.php';

			return compact('database_hostname', 'database_default', 'database_username', 'database_password', 'database_port');
		})();

		$db = new PDO('mysql:host=' . $settings['database_hostname'] . ';port=' . $settings['database_port'] . ';dbname=' . $settings['database_default'],
			$settings['database_username'], $settings['database_password'], array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
	}

	return $db;
}

function reqprobe_e2e_run(array $command) : string {
	$process = proc_open($command, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, reqprobe_e2e_root());
	fclose($pipes[0]);
	$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	if (proc_close($process) !== 0) {
		throw new RuntimeException(implode(' ', $command) . ' failed: ' . $output);
	}

	return $output;
}

function reqprobe_e2e_copy(string $from, string $to) : void {
	mkdir($to);

	foreach (scandir($from) as $name) {
		if ($name !== '.' && $name !== '..') {
			copy($from . '/' . $name, $to . '/' . $name);
		}
	}
}

/**
 * Sends one request and returns the status, headers and body. Redirects are
 * not followed so a denial's Location can be checked.
 */
function reqprobe_e2e_request(string $user, string $path, ?array $post = null, array $headers = array()) : array {
	$state = &$GLOBALS['reqprobe_e2e'];
	$curl  = curl_init($state['base'] . $path);

	curl_setopt_array($curl, array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HEADER         => true,
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_COOKIEFILE     => $state['jar'][$user],
		CURLOPT_COOKIEJAR      => $state['jar'][$user],
		CURLOPT_HTTPHEADER     => $headers,
		CURLOPT_TIMEOUT        => 30
	));

	if ($post !== null) {
		curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));
	}

	$response = (string) curl_exec($curl);
	$status   = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
	$size     = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
	curl_close($curl);

	return array('status' => $status, 'headers' => substr($response, 0, $size), 'body' => substr($response, $size));
}

function reqprobe_e2e_token(string $body) : string {
	if (!preg_match('/name=["\']__csrf_magic["\'] value=["\']([^"\']+)["\']/', $body, $match)) {
		throw new RuntimeException('No CSRF token in the page');
	}

	return $match[1];
}

function reqprobe_e2e_login(string $user, string $password) : void {
	$GLOBALS['reqprobe_e2e']['jar'][$user] = tempnam(sys_get_temp_dir(), 'reqprobe-jar-');

	$form  = reqprobe_e2e_request($user, 'index.php');
	$login = reqprobe_e2e_request($user, 'index.php', array(
		'__csrf_magic'   => reqprobe_e2e_token($form['body']),
		'action'         => 'login',
		'login_username' => $user,
		'login_password' => $password
	));

	if ($login['status'] !== 302) {
		throw new RuntimeException($user . ' could not sign in: ' . $login['status']);
	}
}

function reqprobe_e2e_header(array $response, string $name) : string {
	return preg_match('/^' . preg_quote($name, '/') . ':\s*(.*?)\r?$/mi', $response['headers'], $match) ? $match[1] : '';
}

beforeAll(function () {
	if (getenv(REQPROBE_E2E_ENABLED) !== '1') {
		return;
	}

	$root   = reqprobe_e2e_root();
	$plugin = $root . '/plugins/reqprobe';

	if (file_exists($plugin)) {
		throw new RuntimeException('Refusing to overwrite an existing plugins/reqprobe directory');
	}

	reqprobe_e2e_copy($root . '/tests/fixtures/plugins/reqprobe', $plugin);
	reqprobe_e2e_run(array(PHP_BINARY, 'cli/plugin_manage.php', '--plugin=reqprobe', '--install', '--enable'));

	$db     = reqprobe_e2e_db();
	$realms = $db->query("SELECT file, id + 100 AS realm_id FROM plugin_realms WHERE plugin = 'reqprobe'")->fetchAll(PDO::FETCH_KEY_PAIR);
	$users  = array('admin' => bin2hex(random_bytes(12)), 'reqviewer' => bin2hex(random_bytes(12)));

	$db->prepare("UPDATE user_auth SET password = ?, must_change_password = '', password_change = '', enabled = 'on' WHERE username = 'admin'")
		->execute(array(password_hash($users['admin'], PASSWORD_DEFAULT)));
	$db->exec("DELETE FROM user_auth WHERE username = 'reqviewer'");
	$db->prepare("INSERT INTO user_auth (username, password, realm, full_name, must_change_password, password_change, enabled)
		VALUES ('reqviewer', ?, 0, 'Request probe viewer', '', '', 'on')")
		->execute(array(password_hash($users['reqviewer'], PASSWORD_DEFAULT)));

	$ids   = $db->query("SELECT username, id FROM user_auth WHERE username IN ('admin', 'reqviewer')")->fetchAll(PDO::FETCH_KEY_PAIR);
	$grant = $db->prepare('REPLACE INTO user_auth_realm (user_id, realm_id) VALUES (?, ?)');
	$grant->execute(array($ids['admin'], $realms['reqprobe.php']));
	$grant->execute(array($ids['admin'], $realms['reqprobe_manage.php']));
	$grant->execute(array($ids['reqviewer'], $realms['reqprobe.php']));

	$socket = stream_socket_server('tcp://127.0.0.1:0');
	$port   = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
	fclose($socket);

	$server = proc_open(array(PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root),
		array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes, $root);

	$GLOBALS['reqprobe_e2e'] = array('base' => 'http://127.0.0.1:' . $port . '/', 'server' => $server, 'plugin' => $plugin, 'jar' => array());

	for ($attempt = 0; $attempt < 100 && @fsockopen('127.0.0.1', $port) === false; $attempt++) {
		usleep(50000);
	}

	foreach ($users as $user => $password) {
		reqprobe_e2e_login($user, $password);
	}
});

afterAll(function () {
	$state = $GLOBALS['reqprobe_e2e'] ?? null;

	if ($state === null) {
		return;
	}

	proc_terminate($state['server']);
	proc_close($state['server']);

	foreach ($state['jar'] as $jar) {
		unlink($jar);
	}

	reqprobe_e2e_run(array(PHP_BINARY, 'cli/plugin_manage.php', '--plugin=reqprobe', '--uninstall'));

	foreach (glob($state['plugin'] . '/*') as $file) {
		unlink($file);
	}

	rmdir($state['plugin']);
});

describe('plugin request helpers over HTTP', function () {
	beforeEach(function () {
		if (getenv(REQPROBE_E2E_ENABLED) !== '1') {
			$this->markTestSkipped('Requires the disposable database described in the file header.');
		}
	});

	test('both users open the page registered in the view realm', function (string $user) {
		$response = reqprobe_e2e_request($user, 'plugins/reqprobe/reqprobe.php');

		expect($response['status'])->toBe(200)
			->and($response['body'])->toContain('VIEW-OK');
	})->with(array('admin', 'reqviewer'));

	test('api_plugin_require_realm() lets the administrator manage by file name and by realm id', function (string $action) {
		$response = reqprobe_e2e_request('admin', 'plugins/reqprobe/reqprobe.php?action=' . $action);

		expect($response['status'])->toBe(200)
			->and($response['body'])->toBe('MANAGE-OK');
	})->with(array('manage', 'manage_id'));

	test('api_plugin_require_realm() sends a user without the manage realm to the permission denied page', function (string $action) {
		$response = reqprobe_e2e_request('reqviewer', 'plugins/reqprobe/reqprobe.php?action=' . $action);

		expect($response['status'])->toBe(302)
			->and(reqprobe_e2e_header($response, 'Location'))->toBe('/permission_denied.php')
			->and($response['body'])->not->toContain('MANAGE-OK');

		$denied = reqprobe_e2e_request('reqviewer', 'permission_denied.php');

		expect($denied['body'])->toContain('Permission Denied');
	})->with(array('manage', 'manage_id'));

	test('api_plugin_require_realm() answers an Ajax request without the realm with 401', function () {
		$response = reqprobe_e2e_request('reqviewer', 'plugins/reqprobe/reqprobe.php?action=manage', null, array('X-Requested-With: XMLHttpRequest'));

		expect($response['status'])->toBe(401)
			->and($response['body'])->toContain('You are not permitted to access this section of Cacti.')
			->and($response['body'])->not->toContain('MANAGE-OK');
	});

	test('api_plugin_require_realm() refuses a realm the plugin did not register, even to the administrator', function () {
		$response = reqprobe_e2e_request('admin', 'plugins/reqprobe/reqprobe.php?action=unregistered');

		expect($response['status'])->toBe(302)
			->and(reqprobe_e2e_header($response, 'Location'))->toBe('/permission_denied.php')
			->and($response['body'])->not->toContain('UNREGISTERED-OK');
	});

	test('a POST-only action refuses GET with 405 and runs for a CSRF-checked POST', function (string $user) {
		$get = reqprobe_e2e_request($user, 'plugins/reqprobe/reqprobe.php?action=save');

		expect($get['status'])->toBe(405)
			->and(reqprobe_e2e_header($get, 'Allow'))->toBe('POST')
			->and($get['body'])->not->toContain('SAVED');

		$form = reqprobe_e2e_request($user, 'plugins/reqprobe/reqprobe.php');
		$post = reqprobe_e2e_request($user, 'plugins/reqprobe/reqprobe.php', array('__csrf_magic' => reqprobe_e2e_token($form['body']), 'action' => 'save'));

		expect($post['status'])->toBe(200)
			->and($post['body'])->toBe('SAVED');
	})->with(array('admin', 'reqviewer'));

	test('is_post_request() tells a POST from a GET', function () {
		$form = reqprobe_e2e_request('admin', 'plugins/reqprobe/reqprobe.php');

		expect(reqprobe_e2e_request('admin', 'plugins/reqprobe/reqprobe.php?action=method')['body'])->toBe('METHOD-OTHER')
			->and(reqprobe_e2e_request('admin', 'plugins/reqprobe/reqprobe.php', array('__csrf_magic' => reqprobe_e2e_token($form['body']), 'action' => 'method'))['body'])->toBe('METHOD-POST');
	});

	test('a page that passes its columns sorts by a listed column on the first request and falls back to its default otherwise', function () {
		$page = 'plugins/reqprobe/reqprobe.php?action=sort';

		expect(reqprobe_e2e_request('reqviewer', $page . '&sort_column=description&sort_direction=DESC')['body'])->toBe('ORDER[ORDER BY `description` DESC]')
			->and(reqprobe_e2e_request('reqviewer', $page)['body'])->toBe('ORDER[ORDER BY `description` DESC]')
			->and(reqprobe_e2e_request('reqviewer', $page . '&sort_column=password&sort_direction=DESC')['body'])->toBe('ORDER[ORDER BY `description` DESC, `name` ASC]')
			->and(reqprobe_e2e_request('reqviewer', $page . '&sort_column=name&reset=1')['body'])->toBe('ORDER[ORDER BY `name` ASC]');
	});
});
