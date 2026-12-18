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

require('./include/auth.php');
require_once($config['base_path'] . '/lib/poller.php');

/* performing a full sync can take a lot of memory and time */
ini_set('memory_limit', '-1');
ini_set('max_execution_time', '900');

$poller_actions = array(
	1 => __('Delete'),
	2 => __('Disable'),
	3 => __('Enable'),
	5 => __('Clear Statistics'),
);

if ($config['poller_id'] == 1 && is_realm_allowed(15)) {
	$poller_actions += array(4 =>__('Full Sync'));
}

$poller_status = array(
	0 => '<span class="deviceStatus deviceUnknown">'    . __('New/Idle')     . '</span>',
	1 => '<span class="deviceStatus deviceUp">'         . __('Running')      . '</span>',
	2 => '<span class="deviceStatus deviceRecovering">' . __('Idle')         . '</span>',
	3 => '<span class="deviceStatus deviceDown">'       . __('Down')         . '</span>',
	4 => '<span class="deviceStatus deviceDisabled">'   . __('Disabled')     . '</span>',
	5 => '<span class="deviceStatus deviceDown">'       . __('Recovering')   . '</span>',
	6 => '<span class="deviceStatus deviceDown">'       . __('Heartbeat')    . '</span>',
);

/* file: pollers.php, action: edit */
$fields_poller_edit = array(
	'spacer0' => array(
		'method' => 'spacer',
		'friendly_name' => __('Data Collector Information'),
	),
	'name' => array(
		'method' => 'textbox',
		'friendly_name' => __('Name'),
		'description' => __('The primary name for this Data Collector.'),
		'value' => '|arg1:name|',
		'size' => '50',
		'default' => __('New Data Collector'),
		'max_length' => '100'
	),
	'hostname' => array(
		'method' => 'textbox',
		'friendly_name' => __('Data Collector Hostname'),
		'description' => __('The hostname for Data Collector.  It may have to be a Fully Qualified Domain name for the remote Pollers to contact it for activities such as re-indexing, Real-time graphing, etc.'),
		'value' => '|arg1:hostname|',
		'size' => '50',
		'default' => '',
		'max_length' => '100'
	),
	'timezone' => array(
		'method' => 'drop_callback',
		'friendly_name' => __('TimeZone'),
		'description' => __('The TimeZone for the Data Collector.'),
		'sql' => 'SELECT Name AS id, Name AS name FROM mysql.time_zone_name ORDER BY name',
		'action' => 'ajax_tz',
		'id' => '|arg1:timezone|',
		'value' => '|arg1:timezone|'
		),
	'notes' => array(
		'method' => 'textarea',
		'friendly_name' => __('Notes'),
		'description' => __('Notes for this Data Collectors Database.'),
		'value' => '|arg1:notes|',
		'textarea_rows' => 4,
		'textarea_cols' => 50
	),
	'spacer_collection' => array(
		'method' => 'spacer',
		'friendly_name' => __('Collection Settings'),
	),
	'processes' => array(
		'method' => 'textbox',
		'friendly_name' => __('Processes'),
		'description' => __('The number of Data Collector processes to use to spawn.'),
		'value' => '|arg1:processes|',
		'size' => '10',
		'default' => read_config_option('concurrent_processes'),
		'max_length' => '4'
	),
	'threads' => array(
		'method' => 'textbox',
		'friendly_name' => __('Threads'),
		'description' => __('The number of Spine Threads to use per Data Collector process.'),
		'value' => '|arg1:threads|',
		'size' => '10',
		'default' => read_config_option('max_threads'),
		'max_length' => '4'
	),
	'sync_interval' => array(
		'method' => 'drop_array',
		'friendly_name' => __('Sync Interval'),
		'description' => __('The polling sync interval in use.  This setting will affect how often this poller is checked and updated.'),
		'value' => '|arg1:sync_interval|',
		'default' => read_config_option('poller_sync_interval'),
		'array' => $poller_sync_intervals,
	),
	'spacer_remotedb' => array(
		'method' => 'spacer',
		'friendly_name' => __('Remote Database Connection'),
	),
	'dbhost' => array(
		'method' => 'textbox',
		'friendly_name' => __('Hostname'),
		'description' => __('The hostname for the remote database server.'),
		'value' => '|arg1:dbhost|',
		'size' => '50',
		'default' => '',
		'max_length' => '100'
	),
	'dbdefault' => array(
		'method' => 'textbox',
		'friendly_name' => __('Remote Database Name'),
		'description' => __('The name of the remote database.'),
		'value' => '|arg1:dbdefault|',
		'size' => '20',
		'default' => $database_default,
		'max_length' => '20'
	),
	'dbuser' => array(
		'method' => 'textbox',
		'friendly_name' => __('Remote Database User'),
		'description' => __('The user name to use to connect to the remote database.'),
		'value' => '|arg1:dbuser|',
		'size' => '20',
		'default' => $database_username,
		'max_length' => '20'
	),
	'dbpass' => array(
		'method' => 'textbox_password',
		'friendly_name' => __('Remote Database Password'),
		'description' => __('The user password to use to connect to the remote database.'),
		'value' => '|arg1:dbpass|',
		'size' => '40',
		'default' => '',
		'secret' => true,
		'max_length' => '64'
	),
	'dbport' => array(
		'method' => 'textbox',
		'friendly_name' => __('Remote Database Port'),
		'description' => __('The TCP port to use to connect to the remote database.'),
		'value' => '|arg1:dbport|',
		'size' => '5',
		'default' => $database_port,
		'max_length' => '5'
	),
	'dbretries' => array(
		'method' => 'textbox',
		'friendly_name' => __('Remote Database Retries'),
		'description' => __('The number of times to attempt to retry to connect to the remote database.'),
		'value' => '|arg1:dbretries|',
		'size' => '5',
		'default' => $database_retries,
		'max_length' => '5'
	),
	'dbssl' => array(
		'method' => 'checkbox',
		'friendly_name' => __('Remote Database SSL'),
		'description' => __('If the remote database uses SSL to connect, check the checkbox below.'),
		'value' => '|arg1:dbssl|',
		'default' => $database_ssl ? 'on':''
	),
	'dbsslkey' => array(
		'method' => 'textbox',
		'friendly_name' => __('Remote Database SSL Key'),
		'description' => __('The file holding the SSL Key to use to connect to the remote database.'),
		'value' => '|arg1:dbsslkey|',
		'size' => '50',
		'default' => $database_ssl_key,
		'max_length' => '255'
	),
	'dbsslcert' => array(
		'method' => 'textbox',
		'friendly_name' => __('Remote Database SSL Certificate'),
		'description' => __('The file holding the SSL Certificate to use to connect to the remote database.'),
		'value' => '|arg1:dbsslcert|',
		'size' => '50',
		'default' => $database_ssl_cert,
		'max_length' => '255'
	),
	'dbsslca' => array(
		'method' => 'textbox',
		'friendly_name' => __('Remote Database SSL Authority'),
		'description' => __('The file holding the SSL Certificate Authority to use to connect to the remote database.  This is an optional parameter that can be required by the database provider if they have started SSL using the --ssl-mode=VERIFY_CA option.'),
		'value' => '|arg1:dbsslca|',
		'size' => '50',
		'default' => $database_ssl_ca,
		'max_length' => '255'
	),
	'id' => array(
		'method' => 'hidden',
		'value' => '|arg1:id|',
	),
	'save_component_poller' => array(
		'method' => 'hidden',
		'value' => '1'
	)
);

/* set default action */
set_default_action();

switch (get_request_var('action')) {
	case 'save':
		form_save();

		break;
	case 'actions':
		form_actions();

		break;
	case 'ajax_tz':
		header('Content-Type: application/json');
		print json_encode(db_fetch_assoc_prepared('SELECT Name AS label, Name AS `value`
			FROM mysql.time_zone_name
			WHERE Name LIKE ?
			ORDER BY Name
			LIMIT ' . read_config_option('autocomplete_rows'),
			array('%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), (string) get_filter_request_var('term', FILTER_DEFAULT)) . '%')));

		break;
	case 'ping':
		csrf_require_post();

		/* the connection test takes the same permission as the fields it tests */
		if (is_realm_allowed(15)) {
			test_database_connection();
		}

		break;
	case 'edit':
		top_header();

		poller_edit();

		bottom_footer();
		break;
	default:
		top_header();

		pollers();

		bottom_footer();
		break;
}

/* --------------------------
    Global Form Functions
   -------------------------- */

/* --------------------------
    The Save Function
   -------------------------- */
/**
 * -------------------------- The Save Function --------------------------. Used as part of
 * Cacti's pollers functionality.
 *
 * @return void No value is returned.
 */

function form_save() {
	csrf_require_post();

	if (isset_request_var('save_component_poller')) {

		// Common data
		$save['id']       = get_filter_request_var('id');
		$save['name']     = form_input_validate(get_nfilter_request_var('name'), 'name', '', false, 3);
		$save['hostname'] = form_input_validate(get_nfilter_request_var('hostname'), 'hostname', '', false, 3);
		$save['timezone'] = form_input_validate(get_nfilter_request_var('timezone'), 'timezone', '', false, 3);
		$save['notes']    = form_input_validate(get_nfilter_request_var('notes'), 'notes', '', true, 3);

		// Process settings, at least one of each as in the Poller settings
		$save['processes'] = form_input_validate(get_nfilter_request_var('processes'), 'processes', '^[1-9][0-9]*$', false, 3);
		$save['threads']   = form_input_validate(get_nfilter_request_var('threads'), 'threads', '^[1-9][0-9]*$', false, 3);

		if ($save['id'] != 1) {
			$save['sync_interval'] = form_input_validate(get_nfilter_request_var('sync_interval'), 'sync_interval', '^[0-9]+$', false, 3);
		}

		/* The database connection is where Full Sync and the periodic sync send
		   the main database's tables, including the user and settings tables.
		   Choosing it is an administrative decision, so it takes the Settings
		   permission rather than the device management one that opens this page. */
		if ($save['id'] != 1 && is_realm_allowed(15)) {
			// Database settings
			$save['dbdefault']     = form_input_validate(get_nfilter_request_var('dbdefault'), 'dbdefault', '', true, 3);
			$save['dbhost']        = form_input_validate(get_nfilter_request_var('dbhost'),    'dbhost',    '', true, 3);
			$save['dbuser']        = form_input_validate(get_nfilter_request_var('dbuser'),    'dbuser',    '', true, 3);
			$save['dbpass']        = form_input_validate(form_secret_value('dbpass', poller_stored_dbpass($save['id'])), 'dbpass', '', true, 3);
			$save['dbport']        = form_input_validate(get_nfilter_request_var('dbport'),    'dbport',    '^[0-9]+$', true, 3);
			$save['dbretries']     = form_input_validate(get_nfilter_request_var('dbretries'), 'dbretries', '^[0-9]+$', true, 3);
			$save['dbssl']         = isset_request_var('dbssl') ? 'on':'';
			$save['dbsslkey']      = form_input_validate(get_nfilter_request_var('dbsslkey'),  'dbsslkey',  '', true, 3);
			$save['dbsslcert']     = form_input_validate(get_nfilter_request_var('dbsslcert'), 'dbsslcert', '', true, 3);
			$save['dbsslca']       = form_input_validate(get_nfilter_request_var('dbsslca'),   'dbsslca',   '', true, 3);
		}

		if (!is_ipaddress($save['hostname']) && !str_contains($save['hostname'], '.')) {
			raise_message('bad_host', __('WARNING: Use of Data Collector Hostname \'%s\' is insecure!  Use either a fully qualified domain name or IP address to avoid equivalent hosts from other domains accessing this service', $save['hostname']), MESSAGE_LEVEL_WARN);
		}

		// Check for duplicate hostname
		$error = false;
		if (poller_check_duplicate_poller_id($save['id'], $save['hostname'], 'hostname')) {
			raise_message('dupe_hostname', __('You have already used this hostname \'%s\'.  Please enter a non-duplicate hostname.', $save['hostname']), MESSAGE_LEVEL_ERROR);
			$error = true;
		}

		if (isset($save['dbhost'])) {
			if (poller_check_duplicate_poller_id($save['id'], $save['dbhost'], 'dbhost')) {
				raise_message('dupe_dbhost', __('You have already used this database hostname \'%s\'.  Please enter a non-duplicate database hostname.', $save['dbhost']), MESSAGE_LEVEL_ERROR);
				$error = true;
			}
		}

		/* A blank password keeps the saved one.  As in the connection test, it
		   is kept for the saved target only, so that it is never sent to a
		   different one.  Without a saved password there is nothing to keep,
		   and a blank field means a connection without one. */
		$blank = isset($save['dbhost']) && (string) get_nfilter_request_var('dbpass') === '' && !isset_request_var('dbpass_clear');

		if ((int) $save['id'] < 0) {
			raise_message('poller_id', __('The Data Collector id is not valid.'), MESSAGE_LEVEL_ERROR);
			$error = true;
		} elseif ($blank && poller_stored_dbpass($save['id']) !== '' && poller_saved_test_dbpass($save['id'], $save) === null) {
			raise_message('poller_dbpass', __('Enter the database password to save a changed connection.'), MESSAGE_LEVEL_ERROR);
			$error = true;
		}

		if (isset($save['dbhost']) && $save['dbhost'] == 'localhost' && $save['id'] > 1) {
			raise_message('poller_dbhost');
		} elseif ($save['id'] > 1 && isset($save['dbhost']) && poller_host_duplicate($save['id'], $save['dbhost'])) {
			raise_message('poller_nodupe');
		} elseif (!is_error_message() && $error == false) {
			$poller_id = sql_save($save, 'poller');

			if ($poller_id) {
				raise_message(1);

				poller_push_row_to_remote($poller_id);
			} else {
				raise_message(2);
			}
		}

		header('Location: pollers.php?header=false&action=edit&id=' . (empty($poller_id) ? get_nfilter_request_var('id') : $poller_id));
	}
}

/**
 * Send a saved Remote Data Collector's row to its own database.  Each of its
 * database connections takes the session time zone from the poller row of the
 * database it opens, so until the next sync a changed time zone would shift
 * every timestamp it copies to the main database.
 *
 * @param int $poller_id The Data Collector id.
 *
 * @return void No value is returned.
 */
function poller_push_row_to_remote($poller_id) {
	global $config;

	if ($config['poller_id'] != 1 || $poller_id <= 1 || !remote_poller_up($poller_id)) {
		return;
	}

	$rcnn_id = poller_connect_to_remote($poller_id);

	if ($rcnn_id !== false) {
		$data = db_fetch_assoc_prepared('SELECT * FROM poller WHERE id = ?', array($poller_id));

		replicate_table_to_poller($rcnn_id, $data, 'poller');
	}
}

/**
 * Handles the poller check duplicate poller ID. Used as part of Cacti's pollers functionality.
 *
 * @param int $poller_id The poller ID.
 * @param string $hostname The hostname.
 * @param string $column The column.
 *
 * @return bool True on success, false otherwise.
 */
function poller_check_duplicate_poller_id($poller_id, $hostname, $column) {
	$ip_addresses  = array();
	$ip_hostnames  = array();

	if (is_ipaddress($hostname)) {
		$address = @gethostbyaddr($hostname);

		/* a failed reverse lookup returns false, which is not a name to match */
		if ($address !== false && $address != $hostname) {
			$ip_hostnames[$address] = $address;
		}

		$ip_addresses[$hostname] = $hostname;
	} elseif (strpos($hostname, '.') !== false) {
		$addresses = @dns_get_record($hostname);
		$ip        = @gethostbyname($hostname);

		if ($ip != $hostname) {
			$ip_addresses[$ip] = $ip;
		}

		$ip_hostnames[$hostname] = $hostname;

		if (cacti_sizeof($addresses)) {
			foreach($addresses as $address) {
				if (isset($address['target'])) {
					$ip_hostnames[$address['host']] = $address['host'];
				}

				if (isset($address['host'])) {
					$ip_hostnames[$address['host']] = $address['host'];
				}

				if (isset($address['ip'])) {
					$ip_addresses[$address['ip']] = $address['ip'];
				}
			}
		}
	} else {
		$ip_hostnames[$hostname] = $hostname;

		$address = @gethostbyname($hostname);

		if ($address != $hostname) {
			$ip_addresses[$address] = $address;
		}
	}

	/* $column is one of the literal column names passed by form_save(),
	   every looked up name or address is bound */
	$sql_where  = array();
	$sql_params = array($poller_id);

	if (cacti_sizeof($ip_addresses)) {
		$sql_where[] = "$column IN (" . implode(', ', array_fill(0, cacti_sizeof($ip_addresses), '?')) . ')';
		$sql_params  = array_merge($sql_params, array_values($ip_addresses));
	}

	foreach($ip_hostnames as $host) {
		$parts = explode('.', $host);
		$sql_where[]  = "($column = ? OR $column = ?)";
		$sql_params[] = $parts[0];
		$sql_params[] = $host;
	}

	$sql = 'SELECT id FROM poller WHERE id != ?' . (cacti_sizeof($sql_where) ? ' AND (' . implode(' OR ', $sql_where) . ')' : '');

	$duplicate = db_fetch_cell_prepared($sql, $sql_params);

	if (empty($duplicate)) {
		return false;
	} else {
		return true;
	}
}

/**
 * Handles the poller host duplicate. Used as part of Cacti's pollers functionality.
 *
 * @param int $poller_id The poller ID.
 * @param string $host The host.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function poller_host_duplicate($poller_id, $host) {
	if ($host == 'localhost') {
		return true;
	} else {
		return db_fetch_cell_prepared('SELECT COUNT(*)
			FROM poller
			WHERE dbhost LIKE ?
			AND id != ?',
			array(db_like_escape($host) . '%', $poller_id));
	}
}

/**
 * Handles the form actions. Used as part of Cacti's pollers functionality.
 *
 * @return void No value is returned.
 */
function form_actions() {
	global $config, $poller_actions;

	/* ================= input validation ================= */
	get_filter_request_var('drp_action', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([a-zA-Z0-9_]+)$/')));
	/* ==================================================== */

	/* if we are to save this form, instead of display it */
	if (isset_request_var('selected_items')) {
		csrf_require_post();

		$selected_items = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		/* the action is read once, so the check below and the dispatch agree */
		$drp_action = get_nfilter_request_var('drp_action');

		if ($selected_items != false) {
			$valid = array();

			/* keep plain positive ids only; the Main Data Collector is never deleted or disabled */
			foreach ($selected_items as $item) {
				$item = filter_var($item, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));

				if ($item !== false && !($item == 1 && ($drp_action == '1' || $drp_action == '2'))) {
					$valid[] = $item;
				}
			}

			$selected_items = $valid;
		}

		if ($selected_items != false) {
			if ($drp_action == '1') { // delete
				db_execute_prepared('DELETE FROM poller WHERE id IN (' . implode(',', array_fill(0, cacti_sizeof($selected_items), '?')) . ')', $selected_items);
				db_execute_prepared('UPDATE host SET poller_id=1 WHERE deleted="" AND poller_id IN (' . implode(',', array_fill(0, cacti_sizeof($selected_items), '?')) . ')', $selected_items);
				db_execute_prepared('UPDATE automation_networks SET poller_id=1 WHERE poller_id IN (' . implode(',', array_fill(0, cacti_sizeof($selected_items), '?')) . ')', $selected_items);
				db_execute_prepared('UPDATE automation_processes SET poller_id=1 WHERE poller_id IN (' . implode(',', array_fill(0, cacti_sizeof($selected_items), '?')) . ')', $selected_items);
				db_execute_prepared('UPDATE poller_command SET poller_id=1 WHERE poller_id IN (' . implode(',', array_fill(0, cacti_sizeof($selected_items), '?')) . ')', $selected_items);
				db_execute_prepared('UPDATE poller_item SET poller_id=1 WHERE poller_id IN (' . implode(',', array_fill(0, cacti_sizeof($selected_items), '?')) . ')', $selected_items);
				db_execute_prepared('UPDATE poller_output_realtime SET poller_id=1 WHERE poller_id IN (' . implode(',', array_fill(0, cacti_sizeof($selected_items), '?')) . ')', $selected_items);
				db_execute_prepared('UPDATE poller_time SET poller_id=1 WHERE poller_id IN (' . implode(',', array_fill(0, cacti_sizeof($selected_items), '?')) . ')', $selected_items);

				cacti_log('NOTE: The poller(s) with the id(s): ' . implode(',', $selected_items) . ' deleted by user ' . $_SESSION['sess_user_id'], false, 'WEBUI');
			} elseif ($drp_action == '2') { // disable
				db_execute_prepared('UPDATE poller SET disabled="on" WHERE id IN (' . implode(',', array_fill(0, cacti_sizeof($selected_items), '?')) . ')', $selected_items);

				cacti_log('NOTE: The poller(s) with the id(s): ' . implode(',', $selected_items) . ' disabled by user ' . $_SESSION['sess_user_id'], false, 'WEBUI');
			} elseif ($drp_action == '3') { // enable
				db_execute_prepared('UPDATE poller SET disabled="" WHERE id IN (' . implode(',', array_fill(0, cacti_sizeof($selected_items), '?')) . ')', $selected_items);

				cacti_log('NOTE: The poller(s) with the id(s): ' . implode(',', $selected_items) . ' enabled by user ' . $_SESSION['sess_user_id'], false, 'WEBUI');
			} elseif ($drp_action == '4' && !is_realm_allowed(15)) { // full sync
				raise_message('poller_sync_permission', __('Full Sync requires the Settings permission.'), MESSAGE_LEVEL_ERROR);
			} elseif ($drp_action == '4') { // full sync
				cacti_session_close();

				$success = array();
				$failed  = array();
				$ids     = array();

				foreach($selected_items as $item) {
					// Operation not allowed on the main poller
					if ($item == 1) {
						continue;
					}

					$ids[]   = $item;

					$poller = db_fetch_row_prepared('SELECT *
						FROM poller
						WHERE id = ?',
						array($item));

					if ($poller['dbhost'] == 'localhost') {
						raise_message('poller_dbhost');
						continue;
					} elseif ($item == 1) {
						raise_message('poller_nomain');
						continue;
					} else {
						if (replicate_out($item)) {
							$success[] = $item;

							db_execute_prepared('UPDATE poller
								SET last_sync = NOW()
								WHERE id = ?',
								array($item));
						} else {
							$failed[] = $item;
						}
					}
				}

				cacti_session_start();

				if (cacti_sizeof($failed)) {
					cacti_log('WARNING: Some selected Remote Data Collectors in [' . implode(', ', $ids) . '] failed synchronization by user ' . get_username($_SESSION['sess_user_id']) . ', Successful/Failed[' . cacti_sizeof($success) . '/' . cacti_sizeof($failed) . '].  See log for details.', false, 'WEBUI');
				} else {
					cacti_log('NOTE: All selected Remote Data Collectors in [' . implode(', ', $ids) . '] synchronized correctly by user ' . get_username($_SESSION['sess_user_id']), false, 'WEBUI');
				}
			} elseif ($drp_action == '5') { // clear statistics
				foreach($selected_items as $item) {
					db_execute_prepared('UPDATE poller
						SET total_time = 0, max_time = 0, min_time = 9999999, avg_time = 0, total_polls = 0
						WHERE id = ?',
						array($item));
				}

				raise_message('poller_clear', __('Data Collector Statistics cleared.'), MESSAGE_LEVEL_INFO);
			}
		}

		header('Location: pollers.php?header=false');
		exit;
	}

	/* setup some variables */
	$pollers = ''; $i = 0;

	/* loop through each of the graphs selected on the previous page and get more info about them */
	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			/* ================= input validation ================= */
			input_validate_input_number($matches[1]);
			/* ==================================================== */

			$pollers .= '<li>' . html_escape(db_fetch_cell_prepared('SELECT name FROM poller WHERE id = ?', array($matches[1]))) . '</li>';
			$poller_array[$i] = $matches[1];

			$i++;
		}
	}

	top_header();

	form_start('pollers.php');

	html_start_box(escape_page_action($poller_actions, get_nfilter_request_var('drp_action')), '60%', '', '3', 'center', '');

	if (isset($poller_array) && cacti_sizeof($poller_array)) {
		if (get_nfilter_request_var('drp_action') == '1') { // delete
			print "<tr>
				<td class='textArea' class='odd'>
					<p>" . __n('Click \'Continue\' to delete the following Data Collector.  Note, all devices will be disassociated from this Data Collector and mapped back to the Main Cacti Data Collector.', 'Click \'Continue\' to delete all following Data Collectors.  Note, all devices will be disassociated from these Data Collectors and mapped back to the Main Cacti Data Collector.', cacti_sizeof($poller_array)) . "</p>
					<div class='itemlist'><ul>$pollers</ul></div>
				</td>
			</tr>\n";

			$save_html = "<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . __n('Delete Data Collector', 'Delete Data Collectors', cacti_sizeof($poller_array)) . "'>";
		} elseif (get_request_var('drp_action') == '2') { // disable
			print "<tr>
				<td class='textArea' class='odd'>
					<p>" . __n('Click \'Continue\' to disable the following Data Collector.', 'Click \'Continue\' to disable the following Data Collectors.', cacti_sizeof($poller_array)) . "</p>
					<div class='itemlist'><ul>$pollers</ul></div>
				</td>
			</tr>\n";

			$save_html = "<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . __n('Disable Data Collector', 'Disable Data Collectors', cacti_sizeof($poller_array)) . "'>";
		} elseif (get_request_var('drp_action') == '3') { // enable
			print "<tr>
				<td class='textArea' class='odd'>
					<p>" . __n('Click \'Continue\' to enable the following Data Collector.', 'Click \'Continue\' to enable the following Data Collectors.', cacti_sizeof($poller_array)) . "</p>
					<div class='itemlist'><ul>$pollers</ul></div>
				</td>
			</tr>\n";

			$save_html = "<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . __n('Enable Data Collector', 'Enable Data Collectors', cacti_sizeof($poller_array)) . "'>";
		} elseif (get_request_var('drp_action') == '4') { // full sync
			print "<tr>
				<td class='textArea' class='odd'>
					<p>" . __n('Click \'Continue\' to Synchronize the Remote Data Collector for Offline Operation.', 'Click \'Continue\' to Synchronize the Remote Data Collectors for Offline Operation.', cacti_sizeof($poller_array)) . "</p>
					<div class='itemlist'><ul>$pollers</ul></div>
				</td>
			</tr>\n";

			$save_html = "<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . __n('Enable Data Collector', 'Synchronize Remote Data Collectors', cacti_sizeof($poller_array)) . "'>";
		} elseif (get_request_var('drp_action') == '5') { // clear statistics
			print "<tr>
				<td class='textArea' class='odd'>
					<p>" . __n('Click \'Continue\' to Clear Data Collector Statistics for the Data Collector.', 'Click \'Continue\' to Clear DAta Collector Statistics for the Data Collectors.', cacti_sizeof($poller_array)) . "</p>
					<div class='itemlist'><ul>$pollers</ul></div>
				</td>
			</tr>\n";

			$save_html = "<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . __n('Clear Statistics for Data Collector', 'Clear Statistics for Data Collectors', cacti_sizeof($poller_array)) . "'>";
		}
	} else {
		raise_message(40);
		header('Location: pollers.php?header=false');
		exit;
	}

	print "<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . (isset($poller_array) ? serialize($poller_array) : '') . "'>
			<input type='hidden' name='drp_action' value='" . html_escape(get_nfilter_request_var('drp_action')) . "'>
			$save_html
		</td>
	</tr>\n";

	html_end_box();

	form_end();

	bottom_footer();
}

/* ---------------------
    Site Functions
   --------------------- */
/**
 * --------------------- Site Functions ---------------------. Used as part of Cacti's pollers
 * functionality.
 *
 * @return void No value is returned.
 */

function poller_edit() {
	global $fields_poller_edit;

	/* ================= input validation ================= */
	get_filter_request_var('id');
	/* ==================================================== */

	if (!isempty_request_var('id')) {
		$poller = db_fetch_row_prepared('SELECT *
			FROM poller
			WHERE id = ?',
			array(get_request_var('id')));

		if (!cacti_sizeof($poller)) {
			raise_message('poller_not_found', __('Data Collector not found.'), MESSAGE_LEVEL_ERROR);

			cacti_header('pollers.php');

			exit;
		}

		$header_label = __esc('Data Collector [edit: %s]', $poller['name']);
	} else {
		$poller = array();

		$header_label = __('Data Collector [new]');
	}

	form_start('pollers.php', 'poller');

	html_start_box($header_label, '100%', true, '3', 'center', '');

	if (cacti_sizeof($poller) && $poller['id'] == 1) {
		unset($fields_poller_edit['sync_interval']);
	}

	/* only users with the Settings permission see or change the remote
	   database connection, see form_save() */
	if ((cacti_sizeof($poller) && $poller['id'] == 1) || !is_realm_allowed(15)) {
		foreach (array('spacer_remotedb', 'dbdefault', 'dbhost', 'dbuser', 'dbpass', 'dbport', 'dbretries', 'dbssl', 'dbsslkey', 'dbsslcert', 'dbsslca') as $field) {
			unset($fields_poller_edit[$field]);
		}
	}

	if (cacti_sizeof($poller)) {
		if ($poller['timezone'] == '') {
			$poller['timezone'] = ini_get('date.timezone');
		}
	}

	draw_edit_form(
		array(
			'config' => array('no_form_tag' => true),
			'fields' => inject_form_variables($fields_poller_edit, (isset($poller) ? $poller : array()))
		)
	);

	$tip_text = __('Remote Data Collectors must be able to communicate to the Main Data Collector, and vice versa.  Use this button to verify that the Main Data Collector can communicate to this Remote Data Collector.');

	if (read_config_option('hide_form_description') == 'on') {
		$tooltip = '<br><span class="formFieldDescription">' . $tip_text . '</span>';
	} else {
		$tooltip = '<div class="formTooltip">' . str_replace("\n", '', display_tooltip($tip_text)) . '</div>';
	}

	$row_html = '<div class="formRow odd"><div class="formColumnLeft"><div class="formFieldName">' . __('Test Database Connection') . $tooltip . '</div></div><div class="formColumnRight"><input type="button" class="ui-button ui-corner-all ui-widget" id="dbtest" value="' . __esc('Test Connection') . '"><span id="results"></span></div></div>';

	$pt = read_config_option('poller_type');

	if (isset($poller) && cacti_sizeof($poller)) {
		if ($poller['id'] > 1) {
			?>
			<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>
			pt = <?php print $pt;?>;

			function showHideRemoteDB() {
					var hasSSL = $('#dbssl').is(':checked');
					if (hasSSL) {
						$('#row_dbsslkey').show();
						$('#row_dbsslcert').show();
						$('#row_dbsslca').show();
					} else {
						$('#row_dbsslkey').hide();
						$('#row_dbsslcert').hide();
						$('#row_dbsslca').hide();
					}
			}

			$(function() {
				$('#row_dbsslca').after('<?php print $row_html;?>');
				$('#dbssl').on('click', function() {
					showHideRemoteDB();
				});

				$('#dbtest').on('click', function() {
					ping_database();
				});

				showHideRemoteDB();

				if (pt == 1) {
					$('#row_threads').hide();
				}
			});

			function ping_database() {
				dbssl = $('#dbssl').is(':checked') ? 'on':'';

				$.post('pollers.php', {
					__csrf_magic: csrfMagicToken,
					action:       'ping',
					id:           <?php print (int) $poller['id']; ?>,
					dbdefault:    $('#dbdefault').val(),
					dbhost:       $('#dbhost').val(),
					dbuser:       $('#dbuser').val(),
					dbpass:       $('#dbpass').val(),
					dbport:       $('#dbport').val(),
					dbretries:    $('#dbretries').val(),
					dbssl:        dbssl,
					dbsslkey:     $('#dbsslkey').val(),
					dbsslcert:    $('#dbsslcert').val(),
					dbsslca:      $('#dbsslca').val()
				}).done(function(data) {
					$('#results').empty().show().html(data).fadeOut(2000);
				});
			}
			</script>
			<?php
		} else {
			?>
			<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>
			pt = <?php print $pt;?>;

			$(function() {
				if (pt == 1) {
					$('#row_threads').hide();
				}
			});
			</script>
			<?php
		}
	}

	html_end_box(true, true);

	form_save_button('pollers.php', 'return');
}

/**
 * Handles the test database connection. Used as part of Cacti's pollers functionality.
 *
 * @param array $poller The poller.
 *
 * @return bool True on success, false otherwise.
 */
/**
 * The remote database password the edit form does not render: the saved one
 * for an existing data collector.  A new data collector has none, so its
 * password is never taken from anywhere but the form.
 *
 * @param int $id The data collector id, 0 for a new one
 *
 * @return string
 */
function poller_stored_dbpass($id) {
	if ($id > 0) {
		return (string) db_fetch_cell_prepared('SELECT dbpass FROM poller WHERE id = ?', array($id));
	}

	return '';
}

/**
 * The saved remote database password for a connection test left blank. It is
 * only returned when the tested host, port, user and SSL settings all match
 * the saved data collector, so the saved password is never sent to a
 * different target.
 *
 * @param int   $id     The data collector id
 * @param array $target The connection settings being tested
 *
 * @return string|null The saved password, or null when it must be typed
 */
function poller_saved_test_dbpass($id, $target) {
	$saved = db_fetch_row_prepared('SELECT dbhost, dbport, dbuser, dbpass, dbssl, dbsslkey, dbsslcert, dbsslca FROM poller WHERE id = ?', array($id));

	$saved = is_array($saved) ? $saved : array();

	if (!cacti_sizeof($saved)) {
		return null;
	}

	foreach (array('dbhost', 'dbport', 'dbuser', 'dbssl', 'dbsslkey', 'dbsslcert', 'dbsslca') as $column) {
		if ((string) $saved[$column] !== (string) $target[$column]) {
			return null;
		}
	}

	return (string) $saved['dbpass'];
}

function test_database_connection($poller = array()) {
	if (!cacti_sizeof($poller)) {
		$poller['dbtype'] = 'mysql';

		$fields = array(
			'dbhost',
			'dbuser',
			'dbpass',
			'dbdefault',
			'dbport',
			'dbretries',
			'dbssl',
			'dbsslkey',
			'dbsslcert',
			'dbsslca'
		);

		foreach ($fields as $field) {
			if ($field == 'dbssl') {
				if (isset_request_var('dbssl') && get_nfilter_request_var('dbssl') == 'on') {
					$poller['dbssl'] = 'on';
				} else {
					$poller['dbssl'] = '';
				}
			} elseif (isset_request_var($field)) {
				$poller[$field] = get_nfilter_request_var($field);
			} else {
				print 'ERROR: DB Connection Column ' . $field . ' Missing';
				return false;
			}
		}

		if ($poller['dbpass'] === '') {
			$saved = poller_saved_test_dbpass(get_filter_request_var('id'), $poller);

			if ($saved === null) {
				print __('Enter the database password to test a changed connection');
				return false;
			}

			$poller['dbpass'] = $saved;
		}
	}

	/* Accept what db_connect_real() can connect to: a host name, an IPv4 or
	 * unbracketed IPv6 address, or a path to an existing unix socket. Reject
	 * anything that could alter the PDO DSN, such as ';' or '='. */
	$dbhost_valid = false;

	if (is_string($poller['dbhost']) && $poller['dbhost'] !== '') {
		if (strpos($poller['dbhost'], '/') !== false) {
			$dbhost_valid = preg_match('#^[A-Za-z0-9._/@+~-]+$#D', $poller['dbhost']) && file_exists($poller['dbhost']) && filetype($poller['dbhost']) === 'socket';
		} else {
			$dbhost_valid = filter_var($poller['dbhost'], FILTER_VALIDATE_IP) !== false || preg_match('/^[A-Za-z0-9._-]+$/D', $poller['dbhost']);
		}
	}

	if (!$dbhost_valid) {
		print __('Invalid database host specified');
		return false;
	}

	if (filter_var($poller['dbport'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1, 'max_range' => 65535))) === false) {
		print __('Invalid database port specified');
		return false;
	}

	if (filter_var($poller['dbretries'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 0, 'max_range' => 100))) === false) {
		print __('Invalid database retry count specified');
		return false;
	}

	foreach (array('dbsslkey', 'dbsslcert', 'dbsslca') as $ssl_field) {
		if (!is_string($poller[$ssl_field])) {
			print __('Invalid TLS certificate or key path specified');
			return false;
		}
		if ($poller[$ssl_field] !== '' && (preg_match('/[\x00-\x1F\x7F]/', $poller[$ssl_field]) || (!empty($poller['dbssl']) && !is_file($poller[$ssl_field])))) {
			print __('Invalid TLS certificate or key path specified');
			return false;
		}
	}

	$connection = db_connect_real(
		$poller['dbhost'],
		$poller['dbuser'],
		$poller['dbpass'],
		$poller['dbdefault'],
		$poller['dbtype'],
		$poller['dbport'],
		$poller['dbretries'],
		$poller['dbssl'],
		$poller['dbsslkey'],
		$poller['dbsslcert'],
		$poller['dbsslca']
	);

    if (is_object($connection)) {
        db_close($connection);
        print __('Connection Successful');
    } else {
        print __('Connection Failed');
    }
}

/**
 * Handles the pollers. Used as part of Cacti's pollers functionality.
 *
 * @return void No value is returned.
 */
function pollers() {
	global $poller_actions, $poller_status, $item_rows;

	/* ================= input validation and session storage ================= */
	$filters = array(
		'rows' => array(
			'filter' => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
			),
		'page' => array(
			'filter' => FILTER_VALIDATE_INT,
			'default' => '1'
			),
		'refresh' => array(
			'filter' => FILTER_VALIDATE_INT,
			'default' => '20'
			),
		'filter' => array(
			'filter' => FILTER_DEFAULT,
			'pageset' => true,
			'default' => ''
			),
		'sort_column' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'name',
			'options' => array('options' => 'sanitize_search_string')
			),
		'sort_direction' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => array('options' => 'sanitize_search_string')
			)
	);

	validate_store_request_vars($filters, 'sess_pollers');
	/* ================= input validation ================= */

	$refresh['page']    = 'pollers.php?header=false';
	$refresh['seconds'] = get_request_var('refresh');
	$refresh['logout']  = 'false';

	set_page_refresh($refresh);

	if (get_request_var('rows') == '-1') {
		$rows = read_config_option('num_rows_table');
	} else {
		$rows = get_request_var('rows');
	}

	html_start_box( __('Data Collectors'), '100%', '', '3', 'center', '');

	?>
	<tr class='even'>
		<td>
			<form id='form_poller' action='pollers.php'>
			<table role='presentation' class='filterTable'>
				<tr>
					<?php html_search_filter();?>
					<?php html_rows_filter(__('Rows'));?>
					<td>
						<label for='refresh'><?php print __('Refresh');?></label>
					</td>
					<td>
						<select id='refresh'>
							<?php
							$frequency = array(
								5   => __('%d Seconds', 5),
								10  => __('%d Seconds', 10),
								20  => __('%d Seconds', 20),
								30  => __('%d Seconds', 30),
								45  => __('%d Seconds', 45),
								60  => __('%d Minute', 1),
								120 => __('%d Minutes', 2),
								300 => __('%d Minutes', 5)
							);

							foreach ($frequency as $r => $row) {
								echo "<option value='" . $r . "'" . (isset_request_var('refresh') && $r == get_request_var('refresh') ? ' selected' : '') . '>' . $row . '</option>';
							}
							?>
						</select>
					</td>
					<td>
						<span>
							<input type='submit' class='ui-button ui-corner-all ui-widget' id='go' value='<?php print __esc('Go');?>' title='<?php print __esc('Set/Refresh Filters');?>'>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='clear' value='<?php print __esc('Clear');?>' title='<?php print __esc('Clear Filters');?>'>
						</span>
					</td>
				</tr>
			</table>
			</form>
			<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>

			function applyFilter() {
				strURL  = 'pollers.php?header=false';
				strURL += '&filter='+encodeURIComponent($('#filter').val());
				strURL += '&refresh='+$('#refresh').val();
				strURL += '&rows='+$('#rows').val();
				loadPageNoHeader(strURL);
			}

			function clearFilter() {
				strURL = 'pollers.php?clear=1&header=false';
				loadPageNoHeader(strURL);
			}

			$(function() {
				$('#clear').on('click', function() {
					clearFilter();
				});

				$('#refresh, #rows').on('change', function() {
					applyFilter();
				});

				$('#form_poller').on('submit', function(event) {
					event.preventDefault();
					applyFilter();
				});
			});

			</script>
		</td>
	</tr>
	<?php

	html_end_box();

	/* form the 'where' clause for our main sql query */
	if (get_request_var('filter') != '') {
		$sql_where = 'WHERE name LIKE ' . db_qstr('%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), get_request_var('filter')) . '%');
	} else {
		$sql_where = '';
	}

	$total_rows = db_fetch_cell("SELECT COUNT(*) FROM poller $sql_where");

	$sql_order = get_order_string();
	$sql_limit = ' LIMIT ' . ($rows*(get_request_var('page')-1)) . ',' . $rows;

	$pollers = db_fetch_assoc("SELECT poller.*, UNIX_TIMESTAMP() - UNIX_TIMESTAMP(poller.last_status) as heartbeat, count(h.id) AS hosts
		FROM poller
		LEFT JOIN host AS h
		ON h.poller_id=poller.id
		$sql_where
		GROUP BY poller.id
		$sql_order
		$sql_limit");

	$nav = html_nav_bar('pollers.php?filter=' . urlencode(get_request_var('filter')), MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, 5, __('Pollers'), 'page', 'main');

	form_start('pollers.php', 'chk');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	$display_text = array(
		'name' => array(
			'display' => __('Collector Name'),
			'align' => 'left',
			'sort' => 'ASC',
			'tip' => __('The Name of this Data Collector.')
		),
		'id' => array(
			'display' => __('ID'),
			'align' => 'right',
			'sort' => 'ASC',
			'tip' => __('The unique id associated with this Data Collector.')
		),
		'poller.hostname'    => array(
			'display' => __('Hostname'),
			'align' => 'right',
			'sort' => 'ASC',
			'tip' => __('The Hostname where the Data Collector is running.')
		),
		'status'      => array(
			'display' => __('Status'),
			'align' => 'center',
			'sort' => 'DESC',
			'tip' => __('The Status of this Data Collector.')
		),
		'nosort0'   => array(
			'display' => __('Proc/Threads'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The Number of Poller Processes and Threads for this Data Collector.')
		),
		'total_time'  => array(
			'display' => __('Polling Time'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The last data collection time for this Data Collector.')
		),
		'nosort1'     => array(
			'display' => __('Avg/Max'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The Average and Maximum Collector timings for this Data Collector.')
		),
		'hosts'       => array(
			'display' => __('Devices'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The number of Devices associated with this Data Collector.')
		),
		'snmp'        => array(
			'display' => __('SNMP Gets'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The number of SNMP gets associated with this Collector.')
		),
		'script'      => array(
			'display' => __('Scripts'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The number of script calls associated with this Data Collector.')
		),
		'server'      => array(
			'display' => __('Servers'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The number of script server calls associated with this Data Collector.')
		),
		'last_update' => array(
			'display' => __('Last Finished'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The last time this Data Collector completed.')
		),
		'last_status' => array(
			'display' => __('Last Update'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The last time this Data Collector checked in with the main Cacti site.')
		),
		'last_sync' => array(
			'display' => __('Last Sync'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The last time this Data Collector was full synced with main Cacti site.')
		)
	);

	html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	$i = 0;
	if (cacti_sizeof($pollers)) {
		foreach ($pollers as $poller) {
			if ($poller['id'] == 1) {
				$disabled = true;
			} else {
				$disabled = false;
			}

			if ($poller['disabled'] == 'on') {
				$poller['status'] = 4;
			}else if ($poller['heartbeat'] > 310) {
				$poller['status'] = 6;
			}

			$mma = round($poller['avg_time']?:0, 2) . '/' .  round(max($poller['max_time']?:1,1), 2);

			if (empty($poller['name'])) {
				$poller['name'] = '&lt;no name&gt;';
			}

			$pt = read_config_option('poller_type');

			form_alternate_row('line' . $poller['id'], true, $disabled);
			form_selectable_cell(filter_value($poller['name'], get_request_var('filter'), 'pollers.php?action=edit&id=' . $poller['id']), $poller['id']);
			form_selectable_cell($poller['id'], $poller['id'], '', 'right');
			form_selectable_ecell($poller['hostname'], $poller['id'], '', 'right');
			form_selectable_cell($poller_status[$poller['status']], $poller['id'], '', 'center');
			form_selectable_cell($poller['processes'] . '/' . ($pt == 2 ? $poller['threads']:'-'), $poller['id'], '', 'right');
			form_selectable_cell(number_format_i18n($poller['total_time'], 2), $poller['id'], '', 'right');
			form_selectable_cell($mma, $poller['id'], '', 'right');
			form_selectable_cell(number_format_i18n($poller['hosts'], '-1'), $poller['id'], '', 'right');
			form_selectable_cell(number_format_i18n($poller['snmp'], '-1'), $poller['id'], '', 'right');
			form_selectable_cell(number_format_i18n($poller['script'], '-1'), $poller['id'], '', 'right');
			form_selectable_cell(number_format_i18n($poller['server'], '-1'), $poller['id'], '', 'right');
			form_selectable_cell(substr($poller['last_update'], 5), $poller['id'], '', 'right');
			form_selectable_cell(substr($poller['last_status'], 5), $poller['id'], '', 'right');

			if ($poller['id'] == 1) {
				form_selectable_cell(__('N/A'), $poller['id'], '', 'right');
			} else {
				form_selectable_cell(substr($poller['last_sync'], 5), $poller['id'], '', 'right');
			}

			form_checkbox_cell($poller['name'], $poller['id'], $disabled);
			form_end_row();
		}
	} else {
		print "<tr class='tableRow'><td colspan='" . (cacti_sizeof($display_text)+1) . "'><em>" . __('No Data Collectors Found') . "</em></td></tr>\n";
	}

	html_end_box(false);

	if (cacti_sizeof($pollers)) {
		print $nav;
	}

	/* draw the dropdown containing a list of available actions for this form */
	draw_actions_dropdown($poller_actions);

	form_end();
}

