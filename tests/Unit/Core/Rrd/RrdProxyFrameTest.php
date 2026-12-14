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

require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';
require_once CACTI_PATH_LIBRARY . '/rrd.php';

function rrd_proxy_frame(int $max_size, string ...$writes) : string|false {
	socket_create_pair(AF_UNIX, SOCK_DGRAM, 0, $pair);

	// a datagram is one read, so each write arrives on its own
	foreach ($writes as $write) {
		socket_write($pair[0], $write);
	}

	rrdtool_proxy_set_timeouts($pair[1], 1);

	return rrdtool_proxy_read_frame($pair[1], "_EOT_\r\n", $max_size);
}

test('a frame of the largest allowed size may have a split terminator', function (): void {
	expect(rrd_proxy_frame(10, '0123456789_E', "OT_\r\n"))->toBe('0123456789');
});

test('a frame over the size limit is refused', function (): void {
	expect(rrd_proxy_frame(10, '0123456789A_E', "OT_\r\n"))->toBeFalse()
		->and(rrd_proxy_frame(10, '01234567890123456'))->toBeFalse();
});
