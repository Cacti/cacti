<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace P31mSnmpFormatAgentZone;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/snmp.php', 'snmp_format_agent', __NAMESPACE__);

/*
 * snmp_format_agent() builds the target string that php-snmp receives. Only an
 * IPv6 literal, with or without a zone ID, is bracketed.
 */
test('snmp_format_agent formats plain, IPv6 and transport targets', function (string $host, mixed $port, string $expected) : void {
	expect(snmp_format_agent($host, $port))->toBe($expected);
})->with(array(
	'IPv4 default port'              => array('192.0.2.1', 161, '192.0.2.1'),
	'IPv4 non-default port'          => array('192.0.2.1', 1161, '192.0.2.1:1161'),
	'IPv4 empty port'                => array('192.0.2.1', '', '192.0.2.1'),
	'hostname non-default port'      => array('router.example.com', '1161', 'router.example.com:1161'),
	'bare IPv6 default port'         => array('2001:db8::1', 161, '[2001:db8::1]:161'),
	'link-local IPv6 with zone ID'   => array('fe80::1%eth0', 1161, '[fe80::1%eth0]:1161'),
	'bracketed IPv6 without port'    => array('[2001:db8::1]', 1161, '[2001:db8::1]:1161'),
	'bracketed IPv6 with port'       => array('[2001:db8::1]:2161', 1161, '[2001:db8::1]:2161'),
));
