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

if (PHP_SAPI !== 'cli') {
	exit(1);
}

// One loopback listener per test. A port assigned by the OS avoids sharing state across runs.
$mode    = $argv[1];
$context = stream_context_create();

if (isset($argv[2])) {
	stream_context_set_option($context, 'ssl', 'local_cert', $argv[2]);
}

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $reason, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
print substr(strrchr(stream_socket_get_name($server, false), ':'), 1) . "\n";
$client = stream_socket_accept($server, 5);

if (!$client) {
	exit(2);
}

stream_set_timeout($client, 5);
$sender     = '';
$recipients = [];
$messages   = [];
$tls        = false;
$auth       = '';

if ($mode === 'ssl') {
	$tls = stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
}

fwrite($client, "220 localhost ready\r\n");

while (($line = fgets($client)) !== false) {
	$command = trim($line);

	if (str_starts_with($command, 'EHLO ')) {
		fwrite($client, "250-localhost\r\n");

		if ($mode === 'tls' && !$tls) {
			fwrite($client, "250-STARTTLS\r\n");
		}

		fwrite($client, "250 AUTH PLAIN XOAUTH2\r\n");
	} elseif ($command === 'STARTTLS') {
		fwrite($client, "220 Continue\r\n");
		$tls = stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
	} elseif (str_starts_with($command, 'AUTH ')) {
		$parts = explode(' ', $command);
		$auth  = $parts[1];

		// Never record the credentials, even in a test transcript.
		if (!isset($parts[2])) {
			fwrite($client, "334 \r\n");
			fgets($client);
		}

		fwrite($client, "235 OK\r\n");
	} elseif (str_starts_with($command, 'MAIL FROM:')) {
		$sender = trim(substr($command, 10), '<>');
		fwrite($client, "250 OK\r\n");
	} elseif (str_starts_with($command, 'RCPT TO:')) {
		$recipients[] = trim(substr($command, 8), '<>');
		fwrite($client, $mode === 'refuse' && count($recipients) === 2 ? "550 Rejected\r\n" : "250 OK\r\n");
	} elseif ($command === 'DATA') {
		fwrite($client, "354 Continue\r\n");
		$body = '';

		while (($line = fgets($client)) !== false && $line !== ".\r\n") {
			$body .= str_starts_with($line, '..') ? substr($line, 1) : $line;
		}

		if ($line === false) {
			break;
		}

		$messages[] = $body;

		if ($mode === 'disconnect') {
			break;
		}

		if ($mode === 'timeout') {
			fgets($client);

			break;
		}

		fwrite($client, $mode === 'reject' ? "554 Rejected\r\n" : "250 Accepted\r\n");
	} elseif ($command === 'QUIT') {
		fwrite($client, "221 Goodbye\r\n");

		break;
	} else {
		fwrite($client, "250 OK\r\n");
	}
}

fclose($client);
fclose($server);
print json_encode(compact('sender', 'recipients', 'messages', 'tls', 'auth'), JSON_THROW_ON_ERROR);
