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
 * Every net-snmp exec path interpolates the SNMP port raw into the command line
 * (hostname:port). cacti_snmp_options_sanitize() previously only defaulted an
 * empty port to 161 without casting, so a non-numeric port would pass through
 * verbatim. Force it to an integer so it can never carry shell metacharacters.
 */

require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 4) . '/lib/snmp.php';

/**
 * Run the sanitizer with a hostile port and return what it left in $port.
 */
function snmp_port_after_sanitize(mixed $port) : mixed {
	$timeout  = 500;
	$retries  = 3;
	$max_oids = 10;

	cacti_snmp_options_sanitize(1, 'public', $port, $timeout, $retries, $max_oids);

	return $port;
}

test('cacti_snmp_options_sanitize forces the port to an integer', function () {
	// numeric strings are cast, never passed through as strings
	expect(snmp_port_after_sanitize('1611'))->toBe(1611);
	expect(snmp_port_after_sanitize('162'))->toBe(162);
	expect(snmp_port_after_sanitize(162.0))->toBe(162);
	expect(snmp_port_after_sanitize(162))->toBe(162);

	// non-numeric ports fall back to the default rather than passing through
	expect(snmp_port_after_sanitize('abc'))->toBe(161);
	expect(snmp_port_after_sanitize(null))->toBe(161);
});

// The native session target's port handling runs in SnmpCoverageTest, which loads ext-snmp.

test('the cast neutralises a metacharacter-bearing port value', function () {
	expect(snmp_port_after_sanitize('161; rm -rf /'))->toBe(161);
	expect(snmp_port_after_sanitize('161 -c public'))->toBe(161);
	expect(snmp_port_after_sanitize('$(id)'))->toBe(161);
	expect(snmp_port_after_sanitize(''))->toBe(161);
	expect(snmp_port_after_sanitize('1611'))->toBe(1611);
	expect(snmp_port_after_sanitize(162))->toBe(162);
});
