<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Every procedural php-snmp call takes the target from snmp_format_agent(). An
 * IPv6 address that is joined to the port without brackets is not an address,
 * so a walk or a getnext of such a device returned nothing.
 */

require_once dirname(__DIR__, 4) . '/include/global_constants.php';
require_once dirname(__DIR__, 4) . '/lib/functions.php';
require_once dirname(__DIR__, 4) . '/lib/snmp.php';

test('no procedural SNMP call joins the hostname and the port itself', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/snmp.php');

	expect(preg_match_all('/\b(?:snmpget|snmpgetnext|snmprealwalk|snmp[23]_get|snmp[23]_getnext|snmp[23]_real_walk)\(((?:[^(),]|\([^)]*\))+),/', $source, $matches))->toBeGreaterThan(10)
		->and(implode(' ', $matches[1]))->not->toContain('$hostname .');
});

test('a device with an IPv6 address answers a walk and a getnext', function ($version) {
	global $config;

	$directory = sys_get_temp_dir() . '/cacti-snmpd-' . bin2hex(random_bytes(6));
	$port      = random_int(20000, 60000);

	mkdir($directory, 0700);
	file_put_contents($directory . '/snmpd.conf', "rocommunity6 public ::1\ncreateUser cactiwalk SHA-256 authpass1 AES privpass1\nrouser cactiwalk priv\n");

	$process = proc_open(
		array('snmpd', '-C', '-f', '-c', $directory . '/snmpd.conf', '-Lf', $directory . '/log', 'udp6:[::1]:' . $port),
		array(1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')),
		$pipes,
		null,
		array('SNMP_PERSISTENT_DIR' => $directory, 'PATH' => getenv('PATH') . ':/usr/sbin', 'MIBS' => '')
	);

	$saved  = $config;
	$config = array_merge($config, array('is_web' => false, 'php_snmp_support' => true));

	$config['config_options_array'] = array_merge($config['config_options_array'], array(
		'log_verbosity'                => POLLER_VERBOSITY_NONE,
		'oid_increasing_check_disable' => '',
		'path_snmpbulkwalk'            => '',
		'path_snmpwalk'                => '',
	));

	try {
		$name = false;

		for ($i = 0; $i < 50 && $name === false; $i++) {
			usleep(100000);
			$name = @snmp2_get('[::1]:' . $port, 'public', '.1.3.6.1.2.1.1.5.0', 200000, 0);
		}

		if ($name === false) {
			$this->markTestSkipped('No SNMP agent on the IPv6 loopback address.');
		}

		$walk = cacti_snmp_walk('::1', 'public', '.1.3.6.1.2.1.1.5', $version, 'cactiwalk', 'authpass1', 'SHA-256', 'privpass1', 'AES', '', $port, 500, 0, 10);
		$next = cacti_snmp_getnext('::1', 'public', '.1.3.6.1.2.1.1.5', $version, 'cactiwalk', 'authpass1', 'SHA-256', 'privpass1', 'AES', '', $port, 500, 0);
	} finally {
		$config = $saved;

		proc_terminate($process);
		proc_close($process);

		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
			$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}

		rmdir($directory);
	}

	expect(array_column($walk, 'value'))->toHaveCount(1)
		->and($next)->toBe($walk[0]['value']);
})->with(array('version 1' => array('1'), 'version 2' => array('2'), 'version 3 with SHA-256' => array('3')))
	->skip(!function_exists('snmp2_get') || trim((string) shell_exec('command -v snmpd || ls /usr/sbin/snmpd 2>/dev/null')) === '', 'php-snmp and snmpd are needed');
