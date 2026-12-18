<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * ext-snmp cannot parse a hostname that names its transport, such as
 * tcp:192.0.2.1; it reads the part before the colon as the host. Such a device
 * is served by the Net-SNMP binaries, which understand the transport. A host
 * without a transport, including an IPv6 literal, stays on ext-snmp.
 */

if (!defined('SNMP_POLLER')) {
	define('SNMP_POLLER', 'SNMP');
}

(function () {
	global $config;

	$root = dirname(__DIR__, 4);

	$config['php_snmp_support'] = true;
	$config['include_path']     = $root . '/include';
	$config['base_path']        = $root;

	require_once $root . '/lib/snmp.php';
})();

/* lib/snmp.php declares the native session only when ext-snmp support was on at its first include, which an
 * earlier test in a combined run may have decided otherwise */
if (class_exists('SNMP') && !class_exists('CactiSnmpNativeSession')) {
	class CactiSnmpNativeSession extends \SNMP {
		public $bulk_walk_size;
		public $value_output_format;
	}
}

function snmp_transport_setup() {
	global $config;

	$config['php_snmp_support']     = true;
	$config['config_options_array'] = array('log_verbosity' => POLLER_VERBOSITY_NONE, 'path_snmpbulkwalk' => '/nonexistent/snmpbulkwalk');
}

$prefixed = array(
	'tcp'            => array('tcp:192.0.2.1'),
	'tcp with port'  => array('tcp:192.0.2.1:161'),
	'tcp6'           => array('tcp6:[2001:db8::1]:161'),
	'udp'            => array('udp:192.0.2.1'),
	'udp6 bare'      => array('udp6:2001:db8::1'),
	'udp6 bracketed' => array('udp6:[2001:db8::1]'),
	'upper case'     => array('TCP:device.example'),
	'unix'           => array('unix:/run/snmpd.sock'),
);

$plain = array(
	'IPv4'               => array('192.0.2.1'),
	'name'               => array('device.example'),
	'name with hyphen'   => array('tcp-device.example'),
	'bracketed IPv6'     => array('[2001:db8::1]'),
	'bare IPv6'          => array('2001:db8::1'),
	'IPv6 with zone'     => array('fe80::1%eth0'),
	'IPv6 ending in tcp' => array('2001:db8::tcp'),
);

/* the binary transport writes a debug line into the session when one is open, which needs the
 * localization helpers; another test can leave $_SESSION set, so these run without one */
beforeEach(function () {
	$this->snmpTransportSession = array_key_exists('_SESSION', $GLOBALS) ? array($_SESSION) : array();
	unset($_SESSION);
});

afterEach(function () {
	if (count($this->snmpTransportSession)) {
		$_SESSION = $this->snmpTransportSession[0];
	}
});

test('a hostname with a transport uses the binaries for every version and operation', function ($hostname, $version, $type) {
	snmp_transport_setup();

	expect(snmp_get_method($type, $version, '', '', SNMP_STRING_OUTPUT_GUESS, '', '', $hostname))->toBe(SNMP_METHOD_BINARY);
})->with($prefixed)->with(array(1, 2, 3))->with(array('get', 'getnext', 'walk'));

test('a hostname without a transport stays on ext-snmp', function ($hostname, $version) {
	snmp_transport_setup();

	expect(snmp_get_method('get', $version, '', '', SNMP_STRING_OUTPUT_GUESS, '', '', $hostname))->toBe(SNMP_METHOD_PHP);
})->with($plain)->with(array(1, 2, 3))->skip(!function_exists('snmp3_get'), 'ext-snmp is not loaded');

test('a device without a hostname argument keeps its method', function () {
	snmp_transport_setup();

	expect(snmp_get_method('get', 2))->toBe(SNMP_METHOD_PHP);
})->skip(!function_exists('snmp3_get'), 'ext-snmp is not loaded');

test('a session for a hostname with a transport is served by the binaries', function ($hostname, $version) {
	snmp_transport_setup();

	expect(cacti_snmp_session($hostname, 'public', $version, 'monitor', '', 'SHA', '', 'AES', '', '', 161, 200, 0))->toBeInstanceOf(CactiSnmpBinarySession::class);
})->with($prefixed)->with(array('1', '2', '3'));

test('a session for a hostname without a transport is served by ext-snmp', function ($hostname) {
	snmp_transport_setup();

	set_error_handler(static fn () => true, E_WARNING);

	try {
		$session = cacti_snmp_session($hostname, 'public', '2', '', '', '', '', '', '', '', 161, 200, 0);
	} finally {
		restore_error_handler();
	}

	expect($session)->toBeInstanceOf(CactiSnmpNativeSession::class);
})->with($plain)->skip(!class_exists('CactiSnmpNativeSession'), 'ext-snmp is not loaded');

test('fetching several objects from a hostname with a transport falls back to single gets', function () {
	global $config;

	snmp_transport_setup();
	$config['is_web']                            = false;
	$config['config_options_array']['path_snmpget'] = '/nonexistent/snmpget';

	/* the binary is not there, so the run reports a warning */
	set_error_handler(static fn () => true);

	try {
		$result = cacti_snmp_get_multi('tcp:192.0.2.1', 'public', array('.1.3.6.1.2.1.1.1.0', '.1.3.6.1.2.1.1.3.0'), 2, '', '', '', '', '', '', 161, 200, 0);
	} finally {
		restore_error_handler();
	}

	expect(array_keys($result))->toBe(array('.1.3.6.1.2.1.1.1.0', '.1.3.6.1.2.1.1.3.0'));
});
