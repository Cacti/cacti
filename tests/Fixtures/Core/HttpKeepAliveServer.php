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

// Answers every request on a connection and keeps it open, which PHP's built-in server does not do.
// Prints its address, serves clients one at a time, and ends when it is stopped or after 20 seconds.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$server = stream_socket_server('tcp://127.0.0.1:0');
$until  = time() + 20;

print stream_socket_get_name($server, false) . "\n";

while (time() < $until) {
	$client = @stream_socket_accept($server, 1);

	if ($client === false) {
		continue;
	}

	stream_set_timeout($client, 5);

	while (($line = fgets($client)) !== false) {
		if (rtrim($line) === '') {
			fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: keep-alive\r\n\r\nok");
		}
	}

	fclose($client);
}
