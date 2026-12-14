<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * is_ipaddress() accepts an IPv6 zone index such as fe80::1%eth0.  The zone
 * is an interface name or number of an IPv6 address, so a value is an
 * address only when the zone is made of those characters and follows an
 * IPv6 address.  lib/functions.php and the Net_Ping class carry their own
 * copy of the check; both run here unchanged.
 */

namespace CactiIpAddressZoneTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 3) . '/lib/ping.php';

cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', 'is_ipaddress', __NAMESPACE__);

function zone_check(string $copy, string $value) : bool {
	return $copy === 'Net_Ping' ? (new \Net_Ping())->is_ipaddress($value) : is_ipaddress($value);
}

dataset('ip_zone_checks', array('lib/functions.php', 'Net_Ping'));

test('addresses with and without an interface zone are addresses', function ($check) {
	foreach (array('192.0.2.10', '2001:db8::5', '::1', 'fe80::1%eth0', 'fe80::1%en0', 'fe80::1%2',
		'fe80::1%enp0s31f6', 'fe80::1%br-lan', 'fe80::1%eth0.100', 'fe80::1%wlan_1') as $value) {
		expect(zone_check($check, $value))->toBeTrue($value);
	}
})->with('ip_zone_checks');

test('a zone with characters an interface name does not have is not an address', function ($check) {
	foreach (array("fe80::1%eth0'", "192.0.2.10%a'b", 'fe80::1%eth 0', 'fe80::1%eth0;', 'fe80::1%',
		"fe80::1%eth0\n", 'fe80::1%eth0%1', 'fe80::1%"x"', 'fe80::1%eth0)', '192.0.2.10%eth0',
		'fe80::1%' . str_repeat('a', 65)) as $value) {
		expect(zone_check($check, $value))->toBeFalse(json_encode($value));
	}
})->with('ip_zone_checks');

test('names and malformed addresses are still not addresses', function ($check) {
	foreach (array('', 'collector-b', 'remote.example.test', '999.0.0.1', 'eth0%fe80::1', 'zz::1%eth0') as $value) {
		expect(zone_check($check, $value))->toBeFalse($value);
	}
})->with('ip_zone_checks');
