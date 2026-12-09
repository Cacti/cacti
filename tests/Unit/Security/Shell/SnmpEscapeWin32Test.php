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
 * GHSA-rjvj-r52f-8v5q. On Windows the SNMP binaries run through cmd.exe, which
 * ignores the backslash escape and toggles quote-state on every ". Wrapping a
 * community or credential in quotes therefore cannot neutralize a value that
 * carries & | ^ < > ( ): cmd.exe sees the operator outside quotes and chains
 * the command. snmp_escape_string() handles both the v1/v2 community and every
 * v3 credential field (cacti_get_snmpv3_auth), and snmp_format_target() handles
 * the device address. The win32 branch is exercised directly from Linux by
 * setting cacti_server_os to win32.
 */

namespace SnmpEscapeWin32Test;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

if (!defined('SNMP_ESCAPE_CHARACTER')) {
	define('SNMP_ESCAPE_CHARACTER', '"');
}

if (!defined('CACTI_ESCAPE_CHARACTER')) {
	define('CACTI_ESCAPE_CHARACTER', '"');
}

$root = dirname(__DIR__, 4);
\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_escapeshellarg', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/snmp.php', 'snmp_escape_string', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/snmp.php', 'snmp_format_target', __NAMESPACE__);

test('snmp_escape_string fails closed for cmd.exe metacharacters on win32', function () : void {
	global $config;
	$config['cacti_server_os'] = 'win32';

	/* community string vector (cacti_snmp_get/get_raw/getnext/walk) */
	expect(snmp_escape_string('public" & calc & "'))->toBe('');
});

test('snmp_escape_string fails closed for v3 credential metacharacters on win32', function () : void {
	global $config;
	$config['cacti_server_os'] = 'win32';

	/* v3 auth/priv passphrase vector (cacti_get_snmpv3_auth) */
	expect(snmp_escape_string('pass" | whoami'))->toBe('');
	expect(snmp_escape_string('ctx^more'))->toBe('');
});

test('snmp_escape_string leaves a normal community intact on win32', function () : void {
	global $config;
	$config['cacti_server_os'] = 'win32';

	expect(snmp_escape_string('normalcommunity'))->toBe('"normalcommunity"');
});

test('snmp_format_target strips metacharacters from the device target on win32', function () : void {
	global $config;
	$config['cacti_server_os'] = 'win32';

	$result = snmp_format_target('host" & calc & "', 161);

	/* no breakout: the injected & and the closing " are gone */
	expect(strpos($result, '&'))->toBeFalse();

	/* the only quotes are the wrapper cacti_escapeshellarg adds */
	expect(substr_count($result, '"'))->toBe(2);
	expect($result)->toBe('"host  calc  ":161');
});

test('snmp_format_target drops a crafted %VAR% hostname on win32', function () : void {
	global $config;
	$config['cacti_server_os'] = 'win32';

	$result = snmp_format_target('%USERNAME%', 161);
	expect(strpos($result, '%'))->toBeFalse();
});

test('snmp_format_target drops !VAR! delayed-expansion markers on win32', function () : void {
	global $config;
	$config['cacti_server_os'] = 'win32';

	$result = snmp_format_target('host^!USERNAME!', 161);
	expect(strpos($result, '!'))->toBeFalse();
	expect(strpos($result, '^'))->toBeFalse();
});
