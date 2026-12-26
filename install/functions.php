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
 * Handles the prime default settings. Used as part of Cacti's install functionality.
 *
 * @return void No value is returned.
 */
function prime_default_settings() : bool {
	global $settings;

	if (!is_array($settings)) {
		return false;
	}

	if (!isset($_SESSION['settings_primed'])) {
		foreach ($settings as $tab_array) {
			if (cacti_sizeof($tab_array)) {
				foreach($tab_array as $setting => $attributes) {
					if (isset($attributes['default'])) {
						$current = db_fetch_cell_prepared('SELECT value
							FROM settings
							WHERE name = ?',
							array($setting));

						if ($current == '' || $current == null) {
							if (!db_execute_prepared('INSERT IGNORE INTO settings
								(name, value) VALUES (?, ?)',
								array($setting, $attributes['default']))) {
								return false;
							}
						}
					} elseif (isset($attributes['items'])) {
						foreach($attributes['items'] as $isetting => $iattributes) {
							if (isset($iattributes['default'])) {
								$current = db_fetch_cell_prepared('SELECT value
									FROM settings
									WHERE name = ?',
									array($isetting));

								if ($current == '' || $current == null) {
									if (!db_execute_prepared('INSERT IGNORE INTO settings
										(name, value)
										VALUES (?, ?)',
										array($isetting, $iattributes['default']))) {
										return false;
									}
								}
							}
						}
					}
				}
			}
		}
	}

	$_SESSION['settings_primed'] = true;

	return true;
}

/**
 * Handles the install create CSRF secret. Used as part of Cacti's install functionality.
 *
 * @param string $file The file.
 *
 * @return bool True on success, false otherwise.
 */
function install_create_csrf_secret($file) {
	return csrf_write_secret_atomic($file, csrf_generate_secret());
}

/**
 * Handles the install test local database connection. Used as part of Cacti's install
 * functionality.
 *
 * @return string|false The resulting string.
 */
function install_test_local_database_connection() {
	global $database_type, $database_hostname, $database_username, $database_password, $database_default, $database_type, $database_port, $database_retries, $database_ssl, $database_ssl_key, $database_ssl_cert, $database_ssl_ca;

	if (!isset($database_ssl))      $database_ssl      = false;
	if (!isset($database_ssl_key))  $database_ssl_key  = false;
	if (!isset($database_ssl_cert)) $database_ssl_cert = false;
	if (!isset($database_ssl_ca))   $database_ssl_ca   = false;

	$connection = db_connect_real(
		$database_hostname,
		$database_username,
		$database_password,
		$database_default,
		$database_type,
		$database_port,
		$database_retries,
		$database_ssl,
		$database_ssl_key,
		$database_ssl_cert,
		$database_ssl_ca
	);

	if (is_object($connection)) {
		db_close($connection);
		return json_encode(array('status' => 'true'));
	} else {
		return json_encode(array('status' => 'false'));
	}
}

/**
 * Handles the install test remote database connection. Used as part of Cacti's install
 * functionality.
 *
 * @return string The resulting string.
 */
function install_test_remote_database_connection() {
	global $rdatabase_type, $rdatabase_hostname, $rdatabase_username, $rdatabase_password, $rdatabase_default, $rdatabase_type, $rdatabase_port, $rdatabase_retries, $rdatabase_ssl, $rdatabase_ssl_key, $rdatabase_ssl_cert, $rdatabase_ssl_ca;

	if (!isset($rdatabase_ssl))      $rdatabase_ssl      = false;
	if (!isset($rdatabase_ssl_key))  $rdatabase_ssl_key  = false;
	if (!isset($rdatabase_ssl_cert)) $rdatabase_ssl_cert = false;
	if (!isset($rdatabase_ssl_ca))   $rdatabase_ssl_ca   = false;

	$connection = db_connect_real(
		$rdatabase_hostname,
		$rdatabase_username,
		$rdatabase_password,
		$rdatabase_default,
		$rdatabase_type,
		$rdatabase_port,
		$rdatabase_retries,
		$rdatabase_ssl,
		$rdatabase_ssl_key,
		$rdatabase_ssl_cert,
		$rdatabase_ssl_ca
	);

	if (is_object($connection)) {
		db_close($connection);
		return json_encode(array('status' => 'true'));
	} else {
		return json_encode(array('status' => 'false'));
	}
}

/**
 * Handles the install test temporary table. Used as part of Cacti's install functionality.
 *
 * @return bool True on success, false otherwise.
 */
function install_test_temporary_table() {
	$table = 'test_temp_' . rand();

	if (!db_execute('CREATE TEMPORARY TABLE ' . $table . ' (`cacti` char(20) NOT NULL DEFAULT "", PRIMARY KEY (`cacti`)) ENGINE=InnoDB')) {
		return false;
	} else {
		if (!db_execute('DROP TABLE ' . $table)) {
			return false;
		}
	}

	return true;
}

/**
 * Handles the DB install execute. Used as part of Cacti's install functionality.
 *
 * @param string $sql The SQL.
 * @param array $params The params.
 * @param bool $log The log.
 *
 * @return int The resulting integer value.
 */
function db_install_execute($sql, $params = array(), $log = true) {
	$status = (db_execute_prepared($sql, $params, $log && empty($params), redact: true) ? DB_STATUS_SUCCESS : DB_STATUS_ERROR);

	if ($log) {
		db_install_add_cache($status, $sql, $params);
	}

	return $status;
}

/**
 * Provides database fetch functions during install. Used as part of Cacti's install
 * functionality.
 *
 * @param string $func The func.
 * @param string $sql The SQL.
 * @param array $params The params.
 * @param boolean $log The log.
 *
 * @return array Array.
 */
function db_install_fetch_function($func, $sql, $params = array(), $log = true) {
	global $database_last_error;

	$database_last_error = false;
	$data = false;
	if (!is_callable($func) || !function_exists($func)) {
		$status = DB_STATUS_ERROR;
	}

	if ($func == 'db_fetch_cell_prepared') {
		$data = $func($sql, $params, '', $log);
	} else {
		$data = $func($sql, $params, $log);
	}
	$status = ($database_last_error ? DB_STATUS_ERROR : DB_STATUS_SUCCESS);

	if ($log || $status == DB_STATUS_ERROR) {
		db_install_add_cache($status, $sql, $params);
	}

	return array('status' => $status, 'data' => $data);
}

/**
 * Handles the DB install fetch assoc. Used as part of Cacti's install functionality.
 *
 * @param string $sql The SQL.
 * @param array $params The params.
 * @param bool $log The log.
 *
 * @return array An array of results.
 */
function db_install_fetch_assoc($sql, $params = array(), $log = true) {
	return db_install_fetch_function('db_fetch_assoc_prepared', $sql, $params, $log);
}

/**
 * Handles the DB install fetch cell. Used as part of Cacti's install functionality.
 *
 * @param string $sql The SQL.
 * @param array $params The params.
 * @param bool $log The log.
 *
 * @return array An array of results.
 */
function db_install_fetch_cell($sql, $params = array(), $log = true) {
	return db_install_fetch_function('db_fetch_cell_prepared', $sql, $params, $log);
}

/**
 * Handles the DB install fetch row. Used as part of Cacti's install functionality.
 *
 * @param string $sql The SQL.
 * @param array $params The params.
 * @param bool $log The log.
 *
 * @return array An array of results.
 */
function db_install_fetch_row($sql, $params = array(), $log = true) {
	return db_install_fetch_function('db_fetch_row_prepared', $sql, $params, $log);
}

/**
 * Handles the DB install add column. Used as part of Cacti's install functionality.
 *
 * @param string $table The table.
 * @param array $column The column.
 * @param bool $ignore The ignore.
 *
 * @return int The resulting integer value.
 */
function db_install_add_column($table, $column, $ignore = true) {
	// Example: db_install_add_column ('plugin_config', array('name' => 'test' . rand(1, 200), 'type' => 'varchar (255)', 'NULL' => false));
	global $database_last_error;
	$status = DB_STATUS_SKIPPED;

	$sql = 'ALTER TABLE `' . $table . '` ADD `' . $column['name'] . '`';

	if (!db_table_exists($table)) {
		$database_last_error = 'Table \'' . $table . '\' missing, cannot add column \'' . $column['name'] . '\'';
		$status = DB_STATUS_WARNING;
	} elseif (!db_column_exists($table, $column['name'], false)) {
		$status = db_add_column($table, $column, false) ? DB_STATUS_SUCCESS : DB_STATUS_ERROR;
	} elseif (!$ignore) {
		$status = DB_STATUS_SKIPPED;
	} else {
		$status = DB_STATUS_SUCCESS;
	}

	db_install_add_cache($status, $sql);
	return $status;
}

/**
 * Handles the DB install add key. Used as part of Cacti's install functionality.
 *
 * @param string $table The table.
 * @param string $type The type.
 * @param string $key The key.
 * @param mixed $columns The columns.
 * @param string $using The using.
 *
 * @return int The resulting integer value.
 */
function db_install_add_key($table, $type, $key, $columns, $using = '') {
	if (!is_array($columns)) {
		$columns = array($columns);
	}

	$type = strtoupper($type);
	if ($type == 'KEY' && $key == 'PRIMARY') {
		$sql = 'ALTER TABLE `' . $table . '` ADD ' . $key . ' ' . $type . '(' . implode(',', $columns) . ')';
	} else {
		$sql = 'ALTER TABLE `' . $table . '` ADD ' . $type . ' ' . $key . '(' . implode(',', $columns) . ')';
	}

	if (!empty($using)) {
		$sql .= ' USING ' . $using;
	}

	$status = DB_STATUS_SKIPPED;
	if (db_index_matches($table, $key, $columns, false) !== 0) {
		if (db_index_exists($table, $key)) {
			$status = db_install_drop_key($table, $type, $key);
		}

		if ($status != DB_STATUS_ERROR) {
			$status = db_install_execute($sql);
		}
	}

	db_install_add_cache($status, $sql);
	return $status;
}

/**
 * Handles the DB install drop key. Used as part of Cacti's install functionality.
 *
 * @param string $table The table.
 * @param string $type The type.
 * @param string $key The key.
 *
 * @return int The resulting integer value.
 */
function db_install_drop_key($table, $type, $key) {
	$type = strtoupper(str_ireplace('UNIQUE ', '', $type));
	if ($type == 'KEY' && $key == 'PRIMARY') {
		$sql = "ALTER TABLE $table DROP $key $type;";
	} else {
		$sql = "ALTER TABLE $table DROP $type $key";
	}

	$status = DB_STATUS_SKIPPED;
	if (db_index_exists($table, $key, false)) {
		$status = db_install_execute($sql);
	}

	db_install_add_cache($status, $sql);
	return $status;
}

/**
 * Handles the DB install drop table. Used as part of Cacti's install functionality.
 *
 * @param string $table The table.
 *
 * @return int The resulting integer value.
 */
function db_install_drop_table($table) {
	$sql = 'DROP TABLE `' . $table . '`';

	$status = DB_STATUS_SKIPPED;
	if (db_table_exists($table, false)) {
		$status = db_install_execute($sql, array(), false) ? DB_STATUS_SUCCESS : DB_STATUS_ERROR;
	}

	db_install_add_cache($status, $sql);
	return $status;
}

/**
 * Handles the DB install rename table. Used as part of Cacti's install functionality.
 *
 * @param string $table The table.
 * @param string $newname The newname.
 *
 * @return int The resulting integer value.
 */
function db_install_rename_table($table, $newname) {
	$sql = 'RENAME TABLE `' . $table . '` TO `' . $newname . '`';

	$status = DB_STATUS_SKIPPED;
	if (db_table_exists($table, false) && !db_table_exists($newname, false)) {
		$status = db_install_execute($sql, array(), false) ? DB_STATUS_SUCCESS : DB_STATUS_ERROR;
	}

	db_install_add_cache($status, $sql);
	return $status;
}

/**
 * Handles the DB install drop column. Used as part of Cacti's install functionality.
 *
 * @param string $table The table.
 * @param string $column The column.
 *
 * @return int The resulting integer value.
 */
function db_install_drop_column($table, $column) {
	$sql = 'ALTER TABLE `' . $table . '` DROP `' . $column . '`';

	$status = DB_STATUS_SKIPPED;
	if (db_column_exists($table, $column, false)) {
		$status = db_remove_column($table, $column) ? DB_STATUS_SUCCESS : DB_STATUS_ERROR;
	}

	db_install_add_cache($status, $sql);
	return $status;
}

/**
 * Handles the DB install add cache. Used as part of Cacti's install functionality.
 *
 * @param int $status The status.
 * @param string $sql The SQL.
 * @param mixed $params The params.
 *
 * @return void No value is returned.
 */
function db_install_add_cache($status, $sql, $params = NULL) {
	global $cacti_upgrade_version, $database_last_error, $database_upgrade_status;

	set_config_option('install_updated', microtime(true));

	$status_char = '?';
	$status_array = array(
		DB_STATUS_SKIPPED => '-',
		DB_STATUS_SUCCESS => '+',
		DB_STATUS_WARNING => '!',
		DB_STATUS_ERROR   => 'x',
	);

	if (array_key_exists($status, $status_array)) {
		$status_char = $status_array[$status];
	}

	echo $status_char;
	if (!isset($database_upgrade_status)) {
		$database_upgrade_status = array();
	}

	// add query to upgrade results array by version to the cli global session
	if (!isset($database_upgrade_status[$cacti_upgrade_version])) {
		$database_upgrade_status[$cacti_upgrade_version] = array();
	}

	// Retain placeholders, never substitute parameter values into diagnostics.
	$sql      = clean_up_lines($sql);
	$actual   = is_array($params) ? count($params) : 0;
	$expected = substr_count($sql, '?');
	$error    = empty($database_last_error) ? '' : 'Database operation failed (error details omitted)';

	if ($actual !== $expected) {
		$sql .= "\n [[ WARNING: $expected parameters expected, $actual provided ]]";
	}

	$database_upgrade_status[$cacti_upgrade_version][] = array('status' => $status, 'sql' => $sql, 'error' => $error);

	$cacheFile = '';
	if (isset($database_upgrade_status['file'])) {
		$cacheFile = $database_upgrade_status['file'];
	}

	if (!empty($cacheFile)) {
		log_install_high('cache','<[version]> ' . $cacti_upgrade_version . ' <[status]> ' . $status . ' <[sql]> ' . clean_up_lines($sql) . ' <[error]> ' . $error);
		file_put_contents($cacheFile, '<[version]> ' . $cacti_upgrade_version . ' <[status]> ' . $status . ' <[sql]> ' . clean_up_lines($sql) . ' <[error]> ' . $error . PHP_EOL, FILE_APPEND);
	}
}

/**
 * Handles the find search paths. Used as part of Cacti's install functionality.
 *
 * @param string $os The OS.
 *
 * @return array An array of results.
 */
function find_search_paths($os = 'unix') {
	global $config;

	if ($os == 'win32') {
		$search_suffix = ';';
		$search_slash  = '\\';
		$search_paths  = array(
			'c:/usr/bin',
			'c:/cacti',
			'c:/rrdtool',
			'c:/spine',
			'c:/php',
			'c:/net-snmp/bin',
			'c:/progra~1/net-snmp/bin',
			'c:/progra~1/php',
			'c:/progra~1/spine',
			'c:/progra~1/spine/bin',
			'd:/usr/bin',
			'd:/cacti',
			'd:/rrdtool',
			'd:/spine',
			'd:/php',
			'd:/net-snmp/bin',
			'd:/progra~1/net-snmp/bin',
			'd:/progra~1/php',
			'd:/progra~1/spine',
			'd:/progra~1/spine/bin'
		);
	} else {
		$search_suffix = ':';
		$search_slash  = '';
		$search_paths  = array(
			'/bin',
			'/sbin',
			'/usr/bin',
			'/usr/sbin',
			'/usr/local/bin',
			'/usr/local/sbin',
			'/usr/local/spine/bin',
			'/usr/spine/bin'
		);
	}

	$env_path = getenv('PATH');
	if ($env_path) {
		$env_paths = explode($search_suffix,$env_path);
		if (!empty($search_slash)) {
			foreach ($env_paths as $env_key => $env_folder) {
				$env_paths[$env_key] = str_replace($search_slash, '/', $env_folder);
			}
		}
		$search_paths = array_merge($env_paths, $search_paths);
	}

	$env_php = getenv('PHP_BINDIR');
	if ($env_php) {
		$search_paths = array_merge(explode($search_suffix,$env_php), $search_paths);
	}

	if (!empty($config['php_path'])) {
		$search_paths = array_merge(explode($search_suffix,$config['php_path']), $search_paths);
	}

	// Filter out any blank lines and then make sure those remaining are unique
	$search_paths = array_unique(array_filter($search_paths, function($value) { return !is_null($value) && $value !== ''; }));
	return $search_paths;
}

/**
 * Handles the DB install swap setting. Used as part of Cacti's install functionality.
 *
 * @param string $old_setting The old setting.
 * @param string $new_setting The new setting.
 *
 * @return void No value is returned.
 */
function db_install_swap_setting($old_setting, $new_setting) {
	$exists = db_install_fetch_cell('SELECT COUNT(*) FROM settings WHERE name = ?', array($new_setting));
	if (empty($exists['data'])) {
		db_install_execute('UPDATE `settings` SET name = ? WHERE name = ?', array($new_setting, $old_setting));
	} else {
		$old_value = db_install_fetch_cell('SELECT value FROM settings WHERE NAME = ?', array($old_setting));
		db_install_execute('UPDATE `settings` SET value = ? WHERE name = ?', array($old_value['data'], $new_setting));
		db_install_execute('DELETE FROM `settings` WHERE name = ?', array($old_setting));
	}
}

/**
 * Handles the find best path. Used as part of Cacti's install functionality.
 *
 * @param string $binary_name The binary name.
 *
 * @return string The resulting string.
 */
function find_best_path($binary_name) {
	global $config;

	$search_paths = find_search_paths($config['cacti_server_os']);

	if (cacti_sizeof($search_paths)) {
		foreach($search_paths as $path) {
			$desired_path = $path . '/' . $binary_name;
			if ((@file_exists($desired_path)) && (@is_readable($desired_path))) {
				return $desired_path;
			}
		}
	}
	return '';
}

/**
 * Handles the install setup get templates. Used as part of Cacti's install functionality.
 *
 * @return array An array of results.
 */
function install_setup_get_templates() {
	global $config;

	/* Reading every package costs about 50 ms and the installer asks several
	 * times per request, so read them once. The set is fixed for a request. */
	static $cached = null;

	if ($cached !== null) {
		return $cached;
	}

	if ($config['is_web']) {
		ini_set('zlib.output_compression', '0');
	}

	$templates = array(
		'ACME.xml.gz',
		'AKCP_Device.xml.gz',
		'APC_InfraStruXure_InRow_CRAC.xml.gz',
		'APC_InfraStruXure_PDU.xml.gz',
		'Apache_Webserver.xml.gz',
		'ArubaOS_switch.xml.gz',
		'Aruba_OSCX_switch_VSF.xml.gz',
		'Aruba_OSCX_switch_VSX.xml.gz',
		'Aruba_Instant_AP_Cluster.xml.gz',
		'Aruba_Wireless_Controller.xml.gz',
		'BayTech_PDU.xml.gz',
		'Cacti_Stats.xml.gz',
		'Cisco_Router.xml.gz',
		'Citrix_NetScaler_VPX.xml.gz',
		'Clearpass_policy_manager.xml.gz',
		'Dell_iDrac.xml.gz',
		'ESXi_Device.xml.gz',
		'Fortigate.xml.gz',
		'Generic_SNMP_Device.xml.gz',
		'HPE_iLO.xml.gz',
		'HPE_NimbleAlletra_storage.xml.gz',
		'Local_Linux_Machine.xml.gz',
		'MikroTik_Device.xml.gz',
		'MikroTik_Switch_SWOS.xml.gz',
		'Motorola_SB6141.xml.gz',
		'NetSNMP_Device.xml.gz',
		'PING_Advanced_Ping.xml.gz',
		'SNMP_Printer.xml.gz',
		'SNMP_UPS.xml.gz',
		'Synology_NAS.xml.gz',
		'Windows_Device.xml.gz'
	);

	$path = $config['base_path'] . '/install/templates';
	$info = array();
	$canUnpack = (extension_loaded('simplexml') && extension_loaded('zlib'));

	foreach ($templates as $xmlfile) {
		if ($canUnpack) {
			//Loading Template Information from package
			$filename = "compress.zlib://$path/$xmlfile";

			/* a missing or damaged package is listed by its name alone, its import then fails and says so */
			$xml    = @file_get_contents($filename);
			$xmlget = false;

			if (is_string($xml) && $xml !== '') {
				$libxml_errors = libxml_use_internal_errors(true);
				$xmlget        = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);

				libxml_clear_errors();
				libxml_use_internal_errors($libxml_errors);
			}

			$data = ($xmlget !== false ? to_array($xmlget) : array());

			if (!isset($data['info']) || !is_array($data['info'])) {
				$data['info'] = array();
			}

			if (isset($data['info']['author']) && is_array($data['info']['author'])) {
				$data['info']['author'] = '1';
			}

			if (isset($data['info']['email']) && is_array($data['info']['email'])) {
				$data['info']['email'] = '2';
			}

			if (isset($data['info']['description']) && is_array($data['info']['description'])) {
				$data['info']['description'] = '3';
			}

			if (isset($data['info']['homepage']) && is_array($data['info']['homepage'])) {
				$data['info']['homepage'] = '4';
			}

			$data['info']['filename'] = $xmlfile;
			$data['info']['name']     = $xmlfile;
			$info[] = $data['info'];
		} else {
			// Loading Template Information from package
			$php_binary = (string) read_config_option('path_php_binary');
			$myinfo     = array();
			if (!empty($php_binary) && is_executable($php_binary) && preg_match('/^php[0-9.]*(?:-cgi|-fpm)?(?:\.exe)?$/i', basename($php_binary)) === 1) {
				$pkg_out = array();
				cacti_exec($php_binary, array(
					'-q',
					$config['base_path'] . '/cli/import_package.php',
					'--filename=/' . $path . '/' . $xmlfile,
					'--info'
				), $pkg_out);
				$decoded = @json_decode(implode("\n", $pkg_out), true);
				if (is_array($decoded)) {
					$myinfo = $decoded;
				}
			}
			$myinfo['filename'] = $xmlfile;
			$myinfo['name']     = $xmlfile;
			$info[] = $myinfo;
		}
	}

	$cached = $info;

	return $info;
}

/**
 * Handles the install setup get tables. Used as part of Cacti's install functionality.
 *
 * @return array|false An array of results.
 */
function install_setup_get_tables() {
	/* ensure all tables are utf8 enabled */
	$db_tables = get_cacti_base_tables();
	if ($db_tables === false) {
		return false;
	}

	$t = array();
	foreach ($db_tables as $table) {
		$table_status = db_fetch_row("SHOW TABLE STATUS LIKE '$table'");

		$collation  = '';
		$engine     = '';
		$rows       = 0;
		$row_format = '';

		if ($table_status !== false) {
			if (isset($table_status['Collation']) && $table_status['Collation'] != 'utf8mb4_unicode_ci') {
				$collation = $table_status['Collation'];
			}

			if (isset($table_status['Engine']) && $table_status['Engine'] == 'MyISAM') {
				$engine = $table_status['Engine'];
			}

			if (isset($table_status['Rows'])) {
				$rows = $table_status['Rows'];
			}

			if (isset($table_status['Row_format']) && $table_status['Row_format'] == 'Compact' && $table_status['Engine'] == 'InnoDB') {
				$row_format = 'Dynamic';
			}
		}

		if ($table_status === false || $collation != '' || $engine != '' || $row_format != '') {
			$t[$table]['Name']       = $table;
			$t[$table]['Collation']  = $table_status['Collation'];
			$t[$table]['Engine']     = $table_status['Engine'];
			$t[$table]['Rows']       = $rows;
			$t[$table]['Row_format'] = $table_status['Row_format'];
		}
	}

	return $t;
}

/**
 * Handles the to array. Used as part of Cacti's install functionality.
 *
 * @param SimpleXMLElement|false|string|array $data The data.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function to_array ($data) {
	if (is_object($data)) {
		$data = get_object_vars($data);
	}
	return (is_array($data)) ? array_map(__FUNCTION__,$data) : $data;
}

/**
 * Here, we define each name, default value, type, and path check for each value we want the user
 * to input. The "name" field must exist in the 'settings' table for this to work. Cacti also uses
 * different default values depending on what OS it is running on. Used as part of Cacti's install
 * functionality.
 *
 * @param string $name The name.
 * @param array $defaultPaths The defaultpaths.
 *
 * @return mixed The result of the operation, or false on failure.
 */

function install_tool_path($name, $defaultPaths) {
	global $config, $settings;

	$os = $config['cacti_server_os'];
	if (!isset($defaultPaths[$os])) {
		return false;
	}

	$tool = array(
		'friendly_name' => $name,
		'description' => __('Path for %s', $name),
		'method' => 'filepath',
		'max_length' => 255,
		'default' => ''
	);

	log_install_debug('file', "$name: Locations ($os), Paths: " . clean_up_lines(var_export($defaultPaths, true)));
	if (isset($settings) && isset($settings['path']) && isset($settings['path']['path_' . $name])) {
		$tool = $settings['path']['path_' . $name];
	} elseif (isset($settings) && isset($settings['mail']) && isset($settings['mail'][$name])) {
		$tool = $settings['mail'][$name];
	}

	$which_tool = '';
	/* the sendmail path is a mail setting and is stored under its own name */
	$option     = strpos($name, 'settings_') === 0 ? $name : 'path_' . $name;

	if (config_value_exists($option)) {
		$which_tool = read_config_option($option, true);
		log_install_high('file', "Using config location: $which_tool");
	}

	if (empty($which_tool) && isset($defaultPaths[$os])) {
		$defaultPath = $defaultPaths[$os];
		$basename = basename($defaultPath);
		log_install_debug('file', "Searching best path with location: $defaultPath");
		$which_tool = find_best_path($basename);
		log_install_debug('file', "Searching best path with location return: $which_tool");
	}

	if (empty($which_tool)) {
		$which_tool = $defaultPath;
		log_install_high('file', "Nothing found defaulting to $defaultPath");
	}

	$tool['default'] = $which_tool;
	return $tool;
}

/**
 * Handles the install file paths. Used as part of Cacti's install functionality.
 *
 * @return array An array of results.
 */
function install_file_paths() {
	global $config, $settings;

	$input = array();

	/* PHP Binary Path */
	$input['path_php_binary'] = install_tool_path('php_binary',
		array(
			'unix'  => '/bin/php',
			'win32' => 'c:/php/php.exe'
		));

	// Workaround to support xampp
	if ($config['cacti_server_os'] == 'win32') {
		$paths = array('c:/php/php.exe', 'd:/php/php.exe', 'c:/xampp/php/php.exe', 'd:/xampp/php/php.exe');
		foreach($paths as $path) {
			if (file_exists($path)) {
				$input['path_php_binary']['default'] = $path;
				break;
			}
		}
	}

	/* RRDtool Binary Path */
	$input['path_rrdtool'] = install_tool_path('rrdtool',
		array(
			'unix'  => '/usr/bin/rrdtool',
			'win32' => 'c:/rrdtool/rrdtool.exe'
		));

	/* snmpwalk Binary Path */
	$input['path_snmpwalk'] = install_tool_path('snmpwalk',
		array(
			'unix'  => '/usr/bin/snmpwalk',
			'win32' => 'c:/usr/bin/snmpwalk.exe'
		));

	/* snmpget Binary Path */
	$input['path_snmpget'] = install_tool_path('snmpget',
		array(
			'unix'  => '/usr/bin/snmpget',
			'win32' => 'c:/usr/bin/snmpget.exe'
		));

	/* snmpbulkwalk Binary Path */
	$input['path_snmpbulkwalk'] = install_tool_path('snmpbulkwalk',
		array(
			'unix'  => '/usr/bin/snmpbulkwalk',
			'win32' => 'c:/usr/bin/snmpbulkwalk.exe'
		));

	/* snmpgetnext Binary Path */
	$input['path_snmpgetnext'] = install_tool_path('snmpgetnext',
		array(
			'unix'  => '/usr/bin/snmpgetnext',
			'win32' => 'c:/usr/bin/snmpgetnext.exe'
		));

	/* snmptrap Binary Path */
	$input['path_snmptrap'] = install_tool_path('snmptrap',
		array(
			'unix'  => '/usr/bin/snmptrap',
			'win32' => 'c:/usr/bin/snmptrap.exe'
		));

	/* sendmail Binary Path */
	$input['settings_sendmail_path'] = install_tool_path('settings_sendmail_path',
		array(
			'unix'  => '/usr/sbin/sendmail',
		));

	/* spine Binary Path */
	$input['path_spine'] = install_tool_path('spine',
		array(
			'unix'  => '/usr/local/spine/bin/spine',
			'win32' => 'c:/spine/bin/spine.exe'
		));

	// Workaround to support *BSD systems when the configured or detected spine does not exist
	if ($config['cacti_server_os'] == 'unix' && !file_exists($input['path_spine']['default'])) {
		$paths = array('/usr/local/spine/bin/spine', '/usr/local/bin/spine');
		foreach($paths as $path) {
			if (file_exists($path)) {
				$input['path_spine']['default'] = $path;
				break;
			}
		}
	}

	$input['path_spine_config'] = $settings['path']['path_spine_config'];

	/* log file path */
	if (!config_value_exists('path_cactilog')) {
		$input['path_cactilog'] = $settings['path']['path_cactilog'];
	} else {
		$input['path_cactilog'] = $settings['path']['path_cactilog'];
		$input['path_cactilog']['default'] = read_config_option('path_cactilog');
	}

	if (empty($input['path_cactilog']['default'])) {
		$input['path_cactilog']['default'] = $config['base_path'] . '/log/cacti.log';
	}

	/* stderr log file path */
	if (!config_value_exists('path_cactilog')) {
		$input['path_stderrlog'] = $settings['path']['path_stderrlog'];
		if (empty($input['path_stderrlog']['default'])) {
			$input['path_stderrlog']['default'] = $config['base_path'] . '/log/cacti.stderr.log';
		}
	} else {
		$input['path_stderrlog'] = $settings['path']['path_stderrlog'];
		$input['path_stderrlog']['default'] = read_config_option('path_stderrlog');
	}

	/* RRDtool Version */
	if ((@file_exists($input['path_rrdtool']['default'])) && (($config['cacti_server_os'] == 'win32') || (is_executable($input['path_rrdtool']['default']))) ) {
		$input['rrdtool_version'] = $settings['general']['rrdtool_version'];

		$temp_ver = get_installed_rrdtool_version();

		if (!empty($temp_ver)) {
			$input['rrdtool_version']['default'] = $temp_ver;
		}
	}

	foreach (array_keys($input) as $key) {
		if ($input[$key] === false) {
			unset($input[$key]);
		}
	}

	return $input;
}

/**
 * Replace the remote poller assignment without truncating the live configuration.
 */
function install_write_poller_config(string $file, int $poller_id) : bool {
	$path = realpath($file);

	if ($path === false || !is_file($path) || !is_writable($path)) {
		return false;
	}

	$contents = file_get_contents($path);
	$stat     = stat($path);

	if ($contents === false || $stat === false) {
		return false;
	}

	$original = $contents;
	$contents = preg_replace('~^([ \t]*)\$poller_id[ \t]*=[^;\r\n]*;[ \t]*(?://[^\r\n]*|\#[^\r\n]*)?\r?$~m',
		'${1}$poller_id = ' . $poller_id . ';', $contents, -1, $count);

	if ($contents === null || $count !== 1) {
		return false;
	}

	/* The installer only requires config.php itself to be writable. When its
	   directory is not, or a new inode cannot keep the file's owner and group,
	   the file is rewritten in place instead of being replaced. */
	if (!is_writable(dirname($path))) {
		return install_rewrite_poller_config($path, $contents, $original);
	}

	$temp = tempnam(dirname($path), '.cacti-config-');

	if ($temp === false) {
		return install_rewrite_poller_config($path, $contents, $original);
	}

	try {
		// tempnam can fall back to the system temporary directory.
		if (dirname($temp) !== dirname($path)) {
			return install_rewrite_poller_config($path, $contents, $original);
		}

		$stream = fopen($temp, 'wb');

		if ($stream === false) {
			return false;
		}

		try {
			if (!install_write_whole_stream($stream, $contents)) {
				return false;
			}
		} finally {
			fclose($stream);
		}

		// Keep the original access policy when replacing the inode.
		if ((fileowner($temp) !== $stat['uid'] && !@chown($temp, $stat['uid'])) ||
			(filegroup($temp) !== $stat['gid'] && !@chgrp($temp, $stat['gid']))) {
			return install_rewrite_poller_config($path, $contents, $original);
		}

		if (!chmod($temp, $stat['mode'] & 0777)) {
			return false;
		}

		return rename($temp, $path);
	} finally {
		if (is_file($temp)) {
			unlink($temp);
		}
	}
}

/**
 * Rewrite the configuration in place, which keeps its inode, owner and mode.
 * The original contents are written back when the new contents cannot be.
 */
function install_rewrite_poller_config(string $path, string $contents, string $original) : bool {
	$stream = fopen($path, 'r+b');

	if ($stream === false) {
		return false;
	}

	try {
		if (!flock($stream, LOCK_EX)) {
			return false;
		}

		if (install_write_whole_stream($stream, $contents)) {
			return true;
		}

		install_write_whole_stream($stream, $original);

		return false;
	} finally {
		fclose($stream);
	}
}

/**
 * Write the complete contents from the start of the stream and flush them.
 *
 * @param resource $stream An open, writable file stream
 */
function install_write_whole_stream($stream, string $contents) : bool {
	if (!rewind($stream)) {
		return false;
	}

	$offset = 0;
	$length = strlen($contents);

	while ($offset < $length) {
		$written = fwrite($stream, substr($contents, $offset));

		if ($written === false || $written === 0) {
			return false;
		}

		$offset += $written;
	}

	return ftruncate($stream, $length) && fflush($stream) && fsync($stream);
}

/**
 * Handles the remote update config file. Used as part of Cacti's install functionality.
 *
 * @return string The resulting string.
 */
function remote_update_config_file() {
	global $config, $rdatabase_type, $rdatabase_hostname, $rdatabase_username,
		$rdatabase_password, $rdatabase_default, $rdatabase_type, $rdatabase_port, $rdatabase_retries,
		$rdatabase_ssl, $rdatabase_ssl_key, $rdatabase_ssl_cert, $rdatabase_ssl_ca;

	global $database_type, $database_hostname, $database_username,
		$database_password, $database_default, $database_type, $database_port, $database_retries,
		$database_ssl, $database_ssl_key, $database_ssl_cert, $database_ssl_ca;

	$failure     = '';
	$config_file = $config['base_path'] . '/include/config.php';

	$connection = db_connect_real(
		$rdatabase_hostname,
		$rdatabase_username,
		$rdatabase_password,
		$rdatabase_default,
		$rdatabase_type,
		$rdatabase_port,
		$rdatabase_retries,
		$rdatabase_ssl,
		$rdatabase_ssl_key,
		$rdatabase_ssl_cert,
		$rdatabase_ssl_ca
	);

	if (is_object($connection)) {
		if (function_exists('gethostname')) {
			$hostname = gethostname();
		} else {
			$hostname = php_uname('n');
		}

		// Check for an existing remote poller, never the Main Poller
		$poller_id = db_fetch_cell_prepared('SELECT id
			FROM poller
			WHERE hostname = ?
			AND id > 1',
			array($hostname), '', true, $connection);

		if (empty($poller_id)) {
			$save['name'] = __('New Poller');
			$save['hostname']  = $hostname;
			$save['dbdefault'] = $database_default;
			$save['dbhost']    = $database_hostname;
			$save['dbuser']    = $database_username;
			$save['dbpass']    = $database_password;
			$save['dbport']    = $database_port;
			$save['dbretries'] = $database_retries;
			$save['dbssl']     = $database_ssl ? 'on' : '';
			$save['dbsslkey']  = $database_ssl_key;
			$save['dbsslcert'] = $database_ssl_cert;
			$save['dbsslca']   = $database_ssl_ca;

			$poller_id = sql_save($save, 'poller', 'id', true, $connection);
		}

		if (!empty($poller_id)) {
			if (!install_write_poller_config($config_file, (int) $poller_id)) {
				$failure = 'Failed to update configuration file';
			}
		} else {
			$failure = 'Unable to obtain poller id for this server';
		}

		db_close($connection);
	} else {
		$failure = 'Failed to connect database';
	}

	return $failure;
}

/**
 * Set a config option into the local database only. Used as part of Cacti's install
 * functionality.
 *
 * @param string $name The name of the configuration setting as specified $settings array.
 * @param mixed $value The values to be saved.
 *
 * @return null Nothing is returned.
 */
function set_install_config_option($name, $value) {
	global $config, $local_db_cnn_id;

	/* some additional extension checks */
	switch($name) {
		case 'path_cactilog':
			$extension = pathinfo($value, PATHINFO_EXTENSION);

			if ($extension != 'log') {
				$value = $config['base_path'] . '/log/cacti.log';
			}

			break;
		case 'path_stderrlog':
			$extension = pathinfo($value, PATHINFO_EXTENSION);

			if ($extension != 'log') {
				$value = $config['base_path'] . '/log/cacti.stderr.log';
			}

			break;
	}

	if (is_object($local_db_cnn_id)) {
		db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', array($name, $value), false, $local_db_cnn_id);
	} else {
		set_config_option($name, $value);
	}
}

/**
 * Handles the import colors. Used as part of Cacti's install functionality.
 *
 * @return bool True on success, false otherwise.
 */
function import_colors() {
	global $config;

	if (!file_exists(dirname(__FILE__) . '/colors.csv')) {
		return false;
	}

	$contents = file(dirname(__FILE__) . '/colors.csv');

	if (cacti_count($contents)) {
		foreach($contents as $line) {
			$line = trim($line);

			if ($line === '') {
				continue;
			}

			$parts = str_getcsv($line, ',', '"', '');

			if (cacti_sizeof($parts) < 3) {
				continue;
			}

			$natural = $parts[0];
			$hex     = $parts[1];
			$name    = $parts[2];

			$id = db_fetch_cell_prepared('SELECT hex FROM colors WHERE hex = ?', array($hex));
			if (!empty($id)) {
				db_execute_prepared("UPDATE colors SET name = ?, read_only='on' WHERE hex = ?", array($name, $hex));
			} else {
				db_execute_prepared("INSERT IGNORE INTO colors (name, hex, read_only) VALUES (?, ?, 'on')", array($name, $hex));
			}
		}
	}

	return true;
}

/**
 * Handles the log install debug. Used as part of Cacti's install functionality.
 *
 * @param string $section The section.
 * @param string $text The text.
 * @param bool $background The background.
 *
 * @return void No value is returned.
 */
function log_install_debug($section, $text, $background = false) {
	log_install_and_file(POLLER_VERBOSITY_DEBUG, $text, $section, $background);
}

/**
 * Handles the log install low. Used as part of Cacti's install functionality.
 *
 * @param string $section The section.
 * @param string $text The text.
 * @param bool $background The background.
 *
 * @return void No value is returned.
 */
function log_install_low($section, $text, $background = false) {
	log_install_and_file(POLLER_VERBOSITY_LOW, $text, $section, $background);
}

/**
 * Handles the log install medium. Used as part of Cacti's install functionality.
 *
 * @param string $section The section.
 * @param string $text The text.
 * @param bool $background The background.
 *
 * @return void No value is returned.
 */
function log_install_medium($section, $text, $background = false) {
	log_install_and_file(POLLER_VERBOSITY_MEDIUM, $text, $section, $background);
}

/**
 * Handles the log install high. Used as part of Cacti's install functionality.
 *
 * @param string $section The section.
 * @param string $text The text.
 * @param bool $background The background.
 *
 * @return void No value is returned.
 */
function log_install_high($section, $text, $background = false) {
	log_install_and_file(POLLER_VERBOSITY_HIGH, $text, $section, $background);
}

/**
 * Handles the log install always. Used as part of Cacti's install functionality.
 *
 * @param string $section The section.
 * @param string $text The text.
 * @param bool $background The background.
 *
 * @return void No value is returned.
 */
function log_install_always($section, $text, $background = false) {
	log_install_and_file(POLLER_VERBOSITY_NONE, $text, $section, $background);
}

/**
 * Handles the log install and file. Used as part of Cacti's install functionality.
 *
 * @param int $level The level.
 * @param string $text The text.
 * @param string $section The section.
 * @param bool $background The background.
 *
 * @return void No value is returned.
 */
function log_install_and_file($level, $text, $section = '', $background = false) {
	$level = log_install_level_sanitize($level);
	$name = 'INSTALL:';
	if (!empty($section)) {
		$name = 'INSTALL-' . strtoupper($section) . ':';
	}
	cacti_log(log_install_level_name($level) . ': ' . $text, false, $name, $level);
	log_install_to_file($section, $text, FILE_APPEND, $level);
	if ($background) {
		set_config_option('install_updated', microtime(true));
	}
}

/**
 * Handles the log install section level. Used as part of Cacti's install functionality.
 *
 * @param string $section The section.
 *
 * @return int The resulting integer value.
 */
function log_install_section_level($section) {
	$log_level = POLLER_VERBOSITY_NONE;
	$log_install = log_install_level('log_install', POLLER_VERBOSITY_NONE);
	$log_section = log_install_level('log_install_'.$section, POLLER_VERBOSITY_NONE);

	if ($log_install > $log_level) {
		$log_level = $log_install;
	}

	if ($log_section > $log_level) {
		$log_level = $log_section;
	}
	return $log_level;
}

/**
 * Handles the log install level. Used as part of Cacti's install functionality.
 *
 * @param string $option The option.
 * @param int $default_level The default level.
 *
 * @return int The resulting integer value.
 */
function log_install_level($option, $default_level) {
	$level = read_config_option($option, true);
	return log_install_level_sanitize($level, $default_level, $option);
}

/**
 * // TODO: Why is option passed to this function? Used as part of Cacti's install functionality.
 *
 * @param mixed $level The level.
 * @param int $default_level The default level.
 * @param string $option The option.
 *
 * @return int The resulting integer value.
 */
function log_install_level_sanitize($level, $default_level = POLLER_VERBOSITY_NONE, $option = '') {
	if (empty($level) || !is_numeric($level)) {
		$level = $default_level;
	}

	if ($level < POLLER_VERBOSITY_NONE) {
		echo 'Level too low - "' . $level . '"' . PHP_EOL;
		$level = POLLER_VERBOSITY_NONE;
	} else if ($level > POLLER_VERBOSITY_DEBUG) {
		echo 'Level too high - "' . $level . '"' . PHP_EOL;
		$level = POLLER_VERBOSITY_DEBUG;
	}
	return $level;
}

/**
 * Handles the log install level name. Used as part of Cacti's install functionality.
 *
 * @param int $level The level.
 *
 * @return string The resulting string.
 */
function log_install_level_name($level) {
	$name = 'Unknown (' . $level . ')';
	switch ($level) {
		case POLLER_VERBOSITY_NONE:
			$name = 'always';
			break;
		case POLLER_VERBOSITY_LOW:
			$name = 'general';
			break;
		case POLLER_VERBOSITY_MEDIUM:
			$name = 'info';
			break;
		case POLLER_VERBOSITY_HIGH:
			$name = 'notice';
			break;
		case POLLER_VERBOSITY_DEBUG:
			$name = 'debug';
			break;
	}
	return $name;
}

/**
 * Handles the log install to file. Used as part of Cacti's install functionality.
 *
 * @param string $section The section.
 * @param string $data The data.
 * @param int $flags The flags.
 * @param int $level The level.
 * @param bool $force The force.
 *
 * @return void No value is returned.
 */
function log_install_to_file($section, $data, $flags = FILE_APPEND, $level = POLLER_VERBOSITY_DEBUG, $force = false) {
	global $config, $debug;
	$log_level = log_install_section_level($section);

	$can_log = $level <= $log_level;
	$day = date('Y-m-d');
	$time = date('H:i:s');
	$levelname = log_install_level_name($level);
	$sectionname = empty($section) ? 'global' : $section;

	$format_cli  = '[%s] [ %15s %-7s ] %s%s';
	$format_log1 = '[%s %s] [ %-7s ] %s%s';
	$format_log2 = '[%s %s] [ %15s %-7s ] %s%s';

	if (($force || $can_log) && defined('log_install_echo')) {
		printf($format_cli, $time, $sectionname, $levelname, $data, PHP_EOL);
	}

	if ($can_log) {
		if (empty($section)) {
			$section = 'general';
		}
		$logfile = 'install' . '-' . $section;
		file_put_contents($config['base_path'] . '/log/' . $logfile . '.log', sprintf($format_log1, $day, $time, $levelname, $data, PHP_EOL), $flags);
		file_put_contents($config['base_path'] . '/log/install-complete.log', sprintf($format_log2, $day, $time, $sectionname, $levelname, $data, PHP_EOL), $flags);
	}
}

/**
 * Repair_automation() - Repairs mangled automation graph rules based upon the change in the way
 * that Cacti imports the Graph Templates after Cacti 1.2.4. Used as part of Cacti's install
 * functionality.
 *
 * @return void No value is returned.
 */
function repair_automation() {
	log_install_always('', 'Repairing Automation Rules');

	$hash_array = array(
		array(
			'name' => 'Traffic 64 bit Server',
			'automation_id' => 1,
			'snmp_query_graph_id' => 9,
			'snmp_query_id' => 1,
			'snmp_query_hash' => 'd75e406fdeca4fcef45b8be3a9a63cbc',
			'snmp_query_graph_hash'=> 'ab93b588c29731ab15db601ca0bc9dec',
		),
		array(
			'name' => 'Traffic 64 bit Server Linux',
			'automation_id' => 2,
			'snmp_query_graph_id' => 9,
			'snmp_query_id' => 1,
			'snmp_query_hash' => 'd75e406fdeca4fcef45b8be3a9a63cbc',
			'snmp_query_graph_hash'=> 'ab93b588c29731ab15db601ca0bc9dec',
		),
		array(
			'name' => 'Disk Space',
			'automation_id' => 3,
			'snmp_query_graph_id' => 18,
			'snmp_query_id' => 8,
			'snmp_query_hash' => '9343eab1f4d88b0e61ffc9d020f35414',
			'snmp_query_graph_hash'=> '46c4ee688932cf6370459527eceb8ef3',
		)
	);

	foreach($hash_array as $item) {
		$exists = db_fetch_row_prepared('SELECT *
			FROM automation_graph_rules
			WHERE id = ?
			AND name = ?',
			array(
				$item['automation_id'],
				$item['name']
			)
		);

		if (cacti_sizeof($exists)) {
			$exists_snmp_query_id = db_fetch_cell_prepared('SELECT id
				FROM snmp_query
				WHERE hash = ?',
				array($item['snmp_query_hash']));

			$exists_snmp_query_graph_id = db_fetch_cell_prepared('SELECT id
				FROM snmp_query_graph
				WHERE hash = ?',
				array($item['snmp_query_graph_hash']));

			db_execute_prepared('UPDATE automation_graph_rules
				SET snmp_query_id = ?, graph_type_id = ?
				WHERE id = ?',
				array(
					$exists_snmp_query_id,
					$exists_snmp_query_graph_id,
					$item['automation_id']
				)
			);
		}
	}
}

/**
 * Handles the install full sync. Used as part of Cacti's install functionality.
 *
 * @return array An array of results.
 */
function install_full_sync() {
	global $config;

	include_once($config['base_path'] . '/lib/poller.php');

	$pinterval = read_poller_interval();
	$gap_time  = $pinterval * 2;

	/* counter arrays */
	$failed    = array();
	$success   = array();
	$skipped   = array();
	$timeout   = array();

	$pollers = db_fetch_assoc('SELECT id, status, UNIX_TIMESTAMP() - UNIX_TIMESTAMP(last_update) AS gap
		FROM poller
		WHERE id > 1
		AND disabled = ""');

	log_install_always('sync', 'Found ' . cacti_sizeof($pollers) . ' poller(s) to sync');

	if (cacti_sizeof($pollers)) {
		foreach($pollers as $poller) {
			log_install_debug('sync', 'Poller ' . $poller['id'] . ' has a status of ' . $poller['status'] . ' with gap ' . $poller['gap']);

			if (($poller['status'] == POLLER_STATUS_NEW) ||
				($poller['status'] == POLLER_STATUS_DOWN) ||
				($poller['status'] == POLLER_STATUS_HEARTBEAT) ||
				($poller['status'] == POLLER_STATUS_RECOVERING) ||
				($poller['status'] == POLLER_STATUS_DISABLED)) {
				$skipped[] = $poller['id'];
			} elseif ($poller['gap'] < $gap_time) {
				log_install_medium('sync', 'Replicating to Poller ' . $poller['id']);
				if (replicate_out($poller['id'])) {
					log_install_debug('sync', 'Completed replication to Poller ' . $poller['id']);
					$success[] = $poller['id'];

					db_execute_prepared('UPDATE poller
						SET last_sync = NOW()
						WHERE id = ?',
						array($poller['id']));
				} else {
					log_install_debug('sync', 'Failed replication to Poller ' . $poller['id']);
					$failed[] = $poller['id'];
				}
			} else {
				$timeout[] = $poller['id'];
			}
		}
	}

	log_install_debug('sync', 'Success: ' . cacti_sizeof($success) . ', Failed: ' . cacti_sizeof($failed) . ', Skipped: ' . cacti_sizeof($skipped) . ', Total: ' . cacti_sizeof($pollers));

	return array(
		'success' => $success,
		'failed'  => $failed,
		'skipped' => $skipped,
		'timeout' => $timeout,
		'total'   => cacti_sizeof($pollers)
	);
}
