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

// Router for PHP's built-in server: reports the request it received.

if ($_SERVER['REQUEST_URI'] === '/redirect') {
	header('Location: /hello', true, 302);

	return;
}

// Streams the number of bytes asked for, without announcing a length.
if (str_starts_with($_SERVER['REQUEST_URI'], '/large?bytes=')) {
	$left = (int) substr($_SERVER['REQUEST_URI'], 13);

	while ($left > 0) {
		$chunk = min($left, 65536);
		print str_repeat('x', $chunk);
		flush();
		$left -= $chunk;
	}

	return;
}

header('Content-Type: application/json');
print json_encode([
	'host'       => $_SERVER['HTTP_HOST'] ?? '',
	'method'     => $_SERVER['REQUEST_METHOD'],
	'path'       => $_SERVER['REQUEST_URI'],
	'body'       => file_get_contents('php://input'),
	'agent'      => $_SERVER['HTTP_USER_AGENT'] ?? '',
	'proxy_auth' => $_SERVER['HTTP_PROXY_AUTHORIZATION'] ?? '',
], JSON_UNESCAPED_SLASHES);
