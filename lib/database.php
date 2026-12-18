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

/**
 * Makes a connection to the database server. Used as part of Cacti's lib functionality.
 *
 * @param string $device The hostname of the database server, 'localhost'.
 * @param string $user The username to connect to the database server as.
 * @param string $pass The password to connect to the database server with.
 * @param string $db_name The name of the database to connect to.
 * @param string $db_type The type of database server. Only 'mysql' is currently supported.
 * @param int $port The port to communicate with MySQL/MariaDB on.
 * @param int $retries The number a time the server should attempt to connect before failing.
 * @param bool $db_ssl A boolean true or false.
 * @param string $db_ssl_key String that points to the client ssl key file.
 * @param string $db_ssl_cert String that points to the client ssl cert file.
 * @param string $db_ssl_ca String that points to the ssl ca file.
 * @param bool $persist Set to true if you wish to use a persistent connection.
 *
 * @return bool|object Connection object on success, false for error.
 */
function db_connect_real($device, $user, $pass, $db_name, $db_type = 'mysql', $port = '3306', $retries = 20,
	$db_ssl = false, $db_ssl_key = '', $db_ssl_cert = '', $db_ssl_ca = '', $persist = false) {

	global $database_sessions, $database_details, $database_replaced, $database_total_queries, $database_persist, $config;

	$database_total_queries = 0;

	$i = 0;
	if (isset($database_sessions["$device:$port:$db_name"])) {
		if (!empty($config['DEBUG_SQL_CONNECT'])) {
			error_log(sprintf('NOTE: Connect using cached connection %s:%s/%s.', $device, $port, $db_name));
		}

		$cached = db_current_connection($database_sessions["$device:$port:$db_name"]);

		// a lost connection waits here for its replacement, so this is the next try
		if (is_object($cached) && isset($database_replaced[$cached]) && !db_check_reconnect($cached, false)) {
			return false;
		}

		return $cached;
	}

	$odevice = $device;

	$flags = array();
	if ($db_type == 'mysql') {
		/**
		 * Using 'localhost' will force unix sockets mode, which breaks when
		 * attempting to use mysql on a different port
		 */
		if ($device == 'localhost' && $port != '3306') {
			$device = '127.0.0.1';
		}

		if (!defined('PDO::MYSQL_ATTR_FOUND_ROWS')) {
			if (!empty($config['DEBUG_READ_CONFIG_OPTION'])) {
				$prefix = get_debug_prefix();
				file_put_contents(sys_get_temp_dir() . '/cacti-option.log',
					"$prefix\n$prefix ************* DATABASE MODULE MISSING ****************\n" .
					"$prefix session name: $odevice:$port:$db_name\n$prefix\n", FILE_APPEND);
			}

			return false;
		}

		if (isset($database_persist) && $database_persist == true || $persist) {
			$flags[PDO::ATTR_PERSISTENT] = true;
		}

		$flags[class_exists('Pdo\\Mysql') ? \Pdo\Mysql::ATTR_FOUND_ROWS : PDO::MYSQL_ATTR_FOUND_ROWS] = true;

		/* Disable stacked (multi-) statements. Cacti issues one statement per
		 * db_execute()/db_execute_prepared() call, so an injection into an
		 * unparameterised query (an unescaped identifier, for example) cannot
		 * append a second statement such as UPDATE settings SET value = ...
		 * WHERE name = 'path_rrdtool', which would turn a read-only SQL
		 * injection into settings-driven command execution. The resequencing
		 * sites that used 'SET @seq = 0; UPDATE ...' now run the SET and the
		 * UPDATE as two calls on the same connection. */
		$flags[class_exists('Pdo\\Mysql') ? \Pdo\Mysql::ATTR_MULTI_STATEMENTS : PDO::MYSQL_ATTR_MULTI_STATEMENTS] = false;

		if ($db_ssl) {
			if ($db_ssl_ca != '') {
				if (file_exists($db_ssl_ca)) {
					$flags[class_exists('Pdo\\Mysql') ? \Pdo\Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA] = $db_ssl_ca;
				}
			}
			if ($db_ssl_key != '' && $db_ssl_cert != '') {
				if (file_exists($db_ssl_key) && file_exists($db_ssl_cert)) {
					$flags[class_exists('Pdo\\Mysql') ? \Pdo\Mysql::ATTR_SSL_KEY : PDO::MYSQL_ATTR_SSL_KEY]  = $db_ssl_key;
					$flags[class_exists('Pdo\\Mysql') ? \Pdo\Mysql::ATTR_SSL_CERT : PDO::MYSQL_ATTR_SSL_CERT] = $db_ssl_cert;
				}
			}
		}
	}

	/* set connection timeout for down servers */
	$flags[PDO::ATTR_TIMEOUT] = 2;
	$flags[PDO::ATTR_ERRMODE] = PDO::ERRMODE_EXCEPTION;

	while ($i <= $retries) {
		try {
			if (strpos($device, '/') !== false && filetype($device) == 'socket') {
				$cnn_id = new PDO("$db_type:unix_socket=$device;dbname=$db_name;charset=utf8mb4", $user, $pass, $flags);
			} else {
				$cnn_id = new PDO("$db_type:host=$device;port=$port;dbname=$db_name;charset=utf8mb4", $user, $pass, $flags);
			}
			$cnn_id->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

			if (!empty($config['DEBUG_SQL_CONNECT'])) {
				error_log(sprintf('NOTE: New connection to %s:%s/%s.', $device, $port, $db_name));
			}

			$bad_modes = array(
				'STRICT_TRANS_TABLES',
				'STRICT_ALL_TABLES',
				'TRADITIONAL',
				'NO_ZERO_DATE',
				'NO_ZERO_IN_DATE',
				'ONLY_FULL_GROUP_BY',
				'NO_AUTO_VALUE_ON_ZERO'
			);

			$database_sessions["$odevice:$port:$db_name"] = $cnn_id;

			$object_hash = cacti_object_hash($cnn_id);

			$database_details[$object_hash] = array(
				'database_conn'     => $cnn_id,
				'database_hostname' => $odevice,
				'database_username' => $user,
				'database_password' => $pass,
				'database_default'  => $db_name,
				'database_type'     => $db_type,
				'database_port'     => $port,
				'database_retries'  => $retries,
				'database_ssl'      => $db_ssl,
				'database_ssl_key'  => $db_ssl_key,
				'database_ssl_cert' => $db_ssl_cert,
				'database_ssl_ca'   => $db_ssl_ca,
				'database_persist'  => $persist,
			);

			$ver = db_get_global_variable('version', $cnn_id);

			if (stripos($ver, 'MariaDB') !== false) {
				$srv = 'MariaDB';
				$ver  = str_ireplace('-MariaDB', '', $ver);
				$required_modes[] = 'NO_ENGINE_SUBSTITUTION';
			} else {
				$srv = 'MySQL';

				if (version_compare('8.0.0', $ver, '<=')) {
					$bad_modes[] = 'NO_AUTO_CREATE_USER';
					$required_modes[] = 'NO_ENGINE_SUBSTITUTION';
				}

				if (version_compare('8.1.0', $ver, '<=')) {
					$bad_modes[] = 'NO_ENGINE_SUBSTITUTION';
				}
			}

			// Get rid of bad modes
			// Use the new connection; a remote Data Collector holds its local one as the default
			$modes = explode(',', db_fetch_cell('SELECT @@sql_mode', '', false, $cnn_id));
			$new_modes = array();

			foreach($modes as $mode) {
				if (array_search($mode, $bad_modes) === false) {
					$new_modes[] = $mode;
				}
			}

			// Add Required modes
			$required_modes[] = 'ALLOW_INVALID_DATES';

			foreach($required_modes as $mode) {
				if (array_search($mode, $new_modes) === false) {
					$new_modes[] = $mode;
				}
			}

			$sql_mode = implode(',', $new_modes);

			db_execute_prepared('SET SESSION sql_mode = ?', array($sql_mode), false, $cnn_id);

			/* asked of this connection itself: db_column_exists() shares its answers between PDO connections */
			if (db_fetch_cell("SHOW COLUMNS FROM `poller` LIKE 'timezone'", '', false, $cnn_id)) {
				$timezone = db_fetch_cell_prepared('SELECT timezone
					FROM poller
					WHERE id = ?',
					array($config['poller_id'] ?? 1), '', false, $cnn_id);
			} else {
				$timezone = '';
			}

			if ($timezone != '') {
				db_execute_prepared('SET SESSION time_zone = ?', array($timezone), false, $cnn_id);
			}

			if (!empty($config['DEBUG_READ_CONFIG_OPTION'])) {
				$prefix = get_debug_prefix();
				file_put_contents(sys_get_temp_dir() . '/cacti-option.log',
					"$prefix\n$prefix ************* DATABASE OPEN ****************\n" .
					"$prefix session name: $odevice:$port:$db_name\n$prefix\n", FILE_APPEND);
			}

			if (!empty($config['DEBUG_READ_CONFIG_OPTION_DB_OPEN'])) {
				$config['DEBUG_READ_CONFIG_OPTION'] = false;
			}

			return db_current_connection($cnn_id);
		} catch (PDOException $e) {
			if (!isset($config['DATABASE_ERROR'])) {
				$config['DATABASE_ERROR'] = array();
			}

			$config['DATABASE_ERROR'][] = array(
				'Code' => $e->getCode(),
				'Error' => $e->getMessage(),
			);

			// Must catch this exception or else PDO will display an error with our username/password
			//print $e->getMessage();
			//exit;
		}

		$i++;
		usleep(40000);
	}

	return false;
}

/**
 * db_current_connection - Find the connection that took the place of a lost one
 *
 * @param mixed $db_conn The connection to look up, or false for the default one
 *
 * @return mixed The replacement, or the connection itself when it was never replaced
 */
function db_current_connection($db_conn) {
	global $database_sessions, $database_replaced, $database_hostname, $database_port, $database_default;

	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"] ?? $db_conn;
	}

	while (is_object($db_conn) && is_object($database_replaced[$db_conn] ?? false)) {
		$db_conn = $database_replaced[$db_conn];
	}

	return $db_conn;
}

/**
 * db_config_server - Find out which server config.php names, without using its settings
 *
 * @return array The host name, the port and the database
 */
function db_config_server() {
	global $config, $database_hostname, $database_port, $database_default;

	if (!file_exists($config['base_path'] . '/include/config.php')) {
		return array($database_hostname, (int) $database_port, $database_default);
	}

	return (static function ($config) {
		include($config['base_path'] . '/include/config.php');

		return array($database_hostname ?? '', (int) ($database_port ?? 3306), $database_default ?? '');
	})($config);
}

/**
 * Check the database connection. If the connection is gone attempt to reconnect, otherwise return
 * the connection. Used as part of Cacti's lib functionality.
 *
 * Only the lost connection is replaced. An open transaction is gone with it, so do not call this
 * function to go on with one.
 *
 * @param mixed &$db_conn Bool|object &$db_conn The connection to check. Replaced with the new.
 * @param bool $log Whether or not to log the connection check.
 *
 * @return bool True when the database is connected, otherwise false.
 */
function db_check_reconnect(&$db_conn = false, $log = true) {
	global $config, $database_sessions, $database_details, $database_replaced, $database_reconnecting, $rdatabase_hostname;

	$lost       = db_current_connection($db_conn);
	$is_default = !is_object($lost) || $lost === db_current_connection(false);
	// without $log, db_execute_prepared() does not call this function again
	$alive      = is_object($lost) && db_fetch_cell('SELECT 1', '', false, $lost) !== false;

	if ($alive) {
		if (is_object($db_conn)) {
			$db_conn = $lost;
		}

		return true;
	}

	if ($log) {
		syslog(LOG_ALERT, 'CACTI: Database Connection went away.  Attempting to reconnect!');
	}

	// find out where the lost connection went to; a failed try has moved this to $database_replaced
	$details = is_object($lost) ? ($database_replaced[$lost] ?? array()) : array();

	foreach ((array) $database_details as $hash => $det) {
		if (is_object($lost) && ($det['database_conn'] ?? null) === $lost) {
			foreach (array('hostname', 'username', 'password', 'default', 'type', 'port', 'retries', 'ssl', 'ssl_key', 'ssl_cert', 'ssl_ca') as $name) {
				$details[$name] = $det["database_$name"];
			}

			unset($database_details[$hash]);

			break;
		}
	}

	// free the session slots, as db_connect_real() returns a connection that it finds there
	$slots = array();

	foreach ((array) $database_sessions as $slot => $session) {
		if (is_object($session) && db_current_connection($session) === $lost) {
			$slots[]                  = $slot;
			$database_sessions[$slot] = null;
		}
	}

	/*
	 * config.php can have changed since, so it decides for the default connection.  On a
	 * remote Data Collector that one can be to another server than the one in config.php, see
	 * include/global.php and db_switch_remote_to_main().  It is opened again where it was.
	 */
	if ($is_default && ((($config['poller_id'] ?? 1) <= 1 && !isset($rdatabase_hostname)) || !cacti_sizeof($details) || array($details['hostname'], (int) $details['port'], $details['default']) === db_config_server())) {
		global $database_hostname, $database_username, $database_password, $database_default, $database_type, $database_port, $database_retries;
		global $database_ssl, $database_ssl_key, $database_ssl_cert, $database_ssl_ca;

		if (file_exists($config['base_path'] . '/include/config.php')) {
			include($config['base_path'] . '/include/config.php');
		}

		$settings = array(
			$database_hostname,
			$database_username,
			$database_password,
			$database_default,
			$database_type,
			$database_port ?? 3306,
			$database_retries ?? 2,
			$database_ssl ?? false,
			$database_ssl_key ?? '',
			$database_ssl_cert ?? '',
			$database_ssl_ca ?? '',
		);
	} else {
		// empty when the server is not known, and the default one is not a replacement
		$settings = array_values($details);
	}

	$cnn_id = false;

	if (cacti_sizeof($settings)) {
		// a switched default connection can hold the slot of this server
		$slot = "$settings[0]:$settings[5]:$settings[3]";
		$held = $database_sessions[$slot] ?? null;

		$database_sessions[$slot] = null;

		// a new connection that is lost while it is set up must not start another reconnect
		$database_reconnecting = true;

		try {
			$cnn_id = db_connect_real(...$settings);
		} finally {
			$database_reconnecting = false;

			if ($held !== null) {
				$database_sessions[$slot] = $held;
			}
		}
	}

	if (is_object($lost)) {
		// the caller and others can still hold the lost connection, the details stand for no replacement
		$database_replaced ??= new \WeakMap();

		if ($cnn_id !== false) {
			foreach ($database_replaced as $connection => $replacement) {
				if ($replacement === $lost) {
					$database_replaced[$connection] = $cnn_id;
				}
			}
		}

		$database_replaced[$lost] = $cnn_id === false ? $details : $cnn_id;
	}

	if ($cnn_id === false) {
		// the next try has to find the lost default connection, to replace it for all its holders
		if ($is_default) {
			foreach ($slots as $slot) {
				$database_sessions[$slot] = $lost;
			}
		}

		if ($log) {
			cacti_log('ERROR: The database connection was lost and could not be replaced' . (cacti_sizeof($details) ? ', server ' . $details['hostname'] . ':' . $details['port'] . '/' . $details['default'] : ''), false, 'DBCALL');
		}

		return false;
	}

	foreach ($slots as $slot) {
		$database_sessions[$slot] = $cnn_id;
	}

	// Pass the replacement connection back to callers using a local handle
	if ($db_conn !== false) {
		$db_conn = $cnn_id;
	}

	return true;
}

/**
 * Handles the DB warning handler. Used as part of Cacti's lib functionality.
 *
 * @param int $errno The errno.
 * @param string $errstr The errstr.
 * @param string $errfile The errfile.
 * @param int $errline The errline.
 * @param array $errcontext The errcontext.
 *
 * @return bool|null True on success, false otherwise.
 */
function db_warning_handler($errno, $errstr, $errfile, $errline, $errcontext = []) {
	throw new Exception($errstr, $errno);
}

/**
 * Checks to see if binary logging is enabled on the server. Used as part of Cacti's lib
 * functionality.
 *
 * @return bool True if enabled, else false.
 */
function db_binlog_enabled() {
	$enabled = db_fetch_row('SHOW GLOBAL VARIABLES LIKE "log_bin"');

	if (cacti_sizeof($enabled)) {
		if (strtolower($enabled['Value']) == 'on' || $enabled['Value'] == 1) {
			return true;
		}
	}

	return false;
}

/**
 * Returns the hostnames of all active replicas. Used as part of Cacti's lib functionality.
 *
 * @return array The list of active replicas as an array of hostnames.
 */
function db_get_active_replicas() {
	return array_rekey(
		db_fetch_assoc("SELECT SUBSTRING_INDEX(HOST, ':', 1) AS host
			FROM information_schema.processlist
			WHERE command = 'Binlog Dump'"),
		'host', 'host'
	);
}

/**
 * Closes the open connection. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$db_conn Either the connection to use of false to use the default.
 *
 * @return bool The result of the close command.
 */
function db_close(&$db_conn = false) {
	global $config, $database_sessions, $error_logged, $database_default, $database_hostname, $database_port, $database_details;

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		if (!empty($config['DEBUG_SQL_CONNECT'])) {
			error_log(sprintf('NOTE: Disconnecting from %s:%s/%s.', $database_hostname, $database_port, $database_default));
		}

		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];

		if (!is_object($db_conn)) {
			if (!empty($config['DEBUG_SQL_CONNECT'])) {
				error_log(sprintf('WARNING: Disconnect issues.  Non-object for %s:%s/%s.', $database_hostname, $database_port, $database_default));
			}

			return false;
		}

		/*
		 * Forget the connection's details too: they hold a reference to it, so
		 * otherwise every db_check_reconnect() in a long-running process keeps
		 * one more dead connection in memory.
		 */
		unset($database_details[cacti_object_hash($db_conn)]);

		$database_sessions["$database_hostname:$database_port:$database_default"] = null;

		if (isset($error_logged["$database_hostname:$database_port:$database_default"])) {
			unset($error_logged["$database_hostname:$database_port:$database_default"]);
		}
	} elseif (!empty($config['DEBUG_SQL_CONNECT'])) {
		$id   = spl_object_id($db_conn);
		$hash = cacti_object_hash($db_conn);
		if (isset($database_details[$hash])) {
			$det = $database_details[$hash];

			error_log(sprintf('NOTE: Disconnecting from %s:%s/%s.', $det['database_hostname'], $det['database_port'], $det['database_default']));
		} else {
			error_log("WARNING: Disconnecting from unregistered Object ID: $id.");
		}

		if (isset($error_logged[$id])) {
			unset($error_logged[$id]);
		}
	}

	$db_conn = null;

	return true;
}

/**
 * Run an sql query and do not return any output. Used as part of Cacti's lib functionality.
 *
 * @param string $sql The SQL query to execute.
 * @param bool $log Whether to log error messages, defaults to true.
 * @param bool|resource $db_conn The connection to use or false for the default.
 *
 * @return bool '1' for success, false on error.
 */
function db_execute($sql, $log = true, $db_conn = false) {
	return db_execute_prepared($sql, array(), $log, $db_conn);
}

/**
 * Run an sql query and do not return any output. Used as part of Cacti's lib functionality.
 *
 * @param string $sql The SQL query to execute.
 * @param array $params An array of values to be prepared into the SQL.
 * @param bool $log Whether to log error messages, defaults to true.
 * @param bool|resource $db_conn The connection to use or false for the default.
 * @param string $execute_name The database action/function to run.
 * @param bool $default_value To Be Completed.
 * @param string $return_func To Be Completed.
 * @param array $return_params To Be Completed.
 *
 * @param bool $redact Omit values echoed in database error details.
 *
 * @return bool '1' for success, false for failed.
 */
function db_execute_prepared($sql, $params = array(), $log = true, $db_conn = false, $execute_name = 'Exec', $default_value = true, $return_func = 'no_return_function', $return_params = array(), $redact = false) {
	global $database_sessions, $error_logged, $database_default, $config, $database_hostname, $database_port, $database_total_queries, $database_last_error, $database_log, $affected_rows, $database_details, $database_replaced, $database_reconnecting;

	$database_total_queries++;

	if (!isset($database_log)) {
		$database_log = false;
	}

	$db_conn = db_current_connection($db_conn);

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		if (isset($database_sessions["$database_hostname:$database_port:$database_default"])) {
			$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];
		} elseif (!isset($error_logged["$database_hostname:$database_port:$database_default"])) {
			if (!empty($config['DEBUG_SQL_CONNECT'])) {
				error_log(sprintf('WARNING: Execute unable to find connection for %s:%s/%s.', $database_hostname, $database_port, $database_default));
				$error_logged["$database_hostname:$database_port:$database_default"] = true;
			}
		}

		if (!is_object($db_conn)) {
			if (!empty($config['DEBUG_SQL_CONNECT'])) {
				error_log('FATAL: Unable to find connection Object ID.');
			}

			$database_last_error = 'DB ' . $execute_name . ' -- No connection found';

			return false;
		}
	} elseif (!empty($config['DEBUG_SQL_CONNECT'])) {
		$id   = spl_object_id($db_conn);
		$hash = cacti_object_hash($db_conn);

		if (!isset($error_logged[$id])) {
			if (isset($database_details[$hash])) {
				$det = $database_details[$hash];

				error_log(sprintf('NOTE: Execute Using %s:%s/%s.', $det['database_hostname'], $det['database_port'], $det['database_default']));
			} else {
				error_log("WARNING: Execute Using Object ID: $id.");
			}

			$error_logged[$id] = true;
		}
	}

	/* one failed reconnect is enough, only db_check_reconnect() tries this connection again */
	if (isset($database_replaced[$db_conn])) {
		$database_last_error = 'DB ' . $execute_name . ' -- Connection lost';

		return false;
	}

	$sql = db_strip_control_chars($sql);

	if (!empty($config['DEBUG_SQL_CMD'])) {
		db_echo_sql('db_' . $execute_name . ': "' . $sql . "\"\n");
	}

	$errors = 0;

	$affected_rows[cacti_object_hash($db_conn)] = 0;

	while (true) {
		$query = $db_conn->prepare($sql);

		$in_transaction = $db_conn instanceof PDO && $db_conn->inTransaction();

		$code = 0;
		$en = '';

		if (!empty($config['DEBUG_SQL_CMD'])) {
			db_echo_sql('db_' . $execute_name . ' Memory [Before]: ' . memory_get_usage() . ' / ' . memory_get_peak_usage() . "\n");
		}

		set_error_handler('db_warning_handler',E_WARNING | E_NOTICE);

		try {
			if (empty($params) || cacti_count($params) == 0) {
				$query->execute();
			} else {
				$query->execute($params);
			}
		} catch (Exception $ex) {
			$code = $ex->getCode();
			$en = $code;
			$errorinfo = array(1=>$code, 2=>$ex->getMessage());
		}
		restore_error_handler();

		if (!empty($config['DEBUG_SQL_CMD'])) {
			db_echo_sql('db_' . $execute_name . ' Memory [ After]: ' . memory_get_usage() . ' / ' . memory_get_peak_usage() . "\n");
		}

		if ($code == 0) {
			$code = $query->errorCode();
			if ($code != '00000' && $code != '01000') {
				$errorinfo = $query->errorInfo();
				$en = $errorinfo[1];
			}  else {
				$code = $db_conn->errorCode();
				if ($code != '00000' && $code != '01000') {
					$errorinfo = $db_conn->errorInfo();
					$en = $errorinfo[1];
				}
			}
		}

		// Database errors can echo bound values; installer diagnostics omit them.
		if ($redact && $en != '') {
			$errorinfo[2] = 'Database operation failed (error details omitted)';
		}

		if ($en == '') {
			$affected_rows[cacti_object_hash($db_conn)] = $query->rowCount();

			$return_value = $default_value;
			if (function_exists($return_func)) {
				$return_array = array($query);
				if (!empty($return_params)) {
					if (!is_array($return_params)) {
						$return_params = array($return_params);
					}
					$return_array = array_merge($return_array, $return_params);
				}

				if (!empty($config['DEBUG_SQL_FLOW'])) {
					db_echo_sql('db_' . $execute_name . '_return_func: \'' . $return_func .'\' (' . function_exists($return_func) . ")\n");
					db_echo_sql('db_' . $execute_name . '_return_func: params ' . clean_up_lines(var_export($return_array, true)) . "\n");
				}

				$return_value = call_user_func_array($return_func, $return_array);
			}
			$query->closeCursor();
			unset($query);

			if (!empty($config['DEBUG_SQL_FLOW'])) {
				db_echo_sql('db_' . $execute_name . ': returns ' . clean_up_lines(var_export($return_value, true)) . "\n", true);
			}

			return $return_value;
		} else {
			$database_last_error = 'DB ' . $execute_name . ' Failed!, Error ' . $en . ': ' . (isset($errorinfo[2]) ? $errorinfo[2] : '<no error>');
			if (isset($query)) {
				$query->closeCursor();
			}
			unset($query);

			if ($log) {
				if ($en == 1213 || $en == 1205 || $en == 1020) {
					$errors++;
					if ($in_transaction && $en != 1205) {
						/*
						 * The server has rolled back the whole transaction.  A retry would run the
						 * statement on its own, so the caller has to roll back and start again.
						 */
						cacti_log('ERROR: A DB ' . $execute_name . ' Failed in a transaction!, Error: ' . $en . ', SQL: \'' . clean_up_lines($sql) . '\'', false, 'DBCALL', POLLER_VERBOSITY_DEBUG);
					} elseif ($errors > 30) {
						cacti_log("ERROR: Too many Lock/Deadlock errors occurred! SQL:'" . clean_up_lines($sql) . "'", true, 'DBCALL', POLLER_VERBOSITY_DEBUG);
						$database_last_error = 'Too many Lock/Deadlock errors occurred!';
					} else {
						usleep(200000);

						continue;
					}
				} elseif ($en == 1153) {
					if (strlen($sql) > 1024) {
						$sql = substr($sql, 0, 1024) . '...';
					}

					cacti_log('ERROR: A DB ' . $execute_name . ' Too Large!, Error: ' . $en . ', SQL: \'' . clean_up_lines($sql) . '\'', false, 'DBCALL', POLLER_VERBOSITY_DEBUG);
					cacti_log('ERROR: A DB ' . $execute_name . ' Too Large!, Error: ' . $errorinfo[2], false, 'DBCALL', POLLER_VERBOSITY_DEBUG);
					cacti_debug_backtrace('SQL', false, true, 0, 1);

					$database_last_error = 'DB ' . $execute_name . ' Too Large!, Error ' . $en . ': ' . $errorinfo[2];
				} elseif (($en == 2002 || $en == 2006) && !$in_transaction) {
					/* inside a transaction a retry would run the statement on its own, so the caller has to roll back */
					$errors++;

					/* db_check_reconnect() runs statements of its own, which must not start another reconnect */
					if (empty($database_reconnecting)) {
						cacti_log('WARNING: The DB has gone away during a query.  Retry to connect and query in 5 seconds.', false, 'DBCALL', POLLER_VERBOSITY_LOW);

						sleep(5);

						if (db_check_reconnect($db_conn)) {
							if ($errors < 5) {
								/* retry the query now */
								continue;
							}

							cacti_log('ERROR: The database connection was lost ' . $errors . ' times during a query, giving up', false, 'DBCALL');
						}
					}
				} else {
					cacti_log('ERROR: A DB ' . $execute_name . ' Failed!, Error: ' . $en . ', SQL: \'' . clean_up_lines($sql) . '\'', false, 'DBCALL', POLLER_VERBOSITY_DEBUG);
					cacti_log('ERROR: A DB ' . $execute_name . ' Failed!, Error: ' . $errorinfo[2], false);
					cacti_debug_backtrace('SQL', false, true, 0, 1);

					$database_last_error = 'DB ' . $execute_name . ' Failed!, Error ' . $en . ': ' . (isset($errorinfo[2]) ? $errorinfo[2] : '<no error>');
				}
			}

			if (!empty($config['DEBUG_SQL_FLOW'])) {
				db_echo_sql($database_last_error);
			}

			return false;
		}
	}

	unset($query);

	if (!empty($config['DEBUG_SQL_FLOW'])) {
		db_echo_sql($database_last_error);
	}

	return false;
}


/**
 * Run a 'select' sql query and return the first column of the first row found. Used as part of
 * Cacti's lib functionality.
 *
 * @param string $sql The SQL query to execute.
 * @param string $col_name Use this column name instead of the first one.
 * @param bool $log Whether to log error messages, defaults to true.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool The output of the sql query as a single variable.
 */
function db_fetch_cell($sql, $col_name = '', $log = true, $db_conn = false) {
	global $config;

	if (!empty($config['DEBUG_SQL_FLOW'])) {
		db_echo_sql('db_fetch_cell($sql, $col_name = \'' . $col_name . '\', $log = true, $db_conn = false)' . "\n");
	}

	return db_fetch_cell_prepared($sql, array(), $col_name, $log, $db_conn);
}

/**
 * Run a 'select' sql query and return the first column of the first row found. Used as part of
 * Cacti's lib functionality.
 *
 * @param string $sql The SQL query to execute.
 * @param array $params An array of values to be prepared into the SQL.
 * @param string $col_name Use this column name instead of the first one.
 * @param bool $log Whether to log error messages, defaults to true.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool The output of the sql query as a single variable.
 */
function db_fetch_cell_prepared($sql, $params = array(), $col_name = '', $log = true, $db_conn = false) {
	global $config;

	if (!empty($config['DEBUG_SQL_FLOW'])) {
		db_echo_sql('db_fetch_cell_prepared($sql, $params = ' . clean_up_lines(var_export($params, true)) . ', $col_name = \'' . $col_name . '\', $log = true, $db_conn = false)' . "\n");
	}

	return db_execute_prepared($sql, $params, $log, $db_conn, 'Cell', false, 'db_fetch_cell_return', $col_name);
}

/**
 * Function to process and return data from the db_fetch_cell_prepared function. Used as part of
 * Cacti's lib functionality.
 *
 * @param string $query The SQL query to run.
 * @param string $col_name The column to return if the query is more row or associative.
 *
 * @return bool|string The value of the column or false if failed.
 */
function db_fetch_cell_return($query, $col_name = '') {
	global $config;

	if (!empty($config['DEBUG_SQL_FLOW'])) {
		db_echo_sql('db_fetch_cell_return($query, $col_name = \'' . $col_name . '\')' . "\n");
	}

	$r = $query->fetchAll(PDO::FETCH_BOTH);
	if (isset($r[0]) && is_array($r[0])) {
		if ($col_name != '') {
			if (array_key_exists($col_name, $r[0])) {
				return $r[0][$col_name];
			}

			cacti_log('WARNING: Requested column not found in SQL result: "' . $col_name . '"', false, 'DBCALL', POLLER_VERBOSITY_DEBUG);

			return false;
		} else {
			return reset($r[0]);
		}
	}
	return false;
}

/**
 * Run a 'select' sql query and return the first row found. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $sql The SQL query to execute.
 * @param bool $log Whether to log error messages, defaults to true.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool|array The first row of the result or false if failed.
 */
function db_fetch_row($sql, $log = true, $db_conn = false) {
	global $config;

	if (!empty($config['DEBUG_SQL_FLOW'])) {
		db_echo_sql('db_fetch_row(\'' . clean_up_lines($sql) . '\', $log = ' . $log . ', $db_conn = ' . ($db_conn ? 'true' : 'false') .')' . "\n");
	}

	return db_fetch_row_prepared($sql, array(), $log, $db_conn);
}

/**
 * Run a 'select' sql query and return the first row found. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $sql The SQL query to execute.
 * @param array $params An array of values to be prepared into the SQL.
 * @param bool $log Whether to log error messages, defaults to true.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool|array The first row of the result or false if failed.
 */
function db_fetch_row_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	global $config;

	if (!empty($config['DEBUG_SQL_FLOW'])) {
		db_echo_sql('db_fetch_row_prepared(\'' . clean_up_lines($sql) . '\', $params = (\'' . implode('\', \'', $params) . '\'), $log = ' . $log . ', $db_conn = ' . ($db_conn ? 'true' : 'false') .')' . "\n");
	}

	return db_execute_prepared($sql, $params, $log, $db_conn, 'Row', false, 'db_fetch_row_return');
}

/**
 * Function to execute and process the results for the db_fetch_row_prepared() function. Used as
 * part of Cacti's lib functionality.
 *
 * @param string $query The prepared Query.
 *
 * @return array The row, or false on failure.
 */
function db_fetch_row_return($query) {
	global $config;

	if (!empty($config['DEBUG_SQL_FLOW'])) {
		db_echo_sql('db_fetch_row_return($query)' . "\n");
	}

	if ($query->rowCount()) {
		$r = $query->fetchAll(PDO::FETCH_ASSOC);
	}

	return (isset($r[0])) ? $r[0] : array();
}

/**
 * Run a 'select' sql query and return all rows found. Used as part of Cacti's lib functionality.
 *
 * @param string $sql The SQL query to execute.
 * @param bool $log Whether to log error messages, defaults to true.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool|array The entire result set or false on error.
 */
function db_fetch_assoc($sql, $log = true, $db_conn = false) {
	global $config;

	if (!empty($config['DEBUG_SQL_FLOW'])) {
		db_echo_sql('db_fetch_assoc($sql, $log = true, $db_conn = false)' . "\n");
	}

	return db_fetch_assoc_prepared($sql, array(), $log, $db_conn);
}

/**
 * Run a 'select' sql query and return all rows found. Used as part of Cacti's lib functionality.
 *
 * @param string $sql The sql query to execute.
 * @param array $params An array of values to be prepared into the SQL.
 * @param bool $log Whether to log error messages, defaults to true.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool|array The entire result or false on error.
 */
function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	global $config;

	if (!empty($config['DEBUG_SQL_FLOW'])) {
		db_echo_sql('db_fetch_assoc_prepared($sql, $params = array(), $log = true, $db_conn = false)' . "\n");
	}

	return db_execute_prepared($sql, $params, $log, $db_conn, 'Row', array(), 'db_fetch_assoc_return');
}

/**
 * Function to execute and process the results for the db_fetch_assoc_prepared() function. Used as
 * part of Cacti's lib functionality.
 *
 * @param string $query The prepared Query.
 *
 * @return bool|array The associated array of data, or false on failure.
 */
function db_fetch_assoc_return($query) {
	global $config;

	if (!empty($config['DEBUG_SQL_FLOW'])) {
		db_echo_sql('db_fetch_assoc_return($query)' . "\n");
	}

	$r = $query->fetchAll(PDO::FETCH_ASSOC);
	return (is_array($r)) ? $r : array();
}

/**
 * Get the last insert_id or auto increment. Used as part of Cacti's lib functionality.
 *
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool|int The id of the last auto increment row or false on error.
 */
function db_fetch_insert_id($db_conn = false) {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	$db_conn = db_current_connection($db_conn);

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];
	}

	if (is_object($db_conn)) {
		return $db_conn->lastInsertId();
	}

	return false;
}

/**
 * Return the number of rows affected by the last transaction. Used as part of Cacti's lib
 * functionality.
 *
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool|int The number of rows affected by the last transaction, or false on error.
 */
function db_affected_rows($db_conn = false) {
	global $database_sessions, $database_default, $database_hostname, $database_port, $affected_rows;

	$db_conn = db_current_connection($db_conn);

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];

		if (!is_object($db_conn)) {
			return false;
		}
	}

	return $affected_rows[cacti_object_hash($db_conn)];
}

/**
 * Validate table and column names used in DDL.
 *
 * @param string $identifier Identifier to validate.
 *
 * @return bool True when safe for backtick-quoted DDL.
 */
function db_is_safe_identifier($identifier) {
	return is_string($identifier) && preg_match('/^[A-Za-z0-9_]+$/', $identifier) === 1;
}

/**
 * Validate and quote a table identifier. Used as part of Cacti's lib functionality.
 *
 * @param string $identifier A table name, optionally qualified by a database.
 *
 * @return string|bool The safely quoted identifier or false when invalid.
 */
function db_format_qualified_identifier($identifier) {
	if (!is_string($identifier)) {
		return false;
	}

	$parts = explode('.', $identifier);

	if (count($parts) < 1 || count($parts) > 2) {
		return false;
	}

	$quoted_parts = array();

	foreach ($parts as $part) {
		if (preg_match('/^`([A-Za-z0-9_]+)`$/D', $part, $matches) === 1) {
			$part = $matches[1];
		}

		if (!db_is_safe_identifier($part)) {
			return false;
		}

		$quoted_parts[] = "`$part`";
	}

	return implode('.', $quoted_parts);
}

/**
 * Validate column type clauses used in DDL.
 *
 * @param string $type Column type clause.
 *
 * @return bool True when the type clause contains no unsafe SQL separators.
 */
function db_is_safe_column_type($type) {
	if (!is_string($type) || cacti_has_control_chars($type)) {
		return false;
	}

	$type = trim($type);

	if ($type === '' || preg_match('/[`;#]|--|\/\*/', $type)) {
		return false;
	}

	if (preg_match('/^([A-Za-z]+)\s*(?:\((.*)\))?\s*((?:\s+(?:unsigned|signed|zerofill|binary))*)$/i', $type, $matches) !== 1) {
		return false;
	}

	if (!isset($matches[2]) || $matches[2] === '') {
		return true;
	}

	$base_type = strtolower($matches[1]);
	$params    = $matches[2];

	if (preg_match('/^\s*[0-9]+\s*(?:,\s*[0-9]+\s*)?$/', $params) === 1) {
		return true;
	}

	if ($base_type === 'enum' || $base_type === 'set') {
		$quoted_value = "(?:'([^'\\\\]|\\\\.|'')*'|\"([^\"\\\\]|\\\\.|\"\")*\")";

		return preg_match('/^\\s*' . $quoted_value . '(?:\\s*,\\s*' . $quoted_value . ')*\\s*$/', $params) === 1;
	}

	return false;
}

/**
 * Validate storage engine, charset, collation, and row format tokens. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $option Table option token.
 *
 * @return bool True when safe for DDL option clauses.
 */
function db_is_safe_table_option($option) {
	return is_string($option) && preg_match('/^[A-Za-z0-9_]+$/', $option) === 1;
}

/**
 * Validate index column names with optional prefix lengths. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $column Index column definition.
 *
 * @return bool True when safe for index DDL.
 */
function db_is_safe_index_column($column) {
	return is_string($column) && preg_match('/^`?[A-Za-z0-9_]+`?(?:\([0-9]+\))?$/', trim($column)) === 1;
}

/**
 * Validate a db_add_column column definition. Used as part of Cacti's lib functionality.
 *
 * @param array $column Column definition.
 *
 * @return bool True when safe to compose into an ALTER TABLE statement.
 */
function db_is_safe_column_definition($column) {
	if (!isset($column['name']) || !db_is_safe_identifier($column['name'])) {
		return false;
	}

	if (!isset($column['type']) || !db_is_safe_column_type($column['type'])) {
		return false;
	}

	if (isset($column['after']) && !db_is_safe_identifier($column['after'])) {
		return false;
	}

	if (isset($column['on_update']) && strtoupper($column['on_update']) !== 'CURRENT_TIMESTAMP') {
		return false;
	}

	foreach (['default', 'comment'] as $field) {
		if (isset($column[$field]) && cacti_has_control_chars($column[$field])) {
			return false;
		}
	}

	return true;
}

/**
 * Build a validated column definition fragment. Used as part of Cacti's lib functionality.
 *
 * @param array $column Column definition.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 * @param bool $include_after Include the AFTER clause when present.
 *
 * @return string|bool SQL fragment on success, false when validation fails.
 */
function db_build_column_definition_sql($column, $db_conn = false, $include_after = true) {
	if (!db_is_safe_column_definition($column)) {
		return false;
	}

	$sql = '`' . $column['name'] . '`';

	if (isset($column['type'])) {
		$sql .= ' ' . $column['type'];
	}

	if (isset($column['unsigned'])) {
		$sql .= ' unsigned';
	}

	if (isset($column['NULL']) && $column['NULL'] === false) {
		$sql .= ' NOT NULL';
	}

	if (isset($column['NULL']) && $column['NULL'] === true && !isset($column['default'])) {
		$sql .= ' default NULL';
	}

	if (isset($column['default'])) {
		if (strtolower($column['type']) == 'timestamp' && $column['default'] === 'CURRENT_TIMESTAMP') {
			$sql .= ' default CURRENT_TIMESTAMP';
		} else {
			$sql .= ' default ' . (is_numeric($column['default']) ? $column['default'] : db_qstr($column['default'], $db_conn));
		}
	}

	if (isset($column['on_update'])) {
		$sql .= ' ON UPDATE ' . $column['on_update'];
	}

	if (isset($column['auto_increment'])) {
		$sql .= ' auto_increment';
	}

	if (isset($column['comment'])) {
		$sql .= ' COMMENT ' . db_qstr($column['comment'], $db_conn);
	}

	if ($include_after && isset($column['after'])) {
		$sql .= ' AFTER `' . $column['after'] . '`';
	}

	return $sql;
}

/**
 * Validate table creation/update arrays. Used as part of Cacti's lib functionality.
 *
 * @param array $data Table definition.
 *
 * @return bool True when safe to compose into CREATE/ALTER TABLE statements.
 */
function db_is_safe_table_definition($data) {
	if (!is_array($data) || !isset($data['columns']) || !is_array($data['columns']) || !isset($data['type']) || !db_is_safe_table_option($data['type'])) {
		return false;
	}

	foreach (['charset', 'collate', 'row_format'] as $option) {
		if (isset($data[$option]) && !db_is_safe_table_option($data[$option])) {
			return false;
		}
	}

	if (isset($data['comment']) && cacti_has_control_chars($data['comment'])) {
		return false;
	}

	foreach ($data['columns'] as $column) {
		if (!db_is_safe_column_definition($column)) {
			return false;
		}
	}

	if (isset($data['primary'])) {
		if (db_format_index_create($data['primary']) === false) {
			return false;
		}
	}

	foreach (['keys', 'unique_keys'] as $key_type) {
		if (isset($data[$key_type]) && cacti_sizeof($data[$key_type])) {
			foreach ($data[$key_type] as $key) {
				if (!isset($key['name']) || !db_is_safe_identifier($key['name']) || !isset($key['columns']) || db_format_index_create($key['columns']) === false) {
					return false;
				}
			}
		}
	}

	return true;
}

/**
 * Add a column to table. Used as part of Cacti's lib functionality.
 *
 * @param string $table The name of the table.
 * @param string $column Array of column data ex: array('name' => 'test' .
 * @param bool $log Whether to log error messages, defaults to true.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool '1' for success, false for error.
 */
function db_add_column($table, $column, $log = true, $db_conn = false) {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];

		if (!is_object($db_conn)) {
			return false;
		}
	}

	if (!db_is_safe_identifier($table) || !db_is_safe_column_definition($column)) {
		return false;
	}

	$result = db_fetch_assoc('SHOW columns FROM `' . $table . '`', $log, $db_conn);
	if ($result === false) {
		return false;
	}

	$columns = array();
	foreach($result as $arr) {
		$columns[] = $arr['Field'];
	}

	if (isset($column['name']) && !in_array($column['name'], $columns, true)) {
		$definition = db_build_column_definition_sql($column, $db_conn);

		if ($definition === false) {
			return false;
		}

		$sql = 'ALTER TABLE `' . $table . '` ADD ' . $definition;

		$result = db_execute($sql, $log, $db_conn);

		db_column_type_cache_reset();

		return $result;
	}

	return true;
}

/**
 * Remove a column to table. Used as part of Cacti's lib functionality.
 *
 * @param string $table The name of the table.
 * @param string $column The name of the column.
 * @param bool $log Whether to log error messages, defaults to true.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool '1' for success, false for error.
 */
function db_remove_column($table, $column, $log = true, $db_conn = false) {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];

		if (!is_object($db_conn)) {
			return false;
		}
	}

	if (!db_is_safe_identifier($table) || !db_is_safe_identifier($column)) {
		return false;
	}

	$result  = db_fetch_assoc('SHOW columns FROM `' . $table . '`', $log, $db_conn);
	$columns = [];

	if ($result === false) {
		return false;
	}

	foreach ($result as $arr) {
		$columns[] = $arr['Field'];
	}

	if (isset($column) && in_array($column, $columns)) {
		$sql = 'ALTER TABLE `' . $table . '` DROP `' . $column . '`';
		$result = db_execute($sql, $log, $db_conn);

		db_column_type_cache_reset();

		return $result;
	}

	return true;
}

/**
 * Adds a new index to a table. Used as part of Cacti's lib functionality.
 *
 * @param string $table The name of the table.
 * @param string $type The type of the index.
 * @param string $key The name of the index.
 * @param array $columns An array that defines the columns to include in the index.
 * @param bool $log Whether to log error messages, defaults to true.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool The result of the operation true or false.
 */
function db_add_index($table, $type, $key, $columns, $log = true, $db_conn = false) {
	if (!is_array($columns)) {
		$columns = array($columns);
	}

	if (!db_is_safe_identifier($table) || !db_is_safe_identifier($key) || !preg_match('/^(UNIQUE |FULLTEXT |SPATIAL )?(INDEX|KEY)$/i', $type)) {
		return false;
	}

	foreach ($columns as $column) {
		if (!db_is_safe_index_column($column)) {
			return false;
		}
	}

	$columns = db_format_index_create($columns);

	if ($columns === false) {
		return false;
	}

	$sql = 'ALTER TABLE `' . $table . '` ADD ' . $type . ' `' . $key . '`(' . $columns . ')';

	if (db_index_exists($table, $key, false, $db_conn)) {
		if (!db_execute("ALTER TABLE `$table` DROP INDEX `$key`", $log, $db_conn)) {
			return false;
		}
	}

	return db_execute($sql, $log, $db_conn);
}

/**
 * Checks whether an index exists. Used as part of Cacti's lib functionality.
 *
 * @param string $table The name of the table.
 * @param string $index The name of the index.
 * @param bool $log Whether to log error messages, defaults to true.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool The output of the sql query as a single variable.
 */
function db_index_exists($table, $index, $log = true, $db_conn = false) {
	global $database_log, $config;

	if (!db_is_safe_identifier($table) || !db_is_safe_identifier($index)) {
		return false;
	}

	if (!isset($database_log)) {
		$database_log = false;
	}

	$_log  = $database_log;
	$database_log = false;

	$_data = db_fetch_assoc("SHOW KEYS FROM `$table`", $log, $db_conn);
	$_keys = array_rekey($_data, 'Key_name', 'Key_name');

	$database_log = $_log;
	if (!empty($config['DEBUG_SQL_FLOW'])) {
		db_echo_sql('db_index_exists(\'' . $table . '\', \'' . $index .'\'): '
			. in_array($index, $_keys) . ' - '
			. clean_up_lines(var_export($_keys, true)));
	}

	return in_array($index, $_keys);
}

/**
 * Checks whether an index exists. Used as part of Cacti's lib functionality.
 *
 * @param string $table The name of the table.
 * @param string $index The name of the index.
 * @param array $columns The columns of the index that should match.
 * @param bool $log Whether to log error messages, defaults to true.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool The output of the sql query as a single variable.
 */
function db_index_matches($table, $index, $columns, $log = true, $db_conn = false) {
	global $database_log, $config;

	if (!db_is_safe_identifier($table) || !db_is_safe_identifier($index)) {
		return false;
	}

	if (!isset($database_log)) {
		$database_log = false;
	}

	if (!is_array($columns)) {
		$columns = array($columns);
	}

	foreach ($columns as $column) {
		if (!db_is_safe_identifier($column)) {
			return false;
		}
	}

	$_log         = $database_log;
	$database_log = false;

	$_data = db_fetch_assoc("SHOW KEYS FROM `$table`", $log, $db_conn);
	$_cols = array();
	if ($_data !== false) {
		foreach ($_data as $key_col) {
			$key = $key_col['Key_name'];
			if ($key == $index) {
				$_cols[] = $key_col['Column_name'];
			}
		}
	}

	$status = 0;
	foreach ($columns as $column) {
		if (!in_array($column, $_cols)) {
			$status = -1;
			break;
		}
	}

	if ($status == 0) {
		foreach ($_cols as $column) {
			if (!in_array($column, $columns)) {
				$status = 1;
			}
		}
	}

	$database_log = $_log;
	if (!empty($config['DEBUG_SQL_FLOW'])) {
		db_echo_sql('db_index_matches(\'' . $table . '\', \'' . $index .'\'): '
			. $status . "\n ::: "
			. clean_up_lines(var_export($columns, true))
			. ' ::: '
			. clean_up_lines(var_export($_cols, true)));
	}

	return $status;
}

/**
 * Checks whether a table exists. Used as part of Cacti's lib functionality.
 *
 * @param string $table The name of the table.
 * @param bool $log Whether to log error messages, defaults to true.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool The output of the sql query as a single variable.
 */
function db_table_exists($table, $log = true, $db_conn = false) {
	static $results;

	/* json_encode() makes '{}' of every PDO connection, so tell them apart by their object */
	$index = is_object($db_conn) ? spl_object_id($db_conn) : '-1';

	if (isset($results[$index][$table]) && !defined('IN_CACTI_INSTALL') && !defined('IN_PLUGIN_INSTALL')) {
		return $results[$index][$table];
	}

	// Separate the database from the table and remove backticks
	preg_match("/^([`]{0,1}(?<database>[\w_]+)[`]{0,1}\.){0,1}[`]{0,1}(?<table>[\w_]+)[`]{0,1}$/D", $table, $matches);

	if ($matches !== false && array_key_exists('table', $matches)) {
		$sql = 'SHOW TABLES' . ($matches['database'] != '' ? ' FROM `' . $matches['database'] . '`' : '') . ' LIKE \'' . $matches['table'] . '\'';

		$results[$index][$table] = (db_fetch_cell($sql, '', $log, $db_conn) ? true : false);

		return $results[$index][$table];
	}

	return false;
}

/**
 * Checks whether cacti has been initialized properly and if not exits with a message. Used as
 * part of Cacti's lib functionality.
 *
 * @param bool $is_web Is the session a web session.
 *
 * @return bool True if the database is initialized else false.
 */
function db_cacti_initialized($is_web = true) {
	global $database_sessions, $database_default, $config, $database_hostname, $database_port, $config;

	$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];

	if (!is_object($db_conn)) {
		return false;
	}

	$query = $db_conn->prepare('SELECT cacti FROM version');
	$query->execute();
	$errorinfo = $query->errorInfo();
	$query->closeCursor();

	if ($errorinfo[1] != 0) {
		print ($is_web ? '<head><link href="' . $config['url_path'] . 'include/themes/modern/main.css" type="text/css" rel="stylesheet"></head>':'');
		print ($is_web ? '<table style="height:40px;"><tr><td></td></tr></table>':'');
		print ($is_web ? '<table style="margin-left:auto;margin-right:auto;width:80%;border:1px solid rgba(98,125,77,1)" class="cactiTable"><tr class="cactiTableTitle"><td style="color:snow;font-weight:bold;">Fatal Error - Cacti Database Not Initialized</td></tr>':'');
		print ($is_web ? '<tr class="installArea"><td>':'');
		print ($is_web ? '<p>':'') . 'The Cacti Database has not been initialized.  Please initialize it before continuing.' . ($is_web ? '</p>':"\n");
		print ($is_web ? '<p>':'') . 'To initialize the Cacti database, issue the following commands either as root or using a valid account.' . ($is_web ? '</p>':"\n");
		print ($is_web ? '<p style="font-weight:bold;padding-left:25px;">':'') . '  mysqladmin -uroot -p create cacti' . ($is_web ? '</p>':"\n");
		print ($is_web ? '<p style="font-weight:bold;padding-left:25px;">':'') . '  mysql -uroot -p -e "grant all on cacti.* to \'someuser\'@\'localhost\' identified by \'somepassword\'"' . ($is_web ? '</p>':"\n");
		print ($is_web ? '<p style="font-weight:bold;padding-left:25px;">':'') . '  mysql -uroot -p -e "grant select on mysql.time_zone_name to \'someuser\'@\'localhost\' identified by \'somepassword\'"' . ($is_web ? '</p>':"\n");
		print ($is_web ? '<p style="font-weight:bold;padding-left:25px;">':'') . '  mysql -uroot -p cacti < /pathcacti/cacti.sql' . ($is_web ? '</p>':"\n");
		print ($is_web ? '<p>':'') . 'Where <b>/pathcacti/</b> is the path to your Cacti install location.' . ($is_web ? '</p>':"\n");
		print ($is_web ? '<p>':'') . 'Change <b>someuser</b> and <b>somepassword</b> to match your site preferences.  The defaults are <b>cactiuser</b> for both user and password.' . ($is_web ? '</p>':"\n");
		print ($is_web ? '<p>':'') . '<b>NOTE:</b> When installing a remote poller, the <b>config.php</b> file must be writable by the Web Server account, and must include valid connection information to the main Cacti server.  The file should be changed to read only after the install is completed.' . ($is_web ? '</p>':"\n");
		print ($is_web ? '</td></tr></table>':'');
		exit;
	}
}

/**
 * Checks whether a column exists. Used as part of Cacti's lib functionality.
 *
 * @param string $table The name of the table.
 * @param string $column The name of the column.
 * @param bool $log Whether to log error messages, defaults to true.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool The output of the sql query as a single variable.
 */
function db_column_exists($table, $column, $log = true, $db_conn = false) {
	static $results = [];

	if (!db_is_safe_identifier($table) || !db_is_safe_identifier($column)) {
		return false;
	}

	/* json_encode() makes '{}' of every PDO connection, so tell them apart by their object */
	$index = is_object($db_conn) ? spl_object_id($db_conn) : '-1';

	if (isset($results[$index][$table][$column]) && !defined('IN_CACTI_INSTALL') && !defined('IN_PLUGIN_INSTALL')) {
		return $results[$index][$table][$column];
	}

	$results[$index][$table][$column] = (db_fetch_cell("SHOW columns FROM `$table` LIKE '$column'", '', $log, $db_conn) ? true : false);

	return $results[$index][$table][$column];
}

/**
 * Returns all the types for each column of a table. Used as part of Cacti's lib functionality.
 *
 * @param string $table The name of the table.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return array An array of column types indexed by the column names.
 */
function db_get_table_column_types($table, $db_conn = false) {
	global $database_sessions, $database_default, $database_hostname, $database_port, $db_column_type_cache;

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];

		if (!is_object($db_conn)) {
			return false;
		}
	}

	$table_identifier = db_format_qualified_identifier($table);

	if ($table_identifier === false) {
		return false;
	}

	/* column metadata is invariant within a request, so memoize the SHOW COLUMNS
	 * lookup. sql_save() calls this for every write, and a bulk operation (e.g.
	 * creating many graphs) otherwise re-queries the same tables hundreds of
	 * times. The cache is cleared by the DDL helpers whenever a column changes. */
	$key = spl_object_id($db_conn) . ':' . $table_identifier;

	if (isset($db_column_type_cache[$key])) {
		return $db_column_type_cache[$key];
	}

	$columns = db_fetch_assoc("SHOW COLUMNS FROM $table_identifier", false, $db_conn);
	$cols    = [];
	if (cacti_sizeof($columns)) {
		foreach ($columns as $col) {
			$cols[$col['Field']] = ['type' => $col['Type'], 'null' => $col['Null'], 'default' => $col['Default'], 'extra' => $col['Extra']];
		}

		$db_column_type_cache[$key] = $cols;
	}

	return $cols;
}

/**
 * Clear the memoized column-type cache Called by the DDL helpers when a table's columns change so
 * that a later sql_save() in the same request sees the new schema. Used as part of Cacti's lib
 * functionality.
 *
 * @return void No value is returned.
 */
function db_column_type_cache_reset() {
	global $db_column_type_cache;

	$db_column_type_cache = array();
}

/**
 * A function that will update the table structure based upon a Cacti specific array specification
 * constructed by the sqltable_to_php.php script. That script will construct an array from the
 * table definition. The script is very handy for both Cacti table construction and for plugins.
 * Used as part of Cacti's lib functionality.
 *
 * @param string $table The name of the table.
 * @param array $data Table definition as a Cacti specific array.
 * @param bool $removecolumns Remove any existing columns that are not in the specification.
 * @param bool $log Whether to log error messages, defaults to true.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return array An array of column types indexed by the column names.
 */
function db_update_table($table, $data, $removecolumns = false, $log = true, $db_conn = false) {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];

		if (!is_object($db_conn)) {
			return false;
		}
	}

	if (!db_is_safe_identifier($table)) {
		return false;
	}

	// Validate engine/charset/collate/row_format tokens before string concatenation.
	// Full column arrays are not always present on partial updates, so use option checks
	// rather than db_is_safe_table_definition() here.
	if (isset($data['type']) && !db_is_safe_table_option($data['type'])) {
		return false;
	}

	foreach (['charset', 'collate', 'row_format'] as $option) {
		if (isset($data[$option]) && !db_is_safe_table_option($data[$option])) {
			return false;
		}
	}

	if (isset($data['comment']) && cacti_has_control_chars($data['comment'])) {
		return false;
	}

	if (!db_table_exists($table, $log, $db_conn)) {
		return db_table_create($table, $data, $log, $db_conn);
	}

	$alter_clauses   = [];
	$columns_changed = false;

	if (isset($data['charset']) || isset($data['collate'])) {
		$table_encoding = isset($data['charset']) ? 'DEFAULT CHARSET = ' . $data['charset'] : '';

		if (isset($data['collate'])) {
			$table_encoding .= ($table_encoding !== '' ? ' ' : '') . 'COLLATE = ' . $data['collate'];
		}

		$alter_clauses[] = $table_encoding;
	}

	$info = db_fetch_row('SELECT ENGINE, TABLE_COMMENT
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = SCHEMA()
		AND TABLE_NAME = ' . db_qstr($table, $db_conn), $log, $db_conn);

	if (isset($info['ENGINE']) && isset($data['type']) && strtolower($info['ENGINE']) != strtolower($data['type'])) {
		$alter_clauses[] = 'ENGINE = ' . $data['type'];
	}

	if (isset($data['row_format']) && strtolower(db_get_global_variable('innodb_file_format', $db_conn)) == 'barracuda') {
		$alter_clauses[] = 'ROW_FORMAT = ' . $data['row_format'];
	}

	$allcolumns = array();
	foreach ($data['columns'] as $column) {
		$allcolumns[] = $column['name'];
		if (!db_column_exists($table, $column['name'], $log, $db_conn)) {
			$definition = db_build_column_definition_sql($column, $db_conn);

			if ($definition === false) {
				return false;
			}

			$alter_clauses[] = 'ADD ' . $definition;
			$columns_changed = true;
		} else {
			// Check that column is correct and fix it
			$arr = db_fetch_row('SHOW columns FROM `' . $table . '` LIKE ' . db_qstr($column['name'], $db_conn), $log, $db_conn);

			if (strpos(strtolower($arr['Type']), ' unsigned') !== false) {
				$arr['Type'] = str_ireplace(' unsigned', '', $arr['Type']);
				$arr['unsigned'] = true;
			}

			// Detect drift in the column default (e.g. DEFAULT NULL vs DEFAULT '')
			// which the type/NULL/unsigned/auto_increment checks below do not catch.
			// Timestamp defaults are represented differently by the server, so they
			// are left to the type comparison to avoid needless churn.
			$default_differs = false;

			if (isset($column['default'])) {
				if (strtolower($column['type']) != 'timestamp') {
					if ($arr['Default'] === null) {
						$default_differs = true;
					} elseif (is_numeric($column['default']) && is_numeric($arr['Default'])) {
						$default_differs = ($column['default'] != $arr['Default']);
					} else {
						$default_differs = (strval($column['default']) !== strval($arr['Default']));
					}
				}
			} elseif (isset($column['NULL']) && $column['NULL'] === true) {
				$default_differs = ($arr['Default'] !== null);
			}

			if ($column['type'] != $arr['Type'] || (isset($column['NULL']) && ($column['NULL'] ? 'YES' : 'NO') != $arr['Null'])
				|| (((!isset($column['unsigned']) || !$column['unsigned']) && isset($arr['unsigned']))
					|| (isset($column['unsigned']) && $column['unsigned'] && !isset($arr['unsigned'])))
				|| (isset($column['auto_increment']) && ($column['auto_increment'] ? 'auto_increment' : '') != $arr['Extra'])
				|| $default_differs) {
				$definition = db_build_column_definition_sql($column, $db_conn, false);

				if ($definition === false) {
					return false;
				}

				$alter_clauses[] = 'CHANGE `' . $column['name'] . '` ' . $definition;
				$columns_changed = true;
			}
		}
	}

	if ($removecolumns) {
		$result = db_fetch_assoc('SHOW columns FROM `' . $table . '`', $log, $db_conn);
		foreach($result as $arr) {
			if (!in_array($arr['Field'], $allcolumns)) {
				if (!db_is_safe_identifier($arr['Field'])) {
					return false;
				}

				$alter_clauses[] = 'DROP COLUMN `' . $arr['Field'] . '`';
				$columns_changed = true;
			}
		}
	}

	if (isset($info['TABLE_COMMENT']) && isset($data['comment']) && str_replace("'", '', $info['TABLE_COMMENT']) != str_replace("'", '', $data['comment'])) {
		$alter_clauses[] = 'COMMENT = ' . db_qstr(str_replace("'", '', $data['comment']), $db_conn);
	}

	// Correct any indexes
	$indexes = db_fetch_assoc("SHOW INDEX FROM `$table`", $log, $db_conn);
	$allindexes = array();
	$uniqueindex = array();

	foreach ($indexes as $index) {
		$allindexes[$index['Key_name']][$index['Seq_in_index']-1] = $index['Column_name'];
		// Non_unique is 0 for a UNIQUE index, 1 otherwise.
		$uniqueindex[$index['Key_name']] = ($index['Non_unique'] == 0);
	}

	// Reconcile the regular keys and the unique_keys together so a unique index
	// declared under unique_keys is neither dropped as "undeclared" nor recreated
	// as a non-unique index.
	$declared_keys = array();

	if (isset($data['keys'])) {
		foreach ($data['keys'] as $k) {
			$k['unique']               = false;
			$k['columns']              = db_index_columns_to_array($k['columns']);
			$declared_keys[$k['name']] = $k;
		}
	}

	if (isset($data['unique_keys'])) {
		foreach ($data['unique_keys'] as $k) {
			$k['unique']               = true;
			$k['columns']              = db_index_columns_to_array($k['columns']);
			$declared_keys[$k['name']] = $k;
		}
	}

	if (cacti_sizeof($declared_keys)) {
		foreach ($allindexes as $n => $index) {
			if ($n == 'PRIMARY') {
				continue;
			}

			if (isset($declared_keys[$n])) {
				$k   = $declared_keys[$n];
				$add = array_diff($k['columns'], $index);
				$del = array_diff($index, $k['columns']);

				if (!empty($add) || !empty($del) || $uniqueindex[$n] !== $k['unique']) {
					$columns = db_format_index_create($k['columns']);

					if (!db_is_safe_identifier($n) || $columns === false) {
						return false;
					}

					$alter_clauses[] = "DROP INDEX `$n`";
					$alter_clauses[] = 'ADD ' . ($k['unique'] ? 'UNIQUE ' : '') . 'INDEX `' . $n . '` (' . $columns . ')';
				}
			} else {
				if (!db_is_safe_identifier($n)) {
					return false;
				}

				$alter_clauses[] = "DROP INDEX `$n`";
			}
		}

		// Add any missing indexes (regular and unique alike)
		foreach ($declared_keys as $name => $k) {
			if (!isset($allindexes[$name])) {
				$columns = db_format_index_create($k['columns']);

				if (!db_is_safe_identifier($name) || $columns === false) {
					return false;
				}

				$alter_clauses[] = 'ADD ' . ($k['unique'] ? 'UNIQUE ' : '') . 'INDEX `' . $name . '` (' . $columns . ')';
			}
		}
	}

	// FIXME: It won't allow us to drop a primary key that is set to auto_increment

	// Check Primary Key
	if (!isset($data['primary']) && isset($allindexes['PRIMARY'])) {
		$alter_clauses[] = 'DROP PRIMARY KEY';
		unset($allindexes['PRIMARY']);
	}

	if (isset($data['primary'])) {
		if (!isset($allindexes['PRIMARY'])) {
			// No current primary key, so add it
			$primary = db_format_index_create($data['primary']);

			if ($primary === false) {
				return false;
			}

			$alter_clauses[] = 'ADD PRIMARY KEY (' . $primary . ')';
		} else {
			// Accept an array of columns or the legacy scalar/backtick-joined string
			// form (kept for backward compatibility) before diffing the live PK.
			$primary_columns = db_index_columns_to_array($data['primary']);
			$add = array_diff($primary_columns, $allindexes['PRIMARY']);
			$del = array_diff($allindexes['PRIMARY'], $primary_columns);
			if (!empty($add) || !empty($del)) {
				$primary = db_format_index_create($data['primary']);

				if ($primary === false) {
					return false;
				}

				$alter_clauses[] = 'DROP PRIMARY KEY';
				$alter_clauses[] = 'ADD PRIMARY KEY (' . $primary . ')';
			}
		}
	}

	if (cacti_sizeof($alter_clauses) && !db_execute("ALTER TABLE `$table` " . implode(', ', $alter_clauses), $log, $db_conn)) {
		return false;
	}

	if ($columns_changed) {
		db_column_type_cache_reset();
	}

	return true;
}

/**
 * Normalizes an index column definition to a plain array of column names.
 * Several plugins express a compound key's columns as a single 'col1`,`col2'
 * string (the legacy form db_format_index_create() also accepts) rather than
 * an array; both forms must compare cleanly against the SHOW INDEX column list
 * during a schema refresh.
 *
 * @param mixed $columns An array of column names, or the legacy backtick-joined
 *                       string form.
 *
 * @return array The column names with surrounding backticks and whitespace removed.
 */
function db_index_columns_to_array($columns) {
	if (is_array($columns)) {
		$parts = $columns;
	} else {
		// split the legacy 'col1`,`col2' string on the backtick-quoted comma
		$parts = preg_split('/`\s*,\s*`/', trim((string) $columns));
	}

	$normalized = array();

	foreach ($parts as $part) {
		$normalized[] = trim($part, " \t\n\r\0\x0B`");
	}

	return $normalized;
}

/**
 * Converts and array of indexes to a string that is compatible with the cacti database table
 * creation array. Used as part of Cacti's lib functionality.
 *
 * @param array $indexes An array of indexes to process.
 *
 * @return string A list of preprocessed indexes into a form compatible with the array definition.
 */
function db_format_index_create($indexes) {
	if (is_array($indexes)) {
		$outindex = '';
		foreach($indexes as $index) {
			$index = trim($index);

			if (!db_is_safe_index_column($index)) {
				return false;
			}

			if (substr($index, -1) == ')') {
				$index_name = substr($index, 0, strpos($index, '('));
				$index_len  = substr($index, strpos($index, '('));
				$outindex .= ($outindex != '' ? ',' : '') . '`' . trim($index_name, ' `') . '`' . $index_len;
			} else {
				$outindex .= ($outindex != '' ? ',' : '') . '`' . trim($index, ' `') . '`';
			}
		}

		return $outindex;
	} else {
		$indexes = trim($indexes);

		// several plugins (thold, mactrack) pass a compound key as a single
		// string in the form 'col1`,`col2`,`col3' instead of an array; split
		// on the backtick-quoted comma and validate each column individually
		$parts = preg_split('/`\s*,\s*`/', $indexes);

		if (cacti_sizeof($parts) > 1) {
			$outindex = '';

			foreach ($parts as $part) {
				$part = trim($part, " \t\n\r\0\x0B`");

				if (!db_is_safe_index_column($part)) {
					return false;
				}

				if (substr($part, -1) == ')') {
					$part_name = substr($part, 0, strpos($part, '('));
					$part_len  = substr($part, strpos($part, '('));
					$outindex .= ($outindex != '' ? ',' : '') . '`' . trim($part_name, ' `') . '`' . $part_len;
				} else {
					$outindex .= ($outindex != '' ? ',' : '') . '`' . $part . '`';
				}
			}

			return $outindex;
		}

		if (!db_is_safe_index_column($indexes)) {
			return false;
		}

		if (substr($indexes, -1) == ')') {
			$index_name = substr($indexes, 0, strpos($indexes, '('));
			$index_len  = substr($indexes, strpos($indexes, '('));

			return '`' . trim($index_name, ' `') . '`' . $index_len;
		} else {
			return '`' . trim($indexes, ' `') . '`';
		}
	}
}

/**
 * Checks whether a table exists. Used as part of Cacti's lib functionality.
 *
 * @param string $table The name of the table.
 * @param array $data The table creation array as defined by sqltable_to_php.php script.
 * @param bool $log Whether to log error messages, defaults to true.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool The output of the sql query as a single variable.
 */
function db_table_create($table, $data, $log = true, $db_conn = false) {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];

		if (!is_object($db_conn)) {
			return false;
		}
	}

	if (!db_is_safe_identifier($table)) {
		if ($log) {
			cacti_log('ERROR: Table creation rejected an invalid table identifier.', false, 'DB');
		}

		return false;
	}

	if (!db_is_safe_table_definition($data)) {
		if ($log) {
			cacti_log(sprintf("ERROR: Cannot create table '%s': invalid table definition.", $table), false, 'DB');
		}

		return false;
	}

	if (!db_table_exists($table, $log, $db_conn)) {
		$c = 0;
		$sql = 'CREATE TABLE `' . $table . "` (\n";
		foreach ($data['columns'] as $column) {
			if (isset($column['name'])) {
				if ($c > 0) {
					$sql .= ",\n";
				}

				$definition = db_build_column_definition_sql($column, $db_conn, false);

				if ($definition === false) {
					if ($log) {
						cacti_log(sprintf("ERROR: Cannot create table '%s': invalid column definition.", $table), false, 'DB');
					}

					return false;
				}

				$sql .= $definition;
				$c++;
			}
		}

		if (isset($data['primary'])) {
			$primary = db_format_index_create($data['primary']);

			if ($primary === false) {
				return false;
			}

			$sql .= ",\n PRIMARY KEY (" . $primary . ')';
		}

		if (isset($data['keys']) && cacti_sizeof($data['keys'])) {
			foreach ($data['keys'] as $key) {
				if (isset($key['name'])) {
					$columns = db_format_index_create($key['columns']);

					if ($columns === false) {
						return false;
					}

					$sql .= ",\n KEY `" . $key['name'] . '` (' . $columns . ')';
				}
			}
		}

		if (isset($data['unique_keys']) && cacti_sizeof($data['unique_keys'])) {
			foreach ($data['unique_keys'] as $key) {
				if (isset($key['name'])) {
					$columns = db_format_index_create($key['columns']);

					if ($columns === false) {
						return false;
					}

					$sql .= ",\n UNIQUE KEY `" . $key['name'] . '` (' . $columns . ')';
				}
			}
		}

		$sql .= ') ENGINE = ' . $data['type'];

		if (isset($data['comment'])) {
			$sql .= ' COMMENT = ' . db_qstr($data['comment'], $db_conn);
		}

		if (isset($data['row_format']) && strtolower(db_get_global_variable('innodb_file_format', $db_conn)) == 'barracuda') {
			$sql .= ' ROW_FORMAT = ' . $data['row_format'];
		}

		if (db_execute($sql, $log, $db_conn)) {
			if (isset($data['charset'])) {
				db_execute("ALTER TABLE `$table` CHARSET = " . $data['charset'], $log, $db_conn);
			}

			if (isset($data['collate'])) {
				db_execute("ALTER TABLE `$table` COLLATE = " . $data['collate'], $log, $db_conn);
			}

			return true;
		} else {
			return false;
		}
	}

	return true;
}

/**
 * Get the value of a global variable. Used as part of Cacti's lib functionality.
 *
 * @param string $variable The GLOBAL variable to obtain.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return mixed (string) the value of the variable if found.
 */
function db_get_global_variable($variable, $db_conn = false) {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];

		if (!is_object($db_conn)) {
			return false;
		}
	}

	$data = db_fetch_row_prepared('SHOW GLOBAL VARIABLES LIKE ?', array($variable), true, $db_conn);

	if (cacti_sizeof($data)) {
		return $data['Value'];
	} else {
		return false;
	}
}

/**
 * Get the value of a session variable. Used as part of Cacti's lib functionality.
 *
 * @param string $variable The variable to obtain.
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return string The value of the variable if found.
 */
function db_get_session_variable($variable, $db_conn = false) {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];

		if (!is_object($db_conn)) {
			return false;
		}
	}

	$data = db_fetch_row_prepared('SHOW SESSION VARIABLES LIKE ?', array($variable), true, $db_conn);

	if (cacti_sizeof($data)) {
		return $data['Value'];
	} else {
		return false;
	}
}

/**
 * Start a transaction. Used as part of Cacti's lib functionality.
 *
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool If the begin transaction was successful.
 */
function db_begin_transaction($db_conn = false) {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	$db_conn = db_current_connection($db_conn);

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];

		if (!is_object($db_conn)) {
			return false;
		}
	}

	return db_run_transaction($db_conn, 'beginTransaction');
}

/**
 * Commit a transaction. Used as part of Cacti's lib functionality.
 *
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool If the commit transaction was successful.
 */
function db_commit_transaction($db_conn = false) {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	$db_conn = db_current_connection($db_conn);

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];

		if (!is_object($db_conn)) {
			return false;
		}
	}

	/* @@in_transaction is a MariaDB variable. On MySQL the query raises
	 * "Unknown system variable 'in_transaction'", the comparison is false, and
	 * the transaction was left open without ever being committed. PDO tracks
	 * this itself and answers the same question on both engines. */
	if (!$db_conn->inTransaction()) {
		return false;
	}

	return db_run_transaction($db_conn, 'commit');
}

/**
 * Rollback a transaction. Used as part of Cacti's lib functionality.
 *
 * @param bool|resource $db_conn The connection to use or false to use the default.
 *
 * @return bool If the rollback transaction was successful.
 */
function db_rollback_transaction($db_conn = false) {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	$db_conn = db_current_connection($db_conn);

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];

		if (!is_object($db_conn)) {
			return false;
		}
	}

	if (!$db_conn->inTransaction()) {
		return false;
	}

	return db_run_transaction($db_conn, 'rollBack');
}

/**
 * Start or end a transaction, and replace a connection that is lost. Used as part of Cacti's lib
 * functionality.
 *
 * The server has rolled back the transaction of a lost connection. PDO does not see that, and would
 * report an open transaction until the connection is replaced. A commit on a lost connection fails,
 * and only the start of a transaction is tried again on the new one.
 *
 * @param PDO $db_conn The connection of the transaction.
 * @param string $method The PDO method, one of beginTransaction, commit and rollBack.
 *
 * @return bool True when the method was successful.
 */
function db_run_transaction($db_conn, $method) {
	try {
		$result = $db_conn->$method();
	} catch (PDOException $e) {
		if (($e->errorInfo[1] ?? 0) != 2006) {
			throw $e;
		}

		$result = false;
	}

	if ($result || ($db_conn->errorInfo()[1] ?? 0) != 2006) {
		return $result;
	}

	return db_check_reconnect($db_conn) && $method == 'beginTransaction' && $db_conn->beginTransaction();
}

/**
 * Loops through a single dimensional array and converts each item to a string that can be used in
 * the OR portion of an sql query in the following form: column=item1 OR column=item2 OR
 * column=item2 ...
 *
 * @param array $array The array to convert.
 * @param string $sql_column The column to set each item in the array equal to.
 *
 * @return string A string that can be placed in a SQL OR statement.
 */
function array_to_sql_or($array, $sql_column) {
	/* if the last item is null; pop it off */
	if (end($array) === null) {
		array_pop($array);
	}

	if (cacti_sizeof($array)) {
		$sql_or = '(' . $sql_column . ' IN(' . implode(',', array_map('db_qstr', $array)) . '))';

		return $sql_or;
	}
}

/**
 * db_in_clause - build a safe "column IN (...)" predicate from caller-supplied
 * values. Numeric mode keeps only numeric elements and casts them with
 * intval(), so injected text such as '1) UNION SELECT' or 'abc' is dropped
 * rather than coerced to a real id. String mode quotes each element with
 * db_qstr(). An empty list yields "column IN (NULL)" so the predicate matches
 * nothing rather than producing invalid SQL.
 *
 * @param string $sql_column The column to test
 * @param mixed  $values     An array, or a comma-separated string, of values
 * @param bool   $numeric    Treat values as integer ids (default) or strings
 *
 * @return string A parenthesised IN() predicate
 */
function db_in_clause(string $sql_column, mixed $values, bool $numeric = true) : string {
	if (!is_array($values)) {
		$values = ($values === '' || $values === null) ? [] : explode(',', (string) $values);
	}

	$values = array_filter($values, fn ($v) => $v !== '' && $v !== null);

	if ($numeric) {
		// drop non-numeric garbage instead of letting intval() coerce it to 0,
		// which is a meaningful id in the graph_template_id codepaths
		$values = array_filter(array_map('trim', $values), 'is_numeric');
		$list   = array_values(array_unique(array_map('intval', $values)));
	} else {
		$list = array_map('db_qstr', $values);
	}

	if (cacti_sizeof($list) == 0) {
		return '(' . $sql_column . ' IN (NULL))';
	}

	return '(' . $sql_column . ' IN (' . implode(',', $list) . '))';
}

/**
 * db_in_params - build the placeholders and bound values for "column IN (...)"
 *
 * Numeric mode keeps the same values db_in_clause() keeps: numeric elements,
 * cast with intval() and de-duplicated, so 'abc' or '1) OR 1=1' is dropped
 * instead of becoming id 0.  String mode binds each element as given.  Both
 * modes drop '' and null, as db_in_clause() does.
 *
 * An empty list, including one that numeric filtering emptied, returns an
 * empty placeholder string and no parameters.  Check for it and skip the
 * query: "IN ()" is a syntax error, so a caller that forgets fails loudly
 * instead of matching the wrong rows, as "NOT IN (NULL)" would.
 *
 *   [$in, $params] = db_in_params($ids);
 *
 *   if ($in !== '') {
 *       db_execute_prepared("DELETE FROM host WHERE id IN ($in)", $params);
 *   }
 *
 * @param array $values  The values to match
 * @param bool  $numeric Treat values as integer ids (default) or strings
 *
 * @return array [string $placeholders, array $params]
 */
function db_in_params(array $values, bool $numeric = true) : array {
	$values = array_filter($values, fn ($v) => $v !== '' && $v !== null);

	if ($numeric) {
		$values = array_filter(array_map('trim', $values), 'is_numeric');
		$values = array_unique(array_map('intval', $values));
	}

	$values = array_values($values);

	return [implode(', ', array_fill(0, cacti_sizeof($values), '?')), $values];
}

/**
 * db_insert_batch - write rows with prepared multi-row INSERT or REPLACE
 *   statements of at most $chunk rows each
 *
 * Each row is a list of values in $columns order, or an array keyed by the
 * column names.  Values are always bound.  The table, optionally qualified by
 * a database, and every column must pass db_format_qualified_identifier() and
 * db_is_safe_identifier().  The whole input is validated before anything is
 * written, and invalid input returns false without a query.
 *
 * Each statement is sent as one packet, so keep $chunk times the row size
 * well under max_allowed_packet.
 *
 * Each chunk is its own statement.  When one fails the batch stops and the
 * earlier chunks stay written; call this inside db_begin_transaction() when the
 * batch must be all or nothing.
 *
 * $update_columns adds ON DUPLICATE KEY UPDATE `col` = VALUES(`col`) for each
 * listed column, which must be one of $columns.  It cannot be combined with
 * $replace.
 *
 * As with db_execute(), the result is true or false, and db_affected_rows()
 * then returns the rows affected by every chunk that ran.  MySQL counts a
 * REPLACE or ON DUPLICATE KEY UPDATE that changed an existing row as 2.
 *
 * @param string $table          The table, optionally as database.table
 * @param array  $columns        The column names
 * @param array  $rows           The rows to write
 * @param int    $chunk          The most rows per statement
 * @param bool   $replace        Use REPLACE instead of INSERT
 * @param array  $update_columns Columns to update when the row's key exists
 * @param bool   $log            Whether to log error messages, defaults to true
 * @param mixed  $db_conn        The connection to use or false for the default
 *
 * @return bool true on success, false on invalid input or a failed statement
 */
function db_insert_batch(string $table, array $columns, array $rows, int $chunk = 200, bool $replace = false, array $update_columns = [], bool $log = true, mixed $db_conn = false) : bool {
	global $database_sessions, $database_default, $database_hostname, $database_port, $database_last_error, $affected_rows;

	$error     = '';
	$table_sql = db_format_qualified_identifier($table);
	$columns   = array_values($columns);
	$width     = cacti_sizeof($columns);

	if ($table_sql === false) {
		$error = 'invalid table name';
	} elseif (!$width || cacti_sizeof(array_filter($columns, fn ($column) => !db_is_safe_identifier($column)))) {
		$error = 'the column list is empty or has an invalid name';
	} elseif (cacti_sizeof(array_unique($columns)) != $width) {
		$error = 'the column list repeats a column';
	} elseif ($chunk < 1) {
		$error = 'the chunk size must be at least 1';
	} elseif ($replace && cacti_sizeof($update_columns)) {
		$error = 'REPLACE cannot be combined with update columns';
	} elseif (cacti_sizeof(array_diff($update_columns, $columns))) {
		$error = 'an update column is not in the column list';
	}

	$values = [];

	foreach ($rows as $row) {
		if ($error != '') {
			break;
		}

		if (cacti_sizeof($row) != $width) {
			$error = 'a row does not have one value per column';

			break;
		}

		if (!array_is_list($row)) {
			$keyed = [];

			foreach ($columns as $column) {
				if (!array_key_exists($column, $row)) {
					$error = 'a keyed row does not match the column list';

					break 2;
				}

				$keyed[] = $row[$column];
			}

			$row = $keyed;
		}

		foreach ($row as $value) {
			if ($value !== null && !is_scalar($value)) {
				$error = 'a value is not a scalar or null';

				break 2;
			}
		}

		$values[] = $row;
	}

	if ($error == '' && !is_object($db_conn)) {
		if (isset($database_sessions["$database_hostname:$database_port:$database_default"])) {
			$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];
		}

		if (!is_object($db_conn)) {
			$error = 'no connection found';
		}
	}

	if ($error != '') {
		$database_last_error = 'DB Insert Batch Failed!, Error: ' . $error;

		if ($log) {
			cacti_log('ERROR: ' . $database_last_error . ', Table: ' . $table, false, 'DBCALL');
		}

		return false;
	}

	$row_sql   = '(' . implode(', ', array_fill(0, $width, '?')) . ')';
	$prefix    = ($replace ? 'REPLACE' : 'INSERT') . " INTO $table_sql (`" . implode('`, `', $columns) . '`) VALUES ';
	$suffix    = '';
	$total     = 0;
	$result    = true;

	if (cacti_sizeof($update_columns)) {
		$updates = [];

		foreach ($update_columns as $column) {
			$updates[] = "`$column` = VALUES(`$column`)";
		}

		$suffix = ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates);
	}

	// $chunk was checked above; max() carries that to static analysis.
	foreach (array_chunk($values, max(1, $chunk)) as $batch) {
		$sql = $prefix . implode(', ', array_fill(0, cacti_sizeof($batch), $row_sql)) . $suffix;

		if (db_execute_prepared($sql, array_merge(...$batch), $log, $db_conn, 'Insert Batch') === false) {
			$result = false;

			break;
		}

		$db_conn = db_current_connection($db_conn);
		$total += $affected_rows[cacti_object_hash($db_conn)];
	}

	$affected_rows[cacti_object_hash($db_conn)] = $total;

	return $result;
}

/**
 * Replaces the data contained in a particular row. Used as part of Cacti's lib functionality.
 *
 * @param string $table_name The name of the table to make the replacement in.
 * @param array $array_items An array containing each column -> value mapping in the row.
 * @param string $keyCols A string or array of primary keys.
 * @param mixed $db_conn Db connection object of false.
 *
 * @return int The auto increment id column (if applicable).
 */
function db_replace($table_name, $array_items, $keyCols, $db_conn = false) {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];
	}

	$log_items = $array_items;
	$redact_fields = array(
		'snmp_community', 'snmp_password', 'snmp_priv_passphrase',
		'snmp_auth_passphrase', 'password', 'proxy_password',
		'rsa_private_key', 'secret', 'auth_key', 'priv_key'
	);
	foreach ($redact_fields as $field) {
		if (isset($log_items[$field])) {
			$log_items[$field] = '********';
		}
	}

	cacti_log("DEVEL: SQL Replace on table '$table_name': '" . serialize($log_items) . "'", false, 'DBCALL', POLLER_VERBOSITY_DEVDBG);

	return _db_replace($db_conn, $table_name, $array_items, $keyCols);
}

/**
 * _db_replace - Internal function used as a part of the db_replace public function
 *
 * @param  (resource)     The database connection to use
 * @param  (string)       The table name to use
 * @param  (array)        An array of field values
 * @param  (string|array) A string of a key column or an array of key columns
 *
 * @return (bool|int) Either the insert id of the replace of false on error
 */
/**
 * Sanitize a column name for safe SQL interpolation. Strips backticks and any character that is
 * not alphanumeric or underscore. Used as part of Cacti's lib functionality.
 *
 * @param string $col Raw column name.
 *
 * @return string Safe column name.
 */
function cacti_safe_column_name($col) {
	return preg_replace('/[^a-zA-Z0-9_]/', '', $col);
}

/**
 * Internal function used as a part of the db_replace public function.
 *
 * @param mixed $db_conn The database connection to use.
 * @param string $table The table name to use.
 * @param array $fieldArray An array of field values.
 * @param mixed $keyCols A string of a key column or an array of key columns.
 *
 * @return mixed Either the insert id of the replace of false on error.
 */
function _db_replace($db_conn, $table, $fieldArray, $keyCols) {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];

		if (!is_object($db_conn)) {
			return false;
		}
	}

	$table_identifier = db_format_qualified_identifier($table);

	if ($table_identifier === false) {
		cacti_log('ERROR: SQL Save refused a table name that is not an identifier', false, 'DBCALL');

		return false;
	}

	if (!is_array($keyCols)) {
		$keyCols = array($keyCols);
	}

	$sql  = "INSERT INTO $table_identifier (";
	$sql2 = '';
	$sql3 = '';

	$first  = true;
	$first3 = true;
	foreach($fieldArray as $k => $v) {
		if (!$first) {
			$sql  .= ', ';
			$sql2 .= ', ';
		}

		$k = cacti_safe_column_name($k);

		$sql   .= "`$k`";
		$sql2  .= $v;
		$first  = false;

		if (in_array($k, $keyCols, true)) {
			continue;
		} // skip UPDATE if is key

		if (!$first3) {
			$sql3 .= ', ';
		}

		$sql3 .= "`$k`=VALUES(`$k`)";

		$first3 = false;
	}

	$sql .= ") VALUES ($sql2)" . ($sql3 != '' ? " ON DUPLICATE KEY UPDATE $sql3" : '');

	$return_code = db_execute($sql, true, $db_conn);

	if (!$return_code) {
		$col_names = implode(', ', array_keys($fieldArray));
		cacti_log("ERROR: SQL Save Failed for Table '$table'.  Columns: '$col_names'", false, 'DBCALL');

		return false;
	}

	return db_fetch_insert_id($db_conn);
}

/**
 * Report whether a SHOW COLUMNS type is numeric. Used as part of Cacti's lib functionality.
 *
 * Only the base type is compared, so an enum or set whose value list holds a
 * word such as 'double' or 'int' is not mistaken for a numeric column.
 *
 * @param string $type The column type, for example "int(10) unsigned" or "enum('normal','double')".
 *
 * @return bool True for integer, fixed-point and floating-point columns.
 */
function db_column_type_is_numeric($type) {
	$base = strtolower(strtok(trim((string) $type), '( '));

	return in_array($base, array(
		'tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint',
		'decimal', 'dec', 'numeric', 'fixed', 'float', 'double', 'real',
	), true);
}

/**
 * Saves data to an sql table. Used as part of Cacti's lib functionality.
 *
 * @param array $array_items An array containing each column -> value mapping in the row.
 * @param string $table_name The name of the table to make the replacement in.
 * @param string|array $key_cols The primary key(s) for the table.
 * @param bool $autoinc Use autoinc if available.
 * @param mixed $db_conn Database connection to use.
 *
 * @return bool|int The auto increment id column (if applicable).
 */
function sql_save($array_items, $table_name, $key_cols = 'id', $autoinc = true, $db_conn = false) {
	global $database_sessions, $database_default, $database_hostname, $database_port, $database_last_error;

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];
	}

	$log = true;
	if (!db_table_exists($table_name, $log, $db_conn)) {
		$error_message = "SQL Save on table '$table_name': Table does not exist, unable to save!";
		raise_message('sql_save_table', $error_message, MESSAGE_LEVEL_ERROR);
		cacti_log('ERROR: ' . $error_message, false, 'DBCALL');
		cacti_debug_backtrace('SQL', false, true, 0, 1);
		return false;
	}

	$cols = db_get_table_column_types($table_name, $db_conn);

	$safe_log_items = function_exists('cacti_redact_sensitive') ? cacti_redact_sensitive($array_items) : $array_items;
	cacti_log("DEVEL: SQL Save on table '$table_name': '" . serialize($safe_log_items) . "'", false, 'DBCALL', POLLER_VERBOSITY_DEVDBG);

	foreach ($array_items as $key => $value) {
		if (!isset($cols[$key])) {
			$error_message = "SQL Save on table '$table_name': Column '$key' does not exist, unable to save!";
			raise_message('sql_save_key', $error_message, MESSAGE_LEVEL_ERROR);
			cacti_log('ERROR: ' . $error_message, false, 'DBCALL');
			cacti_debug_backtrace('SQL', false, true, 0, 1);
			return false;
		}

		if (db_column_type_is_numeric($cols[$key]['type'])) {
			if ($value == '') {
				if ($cols[$key]['null'] == 'YES') {
					// TODO: We should make 'NULL', but there are issues that need to be addressed first
					$array_items[$key] = 0;
				} elseif (strpos($cols[$key]['extra'], 'auto_increment') !== false) {
					$array_items[$key] = 0;
				} elseif ($cols[$key]['default'] == '') {
					// TODO: We should make 'NULL', but there are issues that need to be addressed first
					$array_items[$key] = 0;
				} else {
					$array_items[$key] = $cols[$key]['default'];
				}
			} elseif (empty($value)) {
				$array_items[$key] = 0;
			} elseif (is_numeric($value)) {
				$array_items[$key] = $value;
			} else {
				cacti_log('ERROR: Column: ' . $key . ' contains an invalid value: ' . $value, false, 'DBCALL');
				$array_items[$key] = 0;
			}
		} else {
			$array_items[$key] = db_qstr($value);
		}
	}

	$replace_result = _db_replace($db_conn, $table_name, $array_items, $key_cols);

	if ($replace_result === false) {
		return false;
	}

	/* get the last AUTO_ID and return it */
	if (!$replace_result || db_fetch_insert_id($db_conn) == '0') {
		if (!is_array($key_cols)) {
			if (isset($array_items[$key_cols])) {
				return str_replace('"', '', $array_items[$key_cols]);
			}
		}

		return false;
	} else {
		return $replace_result;
	}
}

/**
 * Quote a string using the PDO function and also enclose the remainder of the string in single
 * quotes. Used as part of Cacti's lib functionality.
 *
 * @param string $s The SQL to be escaped.
 * @param bool|resource $db_conn The database connection or false if to use the default.
 *
 * @return string The escaped SQL string.
 */
function db_qstr($s, $db_conn = false) {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];
	}

	if (is_null($s)) {
		return 'NULL';
	}

	if (is_object($db_conn)) {
		return $db_conn->quote($s);
	}

	cacti_log('WARNING: db_qstr() called without a valid database connection. Escaping may be unsafe.', false, 'DBCALL');

	$s = str_replace(array('\\', "\0", "\n", "\r", "'", '"', "\x1a"), array('\\\\', '\\0', '\\n', '\\r', "\\'", '\\"', '\\Z'), $s);

	return  "'" . $s . "'";
}

/**
 * Safely quote a value for use in a RLIKE/REGEXP clause. Caps the length and strips alternation
 * and bounded-repeat metacharacters to limit catastrophic backtracking on attacker-supplied
 * filter input. Normal regex features (anchors, character classes, simple quantifiers) remain
 * available. Used as part of Cacti's lib functionality.
 *
 * @param string $s The regex pattern value to quote.
 * @param mixed $db_conn An optional database connection object.
 *
 * @return string The safe 'RLIKE <quoted>' SQL fragment.
 */
function db_qstr_rlike($s, $db_conn = false) {
	$s = (string) $s;

	if (strlen($s) > 255) {
		$s = substr($s, 0, 255);
	}

	$s = str_replace(array("\0", '|', '{', '}'), '', $s);

	return 'RLIKE ' . db_qstr($s, $db_conn);
}

/**
 * db_like_escape - escape the LIKE wildcard characters in a value so it matches
 *   literally instead of as a pattern.
 *
 *   Pass the result to a bound parameter (LIKE ?), not db_qstr(): the backslash
 *   escapes are meant for MySQL's LIKE, which reads '\%' / '\_' as the literal
 *   characters. db_qstr() would double-escape the backslashes. Wrap with the
 *   surrounding '%' wildcards after escaping, e.g. '%' . db_like_escape($v) . '%'.
 *
 * @param mixed $value The value to neutralise for a LIKE clause
 *
 * @return string The value with '\', '%' and '_' escaped for LIKE
 */
function db_like_escape(mixed $value) : string {
	return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string) $value);
}

/**
 * Strip control characters from SQL command. Used as part of Cacti's lib functionality.
 *
 * @param string $sql The SQL command to loose it's control chars.
 *
 * @return string The SQL command.
 */
function db_strip_control_chars($sql) {
	return trim(clean_up_lines($sql), ';');
}

/**
 * Get the attributes for a column or columns. Used as part of Cacti's lib functionality.
 *
 * @param string $table The name of the table.
 * @param string $columns A comma separated list of columns.
 *
 * @return array|bool An array of column attributes on success or false if failed.
 */
function db_get_column_attributes($table, $columns) {
	if (empty($columns) || empty($table)) {
		return false;
	}

	if (!is_array($columns)) {
		$columns = explode(',', $columns);
	}

	$sql = 'SELECT * FROM information_schema.columns
		WHERE table_schema = SCHEMA()
		AND table_name = ?
		AND column_name IN (';

	$column_names = array();
	foreach ($columns as $column) {
		if (!empty($column)) {
			$sql .= (cacti_sizeof($column_names) ? ',' : '') . '?';
			$column_names[] = $column;
		}
	}
	$sql .= ')';

	$params = array_merge(array($table), $column_names);

	return db_fetch_assoc_prepared($sql, $params);
}

/**
 * Get the length of a array of columns in a table. Used as part of Cacti's lib functionality.
 *
 * @param string $table The name of the table.
 * @param array $columns An array of column names.
 *
 * @return array|bool An array of column lengths on success or false if failed.
 */
function db_get_columns_length($table, $columns) {
	$column_data = db_get_column_attributes($table, $columns);

	if (!empty($column_data)) {
		return array_rekey($column_data, 'COLUMN_NAME', 'CHARACTER_MAXIMUM_LENGTH');
	}

	return false;
}

/**
 * Get the length of a column in a table. Used as part of Cacti's lib functionality.
 *
 * @param string $table The name of the table.
 * @param string $column The name of the table column.
 *
 * @return int|bool The length on success or false if failed.
 */
function db_get_column_length($table, $column) {
	$column_data = db_get_columns_length($table, $column);

	if (!empty($column_data) && isset($column_data[$column])) {
		return $column_data[$column];
	}

	return false;
}

/**
 * Get the length of the password column in the user_auth table and adjust if the password length
 * to 80 chars. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function db_check_password_length() {
	$len = db_get_column_length('user_auth', 'password');

	if ($len === false) {
		die(__('Failed to determine password field length, can not continue as may corrupt password'));
	} elseif ($len < 80) {
		/* Ensure that the password length is increased before we start updating it */
		db_execute("ALTER TABLE user_auth MODIFY COLUMN password varchar(256) NOT NULL default ''");

		$len = db_get_column_length('user_auth','password');
		if ($len < 80) {
			die(__('Failed to alter password field length, can not continue as may corrupt password'));
		}
	}
}

/**
 * Log the database call SQL to the systems tmpdir. Used as part of Cacti's lib functionality.
 *
 * @param string $line The SQL data to be executed.
 * @param bool $force Not used.
 *
 * @return string The last database error if any.
 */
function db_echo_sql($line, $force = false) {
	global $config;

	file_put_contents(sys_get_temp_dir() . '/cacti-sql.log', get_debug_prefix() . $line, FILE_APPEND);
}

/**
 * Return the last error from the database. Used as part of Cacti's lib functionality.
 *
 * @return string The last database error if any.
 */
function db_error() {
	global $database_last_error;

	return $database_last_error;
}

/**
 * Get the database name of the current database or return the default database name. Used as part
 * of Cacti's lib functionality.
 *
 * @param bool|resource $db_conn The connection name or false if one is not passed.
 *
 * @return string Either current db name or default database if no connection/name.
 */
function db_get_default_database($db_conn = false) {
	global $database_default;

	$database = db_fetch_cell('SELECT DATABASE()', '', true, $db_conn);
	if (empty($database)) {
		$database = $database_default;
	}

	return $database;
}

/**
 * Alias for db_switch_remote_to_main() Switches the local database connection to the main server
 * This is required for CLI script that wish to talk to the main database server since by default
 * they are connected to the local database server. Used as part of Cacti's lib functionality.
 *
 * @return void The status of the switch.
 */
function db_force_remote_cnn() {
	return db_switch_remote_to_main();
}

/**
 * Force the local connection to the main database connection This function needs to be used with
 * caution. It is for switching a database connection from the remote connection or the main Cacti
 * poller back to the local connection for all db* calls that do not require the connection to be
 * passed. It's to be used by CLI script, that by default connect to the local database, back and
 * forth to the remote or main database server.
 *
 * @return bool If the switch was successful.
 */
function db_switch_remote_to_main() {
    global $config, $database_sessions, $database_hostname, $database_port, $database_default;
    global $remote_db_cnn_id, $local_db_cnn_id;

    if ($config['poller_id'] > 1) {
        $database_sessions["$database_hostname:$database_port:$database_default"] = is_object($remote_db_cnn_id) ? db_current_connection($remote_db_cnn_id) : $remote_db_cnn_id;

        return true;
    }

    return false;
}

/**
 * Force the main cacti connection to the local poller This function needs to be used with
 * caution. It is for switching a database connection from the remote connection or the main Cacti
 * poller back to the local connection for all db* calls that do not require the connection to be
 * passed. It's to be used by CLI script, that by default connect to the local database, back and
 * forth to the remote or main database server.
 *
 * @return bool If the switch was successful.
 */
function db_switch_main_to_local() {
    global $config, $database_sessions, $database_hostname, $database_port, $database_default;
    global $remote_db_cnn_id, $local_db_cnn_id;

    if ($config['poller_id'] > 1) {
        $database_sessions["$database_hostname:$database_port:$database_default"] = is_object($local_db_cnn_id) ? db_current_connection($local_db_cnn_id) : $local_db_cnn_id;

        return true;
    }

    return false;
}

/**
 * Dump data into a file by mysqldump, minimize password be caught. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $database Default $database_default.
 * @param string $tables Default all tables.
 * @param array $credentials Array($name => value, ...) for user, password, host, port, ssl ...
 * @param string|bool $output_file Dump file name, default /tmp/cacti.dump.sql.
 * @param string $options Option strings for mysqldump, if --defaults-extra-file set, dump the
 *   data directly.
 *
 * @return int Return status of the executed command.
 */
function db_dump_data($database = '', $tables = '', $credentials = array(), $output_file = false, $options = '--extended-insert=FALSE') {
	global $database_default, $database_username, $database_password;

	$database    = ($database == '') ? $database_default : $database;
	$output_file = ($output_file === false) ? '/tmp/cacti.dump.sql' : $output_file;

	/* Extract username and password from credentials array or globals */
	$username = isset($credentials['user']) ? $credentials['user'] : $database_username;
	$password = isset($credentials['password']) ? $credentials['password'] : $database_password;

	/* Use mariadb-dump if available to avoid deprecation warnings on MariaDB */
	$dump_binary = 'mysqldump';
	if (file_exists('/usr/bin/mariadb-dump') || file_exists('/usr/local/bin/mariadb-dump')) {
		$dump_binary = 'mariadb-dump';
	}

	$command = array(
		$dump_binary,
		$options,
		'-u',
		$username,
		$database
	);

	/* Safely parse and append table names */
	$table_arr = is_array($tables) ? $tables : explode(' ', trim($tables));

	foreach ($table_arr as $table) {
		if (trim($table) != '') {
			$command[] = trim($table);
		}
	}

	$env = array(
		'MYSQL_PWD' => $password
	);

	$descriptors = array(
		1 => array('file', $output_file, 'w'),
		2 => array('pipe', 'w')
	);

	/* Construct safe shell arguments using cacti_escapeshellarg */
	$cmd_string = '';

	foreach ($command as $arg) {
		$cmd_string .= cacti_escapeshellarg($arg) . ' ';
	}

	$process = proc_open(trim($cmd_string), $descriptors, $pipes, null, $env);

	if (!is_resource($process)) {
		cacti_log("ERROR: Failed to initialize mysqldump process for database '$database'", false, 'DBCALL');

		return 1;
	}

	fclose($pipes[2]);
	$retval = proc_close($process);

	if ($retval !== 0) {
		cacti_log("ERROR: mysqldump failed with exit code $retval for database '$database'", false, 'DBCALL');
	}

	return $retval;
}

/**
 * Fetch a single row by its integer primary key. Sanitizes the table name, column list, and ID
 * column to prevent injection. Returns false when the ID is non-positive or no row is found. Used
 * as part of Cacti's lib functionality.
 *
 * @param string $table Table name (alphanumeric + underscore only).
 * @param int $id The row ID to look up.
 * @param string|array $columns Column(s) to select ('*' for all).
 * @param string $id_column Name of the primary key column.
 * @param mixed $db_conn Optional database connection.
 *
 * @return array|false The row as an associative array, or false.
 */
function cacti_fetch_by_id($table, $id, $columns = '*', $id_column = 'id', $db_conn = false) {
	$id = intval($id);

	if ($id <= 0) {
		return false;
	}

	$safe_table  = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
	$safe_id_col = preg_replace('/[^a-zA-Z0-9_]/', '', $id_column);

	if (is_array($columns)) {
		$safe_cols = implode(', ', array_map(function($c) {
			return '`' . preg_replace('/[^a-zA-Z0-9_]/', '', $c) . '`';
		}, $columns));
	} else {
		$safe_cols = $columns === '*' ? '*' : '`' . preg_replace('/[^a-zA-Z0-9_]/', '', $columns) . '`';
	}

	$row = db_fetch_row_prepared(
		"SELECT $safe_cols FROM `$safe_table` WHERE `$safe_id_col` = ?",
		array($id),
		true,
		$db_conn
	);

	if (!cacti_sizeof($row)) {
		return false;
	}

	return $row;
}
