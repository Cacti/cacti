<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

declare(strict_types = 1);

if (PHP_SAPI !== 'cli') {
	exit(1);
}

// A single connection must carry the handshake, two reads and the disconnect.
// An optional first argument delays each read reply by that many milliseconds.
$delay  = (int) ($argv[1] ?? 0);
$server = stream_socket_server('tcp://127.0.0.1:0');

if (!$server) {
	exit(1);
}

echo explode(':', stream_socket_get_name($server, false))[1], "\n";
flush();

$public = base64_decode(trim(fgets(STDIN)), true);
$reply  = base64_decode(trim(fgets(STDIN)), true);
$client = stream_socket_accept($server, 8);
fclose($server);

if (!$client) {
	exit(1);
}

stream_set_timeout($client, 4);
$end = "_EOT_\r\n";

foreach ([$public, $reply, $reply, null] as $index => $response) {
	do {
		$line = fgets($client, 65536);

		if ($line === false) {
			exit(1);
		}
	} while (!str_ends_with($line, $end));

	if ($response !== null) {
		if ($index > 0 && $delay > 0) {
			usleep($delay * 1000);
		}

		fwrite($client, $response . $end);
	}
}

fclose($client);
