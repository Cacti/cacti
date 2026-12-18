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

/* Runs Net_Ping against Device hostnames that name their SNMP transport, in
 * any letter case and with the SNMP port in the target, as the SNMP functions
 * accept them. A UDP ping to a closed port on this host answers with port
 * unreachable, a TCP ping answers from a listener opened here. */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

foreach (array('PING_ICMP' => 1, 'PING_UDP' => 2, 'PING_TCP' => 3, 'PING_TCP_CLOSED' => 5,
	'ECONNRESET' => 104, 'ECONNREFUSED' => 111, 'EHOSTUNREACH' => 113) as $ping_constant => $ping_value) {
	define($ping_constant, $ping_value);
}

function __($text, ...$args) {
	return $args ? vsprintf($text, $args) : $text;
}

function cacti_log($message, ...$details) {
	$GLOBALS['ping_log'][] = $message;
}

function html_escape($text) {
	return htmlspecialchars((string) $text, ENT_QUOTES);
}

function cacti_gethostbyname($name) {
	return gethostbyname($name);
}

require dirname(__DIR__, 3) . '/lib/ping.php';

$ping   = new Net_Ping();
$result = array('strip' => array(), 'ping' => array());

foreach (array('tcp:192.0.2.1:1161', 'TCP:localhost', 'Udp:127.0.0.1', 'udp6:[::1]:1161', 'tcp6:[2001:db8::1]',
	'udp6:::1', '[2001:db8::5]', 'host.example.com', '2001:db8::7', 'tcp:host.example.com') as $hostname) {
	$result['strip'][$hostname] = $ping->strip_ip_address($hostname);
}

$listener = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
socket_bind($listener, '127.0.0.1', 0);
socket_listen($listener);
socket_getsockname($listener, $bound, $tcp_port);

/* a UDP port nothing listens on */
$probe = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
socket_bind($probe, '127.0.0.1', 0);
socket_getsockname($probe, $bound, $udp_port);
socket_close($probe);

foreach (array(
	'udp tcp:127.0.0.1:1161' => array('tcp:127.0.0.1:1161', 'udp', $udp_port),
	'udp Udp:127.0.0.1'      => array('Udp:127.0.0.1', 'udp', $udp_port),
	'tcp TCP:localhost:1161' => array('TCP:localhost:1161', 'tcp', $tcp_port),
) as $case => [$hostname, $method, $port]) {
	$GLOBALS['ping_log'] = array();

	$check            = new Net_Ping();
	$check->host      = array('hostname' => $hostname);
	$check->timeout   = 1000;
	$check->retries   = 1;
	$check->port      = $port;
	$check->ping_type = $method == 'tcp' ? PING_TCP : PING_UDP;
	$check->precision = 2;

	$up = $method == 'tcp' ? $check->ping_tcp() : $check->ping_udp();

	$result['ping'][$case] = array('up' => $up, 'log' => $GLOBALS['ping_log']);
}

socket_close($listener);

print json_encode($result, JSON_THROW_ON_ERROR);
