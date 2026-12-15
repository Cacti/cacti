<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Network discovery binds the resolved host name as a parameter in the
 * duplicate system name check, and escapes discovered device fields in the
 * notification email.
 */

$pollerSource = file_get_contents(dirname(__DIR__, 4) . '/poller_automation.php');

test('the discovery system name check binds the resolved host name', function () use ($pollerSource) {
	expect($pollerSource)->toContain('AND (hostname = ? OR hostname = ? OR hostname LIKE ?)')
		->and($pollerSource)->toContain("array(\$snmp_sysName, \$device['ip_address'], \$hostname, \$hostname . '.%')")
		->and($pollerSource)->not->toContain('hostname LIKE "\' . $hostname . \'%"');
});

test('the discovery notification email escapes device fields', function () use ($pollerSource) {
	expect($pollerSource)->toContain("'<tr><td>' . html_escape(\$device['hostname'])")
		->and($pollerSource)->toContain("html_escape(\$device['sysName'])");
});

test('an SNMP reply counts the device as up when SNMP Get is the ping method', function () use ($pollerSource) {
	$start  = strpos($pollerSource, "\$stats['snmp']++;");
	$branch = substr($pollerSource, $start, 400);

	expect($start)->not->toBeFalse()
		->and($branch)->toMatch('/if \(\$bypass_ping\) \{\s*\$stats\[\'ping\'\]\+\+;\s*addUpDevice\(\$network_id, getmypid\(\)\);/');
});
test('adding a discovered device keeps its system information and applies the automation rules', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/automation_devices.php');
	$start  = strpos($source, '$host_id = automation_add_device($d, true);');
	$branch = substr($source, $start, 900);

	expect($start)->not->toBeFalse()
		->and($branch)->toContain('SET snmp_sysDescr = ?, snmp_sysName = ?, snmp_sysLocation = ?')
		->and($branch)->toContain("array(\$d['sysDescr'], \$d['sysName'], \$d['sysLocation'], \$d['sysContact'], (int) \$d['sysUptime'], \$host_id)")
		->and(strpos($branch, 'automation_update_device($host_id);'))->toBeGreaterThan(strpos($branch, 'SET snmp_sysDescr'));
});