<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace Ipv6SupportHardeningTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

#[\AllowDynamicProperties]
class CactiSnmpNativeSession {
	public function __construct($version, $hostname, $community, $timeout, $retries) {
		$GLOBALS['ipv6_snmp_target'] = $hostname;
	}
}

foreach (array('cacti_snmp_session', 'snmp_hostname_has_transport', 'snmp_format_target', 'snmp_format_target_arg') as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/snmp.php', $function, __NAMESPACE__);
}

$snmpSource = file_get_contents(__DIR__ . '/../../../../lib/snmp.php');
$pingSource = file_get_contents(__DIR__ . '/../../../../lib/ping.php');
$funcSource = file_get_contents(__DIR__ . '/../../../../lib/functions.php');

test('cacti_snmp_session brackets IPv6 before port append', function ($hostname, $target) {
	if (!class_exists('SNMP')) {
		$this->markTestSkipped('The snmp extension is needed for a native session.');
	}

	global $config;

	$support                     = $config['php_snmp_support'] ?? false;
	$config['php_snmp_support']  = true;
	$GLOBALS['ipv6_snmp_target'] = '';

	try {
		cacti_snmp_session($hostname, 'public', '2', '', '', '', '', '', '', '', 1161);
	} finally {
		$config['php_snmp_support'] = $support;
	}

	expect($GLOBALS['ipv6_snmp_target'])->toBe($target);
})->with(array(
	'IPv6'             => array('2001:db8::1', '[2001:db8::1]:1161'),
	'bracketed IPv6'   => array('[2001:db8::1]', '[2001:db8::1]:1161'),
	'IPv6 with a zone' => array('fe80::1%eth0', '[fe80::1%eth0]:1161'),
	'IPv4'             => array('192.0.2.1', '192.0.2.1:1161'),
));

test('snmp_format_target function exists', function () use ($snmpSource) {
	expect($snmpSource)->toContain('function snmp_format_target($hostname, $port)');
});

test('snmp_format_target forces udp6 for IPv6', function ($hostname, $target) {
	global $config;

	$server_os                 = $config['cacti_server_os'] ?? null;
	$config['cacti_server_os'] = 'unix';

	try {
		expect(snmp_format_target($hostname, 1161))->toBe($target);
	} finally {
		$config['cacti_server_os'] = $server_os;
	}
})->with(array(
	'IPv6'             => array('2001:db8::1', "'udp6:[2001:db8::1]:1161'"),
	'bracketed IPv6'   => array('[2001:db8::1]', "'udp6:[2001:db8::1]:1161'"),
	'IPv6 with a zone' => array('fe80::1%eth0', "'udp6:[fe80::1%eth0]:1161'"),
	'IPv4'             => array('192.0.2.1', "'192.0.2.1':1161"),
));

test('binary SNMP commands use a single target argv element', function () use ($snmpSource) {
	$count = substr_count($snmpSource, 'snmp_format_target_arg($hostname, $port)');
	expect($count)->toBeGreaterThanOrEqual(5);
});

test('ping.php is_ipaddress strips zone index', function () use ($pingSource) {
	$start = strpos($pingSource, 'function is_ipaddress(');
	$body = substr($pingSource, $start, 500);
	expect($body)->toContain("explode('%', \$clean_ip, 2)");
});

test('functions.php is_ipaddress strips zone index', function () use ($funcSource) {
	$start = strpos($funcSource, 'function is_ipaddress(');
	$body = substr($funcSource, $start, 500);
	expect($body)->toContain("explode('%', \$clean_ip, 2)");
});
