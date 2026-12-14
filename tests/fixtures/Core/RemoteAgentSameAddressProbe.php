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
 * Runs the unchanged remote_client_authorized() of remote_agent.php for a
 * client address against one registered Data Collector, with the reverse
 * lookup, DNS records and system resolver answers given, and prints whether
 * the client is allowed.
 *
 *   php RemoteAgentSameAddressProbe.php '{"poller":"collector.example","client":"192.0.2.9","name":"collector.example","hosts":["192.0.2.9"]}'
 */

namespace RemoteAgentSameAddressProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

define('POLLER_VERBOSITY_MEDIUM', 3);

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

function scenario($key, $default = null) {
	return array_key_exists($key, $GLOBALS['scenario']) ? $GLOBALS['scenario'][$key] : $default;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_log($message, $output = false, $environ = '', $level = 0) {
}

function db_fetch_assoc($sql, $log = true, $connection = false) {
	return array(array('hostname' => 'localhost.invalid'), array('hostname' => scenario('poller')));
}

function remote_agent_auth_cache_get($key) {
	return null;
}

function remote_agent_auth_cache_set($key, $value) {
}

function gethostbyaddr($address) {
	return scenario('name', false);
}

/* the DNS records of the name, false when the lookup fails */
function dns_get_record($name, $type) {
	return scenario('dns', array(array('ipv6' => '2001:DB8:0:0:0:0:0:5')));
}

/* the system resolver, which also reads the hosts file */
function gethostbynamel($name) {
	return scenario('hosts', false);
}

$file = dirname(__DIR__, 3) . '/remote_agent.php';

\cacti_fixture_source_function($file, 'remote_agent_same_address', __NAMESPACE__);
\cacti_fixture_source_function($file, 'remote_client_authorized', __NAMESPACE__);

$_SERVER['REMOTE_ADDR'] = $scenario['client'];

print json_encode(array('allowed' => remote_client_authorized()));
