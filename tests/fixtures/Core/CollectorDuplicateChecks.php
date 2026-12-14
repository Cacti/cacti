<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\CollectorDuplicateChecks;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

/*
 * Runs the Data Collector duplicate checks and the IP address checks from
 * their checked-in source against a recording database layer and fixed DNS
 * answers, and prints the number of passed cases. Every name and address the
 * duplicate check looks up must reach the query as a bound value, whatever
 * the address check accepts.
 */
$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/lib/ping.php';

cacti_fixture_source_function($root . '/lib/functions.php', 'is_ipaddress', __NAMESPACE__);
// Net_Ping::is_ipaddress() calls the global function.
cacti_fixture_source_function($root . '/lib/functions.php', 'is_ipaddress', '');
cacti_fixture_source_function($root . '/lib/database.php', 'db_like_escape', __NAMESPACE__);

$passed = 0;
$failed = [];

function check(bool $condition, string $message) : void {
	if ($condition) {
		$GLOBALS['passed']++;
	} else {
		$GLOBALS['failed'][] = $message;
	}
}

// The address check: an interface name or number as the zone of an IPv6 address.
$ping = new \Net_Ping();

foreach (['192.0.2.10', '2001:db8::5', '::1', 'fe80::1%eth0', 'fe80::1%en0', 'fe80::1%2', 'fe80::1%enp0s31f6',
	'fe80::1%br-lan', 'fe80::1%eth0.100', 'fe80::1%wlan_1'] as $value) {
	check(is_ipaddress($value) && $ping->is_ipaddress($value), $value . ' is an address');
}

foreach (["fe80::1%eth0'", "192.0.2.10%a'b", 'fe80::1%eth 0', 'fe80::1%eth0;', 'fe80::1%', "fe80::1%eth0\n",
	'fe80::1%eth0%1', 'fe80::1%"x"', 'fe80::1%eth0)', '192.0.2.10%eth0', 'fe80::1%' . str_repeat('a', 65),
	'', 'collector-b', 'remote.example.test', '999.0.0.1', 'eth0%fe80::1', 'zz::1%eth0'] as $value) {
	check(!is_ipaddress($value) && !$ping->is_ipaddress($value), json_encode($value) . ' is not an address');
}

// The duplicate checks, against fixed DNS answers and a recording database layer.
$pollers = $root . '/pollers.php';
cacti_fixture_source_function($pollers, 'poller_check_duplicate_poller_id', __NAMESPACE__ . '\Dup');
cacti_fixture_source_function($pollers, 'poller_host_duplicate', __NAMESPACE__ . '\Dup');
cacti_fixture_source_function($pollers, 'form_save', __NAMESPACE__ . '\Dup');
cacti_fixture_source_function($pollers, 'poller_stored_dbpass', __NAMESPACE__ . '\Dup');
cacti_fixture_source_function($root . '/lib/html_form.php', 'form_secret_value', __NAMESPACE__ . '\Dup');

require __DIR__ . '/CollectorDuplicateChecksRuntime.php';

function duplicate_check(string $value, string $column = 'hostname', ?bool $is_ip = null) : array {
	$GLOBALS['dup']['is_ip']   = $is_ip;
	$GLOBALS['dup']['queries'] = [];
	$found                     = Dup\poller_check_duplicate_poller_id(7, $value, $column);

	check(count($GLOBALS['dup']['queries']) === 1, 'one query per check');

	return [$found, ...($GLOBALS['dup']['queries'][0] ?? ['', []])];
}

const MARK = 'DUPLICATE_CHECK_MARK';

// A value the address check accepts is still a bound value.
foreach (['hostname', 'dbhost'] as $column) {
	$value            = "192.0.2.77%z'" . MARK;
	[, $sql, $params] = duplicate_check($value, $column, true);
	check(!str_contains($sql, MARK) && str_contains($sql, "$column IN (?)") && $params === [7, $value], 'the address is bound');
}

// Names and addresses found in DNS are bound values.
$GLOBALS['dup']['forward'] = ['remote.example.test' => '192.0.2.20'];
$GLOBALS['dup']['records'] = [
	['host' => 'remote.example.test', 'ip' => '192.0.2.21'],
	['host' => "alias'" . MARK . '.example.test', 'target' => 'remote.example.test'],
];
[, $sql, $params] = duplicate_check('remote.example.test');
check(!str_contains($sql, MARK) && !str_contains($sql, 'example') && !str_contains($sql, '192.0.2'), 'no name in the SQL text');
check(substr_count($sql, '?') === count($params), 'one bound value per placeholder');

foreach (['192.0.2.20', '192.0.2.21', 'remote', 'remote.example.test', "alias'" . MARK . '.example.test'] as $value) {
	check(in_array($value, $params, true), $value . ' is bound');
}
$GLOBALS['dup']['forward'] = $GLOBALS['dup']['records'] = null;

// A short hostname is compared with the other collectors.
[$found, $sql, $params] = duplicate_check('collector-f');
check($found === false && str_contains($sql, 'hostname = ?') && $params === [7, 'collector-f', 'collector-f'], 'short hostname compared');
$GLOBALS['dup']['answer'] = 3;
check(duplicate_check('collector-d')[0] === true, 'short hostname duplicate found');
$GLOBALS['dup']['answer'] = false;

// A zoned address goes through the real address check; a failed reverse lookup adds no empty name.
[, , $params] = duplicate_check('fe80::9%eth1', 'dbhost');
check($params === [7, 'fe80::9%eth1'], 'zoned address bound alone');
$GLOBALS['dup']['reverse'] = 'collector.example.test';
[, , $params]              = duplicate_check('fe80::9%eth1', 'dbhost');
check($params === [7, 'fe80::9%eth1', 'collector', 'collector.example.test'], 'reverse name compared');
$GLOBALS['dup']['reverse'] = null;

// The database host is matched as text, not as a pattern.
$GLOBALS['dup']['queries'] = [];
Dup\poller_host_duplicate(7, 'db_1%.example\\test');
check($GLOBALS['dup']['queries'][0][1] === ['db\\_1\\%.example\\\\test%', 7], 'LIKE wildcards escaped');
check(Dup\poller_host_duplicate(7, 'localhost') === true, 'localhost is always a duplicate');

// Saving a collector whose database host another collector uses names the database host.
$_REQUEST = [
	'save_component_poller' => 'on', 'id' => '4', 'name' => 'Remote', 'hostname' => 'remote-c.example.test',
	'log_level'             => '1', 'timezone' => 'UTC', 'notes' => '', 'processes' => '1', 'threads' => '1',
	'sync_interval'         => '7200', 'dbhost' => 'db-a.example.test', 'dbpass' => 'typed-with-the-new-host',
];
$GLOBALS['dup']['answer']   = 2;
$GLOBALS['dup']['messages'] = [];
Dup\form_save();
check(str_contains($GLOBALS['dup']['messages']['dupe_dbhost'] ?? '', "'db-a.example.test'"), 'the message names the database host');

print json_encode(['passed' => $passed, 'failed' => $failed], JSON_THROW_ON_ERROR) . "\n";
