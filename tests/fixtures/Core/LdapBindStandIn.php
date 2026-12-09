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
 * A stand-in LDAP server for sign-in tests. It accepts a simple bind with
 * the password given on the command line, answers every other bind with
 * invalidCredentials (49) and closes the connection on anything else, so a
 * test can tell a rejected password from an unreachable directory without a
 * real directory.
 *
 *   php LdapBindStandIn.php <port> [seconds] [accepted password]
 *
 * It listens on 127.0.0.1 only and exits after the given number of seconds.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$port    = (int) ($argv[1] ?? 0);
$seconds = (int) ($argv[2] ?? 600);
$accept  = (string) ($argv[3] ?? '');

if ($port <= 0) {
	fwrite(STDERR, "usage: LdapBindStandIn.php <port> [seconds] [accepted password]\n");
	exit(1);
}

$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);

if ($server === false) {
	fwrite(STDERR, "listen failed: $errstr\n");
	exit(1);
}

/* split a BER string into its [tag, value] elements */
function ldap_fixture_elements($data) {
	$elements = [];

	while (strlen($data) >= 2) {
		$tag = ord($data[0]);
		$len = ord($data[1]);
		$pos = 2;

		if ($len & 0x80) {
			$bytes = $len & 0x7f;
			$len   = 0;

			for ($i = 0; $i < $bytes; $i++) {
				$len = ($len << 8) | ord($data[$pos + $i]);
			}

			$pos += $bytes;
		}

		$elements[] = [$tag, (string) substr($data, $pos, $len)];
		$data       = (string) substr($data, $pos + $len);
	}

	return $elements;
}

/* read one BER element: returns [tag, value] or null when the peer is gone */
function ldap_fixture_read($conn) {
	$tag = fread($conn, 1);

	if ($tag === false || $tag === '') {
		return null;
	}

	$len = ord(fread($conn, 1));

	if ($len & 0x80) {
		$bytes = fread($conn, $len & 0x7f);
		$len   = 0;

		foreach (str_split($bytes) as $byte) {
			$len = ($len << 8) | ord($byte);
		}
	}

	$value = '';

	while (strlen($value) < $len) {
		$chunk = fread($conn, $len - strlen($value));

		if ($chunk === false || $chunk === '') {
			return null;
		}

		$value .= $chunk;
	}

	return [ord($tag), $value];
}

$deadline = time() + $seconds;

while (time() < $deadline) {
	$conn = @stream_socket_accept($server, 1);

	if ($conn === false) {
		continue;
	}

	stream_set_timeout($conn, 5);

	while (($message = ldap_fixture_read($conn)) !== null) {
		[$tag, $body] = $message;

		/* LDAPMessage: SEQUENCE { messageID INTEGER, protocolOp } */
		if ($tag !== 0x30 || strlen($body) < 3 || ord($body[0]) !== 0x02) {
			break;
		}

		$id_len   = ord($body[1]);
		$id       = substr($body, 0, 2 + $id_len);
		$elements = ldap_fixture_elements(substr($body, 2 + $id_len));

		/* BindRequest [APPLICATION 0] { version, name, simple [0] password } */
		if (!isset($elements[0]) || $elements[0][0] !== 0x60) {
			break;
		}

		$request  = ldap_fixture_elements($elements[0][1]);
		$password = (isset($request[2]) && $request[2][0] === 0x80) ? $request[2][1] : null;
		$result   = ($accept !== '' && $password === $accept) ? "\x00" : "\x31";

		/* BindResponse [APPLICATION 1] { resultCode, matchedDN "", diagnosticMessage "" } */
		$response = "\x61\x07\x0a\x01" . $result . "\x04\x00\x04\x00";
		$payload  = $id . $response;

		fwrite($conn, "\x30" . chr(strlen($payload)) . $payload);
	}

	fclose($conn);
}
