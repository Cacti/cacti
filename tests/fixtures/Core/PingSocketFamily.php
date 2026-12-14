<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Test\PingSocketFamily;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

/*
 * Runs Net_Ping's TCP and UDP checks from lib/ping.php against IPv4 and IPv6
 * addresses and prints the number of passed cases. The class is loaded
 * unchanged into this namespace, where defined() reports AF_INET6 missing as
 * it is on a PHP built without IPv6 support; every other constant and
 * function resolves to the real global one.
 */
$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/include/global_constants.php';
require $root . '/tests/Helpers/SourceSlice.php';

function defined(string $name) : bool {
	return $name !== 'AF_INET6' && \defined($name);
}

function __(string $text, mixed ...$args) : string {
	return $args ? vsprintf($text, $args) : $text;
}

function cacti_log(string $message, mixed ...$details) : void {
}

function cacti_gethostbyname(string $name) : string {
	return $name;
}

function cacti_strtolower(string $text) : string {
	return strtolower($text);
}

\cacti_fixture_source_function($root . '/lib/functions.php', 'is_ipaddress', __NAMESPACE__);
// The class declares its socket property with the global type name unqualified.
class_alias(\Socket::class, __NAMESPACE__ . '\\Socket');

require \cacti_fixture_source_region($root . '/lib/ping.php', '/^(class Net_Ping \{.*^\})/ms', __NAMESPACE__);

$passed = 0;
$failed = [];

function check(bool $condition, string $message) : void {
	if ($condition) {
		$GLOBALS['passed']++;
	} else {
		$GLOBALS['failed'][] = $message;
	}
}

function ping(string $address, string $method, int $port) : array {
	$ping            = new Net_Ping();
	$ping->host      = ['hostname' => $address];
	$ping->timeout   = 1000;
	$ping->retries   = 1;
	$ping->port      = $port;
	$ping->ping_type = $method === 'tcp' ? PING_TCP : PING_UDP;
	$ping->precision = 2;

	$result = $method === 'tcp' ? $ping->ping_tcp() : $ping->ping_udp();

	return [$ping, $result];
}

// The current error handler, read without changing it.
function error_handler() : mixed {
	$handler = set_error_handler(null);
	set_error_handler($handler);

	return $handler;
}

$listener = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
socket_set_option($listener, SOL_SOCKET, SO_REUSEADDR, 1);
socket_bind($listener, '127.0.0.1', 0);
socket_listen($listener);
socket_getsockname($listener, $bound, $port);

try {
	foreach (['tcp', 'udp'] as $method) {
		$handler = error_handler();

		// Without IPv6 support an IPv6 address is reported down, not attempted.
		[$ping, $result] = ping('::1', $method, $port);
		check($result === false, $method . ' to IPv6 without IPv6 support fails');
		check($ping->ping_status === 'down', $method . ' to IPv6 without IPv6 support is down');
		check($ping->ping_response === 'IPv6 support seems to be missing!', $method . ' to IPv6 says why: ' . $ping->ping_response);
		check(error_handler() === $handler, $method . ' to IPv6 restores the error handler');
	}

	// An IPv4 address still opens an IPv4 socket and connects to the listener.
	[$ping, $result] = ping('127.0.0.1', 'tcp', $port);
	check($result === true && $ping->ping_status !== 'down', 'tcp to IPv4 answers: ' . $ping->ping_response);
} finally {
	socket_close($listener);
}

print json_encode(['passed' => $passed, 'failed' => $failed], JSON_THROW_ON_ERROR) . "\n";
