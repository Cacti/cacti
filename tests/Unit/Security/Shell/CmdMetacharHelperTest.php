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
 * GHSA-rjvj-r52f-8v5q. cacti_escapeshellarg_cmd() strips the cmd.exe command
 * operators (" & | ^ < > ( )) on Windows before quoting, because cmd.exe
 * ignores the \" escape and toggles quote-state on every ", so quoting alone
 * cannot stop command chaining. The behaviour is exercised directly on the
 * win32 branch from a Linux test host by setting cacti_server_os to win32.
 */

namespace CmdMetacharHelperTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

if (!defined('CACTI_ESCAPE_CHARACTER')) {
	define('CACTI_ESCAPE_CHARACTER', '"');
}

$root = dirname(__DIR__, 4);
\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_escapeshellarg', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_escapeshellarg_cmd', __NAMESPACE__);

test('on win32 the helper strips cmd.exe operators before quoting', function () : void {
	global $config;
	$config['cacti_server_os'] = 'win32';

	$out = cacti_escapeshellarg_cmd('eth0" & calc.exe & ');

	/* the outer wrapping quotes are the (safe) escaping; the value between them
	 * must carry no cmd.exe operator that a rogue value tried to inject. */
	$inner = trim($out, '"');
	foreach (array('"', '&', '|', '^', '<', '>', '(', ')') as $meta) {
		expect($inner)->not->toContain($meta);
	}
	expect($inner)->toContain('calc.exe');
});

test('on unix the helper is exactly cacti_escapeshellarg', function () : void {
	global $config;
	$config['cacti_server_os'] = 'unix';

	$value = "eth0' && id";
	expect(cacti_escapeshellarg_cmd($value))->toBe(cacti_escapeshellarg($value));
});

test('the percent strip is opt-in: credentials keep %, hostnames drop it', function () : void {
	global $config;
	$config['cacti_server_os'] = 'win32';

	/* default: a community/credential may legitimately contain a percent, so it
	 * survives (same result as the base escaper). */
	expect(cacti_escapeshellarg_cmd('p%ss'))->toBe(cacti_escapeshellarg('p%ss'));

	/* opt-in: a hostname never legitimately contains a percent, and cmd.exe
	 * would expand %VAR%, so the hostname-class caller strips it. */
	$out = cacti_escapeshellarg_cmd('%USERNAME%host', true, true);
	expect(trim($out, '"'))->not->toContain('%');
	expect(trim($out, '"'))->toContain('host');
});

test('the adjacent Windows shell sinks route their device values through the cmd helper', function () use ($root) : void {
	/* regression guard: the device-/request-supplied values that reach a
	 * Windows shell in these callers must go through cacti_escapeshellarg_cmd,
	 * not the base escaper (which cannot stop cmd.exe operators). */
	$ping      = file_get_contents($root . '/lib/ping.php');
	$functions = file_get_contents($root . '/lib/functions.php');
	$snmpagent = file_get_contents($root . '/lib/snmpagent.php');

	expect($ping)->toContain("cacti_escapeshellarg_cmd(\$this->host['hostname'], true, true)");
	expect($functions)->toContain("cacti_escapeshellarg_cmd(\$item['value'])");
	expect($functions)->toContain("cacti_escapeshellarg_cmd(\$host[\$item['data_name']], true, \$item['data_name'] == 'hostname')");
	expect($snmpagent)->toContain("cacti_escapeshellarg_cmd(\$notification_manager['snmp_community'])");
	expect($snmpagent)->not->toContain("cacti_escapeshellarg(\$notification_manager['snmp_community'])");
});
