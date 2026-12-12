<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

/*
 * Runs Net_Ping's TCP and UDP checks from lib/ping.php against IPv6 addresses
 * with a zone index and prints the number of passed and skipped cases. An
 * address on an interface that does not exist is down; this host's own
 * link-local address, on its interface, answers. The reachable cases need a
 * link-local IPv6 address on a network interface and are skipped without one.
 */
$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/include/global_constants.php';
require $root . '/lib/ping.php';

function __(string $text, mixed ...$args) : string {
	return $args ? vsprintf($text, $args) : $text;
}

function cacti_log(string $message, mixed ...$details) : void {
}

function html_escape(mixed $text) : string {
	return htmlspecialchars((string) $text, ENT_QUOTES);
}

function cacti_gethostbyname(string $name) : string {
	return $name;
}

function cacti_strtolower(string $text) : string {
	return strtolower($text);
}

require $root . '/tests/Helpers/SourceSlice.php';
cacti_fixture_source_function($root . '/lib/functions.php', 'is_ipaddress', '');

$passed  = 0;
$skipped = 0;
$failed  = [];

function check(bool $condition, string $message) : void {
	if ($condition) {
		$GLOBALS['passed']++;
	} else {
		$GLOBALS['failed'][] = $message;
	}
}

// The link-local address and interface of the first non-loopback interface
// that has one, waiting for duplicate address detection to finish with it.
function local_link() : ?array {
	for ($attempt = 0; $attempt < 50; $attempt++) {
		$tentative = false;

		foreach (@file('/proc/net/if_inet6') ?: [] as $line) {
			$fields = preg_split('/\s+/', trim($line));

			if (count($fields) === 6 && $fields[5] !== 'lo' && str_starts_with($fields[0], 'fe80')) {
				// IFA_F_TENTATIVE
				if (hexdec($fields[4]) & 0x40) {
					$tentative = true;
				} else {
					return [inet_ntop(hex2bin($fields[0])), $fields[5]];
				}
			}
		}

		if (!$tentative) {
			return null;
		}
		usleep(100000);
	}

	return null;
}

function zoned_ping(string $address, string $method, int $port) : Net_Ping {
	$ping            = new Net_Ping();
	$ping->host      = ['hostname' => $address];
	$ping->timeout   = 1000;
	$ping->retries   = 1;
	$ping->port      = $port;
	$ping->ping_type = $method === 'tcp' ? PING_TCP : PING_UDP;
	$ping->precision = 2;

	$method === 'tcp' ? $ping->ping_tcp() : $ping->ping_udp();

	return $ping;
}

foreach (['tcp', 'udp'] as $method) {
	$ping = zoned_ping('fe80::dead%nosuchif0', $method, 33441);
	check($ping->ping_status === 'down', $method . ' on a missing interface: ' . $ping->ping_response);
}

$link = local_link();

if ($link === null) {
	$skipped = 2;
} else {
	$listener = socket_create(AF_INET6, SOCK_STREAM, SOL_TCP);
	socket_set_option($listener, SOL_SOCKET, SO_REUSEADDR, 1);
	socket_bind($listener, '::', 0);
	socket_listen($listener);
	socket_getsockname($listener, $bound, $port);
	$address = $link[0] . '%' . $link[1];

	try {
		$tcp = zoned_ping($address, 'tcp', $port);
		check($tcp->ping_status !== 'down', 'tcp on the local link: ' . $tcp->ping_response);
		// nothing listens on UDP, so the port unreachable reply is the answer
		$udp = zoned_ping($address, 'udp', $port);
		check($udp->ping_status !== 'down', 'udp on the local link: ' . $udp->ping_response);
	} finally {
		socket_close($listener);
	}
}

print json_encode(['passed' => $passed, 'skipped' => $skipped, 'failed' => $failed], JSON_THROW_ON_ERROR) . "\n";
