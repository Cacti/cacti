<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A device hostname can name its transport, such as tcp:192.0.2.1. The Net-SNMP
 * target keeps that transport instead of reading the colon as IPv6.
 */

namespace SnmpTransportTargetFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function cacti_escapeshellarg($value) {
	return "'" . $value . "'";
}

beforeAll(function () {
	foreach (array('snmp_format_target', 'snmp_format_target_arg') as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/snmp.php', $function, __NAMESPACE__);
	}
});

test('the target keeps an explicit transport', function ($hostname, $expected) {
	$GLOBALS['config']['cacti_server_os'] = 'unix';

	expect(snmp_format_target_arg($hostname, 1161))->toBe($expected)
		->and(str_replace("'", '', snmp_format_target($hostname, 1161)))->toBe($expected);
})->with(array(
	array('192.0.2.1', '192.0.2.1:1161'),
	array('2001:db8::1', 'udp6:[2001:db8::1]:1161'),
	array('fe80::1%eth0', 'udp6:[fe80::1%eth0]:1161'),
	array('udp:192.0.2.1', 'udp:192.0.2.1:1161'),
	array('TCP:device.example', 'TCP:device.example:1161'),
	array('tcp:192.0.2.1:161', 'tcp:192.0.2.1:161'),
	array('udp6:2001:db8::1', 'udp6:[2001:db8::1]:1161'),
	array('udp6:[2001:db8::1]', 'udp6:[2001:db8::1]:1161'),
	array('tcp6:[2001:db8::1]:161', 'tcp6:[2001:db8::1]:161'),
	array('unix:/run/snmpd.sock', 'unix:/run/snmpd.sock'),
));

test('a target with a transport is still one quoted argument', function () {
	$GLOBALS['config']['cacti_server_os'] = 'unix';

	expect(snmp_format_target('udp:192.0.2.1 x|y', 161))->toBe("'udp:192.0.2.1 xy:161'");
});
