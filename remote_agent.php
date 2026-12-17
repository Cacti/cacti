<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require(__DIR__ . '/include/global.php');
require_once($config['base_path'] . '/lib/api_device.php');
require_once($config['base_path'] . '/lib/api_data_source.php');
include_once($config['base_path'] . '/lib/data_query.php');
require_once($config['base_path'] . '/lib/api_graph.php');
require_once($config['base_path'] . '/lib/api_tree.php');
require_once($config['base_path'] . '/lib/data_query.php');
require_once($config['base_path'] . '/lib/html_form_template.php');
require_once($config['base_path'] . '/lib/ping.php');
require_once($config['base_path'] . '/lib/poller.php');
require_once($config['base_path'] . '/lib/rrd.php');
require_once($config['base_path'] . '/lib/snmp.php');
require_once($config['base_path'] . '/lib/sort.php');
require_once($config['base_path'] . '/lib/template.php');
require_once($config['base_path'] . '/lib/utility.php');

$debug = false;

if ($config['poller_id'] > 1 && $config['connection'] == 'online') {
	if (get_nfilter_request_var('action') == 'runquery') {
		db_force_remote_cnn();
	}

	$poller_db_cnn_id = $remote_db_cnn_id;
} else {
	$poller_db_cnn_id = false;
}

if (!remote_client_authorized()) {
	print 'FATAL: Client authorization failed.  You are not authorized to use this service';
	exit;
}

set_default_action();

switch (get_request_var('action')) {
	case 'polldata':
		// Only let realtime polling run for a short time
		ini_set('max_execution_time', read_config_option('script_timeout'));

		debug('Start: Poling Data for Realtime');
		poll_for_data();
		debug('End: Poling Data for Realtime');

		break;
	case 'runquery':
		debug('Start: Running Data Query');
		run_remote_data_query();
		debug('End: Running Data Query');

		break;
	case 'ping':
		debug('Start: Pinging Device');
		ping_device();
		debug('End: Pinging Device');

		break;
	case 'snmpget':
		debug('Start: Performing SNMP Get Request');
		get_snmp_data();
		debug('End: Performing SNMP Get Request');

		break;
	case 'snmpwalk':
		debug('Start: Performing SNMP Walk Request');
		get_snmp_data_walk();
		debug('End: Performing SNMP Walk Request');

		break;
	case 'graph_json':
		debug('Start: Performing Graph Request');
		get_graph_data();
		debug('End: Performing Graph Request');

		break;
	case 'discover':
		debug('Start:Performing Network Discovery Request');
		run_remote_discovery();
		debug('End:Performing Network Discovery Request');

		break;
	default:
		if (!api_plugin_hook_function('remote_agent', get_request_var('action'))) {
			debug('WARNING: Unknown Agent Request');
			print 'Unknown Agent Request';
		}
}

exit;

/**
 * Debug. Used as part of Cacti's remote agent functionality.
 *
 * @param mixed $message The message.
 *
 * @return void No value is returned.
 */
function debug($message) {
	global $debug;

	if ($debug) {
		cacti_log("REMOTE DEBUG: " . trim($message), false, 'WEBSVCS');
	}
}

/**
 * Handles the remote agent strip domain. Used as part of Cacti's remote agent functionality.
 *
 * @param mixed $host The host.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function remote_agent_strip_domain($host) {
	if (strpos($host, '.') !== false) {
		$parts = explode('.', $host);
		return $parts[0];
	} else {
		return $host;
	}
}

/**
 * Handles the remote agent auth cache get. Used as part of Cacti's remote agent functionality.
 *
 * @param mixed $key The key.
 *
 * @return bool|null The cached boolean result, or null on a cache miss.
 */
function remote_agent_auth_cache_get($key) {
	if (function_exists('apcu_fetch')) {
		$success = false;
		$result = apcu_fetch($key, $success);

		if ($success) {
			return (bool)$result;
		}
	}

	return null;
}

/**
 * Handles the remote agent auth cache set. Used as part of Cacti's remote agent functionality.
 *
 * @param mixed $key The key.
 * @param mixed $value The value.
 * @param int $ttl The ttl.
 *
 * @return void No value is returned.
 */
function remote_agent_auth_cache_set($key, $value, $ttl = 30) {
	if (function_exists('apcu_store')) {
		apcu_store($key, (bool)$value, $ttl);
	}
}

/**
 * Compare two IP addresses, because IPv6 has several spellings of one address.
 *
 * @param string $configured The configured or resolved address.
 * @param string $client The address of the client.
 *
 * @return bool True when both are the same address.
 */
function remote_agent_same_address($configured, $client) {
	if ($configured === $client) {
		return true;
	}

	$packed = @inet_pton((string) $configured);

	return $packed !== false && $packed === @inet_pton((string) $client);
}

/**
 * Handles the remote client authorized. Used as part of Cacti's remote agent functionality.
 *
 * @return bool True on success, false otherwise.
 */
function remote_client_authorized() {
	global $config, $poller_db_cnn_id;

	/* GHSA-h96j-8xhc-2p3w: authorize on the genuine TCP peer, not
	 * get_client_addr(), which honours client-settable proxy headers
	 * (X-Forwarded-For, etc.). A remote data collector connects directly, so a
	 * forwarded header must never be allowed to decide this access check. A
	 * proxied deployment must list the proxy's own address as a poller. */
	$client_addr = $_SERVER['REMOTE_ADDR'] ?? false;
	if ($client_addr === false) {
		return false;
	}

	if (!filter_var($client_addr, FILTER_VALIDATE_IP)) {
		cacti_log('ERROR: Invalid remote agent client IP Address.  Exiting');
		return false;
	}

	$pollers = db_fetch_assoc('SELECT * FROM poller WHERE disabled = ""', true, $poller_db_cnn_id);

	if (cacti_sizeof($pollers) <= 1) {
		cacti_log("Unauthorized remote agent access attempt from $client_addr", false, 'SECURITY');

		return false;
	}

	$allowed_hostnames = array();

	foreach($pollers as $poller) {
		$poller_host = trim($poller['hostname']);

		if ($poller_host === '') {
			continue;
		}

		/* Fast-path: the same IP address requires no DNS lookups */
		if (remote_agent_same_address($poller_host, $client_addr)) {
			return true;
		}

		if (!filter_var($poller_host, FILTER_VALIDATE_IP)) {
			$allowed_hostnames[] = strtolower(rtrim($poller_host, '.'));
		}
	}

	if (!cacti_sizeof($allowed_hostnames)) {
		cacti_log("Unauthorized remote agent access attempt from $client_addr", false, 'SECURITY');

		return false;
	}

	sort($allowed_hostnames);
	$cache_key = 'remote_agent_auth:' . md5($client_addr . '|' . implode(',', $allowed_hostnames));
	$cached = remote_agent_auth_cache_get($cache_key);
	if ($cached !== null) {
		return $cached;
	}

	$client_name = gethostbyaddr($client_addr);

	if ($client_name === false || $client_name == $client_addr) {
		cacti_log('NOTE: Unable to resolve hostname from address ' . $client_addr, false, 'WEBUI', POLLER_VERBOSITY_MEDIUM);
		cacti_log("Unauthorized remote agent access attempt from $client_addr", false, 'SECURITY');
		remote_agent_auth_cache_set($cache_key, false);

		return false;
	}

	$normalized_client_name = strtolower(rtrim($client_name, '.'));

	if (!in_array($normalized_client_name, $allowed_hostnames, true)) {
		cacti_log("Unauthorized remote agent access attempt from $client_name ($client_addr)", false, 'SECURITY');
		remote_agent_auth_cache_set($cache_key, false);

		return false;
	}

	/* Forward-verify PTR result to prevent DNS spoofing.  The reverse lookup
	 * goes through the system resolver, which also reads the hosts file, so the
	 * forward lookup must accept its answers as well as those of DNS. */
	$forward_records = dns_get_record($client_name, DNS_A | DNS_AAAA);
	$forward_match   = false;

	if (!is_array($forward_records)) {
		$forward_records = array();
	}

	$resolved = gethostbynamel($client_name);

	if (is_array($resolved)) {
		foreach ($resolved as $ip) {
			$forward_records[] = array('ip' => $ip);
		}
	}

	foreach ($forward_records as $record) {
		$ip = isset($record['ip']) ? $record['ip'] : (isset($record['ipv6']) ? $record['ipv6'] : '');

		if (remote_agent_same_address($ip, $client_addr)) {
			$forward_match = true;
			break;
		}
	}

	if (!$forward_match) {
		$safe_name = preg_replace('/[^a-zA-Z0-9.\-:]/', '', $client_name);
		cacti_log('WARNING: PTR record for ' . $client_addr . ' resolves to ' . $safe_name . ' but forward lookup does not match. Rejecting.', false, 'SECURITY');
		remote_agent_auth_cache_set($cache_key, false);

		return false;
	}

	remote_agent_auth_cache_set($cache_key, true);

	return true;
}

/**
 * Checks that the user a Remote Agent graph request is made for is an existing, enabled user.
 * Used as part of Cacti's remote agent functionality.
 *
 * @param mixed $user_id The user id from the request.
 *
 * @return int|false The user id, or false when there is no such enabled user.
 */
function remote_agent_validate_effective_user($user_id) {
	if (!is_numeric($user_id) || $user_id < 1) {
		return false;
	}

	$enabled = db_fetch_cell_prepared('SELECT enabled
		FROM user_auth
		WHERE id = ?',
		array($user_id));

	return $enabled == 'on' ? (int) $user_id : false;
}

/**
 * Retrieves the graph data. Used as part of Cacti's remote agent functionality.
 *
 * @return bool True on success, false otherwise.
 */
function get_graph_data() {
	get_filter_request_var('graph_start');
	get_filter_request_var('graph_end');
	get_filter_request_var('graph_height');
	get_filter_request_var('graph_width');
	get_filter_request_var('local_graph_id');
	get_filter_request_var('rra_id');
	get_filter_request_var('graph_theme', FILTER_CALLBACK, array('options' => 'sanitize_search_string'));
	get_filter_request_var('graph_nolegend', FILTER_CALLBACK, array('options' => 'sanitize_search_string'));
	get_filter_request_var('effective_user');

	$local_graph_id   = get_filter_request_var('local_graph_id');
	$rra_id           = get_filter_request_var('rra_id');

	$graph_data_array = array();

	/* override: graph start time (unix time) */
	if (!isempty_request_var('graph_start') && get_request_var('graph_start') < FILTER_VALIDATE_MAX_DATE_AS_INT) {
		$graph_data_array['graph_start'] = get_request_var('graph_start');
	}

	/* override: graph end time (unix time) */
	if (!isempty_request_var('graph_end') && get_request_var('graph_end') < FILTER_VALIDATE_MAX_DATE_AS_INT) {
		$graph_data_array['graph_end'] = get_request_var('graph_end');
	}

	/* override: graph height (in pixels) */
	if (!isempty_request_var('graph_height') && get_request_var('graph_height') < 3000) {
		$graph_data_array['graph_height'] = get_request_var('graph_height');
	}

	/* override: graph width (in pixels) */
	if (!isempty_request_var('graph_width') && get_request_var('graph_width') < 3000) {
		$graph_data_array['graph_width'] = get_request_var('graph_width');
	}

	/* override: skip drawing the legend? */
	if (!isempty_request_var('graph_nolegend')) {
		$graph_data_array['graph_nolegend'] = get_request_var('graph_nolegend');
	}

	/* print RRDtool graph source? */
	if (!isempty_request_var('show_source')) {
		$graph_data_array['print_source'] = get_request_var('show_source');
	}

	/* disable cache check */
	if (isset_request_var('disable_cache')) {
		$graph_data_array['disable_cache'] = true;
	}

	/* set the theme */
	if (isset_request_var('graph_theme')) {
		$graph_data_array['graph_theme'] = cacti_validate_theme(get_request_var('graph_theme'));
	}

	/* validate the effective user when authentication is active */
	if (isset_request_var('effective_user')) {
		$user = remote_agent_validate_effective_user(get_request_var('effective_user'));

		if ($user === false) {
			http_response_code(403);
			cacti_log('WARNING: Rejected a Remote Agent graph request for an unknown or disabled effective user.', false, 'SECURITY');

			return false;
		}
	} elseif (read_config_option('auth_method') != 0) {
		http_response_code(403);
		cacti_log('WARNING: Rejected a Remote Agent graph request missing an effective user.', false, 'SECURITY');

		return false;
	} else {
		$user = 0;
	}

	$graph_data_array['graphv'] = true;

	$xport_options = array();

	print @rrdtool_function_graph($local_graph_id, $rra_id, $graph_data_array, null, $xport_options, $user);

	return true;
}

/**
 * Retrieves the SNMP data. Used as part of Cacti's remote agent functionality.
 *
 * @return void No value is returned.
 */
function get_snmp_data() {
	$host_id = get_filter_request_var('host_id');
	$oid     = get_nfilter_request_var('oid');

	if (!is_string($oid) || !preg_match('/^[0-9.]+$/', $oid)) {
		print 'U';
		return;
	}

	$output = '';

	if (!empty($host_id)) {
		$host = db_fetch_row_prepared('SELECT * FROM host WHERE id = ?', array($host_id));

		if (!cacti_sizeof($host)) {
			print 'U';
			return;
		}

		$session = cacti_snmp_session($host['hostname'], $host['snmp_community'], $host['snmp_version'],
			$host['snmp_username'], $host['snmp_password'], $host['snmp_auth_protocol'], $host['snmp_priv_passphrase'],
			$host['snmp_priv_protocol'], $host['snmp_context'], $host['snmp_engine_id'], $host['snmp_port'],
			$host['snmp_timeout'], $host['ping_retries'], $host['max_oids']);

		if ($session === false) {
			$output = 'U';
		} else {
			$output = cacti_snmp_session_get($session, $oid);
			$session->close();
		}
	}

	print $output;
}

/**
 * Retrieves the SNMP data walk. Used as part of Cacti's remote agent functionality.
 *
 * @return void No value is returned.
 */
function get_snmp_data_walk() {
	$host_id = get_filter_request_var('host_id');
	$oid     = get_nfilter_request_var('oid');

	if (!is_string($oid) || !preg_match('/^[0-9.]+$/', $oid)) {
		print 'U';
		return;
	}

	$output = array();

	if (!empty($host_id)) {
		$host = db_fetch_row_prepared('SELECT * FROM host WHERE id = ?', array($host_id));

		if (!cacti_sizeof($host)) {
			print 'U';
			return;
		}

		$session = cacti_snmp_session($host['hostname'], $host['snmp_community'], $host['snmp_version'],
			$host['snmp_username'], $host['snmp_password'], $host['snmp_auth_protocol'], $host['snmp_priv_passphrase'],
			$host['snmp_priv_protocol'], $host['snmp_context'], $host['snmp_engine_id'], $host['snmp_port'],
			$host['snmp_timeout'], $host['ping_retries'], $host['max_oids']);

		if ($session === false) {
			$output = 'U';
		} else {
			$output = cacti_snmp_session_walk($session, $oid);
			$session->close();
		}
	}

	if (cacti_sizeof($output)) {
		print json_encode($output);
	} else {
		print 'U';
	}
}

/**
 * Handles the ping device. Used as part of Cacti's remote agent functionality.
 *
 * @return void No value is returned.
 */
function ping_device() {
	$host_id = get_filter_request_var('host_id');
	api_device_ping_device($host_id, true);
}

/**
 * Handles the poll for data. Used as part of Cacti's remote agent functionality.
 *
 * @return void The polled results, or an empty list for a malformed poller ID, are printed as JSON.
 */
function poll_for_data() {
	global $config;

	$local_data_ids = get_nfilter_request_var('local_data_ids');
	$host_id        = get_filter_request_var('host_id');
	$poller_id      = get_nfilter_request_var('poller_id');
	$return         = array();

	/* ensure we have a valid poller_id, the main server reads an empty list as no data */
	if (!is_string($poller_id) || !preg_match('/^[a-z0-9]+$/i', $poller_id)) {
		print json_encode(array());

		return;
	}

	$i = 0;

	if (cacti_sizeof($local_data_ids)) {
		foreach($local_data_ids as $local_data_id) {
			input_validate_input_number($local_data_id);

			$items = db_fetch_assoc_prepared('SELECT *
				FROM poller_item
				WHERE host_id = ?
				AND local_data_id = ?',
				array($host_id, $local_data_id));

			$script_server_calls = db_fetch_cell_prepared('SELECT COUNT(*)
				FROM poller_item
				WHERE host_id = ?
				AND local_data_id = ?
				AND action = 2',
				array($host_id, $local_data_id));

			if (cacti_sizeof($items)) {
				foreach($items as $item) {
					switch ($item['action']) {
					case POLLER_ACTION_SNMP: /* snmp */
						if (($item['snmp_version'] == 0) || (($item['snmp_community'] == '') && ($item['snmp_version'] != 3))) {
							$output = 'U';
						} else {
							/* several devices can share a hostname, so read the requested one */
							$host = db_fetch_row_prepared('SELECT ping_retries, max_oids FROM host WHERE id = ?', array($host_id));

							if (!cacti_sizeof($host)) {
								$host['ping_retries'] = 1;
								$host['max_oids']     = 1;
							}

							$session = cacti_snmp_session($item['hostname'], $item['snmp_community'], $item['snmp_version'],
								$item['snmp_username'], $item['snmp_password'], $item['snmp_auth_protocol'], $item['snmp_priv_passphrase'],
								$item['snmp_priv_protocol'], $item['snmp_context'], $item['snmp_engine_id'], $item['snmp_port'],
								$item['snmp_timeout'], $host['ping_retries'], $host['max_oids']);

							if ($session === false) {
								$output = 'U';
							} else {
								$output = cacti_snmp_session_get($session, $item['arg1']);
								$session->close();
							}

							if (prepare_validate_result($output) === false) {
								if (strlen($output) > 20) {
									$strout = 20;
								} else {
									$strout = strlen($output);
								}

								$output = 'U';
							}
						}

						$return[$i]['value']         = $output;
						$return[$i]['rrd_name']      = $item['rrd_name'];
						$return[$i]['local_data_id'] = $local_data_id;

						break;
					case POLLER_ACTION_SCRIPT: /* script (popen) */
						$output = trim(exec_poll($item['arg1']));

						if (prepare_validate_result($output) === false) {
							if (strlen($output) > 20) {
								$strout = 20;
							} else {
								$strout = strlen($output);
							}

							$output = 'U';
						}

						$return[$i]['value']         = $output;
						$return[$i]['rrd_name']      = $item['rrd_name'];
						$return[$i]['local_data_id'] = $local_data_id;

						break;
					case POLLER_ACTION_SCRIPT_PHP: /* script (php script server) */
						$cactides = array(
							0 => array('pipe', 'r'), // stdin is a pipe that the child will read from
							1 => array('pipe', 'w'), // stdout is a pipe that the child will write to
							2 => array('pipe', 'w')  // stderr is a pipe to write to
						);

						$cactiphp = false;

						/* without a script server the item is answered with U */
						$using_proc_function = false;

						if (function_exists('proc_open')) {
							$php_bin  = cacti_escapeshellcmd(read_config_option('path_php_binary'));
							$srv_path = cacti_escapeshellarg($config['base_path'] . '/script_server.php');
							$cactiphp = proc_open($php_bin . ' -q ' . $srv_path . ' realtime ' . cacti_escapeshellarg($poller_id), $cactides, $pipes);
						}

						if (is_resource($cactiphp)) {
							$output = fgets($pipes[1], 1024);

							if (substr_count((string) $output, 'Started') != 0) {
								$using_proc_function = true;
							} else {
								/* the script server is started through a shell, so a missing or failing PHP binary
								 * still yields a process; end it rather than write to its pipes */
								cacti_log('ERROR: The PHP Script Server did not report its start', false, 'POLLER');

								foreach ($pipes as $pipe) {
									fclose($pipe);
								}

								proc_terminate($cactiphp);
								proc_close($cactiphp);
							}
						} else {
							cacti_log('ERROR: Unable to start the PHP Script Server', false, 'POLLER');
						}

						if ($using_proc_function == true) {
							$output = trim(str_replace("\n", '', exec_poll_php($item['arg1'], $using_proc_function, $pipes, $cactiphp)));

							if (prepare_validate_result($output) === false) {
								if (strlen($output) > 20) {
									$strout = 20;
								} else {
									$strout = strlen($output);
								}

								$output = 'U';
							}
						} else {
							$output = 'U';
						}

						$return[$i]['value']         = $output;
						$return[$i]['rrd_name']      = $item['rrd_name'];
						$return[$i]['local_data_id'] = $local_data_id;

						if (($using_proc_function == true) && ($script_server_calls > 0)) {
							/* close php server process */
							fwrite($pipes[0], "quit\r\n");
							fclose($pipes[0]);
							fclose($pipes[1]);
							fclose($pipes[2]);

							$return_value = proc_close($cactiphp);
						}

						break;
					}

					$i++;
				}
			}
		}
	}

	print json_encode($return);
}

/**
 * Handles the run remote data query. Used as part of Cacti's remote agent functionality.
 *
 * @return void No value is returned.
 */
function run_remote_data_query() {
	$host_id = get_filter_request_var('host_id');
	$data_query_id = get_filter_request_var('data_query_id');

	if ($host_id > 0 && $data_query_id > 0) {
		run_data_query($host_id, $data_query_id);
	}
}

/**
 * Handles the run remote discovery. Used as part of Cacti's remote agent functionality.
 *
 * @return void No value is returned.
 */
function run_remote_discovery() {
	global $config;

	$poller_id = cacti_escapeshellarg($config['poller_id']);
	$network   = cacti_escapeshellarg(get_filter_request_var('network'));
	$php       = cacti_escapeshellcmd(read_config_option('path_php_binary'));
	$path      = cacti_escapeshellarg($config['base_path'] . '/poller_automation.php');

	$options   = ' --poller=' . $poller_id . ' --network=' . $network . ' --force';
	if (isset_request_var('debug')) {
		$options .= ' --debug';
	}

	exec_background($php, '-q ' . $path . $options);

	sleep(2);

	return;
}
