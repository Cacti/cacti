<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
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

function read_config_option($name) {
	return $name === 'auth_method' ? $GLOBALS['realm_binding_configured'] : '';
}

function get_nfilter_request_var($name) {
	return $name === 'login_password' ? 'secret' : '';
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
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

function auth_login_is_valid_domain_realm($realm) {
	return $realm === 1001;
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
	// the realm may arrive as the configured method's string; compare its value
	$GLOBALS['realm_binding_template_realm'] = (int) $realm;

	return array('id' => 9, 'username' => $username, 'realm' => $realm);
}

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function realm_binding_sign_in($configured, $posted) {
	$GLOBALS['realm_binding_configured']     = $configured;
	$GLOBALS['realm_binding_process']        = null;
	$GLOBALS['realm_binding_template_realm'] = null;

	$vars = \cacti_fixture_source_block(
		dirname(__DIR__, 3) . '/auth_login.php',
		__NAMESPACE__,
		'~\n\t(if \(\$auth_method > 2 && \$frv_realm <= 1\) \{.*?\$user = auth_login_create_user_from_template\(\$username, \$realm\);\n\t\})~s',
		array(
			'auth_method' => $configured,
			'frv_realm'   => $posted,
			'username'    => 'newuser',
			'user'        => array(),
			'error'       => false,
			'error_msg'   => '',
		)
	);

	return array($GLOBALS['realm_binding_process'], $GLOBALS['realm_binding_template_realm'], $vars['error']);
}

test('a new user gets the realm of the method that signed them in', function ($configured, $posted, $process, $realm) {
	expect(realm_binding_sign_in($configured, $posted))->toBe(array($process, $realm, false));
})->with(array(
	'local, form realm 0'                  => array('1', 0, 'local', 0),
	'local, form realm 1'                  => array('1', 1, 'local', 0),
	'local, form realm of a domain'        => array('1', 1001, 'local', 0),
	'Web Basic, form realm 0'              => array('2', 0, 'basic', 2),
	'Web Basic, form realm 2'              => array('2', 2, 'basic', 2),
	'Web Basic, form realm 3'              => array('2', 3, 'basic', 2),
	'LDAP, Local picked'                   => array('3', 0, 'local', 0),
	'LDAP, Local picked as realm 1'        => array('3', 1, 'local', 0),
	'LDAP, LDAP picked'                    => array('3', 3, 'ldap', 3),
	'LDAP, older LDAP dropdown value'      => array('3', 2, 'ldap', 3),
	'LDAP, form realm of a domain'         => array('3', 1001, 'ldap', 3),
	'Domains, Local picked'                => array('4', 0, 'local', 0),
	'Domains, Local picked as realm 1'     => array('4', 1, 'local', 0),
	'Domains, enabled domain picked'       => array('4', 1001, 'domains', 1001),
));

test('a Domains sign-in with a realm that is not an enabled domain is refused', function ($posted) {
	expect(realm_binding_sign_in('4', $posted))->toBe(array(null, null, true));
})->with(array(
	'Web Basic realm' => array(2),
	'LDAP realm'      => array(3),
	'unknown domain'  => array(1002),
));
