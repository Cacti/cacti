<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Loads the production ldap_login_process() from lib/auth.php unchanged and
 * replaces only its I/O boundaries: the directory lookups, the lockout
 * helpers, the log and the database.  Each scenario prints the message the
 * login page would show and the line written to the Cacti log.
 */

$root   = dirname(__DIR__, 3);
$source = (string) file_get_contents(getenv('CACTI_PROBE_AUTH') ?: $root . '/lib/auth.php');

/* Return the source of one top-level function, up to its closing brace in column 0. */
function probe_function_source($source, $name) {
	$start = strpos($source, "\nfunction " . $name . '(');
	$end   = $start === false ? false : strpos($source, "\n}\n", $start);

	if ($start === false || $end === false) {
		fwrite(STDERR, $name . "() not found\n");
		exit(2);
	}

	return substr($source, $start + 1, $end + 2 - $start - 1);
}

$GLOBALS['probe'] = array('search' => array(), 'auth' => array(), 'log' => array(), 'lockouts' => 0);

function get_nfilter_request_var($name) {
	return $GLOBALS['probe']['password'];
}

function __($text) {
	$args = func_get_args();
	array_shift($args);

	return $args ? vsprintf($text, $args) : $text;
}

function cacti_log($message) {
	$GLOBALS['probe']['log'][] = $message;
}

function auth_checkclear_lockout() {
}

function auth_process_lockout_check() {
	return false;
}

function auth_process_lockout() {
	$GLOBALS['probe']['lockouts']++;
}

function get_filter_request_var() {
	return $GLOBALS['probe']['realm'];
}

function get_auth_realms() {
	return array(0 => 'Local', 3 => 'LDAP', 1001 => 'Domain');
}

function cacti_ldap_search_dn() {
	return $GLOBALS['probe']['search'];
}

function cacti_ldap_auth() {
	return $GLOBALS['probe']['auth'];
}

function domains_ldap_search_dn() {
	return $GLOBALS['probe']['search'];
}

function domains_ldap_auth() {
	return $GLOBALS['probe']['auth'];
}

function db_fetch_row_prepared() {
	return array('username' => 'someone');
}

$function_file = tempnam(sys_get_temp_dir(), 'cacti_ldap_probe_');

/* the search failure check the login functions call, when this lib/auth.php has it */
$helper = strpos($source, "\nfunction auth_ldap_search_account_failed(") === false ? '' : probe_function_source($source, 'auth_ldap_search_account_failed') . "\n";

file_put_contents($function_file, "<?php\n" . $helper . probe_function_source($source, 'ldap_login_process') . "\n" . probe_function_source($source, 'domains_login_process'));
require $function_file;
unlink($function_file);

$scenarios = array(
	'search_error' => array(
		'password' => 'secret',
		'search'   => array('error_num' => 2, 'error_text' => 'No such object: uid=ghost,ou=people,dc=example,dc=org'),
		'auth'     => array('error_num' => 0, 'error_text' => ''),
	),
	'bind_error' => array(
		'password' => 'secret',
		'search'   => array('error_num' => 0, 'error_text' => '', 'dn' => 'uid=real,ou=people,dc=example,dc=org'),
		'auth'     => array('error_num' => 1, 'error_text' => 'Invalid credentials for uid=real,ou=people,dc=example,dc=org'),
	),
	'success' => array(
		'password' => 'secret',
		'search'   => array('error_num' => 0, 'error_text' => '', 'dn' => 'uid=real,ou=people,dc=example,dc=org'),
		'auth'     => array('error_num' => 0, 'error_text' => ''),
	),
);

$domain = array();

foreach (array('search_error', 'bind_error') as $name) {
	$domain['domain_' . $name] = $scenarios[$name] + array('realm' => 1001, 'function' => 'domains_login_process');
}

$scenarios = array_merge(
	array_map(function ($scenario) {
		return $scenario + array('realm' => 3, 'function' => 'ldap_login_process');
	}, $scenarios),
	$domain
);

$result = array();

foreach ($scenarios as $name => $scenario) {
	$GLOBALS['probe'] = $scenario + array('log' => array(), 'lockouts' => 0);
	$error            = false;
	$error_msg        = '';

	$user = $scenario['function']('someone');

	$result[$name] = array(
		'error'    => $error,
		'message'  => $error_msg,
		'log'      => $GLOBALS['probe']['log'],
		'lockouts' => $GLOBALS['probe']['lockouts'],
		'user'     => $user,
	);
}

print json_encode($result);
