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
 * The MikroTik templates poll objects that many devices do not implement, such
 * as ipCidrRouteNumber.  When the SNMP extension reports "No Such Object" for
 * one, cacti_snmp_get() must return U without a WARNING in the Cacti log, while
 * a timeout or any other failure is still logged.  The real function runs here;
 * only the extension call is replaced through its native_get parameter.
 */

$root = dirname(__DIR__, 4);

(function () use ($root) {
	global $config;

	$config['include_path'] = $root . '/include';
	$config['base_path']    = $root;

	require_once $root . '/lib/snmp.php';
})();

/**
 * Path of the log file the poll writes to.
 *
 * @return string The path.
 */
function snmp_absent_log_path() {
	return sys_get_temp_dir() . '/cacti-snmp-absent-' . getmypid() . '.log';
}

/**
 * Poll one object with the extension answer queued, and read back the log.
 *
 * @param mixed  $result      What the extension returns.
 * @param string $warning     Warning the extension raises first.
 * @param array  $credentials The community, authentication and privacy pass phrases of the device.
 *
 * @return array The value returned and the Cacti log text written during the poll.
 */
function snmp_absent_poll($result, $warning = '', $credentials = array('public', '', '')) {
	global $config;

	$log = snmp_absent_log_path();

	if (is_file($log)) {
		unlink($log);
	}

	$GLOBALS['snmp_absent_saved'] = array($config['php_snmp_support'], $config['config_options_array']);

	$config['php_snmp_support']     = true;
	$config['config_options_array'] = array(
		'path_cactilog'   => $log,
		'log_destination' => 1,
		'log_verbosity'   => POLLER_VERBOSITY_LOW,
		'snmp_retries'    => 0
	);

	list($community, $auth_pass, $priv_pass) = $credentials;

	$value = cacti_snmp_get('192.0.2.1', $community, '1.3.6.1.2.1.4.24.3.0', 2, 'probe', $auth_pass, 'SHA', $priv_pass, 'AES', '', 161, 500, 0, 'SNMP', '', SNMP_STRING_OUTPUT_GUESS,
		function() use ($result, $warning) {
			if ($warning !== '') {
				trigger_error($warning, E_USER_WARNING);
			}

			return $result;
		});

	return array($value, is_file($log) ? file_get_contents($log) : '');
}

afterEach(function () {
	global $config;

	if (isset($GLOBALS['snmp_absent_saved'])) {
		list($config['php_snmp_support'], $config['config_options_array']) = $GLOBALS['snmp_absent_saved'];

		unset($GLOBALS['snmp_absent_saved']);
	}

	if (is_file(snmp_absent_log_path())) {
		unlink(snmp_absent_log_path());
	}
});

test('a device without the object reads U and is not logged as a warning', function ($warning) {
	list($value, $logged) = snmp_absent_poll(false, $warning);

	expect($value)->toBe('U')
		->and($logged)->toBe('');
})->with(array(
	'no such object'   => array("snmp2_get(): Error in packet at 'iso.3.6.1.2.1.4.24.3.0': No Such Object available on this agent at this OID"),
	'no such instance' => array('snmp2_get(): No Such Instance currently exists at this OID'),
	'end of mib'       => array('snmp2_get(): Error in packet at \'iso.3.6.1.2.1.4.24.3.0\': No more variables left in this MIB View (It is past the end of the MIB tree)')
));

test('a value from the device is returned unchanged', function () {
	list($value, $logged) = snmp_absent_poll('INTEGER: 42');

	expect($value)->toBe('42')
		->and($logged)->toBe('');
});

test('a real failure still reads U and is logged as a warning with its reason', function ($warning, $reason) {
	list($value, $logged) = snmp_absent_poll(false, $warning);

	expect($value)->toBe('U')
		->and($logged)->toContain("WARNING: SNMP Error:'" . $reason . "', Device:'192.0.2.1', OID:'1.3.6.1.2.1.4.24.3.0'");
})->with(array(
	'timeout'        => array('snmp2_get(): No response from 192.0.2.1:161', 'No response from the device'),
	'authentication' => array('snmp3_get(): Fatal error: Authentication failure (incorrect password, community or key)', 'Authentication failure (incorrect password, community or key)'),
	'unknown user'   => array('snmp3_get(): Fatal error: Unknown user name', 'Unknown user name'),
	'unknown host'   => array('snmp2_get(): php_network_getaddresses: getaddrinfo for nohost.invalid failed: Name or service not known', 'Unknown host'),
	'no message'     => array('', '')
));

/* dummy credentials; the extension copies a pass phrase it cannot turn into a key into its warning */
const SNMP_ABSENT_CREDENTIALS = array('community-dummy', 'authpw7', 'privpw7');

test('a pass phrase the extension cannot use is logged as a reason, never as the pass phrase', function ($warning, $reason) {
	list($value, $logged) = snmp_absent_poll(false, $warning, SNMP_ABSENT_CREDENTIALS);

	expect($value)->toBe('U')
		->and($logged)->toContain("WARNING: SNMP Error:'" . $reason . "', Device:'192.0.2.1'")
		->and($logged)->not->toContain('authpw7')
		->and($logged)->not->toContain('privpw7');
})->with(array(
	'short privacy'        => array('snmp3_get(): Error generating a key for privacy pass phrase \'privpw7\': Generic error (The supplied password length is too short.)', 'The SNMPv3 privacy pass phrase is shorter than the 8 characters SNMPv3 requires'),
	'short authentication' => array('snmp3_get(): Error generating a key for authentication pass phrase \'authpw7\': Generic error (The supplied password length is too short.)', 'The SNMPv3 authentication pass phrase is shorter than the 8 characters SNMPv3 requires'),
	'other key error'      => array('snmp3_get(): Error generating a key for privacy pass phrase \'privpw7\': Generic error', 'Unable to generate a key from the SNMPv3 privacy pass phrase'),
	/* a credential that contains a recognised word must not decide the reason */
	'credential as word'   => array('snmp3_get(): Error generating a key for privacy pass phrase \'Timeout\': Generic error (The supplied password length is too short.)', 'The SNMPv3 privacy pass phrase is shorter than the 8 characters SNMPv3 requires'),
));

test('an unrecognised warning is logged with each credential redacted', function ($warning, $expected) {
	list($value, $logged) = snmp_absent_poll(false, $warning, SNMP_ABSENT_CREDENTIALS);

	expect($value)->toBe('U')
		->and($logged)->toContain("WARNING: SNMP Error:'" . $expected . "', Device:'192.0.2.1'")
		->and($logged)->not->toContain('community-dummy')
		->and($logged)->not->toContain('authpw7')
		->and($logged)->not->toContain('privpw7');
})->with(array(
	'community'        => array('snmp2_get(): Odd failure for community-dummy here', 'snmp2_get(): Odd failure for [REDACTED] here'),
	'quoted auth'      => array('snmp3_get(): Odd failure for \'authpw7\'', 'snmp3_get(): Odd failure for \'[REDACTED]\''),
	'double priv'      => array('snmp3_get(): Odd failure for "privpw7"', 'snmp3_get(): Odd failure for "[REDACTED]"'),
	'line break'       => array("snmp3_get(): Odd\nfailure privpw7", 'snmp3_get(): Odd failure [REDACTED]'),
));

test('a quoted pass phrase that matches no credential is still redacted', function ($warning, $expected) {
	expect(cacti_snmp_redact_secrets($warning))->toBe($expected);
})->with(array(
	'single quote'    => array('Bad pass phrase \'other-value\': Generic error', 'Bad pass phrase \'[REDACTED]\': Generic error'),
	'quote in value'  => array('Bad pass phrase \'it\'s-secret\': Generic error', 'Bad pass phrase \'[REDACTED]\': Generic error'),
	'no closing'      => array('Bad passphrase "unterminated value', 'Bad passphrase "[REDACTED]'),
	'nothing quoted'  => array('No response from 192.0.2.1:161', 'No response from 192.0.2.1:161'),
));

test('a short credential does not hide a recognised reason', function () {
	list($value, $logged) = snmp_absent_poll(false, 'snmp3_get(): Fatal error: Authentication failure (incorrect password, community or key)', array('e', 'key', 'privpw78'));

	expect($logged)->toContain("WARNING: SNMP Error:'Authentication failure (incorrect password, community or key)'");
});

test('a credential HTML-escaped in the warning is redacted', function () {
	expect(cacti_snmp_redact_secrets('Odd ' . htmlspecialchars('pw<&>"q\'1', ENT_QUOTES) . ' and ' . htmlspecialchars('pw<&>"q\'1', ENT_COMPAT), array('pw<&>"q\'1')))->toBe('Odd [REDACTED] and [REDACTED]');
});

test('credentials are redacted longest first and empty ones are ignored', function () {
	expect(cacti_snmp_redact_secrets('keys abc and abcdef', array('abc', 'abcdef', '', null)))->toBe('keys [REDACTED] and [REDACTED]')
		->and(cacti_snmp_redact_secrets('it\\\'s here', array("it's")))->toBe('[REDACTED] here')
		->and(cacti_snmp_failure_reason(''))->toBe('');
});

test('the SNMP extension\'s own key warning never puts a pass phrase in the log', function () {
	global $config;

	$log = snmp_absent_log_path();
	$GLOBALS['snmp_absent_saved'] = array($config['php_snmp_support'], $config['config_options_array']);

	$config['php_snmp_support']     = true;
	$config['config_options_array'] = array(
		'path_cactilog'   => $log,
		'log_destination' => 1,
		'log_verbosity'   => POLLER_VERBOSITY_LOW,
		'snmp_retries'    => 0
	);

	/* net-snmp refuses to make a key from a 7 character pass phrase before anything is sent.
	 * Like Cacti's IgnoreErrorHandler(), which runs before the @ check, this handler copies a
	 * warning holding an ignored word such as "Timeout" into $snmp_error; get_raw and getnext
	 * log $snmp_error, so the pass phrase "Timeout" reaches their log line unless it is redacted. */
	set_error_handler(function($level, $message) {
		global $snmp_error;

		if (stripos($message, 'Timeout') !== false) {
			$snmp_error = $message;
		}

		return true;
	});

	try {
		foreach (array('cacti_snmp_get', 'cacti_snmp_get_raw', 'cacti_snmp_getnext') as $function) {
			expect($function('127.0.0.1', 'community-dummy', '1.3.6.1.2.1.1.5.0', 3, 'probe', 'authpass1', 'SHA', 'Timeout', 'AES', '', 161, 500, 0))->toBe('U', $function);
		}
	} finally {
		restore_error_handler();
	}

	$logged = is_file($log) ? file_get_contents($log) : '';

	expect(substr_count($logged, "WARNING: SNMP Error:'The SNMPv3 privacy pass phrase is shorter than the 8 characters SNMPv3 requires', Device:'127.0.0.1'"))->toBe(3)
		->and($logged)->not->toContain("'Timeout'")
		->and($logged)->not->toContain('authpass1');
})->skip(!function_exists('snmp3_get'), 'the SNMP extension is not loaded');

test('the SNMP warning handler is removed after each poll', function () {
	snmp_absent_poll(false, 'snmp2_get(): No Such Object available on this agent at this OID');

	$seen = array();

	set_error_handler(function($level, $message) use (&$seen) {
		$seen[] = $message;

		return true;
	});
	trigger_error('after', E_USER_WARNING);
	restore_error_handler();

	expect($seen)->toBe(array('after'));
});

test('device text that starts like the end of view message is kept', function () {
	expect(format_snmp_string('STRING: "No more spare ports"', false))->toBe('No more spare ports')
		->and(format_snmp_string('No more variables left in this MIB View (It is past the end of the MIB tree)', false))->toBe('');
});
