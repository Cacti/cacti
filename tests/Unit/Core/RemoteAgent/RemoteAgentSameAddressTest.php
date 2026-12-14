<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A data collector can be registered with any spelling of its IPv6 address.
 */

namespace RemoteAgentSameAddressFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_log($message, $output = false, $environ = '', $level = 0) {
}

function db_fetch_assoc($sql, $log = true, $connection = false) {
	return array(array('hostname' => 'localhost.invalid'), array('hostname' => $GLOBALS['same_address_poller']));
}

function remote_agent_auth_cache_get($key) {
	return null;
}

function remote_agent_auth_cache_set($key, $value) {
}

function gethostbyaddr($address) {
	return $GLOBALS['same_address_name'];
}

function dns_get_record($name, $type) {
	return array(array('ipv6' => '2001:DB8:0:0:0:0:0:5'));
}

/* the system resolver, which also reads the hosts file */
function gethostbynamel($name) {
	return $GLOBALS['same_address_hosts'] ?? false;
}

beforeAll(function () {
	$file = dirname(__DIR__, 4) . '/remote_agent.php';

	if (strpos(file_get_contents($file), 'function remote_agent_same_address(') !== false) {
		\cacti_fixture_source_function($file, 'remote_agent_same_address', __NAMESPACE__);
	}

	\cacti_fixture_source_function($file, 'remote_client_authorized', __NAMESPACE__);

	defined('POLLER_VERBOSITY_MEDIUM') || define('POLLER_VERBOSITY_MEDIUM', 3);
});

afterEach(function () {
	unset($_SERVER['REMOTE_ADDR'], $GLOBALS['same_address_hosts']);
});

test('a collector address is accepted in any spelling', function ($registered, $client, $name, $allowed) {
	$GLOBALS['same_address_poller'] = $registered;
	$GLOBALS['same_address_name']   = $name;
	$_SERVER['REMOTE_ADDR']         = $client;

	expect(remote_client_authorized())->toBe($allowed);
})->with(array(
	'same text'         => array('192.0.2.7', '192.0.2.7', false, true),
	'expanded IPv6'     => array('2001:0DB8:0:0:0:0:0:5', '2001:db8::5', false, true),
	'other IPv6'        => array('2001:db8::6', '2001:db8::5', false, false),
	'name with IPv6'    => array('collector.example', '2001:db8::5', 'collector.example', true),
	'name elsewhere'    => array('collector.example', '2001:db8::6', 'collector.example', false),
	'not an address'    => array('', '2001:db8::5', false, false),
));

test('a collector named only in the hosts file is confirmed by the system resolver', function ($hosts, $allowed) {
	$GLOBALS['same_address_poller'] = 'collector.example';
	$GLOBALS['same_address_name']   = 'collector.example';
	$GLOBALS['same_address_hosts']  = $hosts;
	$_SERVER['REMOTE_ADDR']         = '192.0.2.9';

	expect(remote_client_authorized())->toBe($allowed);
})->with(array(
	'resolves to the client'   => array(array('192.0.2.9'), true),
	'resolves elsewhere'       => array(array('192.0.2.10'), false),
	'does not resolve at all'  => array(false, false),
));