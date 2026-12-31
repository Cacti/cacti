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
 * The realm a new user is created in comes from the authentication method
 * that signed them in, not from the realm field of the sign-in form. Only a
 * Domains sign-in takes its realm from the form, and only for an enabled
 * domain. The unchanged sign-in dispatch of auth_login.php runs here, up to
 * the template-user step, with each sign-in method answered by the test.
 */

namespace LoginRealmBindingTest;

const POLLER_VERBOSITY_DEBUG = 5;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/auth.php', 'auth_login_is_valid_domain_realm', __NAMESPACE__);

function read_config_option($name) {
	return $name === 'auth_method' ? $GLOBALS['realm_binding_configured'] : '';
}

function get_auth_realms($login = false) {
	return $GLOBALS['realm_binding_realms'];
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
	$GLOBALS['realm_binding_log'][] = $message;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function __($text) {
	return $text;
}

function __esc($text) {
	return $text;
}

function local_auth_login_process($username) {
	$GLOBALS['realm_binding_process'] = 'local';

	return array();
}

function basic_auth_login_process($username) {
	$GLOBALS['realm_binding_process'] = 'basic';

	return array();
}

function ldap_login_process($username) {
	$GLOBALS['realm_binding_process'] = 'ldap';

	return array();
}

function domains_login_process($username) {
	$GLOBALS['realm_binding_process'] = 'domains';

	return array();
}

function get_template_account($username) {
	return 5;
}

function auth_login_create_user_from_template($username, $realm) {
	// the posted Domains realm arrives as a string; compare its value
	$GLOBALS['realm_binding_template_realm'] = (int) $realm;

	return array('id' => 9, 'username' => $username, 'realm' => $realm);
}

function realm_binding_sign_in($configured, $posted, $realms = null) {
	$GLOBALS['realm_binding_configured']     = $configured;
	$GLOBALS['realm_binding_realms']         = $realms ?? array(
		'0'    => array('name' => 'Local'),
		'1001' => array('name' => 'Example Domain'),
	);
	$GLOBALS['realm_binding_process']        = null;
	$GLOBALS['realm_binding_template_realm'] = null;
	$GLOBALS['realm_binding_log']            = array();

	$vars = \cacti_fixture_source_block(
		dirname(__DIR__, 3) . '/auth_login.php',
		__NAMESPACE__,
		'~\n\t(if \(\$auth_method > 2 && is_numeric\(\$frv_realm\) && \$frv_realm <= 1\) \{.*?\$user = auth_login_create_user_from_template\(\$username, \$realm\);\n\t\})~s',
		array(
			'auth_method' => $configured,
			'frv_realm'   => $posted,
			'username'    => 'newuser',
			'user'        => array(),
			'error'       => false,
			'error_msg'   => '',
		)
	);

	$GLOBALS['realm_binding_error_msg'] = $vars['error_msg'];

	return array($GLOBALS['realm_binding_process'], $GLOBALS['realm_binding_template_realm'], $vars['error']);
}

test('a new user gets the realm of the method that signed them in', function ($configured, $posted, $process, $realm) {
	expect(realm_binding_sign_in($configured, $posted))->toBe(array($process, $realm, false));
})->with(array(
	'local, form realm 0'                  => array('1', '0', 'local', 0),
	'local, form realm 1'                  => array('1', '1', 'local', 0),
	'local, form realm of LDAP'            => array('1', '2', 'local', 0),
	'local, form realm 3'                  => array('1', '3', 'local', 0),
	'local, form realm of a domain'        => array('1', '1001', 'local', 0),
	'local, forged form realm'             => array('1', 'admin', 'local', 0),
	'Web Basic, form realm 0'              => array('2', '0', 'basic', 2),
	'Web Basic, form realm 2'              => array('2', '2', 'basic', 2),
	'Web Basic, form realm 3'              => array('2', '3', 'basic', 2),
	'Web Basic, form realm of a domain'    => array('2', '1001', 'basic', 2),
	'LDAP, Local picked'                   => array('3', '0', 'local', 0),
	'LDAP, Local picked as realm 1'        => array('3', '1', 'local', 0),
	'LDAP, LDAP picked'                    => array('3', '3', 'ldap', 3),
	'LDAP, older LDAP dropdown value'      => array('3', '2', 'ldap', 3),
	'LDAP, form realm of a domain'         => array('3', '1001', 'ldap', 3),
	'LDAP, forged form realm'              => array('3', '99999', 'ldap', 3),
	'LDAP, hexadecimal form realm'         => array('3', '0x3E9', 'ldap', 3),
	'Domains, Local picked'                => array('4', '0', 'local', 0),
	'Domains, Local picked as realm 1'     => array('4', '1', 'local', 0),
	'Domains, enabled domain picked'       => array('4', '1001', 'domains', 1001),
));

test('a Domains sign-in with a realm that is not an enabled domain is refused', function ($posted, $realms) {
	expect(realm_binding_sign_in('4', $posted, $realms))->toBe(array(null, null, true))
		->and($GLOBALS['realm_binding_error_msg'])->toBe('Access Denied!  Login Failed.');
})->with(array(
	'Web Basic realm'           => array('2', null),
	'LDAP realm'                => array('3', null),
	'realm 1000'                => array('1000', null),
	'unknown domain'            => array('1002', null),
	'forged text realm'         => array('1001x', null),
	'decimal realm'             => array('1001.5', null),
	'exponent realm'            => array('1.001e3', null),
	'leading space realm'       => array(' 1001', null),
	'signed realm'              => array('+1001', null),
	'hexadecimal realm'         => array('0x3E9', null),
	'no enabled domains'        => array('1001', array()),
	'domain list not available' => array('1001', false),
));

test('the sign-in log names a posted realm only when it is a number', function ($configured, $posted, $logged) {
	realm_binding_sign_in($configured, $posted);

	$lines = preg_grep('/ realm /', $GLOBALS['realm_binding_log']);

	expect($lines)->not->toBeEmpty();

	foreach ($lines as $line) {
		expect($line)->toContain($logged);

		if ($logged === "invalid") {
			expect($line)->not->toContain($posted);
		}
	}
})->with(array(
	'refused Domains realm, text'      => array('4', 'not <a> realm', 'invalid'),
	'refused Domains realm, decimal'   => array('4', '1001.5', 'invalid'),
	'refused Domains realm, unknown'   => array('4', '1002', '1002'),
	'local sign-in, text realm'        => array('1', 'not <a> realm', 'invalid'),
	'LDAP sign-in, text realm'         => array('3', 'not <a> realm', 'invalid'),
));
