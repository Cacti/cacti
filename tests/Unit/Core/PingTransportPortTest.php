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

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/lib/ping.php';

test('a transport prefixed target leaves only the address to ping', function (string $target, string $address) {
	expect((new Net_Ping())->strip_ip_address($target))->toBe($address);
})->with([
	'tcp with a port'          => ['tcp:192.0.2.1:1161', '192.0.2.1'],
	'udp with a port'          => ['udp:router.example.net:161', 'router.example.net'],
	'upper case with a port'   => ['UDP:192.0.2.1:161', '192.0.2.1'],
	'tcp6 with a port'         => ['tcp6:[2001:db8::1]:161', '2001:db8::1'],
	'udp6 without brackets'    => ['udp6:2001:db8::1', '2001:db8::1'],
	'udp without a port'       => ['udp:192.0.2.1', '192.0.2.1'],
	'no prefix'                => ['192.0.2.1', '192.0.2.1'],
	'a bracketed address'      => ['[2001:db8::1]:161', '2001:db8::1'],
]);
