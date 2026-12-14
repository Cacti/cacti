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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/* Router for the PHP built-in server used by check_security_headers.sh only.
 *
 * The built-in server cannot terminate TLS or sit behind a proxy, so the
 * harness describes the connection with two request headers and this router
 * turns them into the server variables a real front end would set:
 *
 *   X-Cacti-Test-Https: on | empty  -> $_SERVER['HTTPS'] = 'on' | ''
 *   X-Cacti-Test-Peer:  <address>   -> $_SERVER['REMOTE_ADDR']
 *
 * Requests under /cacti/ are mapped onto the checkout so cookie paths match
 * the default $url_path, and only a fixed list of pages is served. Never use
 * this router outside the test harness. */

if (php_sapi_name() !== 'cli-server') {
	exit(1);
}

$cacti_test_path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if (strpos($cacti_test_path, '/cacti/') === 0) {
	$cacti_test_path = substr($cacti_test_path, strlen('/cacti'));
}

if ($cacti_test_path === '/') {
	$cacti_test_path = '/index.php';
}

/* Only the pages the harness requests may run. The request picks a key; the
 * file included is the fixed path stored under it. */
$cacti_test_root    = realpath(__DIR__ . '/../..');
$cacti_test_scripts = array(
	'/index.php'       => $cacti_test_root . '/index.php',
	'/graph_image.php' => $cacti_test_root . '/graph_image.php',
	'/graph_json.php'  => $cacti_test_root . '/graph_json.php',
	'/graph_xport.php' => $cacti_test_root . '/graph_xport.php',
	'/csp_report.php'  => $cacti_test_root . '/csp_report.php',
);

if (!isset($cacti_test_scripts[$cacti_test_path])) {
	http_response_code(404);
	exit;
}

$cacti_test_file = $cacti_test_scripts[$cacti_test_path];

if (isset($_SERVER['HTTP_X_CACTI_TEST_HTTPS'])) {
	$_SERVER['HTTPS'] = ($_SERVER['HTTP_X_CACTI_TEST_HTTPS'] === 'on' ? 'on' : '');
	unset($_SERVER['HTTP_X_CACTI_TEST_HTTPS']);
}

if (isset($_SERVER['HTTP_X_CACTI_TEST_PEER'])) {
	$_SERVER['REMOTE_ADDR'] = $_SERVER['HTTP_X_CACTI_TEST_PEER'];
	unset($_SERVER['HTTP_X_CACTI_TEST_PEER']);
}

$_SERVER['SCRIPT_FILENAME'] = $cacti_test_file;
$_SERVER['SCRIPT_NAME']     = '/cacti' . substr($cacti_test_file, strlen($cacti_test_root));
$_SERVER['PHP_SELF']        = $_SERVER['SCRIPT_NAME'];

chdir(dirname($cacti_test_file));

require $cacti_test_file;
