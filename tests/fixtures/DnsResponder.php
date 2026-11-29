<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

/* Answers one UDP query per argument on an ephemeral loopback port so that
 * get_dns_from_ip() can be driven without a real DNS server. Prints the bound
 * address first. Modes: 'ptr' answers HOST.EXAMPLE.COM, 'refused' sends a
 * bare REFUSED header that is shorter than the query. */
$server = stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);

if ($server === false) {
	fwrite(STDERR, "$errstr\n");
	exit(1);
}

print stream_socket_get_name($server, false) . "\n";
fflush(STDOUT);

foreach (array_slice($argv, 1) as $mode) {
	$read   = [$server];
	$write  = null;
	$except = null;

	if (!stream_select($read, $write, $except, 5)) {
		exit(1);
	}

	$query = stream_socket_recvfrom($server, 512, 0, $peer);

	if ($mode === 'ptr') {
		$reply = $query . "\xC0\x0C\0\x0C\0\1\0\0\x0E\x10\0\x12\4host\7example\3com\0";
	} else {
		$reply = substr($query, 0, 2) . "\x81\x05\0\0\0\0\0\0\0\0";
	}

	stream_socket_sendto($server, $reply, 0, $peer);
}
