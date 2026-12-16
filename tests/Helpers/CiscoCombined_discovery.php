<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
require_once __DIR__ . '/CiscoFixture.php';
const SNMP_POLLER              = 'POLLER';
const SNMP_STRING_OUTPUT_GUESS = 1;
$root                          = sys_get_temp_dir() . '/cisco-discovery-' . bin2hex(random_bytes(6));
mkdir($root);
mkdir($root . '/scripts');
mkdir($root . '/lib');
file_put_contents($root . '/lib/snmp.php', '<?php');

foreach (['ss_cisco_health.php', 'ss_memory_combined.php', 'ss_temperature_slots.php'] as $name) {
	cisco_fixture_copy($root, 'scripts/' . $name);
}
register_shutdown_function(function () use ($root) {
	foreach (glob($root . '/scripts/*') as $p) {
		unlink($p);
	}
	unlink($root . '/lib/snmp.php');
	rmdir($root . '/scripts');
	rmdir($root . '/lib');
	rmdir($root);
});
$config = ['base_path'=>$root];
$saved  = true;
$walks  = [];
$gets   = [];
function db_fetch_assoc_prepared($sql, $args) {
	global $saved;

	if ($saved === null) {
		return false;
	}

	if (!$saved) {
		return [];
	}

	return [['binding'=>$args[1] === '59bb7c19c1f17052ccb33a1937e40155' ? 't10_20_0_0_0_0_0_0' : 'm7.1_7.2']];
}
function db_fetch_row_prepared(...$args) {
	if (!empty($GLOBALS['hostMissing'])) {
		return false;
	}

	return ['hostname'=>'fixture', 'snmp_community'=>'fixture', 'snmp_version'=>'2', 'snmp_username'=>'', 'snmp_password'=>'', 'snmp_auth_protocol'=>'', 'snmp_priv_passphrase'=>'', 'snmp_priv_protocol'=>'', 'snmp_context'=>'', 'snmp_port'=>161, 'snmp_timeout'=>100, 'bulk_walk_size'=>10];
}
function cacti_snmp_walk($host,$community,$oid,...$args) {
	global $walks;
	$walks[] = $oid;
	$index   = str_contains($oid,'.99.') ? '30' : '7.3';

	return [['oid'=>$oid . '.' . $index, 'value'=>str_contains($oid,'.99.') ? '8' : 'Processor']];
}
function cacti_snmp_get($host,$community,$oid,...$args) {
	global $gets;
	$gets[] = $oid;

	return str_contains($oid,'.221.') ? 'Processor' : 'Entity';
}
require $root . '/scripts/ss_memory_combined.php';
require $root . '/scripts/ss_temperature_slots.php';
function verify($value,$expected,$label) {
	if ($value !== $expected) {
		throw new RuntimeException($label . ': ' . json_encode($value));
	}
}

foreach (['index', 'num_indexes'] as $cmd) {
	ss_memory_combined(1,'memory',$cmd);
	ss_memory_combined(1,'qfp_memory',$cmd);
	ss_temperature_slots(1,$cmd);
}
verify($walks,[],'Saved index/count must not walk');
verify($gets,[],'Saved index/count must not GET');
ss_memory_combined(1,'memory','query','pool1Name');
verify(count($gets),2,'One enhanced pool uses two label GETs');
verify($gets[0],'.1.3.6.1.4.1.9.9.221.1.1.1.1.3.7.1','Bound pool only');
$gets = [];
ss_memory_combined(1,'qfp_memory','query','pool2Name');
verify(count($gets),1,'One QFP entity GET');
$gets = [];
ss_temperature_slots(1,'query','sensor2Name');
verify($gets,['.1.3.6.1.2.1.47.1.1.1.1.7.20'],'Bound sensor only');
$gets = [];
ss_temperature_slots(1,'query','sensor8Name');
ss_memory_combined(1,'memory','query','pool8Name');
verify($gets,[],'Unused slots do not GET');
verify($walks,[],'Saved labels do not walk');
ss_memory_combined(1,'memory','query','newPools');
ss_temperature_slots(1,'query','newSensors');

if (!$walks) {
	throw new RuntimeException('New resource checks must still discover');
}
$walks = [];
$saved = false;
ss_memory_combined(1,'memory','index');
ss_temperature_slots(1,'index');

if (!$walks) {
	throw new RuntimeException('Fresh groups must still discover');
}
verify(ss_memory_combined('1', 'memory', 'index'), "m7.3\n", 'Fresh pool index');
verify(ss_temperature_slots('1', 'index'), "t30_0_0_0_0_0_0_0\n", 'Fresh sensor index');
$saved = true;

foreach (['index' => 'm7.1_7.2', 'name' => 'All pools', 'poolCount' => '2', 'newPools' => '1'] as $field => $value) {
	verify(ss_memory_combined('1', 'memory', 'query', $field), "m7.1_7.2!$value\n", $field);
}

foreach (['index' => 't10_20_0_0_0_0_0_0', 'name' => 'All sensors', 'sensorCount' => '2', 'newSensors' => '1'] as $field => $value) {
	verify(ss_temperature_slots('1', 'query', $field), "t10_20_0_0_0_0_0_0!$value\n", $field);
}
$walks       = $gets = [];
$hostMissing = true;
verify(ss_memory_combined(1, 'memory', 'query', 'newPools'), false, 'Failed host lookup cannot create a pool');
verify(ss_temperature_slots(1, 'query', 'newSensors'), false, 'Failed host lookup cannot create a sensor');
$hostMissing = false;
$saved       = null;

foreach (['index', 'num_indexes', 'query'] as $cmd) {
	verify(ss_memory_combined(1, 'memory', $cmd, 'newPools'), false, 'Pool lookup failure');
	verify(ss_temperature_slots(1, $cmd, 'newSensors'), false, 'Sensor lookup failure');
}
verify(ss_temperature_slots(1, 'get', 'temperature9'), 'U', 'Invalid sensor slot');
verify(ss_memory_combined(1, 'memory', 'get', 'used9'), 'U', 'Invalid pool slot');
verify($walks, [], 'Failed binding lookup must not discover replacement indexes');
verify($gets, [], 'Failed binding lookup must not poll replacement resources');
$saved = true;
verify(ss_memory_combined(1, 'memory'), "m7.1_7.2\n", 'Saved pool identity after recovery');
verify(ss_temperature_slots(1), "t10_20_0_0_0_0_0_0\n", 'Saved sensor identity after recovery');
mkdir($root . '/include');
file_put_contents($root . '/include/cli_check.php', '<?php function db_fetch_assoc_prepared(...$args) { return false; }');

try {
	foreach (['ss_memory_combined' => ['1', 'memory'], 'ss_temperature_slots' => ['1']] as $script => $args) {
		$process = proc_open([PHP_BINARY, "$root/scripts/$script.php", ...$args, 'index'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		verify(stream_get_contents($pipes[1]), '', 'Failed discovery printed indexes');
		verify(stream_get_contents($pipes[2]), '', 'Unexpected CLI error');
		fclose($pipes[1]);
		fclose($pipes[2]);
		verify(proc_close($process), 1, 'Failed discovery must leave the reindex pending');
	}
} finally {
	unlink($root . '/include/cli_check.php');
	rmdir($root . '/include');
}
print "PASS saved bindings skip walks; targeted and unused labels; new resources still discovered\n";
