<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace Ipv6HelpersTest;

require_once dirname(__DIR__, 3) . '/lib/functions.php';

/**
 * Starts a DNS server on udp [::1]:53 that answers one PTR query with
 * host.example.com, and returns [process, stdout pipe, status line].
 */
function dns_server() : array {
	$code = <<<'PHP'
$server = @stream_socket_server('udp://[::1]:53', $errno, $errstr, STREAM_SERVER_BIND);
if ($server === false) { echo "unavailable\n"; exit; }
echo "ready\n";
$read = [$server]; $write = $except = null;
if (!stream_select($read, $write, $except, 5)) { exit; }
$query = stream_socket_recvfrom($server, 512, 0, $peer);
stream_socket_sendto($server, $query . "\xC0\x0C\0\x0C\0\1\0\0\x0E\x10\0\x12\4host\7example\3com\0", 0, $peer);
PHP;

	$process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

	return [$process, $pipes[1], trim((string) fgets($pipes[1]))];
}

test('cacti_format_ipv6_colon brackets an IPv6 literal with a zone index', function (): void {
	expect(cacti_format_ipv6_colon('fe80::1%eth0'))->toBe('[fe80::1%eth0]')
		->and(cacti_format_ipv6_colon('2001:db8::1'))->toBe('[2001:db8::1]')
		->and(cacti_format_ipv6_colon('[2001:db8::1]'))->toBe('[2001:db8::1]')
		->and(cacti_format_ipv6_colon('[fe80::1%eth0]'))->toBe('[fe80::1%eth0]')
		->and(cacti_format_ipv6_colon('192.0.2.1'))->toBe('192.0.2.1')
		->and(cacti_format_ipv6_colon('dns.example.com'))->toBe('dns.example.com')
		->and(cacti_format_ipv6_colon('host%eth0'))->toBe('host%eth0')
		->and(cacti_format_ipv6_colon('fe80::1%'))->toBe('fe80::1%')
		->and(cacti_format_ipv6_colon('::1%a b;c'))->toBe('::1%a b;c')
		->and(cacti_format_ipv6_colon('fe80::1%eth0]'))->toBe('fe80::1%eth0]');
});

test('get_dns_from_ip queries a DNS server given as an IPv6 address', function (): void {
	$dns = dns_server();

	try {
		if ($dns[2] !== 'ready') {
			// Known only after the DNS stand-in above tries to bind its port.
			$this->markTestSkipped('udp [::1]:53 cannot be bound by an unprivileged user here');
		}

		expect(get_dns_from_ip('192.0.2.10', '::1', 2000))->toBe('HOST.EXAMPLE.COM');
	} finally {
		fclose($dns[1]);
		proc_terminate($dns[0]);
		proc_close($dns[0]);
	}
});
