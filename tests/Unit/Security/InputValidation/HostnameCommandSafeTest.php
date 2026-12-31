<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * A saved device or SNMP notification receiver hostname becomes the target of
 * the SNMP and ping commands. Those commands remove a transport prefix and
 * brackets first, so the check looks past them as well.
 */

namespace Cacti\Test\HostnameCommandSafe;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', 'cacti_hostname_is_command_safe', __NAMESPACE__);

test('a hostname the commands could read as an option is refused', function ($hostname) {
	expect(cacti_hostname_is_command_safe($hostname))->toBeFalse();
})->with(array(
	'leading dash'          => array('-router.example'),
	'after a transport'     => array('tcp:-router.example'),
	'upper case transport'  => array('UDP:-router.example'),
	'after two transports'  => array('udp:tcp:-router.example'),
	'in brackets'           => array('[-router.example]'),
	'two brackets'          => array('[[-router.example]'),
	'two after udp6'        => array('udp6:[[-router.example]'),
	'bracketed after udp6'  => array('udp6:[-router.example]:161'),
	'after a unix socket'   => array('unix:-router.example'),
	'space'                 => array('router example'),
	'tab'                   => array("router\texample"),
	'control character'     => array("router.example\x01"),
));

test('an ordinary hostname is accepted', function ($hostname) {
	expect(cacti_hostname_is_command_safe($hostname))->toBeTrue();
})->with(array(
	'name'                  => array('router.example'),
	'inner hyphen'          => array('router-1.example'),
	'trailing hyphen label' => array('router-.example'),
	'IPv4'                  => array('192.0.2.1'),
	'IPv6'                  => array('2001:db8::1'),
	'IPv6 with a zone'      => array('fe80::1%eth0'),
	'tcp'                   => array('tcp:router.example:1161'),
	'udp6 bracketed'        => array('udp6:[2001:db8::1]:161'),
	'unix socket'           => array('unix:/run/snmpd.sock'),
));
