<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Net_Ping's TCP and UDP checks against IPv6 addresses with a zone index.
 * An address on an interface that does not exist is down; this host's own
 * link-local address, on its interface, answers. The reachable cases need a
 * link-local IPv6 address on a network interface and skip without one.
 */

/* the values include/global_constants.php gives them */
foreach (array('PING_ICMP' => 1, 'PING_UDP' => 2, 'PING_TCP' => 3, 'PING_TCP_CLOSED' => 5,
	'ECONNRESET' => 104, 'ECONNREFUSED' => 111, 'EHOSTUNREACH' => 113) as $ping_constant => $ping_value) {
	if (!defined($ping_constant)) {
		define($ping_constant, $ping_value);
	}
}

if (!function_exists('__')) {
	function __($text, ...$args) {
		return $args ? vsprintf($text, $args) : $text;
	}
}

if (!function_exists('cacti_log')) {
	function cacti_log($message, ...$details) {
	}
}

if (!function_exists('html_escape')) {
	function html_escape($text) {
		return htmlspecialchars((string) $text, ENT_QUOTES);
	}
}

if (!function_exists('cacti_gethostbyname')) {
	function cacti_gethostbyname($name) {
		return $name;
	}
}

require_once dirname(__DIR__, 3) . '/lib/ping.php';

/* the link-local address and interface of the first non-loopback interface
   that has one, waiting for duplicate address detection to finish with it */
function zoned_ping_local_link() : ?array {
	for ($attempt = 0; $attempt < 50; $attempt++) {
		$tentative = false;

		foreach (@file('/proc/net/if_inet6') ?: array() as $line) {
			$fields = preg_split('/\s+/', trim($line));

			if (count($fields) == 6 && $fields[5] != 'lo' && strpos($fields[0], 'fe80') === 0) {
				/* IFA_F_TENTATIVE */
				if (hexdec($fields[4]) & 0x40) {
					$tentative = true;
				} else {
					return array(inet_ntop(hex2bin($fields[0])), $fields[5]);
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
	$ping = new Net_Ping();
	$ping->host      = array('hostname' => $address);
	$ping->timeout   = 1000;
	$ping->retries   = 1;
	$ping->port      = $port;
	$ping->ping_type = $method == 'tcp' ? PING_TCP : PING_UDP;
	$ping->precision = 2;

	$method == 'tcp' ? $ping->ping_tcp() : $ping->ping_udp();

	return $ping;
}

test('an address on an interface that does not exist is down', function () {
	foreach (array('tcp', 'udp') as $method) {
		$ping = zoned_ping('fe80::dead%nosuchif0', $method, 33441);

		expect($ping->ping_status)->toBe('down', $method . ': ' . $ping->ping_response);
	}
});

test('this host answers on its own zoned link-local address', function () {
	$link = zoned_ping_local_link();

	if ($link === null) {
		$this->markTestSkipped('no link-local IPv6 address on a network interface');
	}

	$listener = socket_create(AF_INET6, SOCK_STREAM, SOL_TCP);
	socket_set_option($listener, SOL_SOCKET, SO_REUSEADDR, 1);
	expect(socket_bind($listener, '::', 0))->toBeTrue();
	socket_listen($listener);
	socket_getsockname($listener, $bound, $port);

	try {
		$address = $link[0] . '%' . $link[1];
		$tcp     = zoned_ping($address, 'tcp', $port);
		/* nothing listens on UDP, so the port unreachable reply is the answer */
		$udp     = zoned_ping($address, 'udp', $port);

		expect($tcp->ping_status)->not->toBe('down', 'tcp: ' . $tcp->ping_response)
			->and($udp->ping_status)->not->toBe('down', 'udp: ' . $udp->ping_response);
	} finally {
		socket_close($listener);
	}
});

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

/*
 * A Device hostname may name its SNMP transport in any letter case, and with
 * the SNMP port in the target, as the SNMP functions accept it. The ping took
 * only lower case prefixes off and kept the port, so cmd.php found no address
 * and reported such a Device down whenever its availability included a ping.
 */
function ping_transport_probe() : array {
	static $result = null;

	if ($result === null) {
		$result = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/PingTransportHostnameProbe.php');
	}

	return $result;
}

test('the ping takes the transport and the SNMP port off a Device hostname', function () {
	expect(ping_transport_probe()['strip'])->toBe([
		'tcp:192.0.2.1:1161'   => '192.0.2.1',
		'TCP:localhost'        => 'localhost',
		'Udp:127.0.0.1'        => '127.0.0.1',
		'udp6:[::1]:1161'      => '::1',
		'tcp6:[2001:db8::1]'   => '2001:db8::1',
		'udp6:::1'             => '::1',
		'[2001:db8::5]'        => '2001:db8::5',
		'host.example.com'     => 'host.example.com',
		'2001:db8::7'          => '2001:db8::7',
		'tcp:host.example.com' => 'host.example.com',
	]);
});

test('a Device whose hostname names its transport answers a UDP and a TCP ping', function () {
	foreach (ping_transport_probe()['ping'] as $case => $ping) {
		expect($ping)->toBe(['up' => true, 'log' => []], $case);
	}
});

test('the SNMP check after a ping keeps the transport and port of the Device hostname', function () {
	expect(ping_transport_probe()['snmp'])->toBe([
		'snmp or tcp ping'  => ['hostnames' => ['TCP:127.0.0.1:1161'], 'kept' => 'TCP:127.0.0.1:1161'],
		'snmp and udp ping' => ['hostnames' => ['TCP:127.0.0.1:1161'], 'kept' => 'TCP:127.0.0.1:1161'],
	]);
});