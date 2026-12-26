<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Issue #9343: the ext-snmp calls must be given a target without a udp:/udp6:
 * transport prefix, and a tcp:/tcp6: host must use the Net-SNMP binary.
 *
 * The real functions are sliced from lib/snmp.php into this namespace, where
 * CACTI_PHP_SNMP is true and the ext-snmp functions are recording stubs, so the
 * native paths run with or without the extension installed.
 */

namespace {
	if (!class_exists('SNMP', false)) {
		class SNMP {
			public const VERSION_1  = 0;
			public const VERSION_2c = 1;
			public const VERSION_3  = 3;
		}
	}

	// snmp_get_method() and the multi-OID path test function_exists() for these
	foreach (['snmpget', 'snmp2_get', 'snmp3_get', 'snmpgetnext', 'snmp2_getnext', 'snmp3_getnext', 'snmprealwalk', 'snmp2_real_walk'] as $name) {
		if (!function_exists($name)) {
			eval('function ' . $name . '() { return false; }');
		}
	}
}

namespace Cacti\Test\SnmpTransportPrefixCoverage {
	use RuntimeException;

	require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
	// Start coverage after the application bootstrap: instrumenting all of it makes the dump too large.
	require dirname(__DIR__, 2) . '/bootstrap-unit.php';
	require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
	$root = dirname(__DIR__, 3);
	require $root . '/lib/snmp.php';

	$config['library_path']                                         = $root . '/lib';
	$config['include_path']                                         = $root . '/include';
	$config['php_snmp_support']                                     = false;
	$config['config_options_array']['log_verbosity']                = POLLER_VERBOSITY_NONE;
	$config['config_options_array']['oid_increasing_check_disable'] = '';
	// no binary may run here: a binary path would mean the native path was not taken
	$config['config_options_array']['path_snmpbulkwalk']             = '/nonexistent/snmpbulkwalk';
	$config['config_options_array']['path_snmpget']                  = '/nonexistent/snmpget';

	const CACTI_PHP_SNMP = true;

	$agents = [];

	/** Records the agent an ext-snmp call was given. */
	function record(string $call, mixed $agent, mixed $value) : mixed {
		global $agents;
		$agents[] = [$call, $agent];

		return $value;
	}

	function snmpget($agent, ...$rest) {
		return record('snmpget', $agent, is_array($rest[1]) ? array_fill_keys($rest[1], 'STRING: ok') : 'STRING: ok');
	}
	function snmp2_get($agent, ...$rest) {
		return record('snmp2_get', $agent, is_array($rest[1]) ? array_fill_keys($rest[1], 'STRING: ok') : 'STRING: ok');
	}
	function snmp3_get($agent, ...$rest) {
		return record('snmp3_get', $agent, is_array($rest[6]) ? array_fill_keys($rest[6], 'STRING: ok') : 'STRING: ok');
	}
	function snmpgetnext($agent, ...$rest) {
		return record('snmpgetnext', $agent, 'STRING: ok');
	}
	function snmp2_getnext($agent, ...$rest) {
		return record('snmp2_getnext', $agent, 'STRING: ok');
	}
	function snmp3_getnext($agent, ...$rest) {
		return record('snmp3_getnext', $agent, 'STRING: ok');
	}
	function snmprealwalk($agent, ...$rest) {
		return record('snmprealwalk', $agent, ['.1.3.6.1.2.1.1.5.0' => 'STRING: ok']);
	}
	function snmp2_real_walk($agent, ...$rest) {
		return record('snmp2_real_walk', $agent, ['.1.3.6.1.2.1.1.5.0' => 'STRING: ok']);
	}
	function snmp_set_quick_print($value) {
	}
	function snmp_set_enum_print($value) {
	}

	/** Stand-in for the CactiSnmpNativeSession subclass of ext-snmp's SNMP. */
	#[\AllowDynamicProperties]
	class CactiSnmpNativeSession {
		public ?int $bulk_walk_size     = null;
		public int $value_output_format = 0;
		public bool $walk_failed        = false;

		public function __construct($version, $agent, $community, $timeout, $retries) {
			record('session', $agent, null);
		}

		public function setSecurity(...$arguments) {
		}
	}

	foreach (['cacti_snmp_session', 'cacti_snmp_get', 'cacti_snmp_get_raw', 'cacti_snmp_getnext', 'cacti_snmp_walk', 'cacti_snmp_get_multi', 'snmp_get_method', 'snmp_host_requires_binary', 'snmp_format_native_agent'] as $function) {
		\cacti_fixture_source_function($root . '/lib/snmp.php', $function, __NAMESPACE__);
	}

	$oid     = '.1.3.6.1.2.1.1.5.0';
	$targets = [];

	foreach (['udp:192.0.2.1:1161', 'udp:192.0.2.1', 'udp6:[2001:db8::1]:1161', 'udp6:[2001:db8::1]'] as $host) {
		foreach (['1', '2', '3'] as $version) {
			$agents = [];
			cacti_snmp_get($host, 'public', $oid, $version, 'user', 'pass', 'MD5', 'priv', 'DES', '', 1161);
			cacti_snmp_get_raw($host, 'public', $oid, $version, 'user', 'pass', 'MD5', 'priv', 'DES', '', 1161);
			cacti_snmp_getnext($host, 'public', $oid, $version, 'user', 'pass', 'MD5', 'priv', 'DES', '', 1161);
			cacti_snmp_get_multi($host, 'public', [$oid], $version, 'user', 'pass', 'MD5', 'priv', 'DES', '', 1161);
			cacti_snmp_session($host, 'public', $version, 'user', 'pass', 'MD5', 'priv', 'DES', '', '', 1161);

			if ($version !== '3') {
				cacti_snmp_walk($host, 'public', $oid, $version, '', '', '', '', '', '', 1161);
			}
			$targets[$host . ' v' . $version] = $agents;
		}
	}

	$binary = [];

	foreach (['tcp:192.0.2.1:1161', 'tcp6:[2001:db8::1]:1161', 'udp:192.0.2.1:1161'] as $host) {
		$agents = [];
		cacti_snmp_get($host, 'public', $oid, '2', '', '', '', '', '', '', 1161);
		$session       = cacti_snmp_session($host, 'public', '2', '', '', '', '', '', '', '', 1161);
		$binary[$host] = ['native_calls' => count($agents), 'binary_session' => $session instanceof \CactiSnmpBinarySession];
	}

	foreach ($targets as $case => $calls) {
		foreach ($calls as $call) {
			if (preg_match('/^(udp|tcp)/i', (string) $call[1])) {
				throw new RuntimeException($call[0] . '() was given the prefixed target ' . $call[1] . ' for ' . $case);
			}
		}
	}

	print json_encode(['targets' => $targets, 'binary' => $binary], JSON_THROW_ON_ERROR) . "\n";
}
