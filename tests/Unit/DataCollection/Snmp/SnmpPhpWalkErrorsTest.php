<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * cacti_snmp_walk() through the procedural ext-snmp calls must handle the same
 * inputs as cacti_snmp_get(): an auth protocol of [None] is no authentication,
 * and an error the extension throws is a failed walk, not an uncaught error.
 * The target is the local loopback on a closed port, so nothing answers.
 */

if (!defined('SNMP_POLLER')) {
	define('SNMP_POLLER', 'SNMP');
}

(function () {
	global $config;

	$root = dirname(__DIR__, 4);

	$config['include_path'] = $root . '/include';
	$config['base_path']    = $root;

	require_once $root . '/lib/snmp.php';
})();

function snmp_php_walk_setup() {
	global $config;

	/* the extension warns that nothing answered; Cacti's own handler logs it */
	set_error_handler(static fn () => true, E_WARNING);

	$config['php_snmp_support']     = true;
	$config['is_web']               = false;
	$config['config_options_array'] = array(
		'snmp_retries'      => 0,
		'path_snmpbulkwalk' => '/nonexistent/snmpbulkwalk',
		'log_verbosity'     => POLLER_VERBOSITY_LOW,
		'path_cactilog'     => sys_get_temp_dir() . '/cacti-snmp-phpwalk-' . getmypid() . '.log',
		'log_destination'   => 1,
	);
}

afterEach(function () {
	global $snmp_error;

	/* the last failure is a global that other tests read */
	$snmp_error = '';

	restore_error_handler();
});

test('an SNMPv3 walk with the [None] auth protocol does not throw and takes the no-authentication path', function () {
	global $snmp_error;

	snmp_php_walk_setup();

	$log = $GLOBALS['config']['config_options_array']['path_cactilog'];

	if (is_file($log)) {
		unlink($log);
	}

	expect(snmp_get_method('walk', 3, '', '', SNMP_STRING_OUTPUT_GUESS, '[None]', '[None]'))->toBe(SNMP_METHOD_PHP);

	$result = cacti_snmp_walk('127.0.0.1', 'public', '.1.3.6.1.2.1.1', 3, 'monitor', 'ignored-secret', '[None]', '', '[None]', '', 1, 200, 0, 10);

	/* authNoPriv with the [None] protocol is rejected by the extension with a
	 * ValueError, which the walk reports in $snmp_error and the log; the
	 * no-authentication level is not rejected */
	expect($result)->toBe(array())
		->and($snmp_error)->toBe('')
		->and(is_file($log) ? file_get_contents($log) : '')->not->toContain('SNMP Error');
})->skip(!function_exists('snmp3_real_walk'), 'ext-snmp is not loaded');

test('an SNMPv3 get with the [None] auth protocol does not throw', function () {
	snmp_php_walk_setup();

	expect(cacti_snmp_get('127.0.0.1', 'public', '.1.3.6.1.2.1.1.1.0', 3, 'monitor', 'ignored-secret', '[None]', '', '[None]', '', 1, 200, 0))->toBe('U');
})->skip(!function_exists('snmp3_get'), 'ext-snmp is not loaded');

test('an SNMPv1 and v2 walk of a silent device returns an empty array', function (int $version) {
	snmp_php_walk_setup();

	expect(cacti_snmp_walk('127.0.0.1', 'public', '.1.3.6.1.2.1.1', $version, '', '', '', '', '', '', 1, 200, 0, 10))->toBe(array());
})->with(array(1, 2))->skip(!function_exists('snmp2_real_walk'), 'ext-snmp is not loaded');

test('an SNMPv3 walk with authentication and privacy returns an empty array from a silent device', function (string $auth_pass, string $priv_pass) {
	snmp_php_walk_setup();

	expect(cacti_snmp_walk('127.0.0.1', 'public', '.1.3.6.1.2.1.1', 3, 'monitor', $auth_pass, 'SHA', $priv_pass, $priv_pass === '' ? '[None]' : 'AES', '', 1, 200, 0, 10))->toBe(array());
})->with(array(
	'authNoPriv' => array('authpass12', ''),
	'authPriv'   => array('authpass12', 'privpass12'),
))->skip(!function_exists('snmp3_real_walk'), 'ext-snmp is not loaded');

test('a combination the extension rejects with a ValueError is a failed walk that is logged', function () {
	snmp_php_walk_setup();

	$log = $GLOBALS['config']['config_options_array']['path_cactilog'];

	if (is_file($log)) {
		unlink($log);
	}

	/* a privacy pass phrase without a privacy protocol is authPriv with no protocol, which the extension rejects */
	$result = cacti_snmp_walk('127.0.0.1', 'public', '.1.3.6.1.2.1.1', 3, 'monitor', 'authpass12', 'SHA', 'privpass12', '', '', 1, 200, 0, 10);

	expect($result)->toBe(array())
		->and(is_file($log) ? file_get_contents($log) : '')->toContain('SNMP Error');
})->skip(!function_exists('snmp2_real_walk'), 'ext-snmp is not loaded');
