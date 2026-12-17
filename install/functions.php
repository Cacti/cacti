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

include_once(CACTI_PATH_LIBRARY . '/xml.php');

function prune_deprecated_files() : void {
	$files = [
		'reports_admin.php',
		'reports_user.php',
		'rrd.php',
		'graph_templates_inputs.php',
		'graph_templates_items.php',
		'poller_export.php',
		'script_server.pl',
		'lib/graph_export.php',
		'lib/adodb',
		'include/zoom.js',
		'formats/lotus_notes.format',
		'include/main.css',
		'include/jscalendar',
		'include/html',
		'include/constants.php',
		'include/treeview',
		'include/tabler/eps',
		'include/tabler/pdf',
		'include/tabler/png',
		'include/tabler/svg',
		'include/js/jquery',
		'include/js/dygraph-combined.js',
		'include/js/jquery.sparkline.js',
		'include/vendor/flag-icons',
		// PHPMailer was replaced by Symfony Mailer; remove the whole vendored tree
		// (covers both the legacy include/vendor/phpmailer/* layout and the
		// composer include/vendor/phpmailer/phpmailer/ layout) on upgrade.
		'include/vendor/phpmailer',
		'install/0_8_1_to_0_8_2.php',
		'install/0_8_2a_to_0_8_3.php',
		'install/0_8_2_to_0_8_2a.php',
		'install/0_8_3_to_0_8_4.php',
		'install/0_8_4_to_0_8_5.php',
		'install/0_8_5a_to_0_8_6.php',
		'install/0_8_6c_to_0_8_6d.php',
		'install/0_8_6d_to_0_8_6e.php',
		'install/0_8_6f_to_0_8_6g.php',
		'install/0_8_6g_to_0_8_6h.php',
		'install/0_8_6h_to_0_8_6i.php',
		'install/0_8_6j_to_0_8_7.php',
		'install/0_8_6_to_0_8_6a.php',
		'install/0_8_7a_to_0_8_7b.php',
		'install/0_8_7b_to_0_8_7c.php',
		'install/0_8_7c_to_0_8_7d.php',
		'install/0_8_7d_to_0_8_7e.php',
		'install/0_8_7e_to_0_8_7f.php',
		'install/0_8_7f_to_0_8_7g.php',
		'install/0_8_7g_to_0_8_7h.php',
		'install/0_8_7h_to_0_8_7i.php',
		'install/0_8_7i_to_0_8_8.php',
		'install/0_8_7_to_0_8_7a.php',
		'install/0_8_8_to_0_8_8a.php',
		'install/0_8_8_to_0_8_8b.php',
		'install/0_8_to_0_8_1.php',
		'install/install_finish.gif',
		'install/install_next.gif',
		'images/auth_deny.gif',
		'images/auth_login.gif',
		'images/auth_logout.gif',
		'images/button_add.gif',
		'images/button_cancel.gif',
		'images/button_clear.gif',
		'images/button_colapse_all.gif',
		'images/button_create.gif',
		'images/button_default.gif',
		'images/button_delete.gif',
		'images/button_expand_all.gif',
		'images/button_export.gif',
		'images/button_go.gif',
		'images/button_help.gif',
		'images/button_import.gif',
		'images/button_no.gif',
		'images/button_purge.gif',
		'images/button_refresh.gif',
		'images/button_save.gif',
		'images/button_view.gif',
		'images/button_yes.gif',
		'images/hide.gif',
		'images/left_border.gif',
		'images/menu_line.gif',
		'images/show.gif',
		'images/auth_background.gif',
		'images/cacti_backdrop.gif',
		'images/cacti_logo_new.gif',
		'images/cacti_logo.png',
		'images/cog_delete.png',
		'images/cog_error.png',
		'images/delete_icon.gif',
		'images/delete_icon_large.gif',
		'images/disable_icon.png',
		'images/enable_icon_disabled.png',
		'images/enable_icon.png',
		'images/graph_page_top.gif',
		'images/graph_query.png',
		'images/graph_zoom.gif',
		'images/install_icon_disabled.png',
		'images/install_icon.png',
		'images/move_down.gif',
		'images/move_left.gif',
		'images/move_right.gif',
		'images/move_up.gif',
		'images/reload_icon_small.gif',
		'images/rrd_not_found.png',
		'images/tab_cacti.gif',
		'images/tab_clog_down.png',
		'images/tab_clog.png',
		'images/tab_console_down.gif',
		'images/tab_graphs_down.gif',
		'images/tab_graphs.gif',
		'images/tab_mode_list_down.gif',
		'images/tab_mode_list.gif',
		'images/tab_mode_preview_down.gif',
		'images/tab_mode_preview.gif',
		'images/tab_mode_tree_down.gif',
		'images/tab_mode_tree.gif',
		'images/tab_nectar_down.gif',
		'images/tab_nectar.gif',
		'images/tab_settings_down.gif',
		'images/tab_settings.gif',
		'images/uninstall_icon.gif',
		'install/upgrades/0_8_1_to_0_8_2.php',
		'install/upgrades/0_8_2a_to_0_8_3.php',
		'install/upgrades/0_8_2_to_0_8_2a.php',
		'install/upgrades/0_8_3_to_0_8_4.php',
		'install/upgrades/0_8_4_to_0_8_5.php',
		'install/upgrades/0_8_5a_to_0_8_6.php',
		'install/upgrades/0_8_6c_to_0_8_6d.php',
		'install/upgrades/0_8_6d_to_0_8_6e.php',
		'install/upgrades/0_8_6f_to_0_8_6g.php',
		'install/upgrades/0_8_6g_to_0_8_6h.php',
		'install/upgrades/0_8_6h_to_0_8_6i.php',
		'install/upgrades/0_8_6j_to_0_8_7.php',
		'install/upgrades/0_8_6_to_0_8_6a.php',
		'include/themes/dark/c3.css',
		'include/themes/modern/c3.css',
		'include/themes/paper-plane/c3.css',
		'include/themes/paw/c3.css',
		'include/themes/sunrise/c3.css',
		'include/themes/cacti/c3.css',
		'include/themes/carrot/c3.css',
		'include/themes/hollyberry/c3.css',
		'include/themes/raspberry/c3.css',
		'include/themes/midwinter/c3.css',
		'include/themes/dark/billboard.css',
		'include/themes/modern/billboard.css',
		'include/themes/paper-plane/billboard.css',
		'include/themes/paw/billboard.css',
		'include/themes/sunrise/billboard.css',
		'include/themes/cacti/billboard.css',
		'include/themes/carrot/billboard.css',
		'include/themes/hollyberry/billboard.css',
		'include/themes/raspberry/billboard.css',
		'include/themes/midwinter/billboard.css',
		'include/themes/carrot',
		'include/themes/hollyberry',
		'include/js/c3.js',
		'include/js/c3.js',
	];

	foreach ($files as $file) {
		$full_path = CACTI_PATH_BASE . '/' . $file;

		if (file_exists($full_path)) {
			if (is_writable($full_path)) {
				if (is_dir($full_path)) {
					install_rmdir_recursive($file, true);
				} else {
					install_unlink($file);
				}
			} else {
				log_install_high('file', "Unlinking file: $file failed due to permission errors.");
			}
		}
	}

	$remove_plugins = [
		'aggregate',
		'autom8',
		'clog',
		'discovery',
		'domains',
		'dsstats',
		'nectar',
		'realtime',
		'rrdclean',
		'settings',
		'snmpagent',
		'spikekill',
		'superlinks',
		'ugroup'
	];

	foreach ($remove_plugins as $pi) {
		$full_path = CACTI_PATH_BASE . '/plugins/' . $pi;

		if (file_exists($full_path) && is_dir($full_path)) {
			install_rmdir_recursive("plugins/$pi", true);
		}
	}
}

/**
 * Check the prepared production dependency tree without executing Composer.
 * This checks package metadata and directories, not individual file integrity.
 */
function install_validate_vendor_dependencies(string $base) : bool {
	$vendor = $base . '/include/vendor';

	if (!is_file($vendor . '/autoload.php') ||
		!is_readable($base . '/composer.lock') ||
		!is_readable($vendor . '/composer/installed.json')) {
		return false;
	}

	$lock_json      = file_get_contents($base . '/composer.lock');
	$installed_json = file_get_contents($vendor . '/composer/installed.json');

	if ($lock_json === false || $installed_json === false) {
		return false;
	}

	$lock      = json_decode($lock_json, true);
	$installed = json_decode($installed_json, true);

	if (!isset($lock['packages'], $installed['packages']) ||
		!is_array($lock['packages']) || !is_array($installed['packages'])) {
		return false;
	}

	$packages = array_column($installed['packages'], null, 'name');

	foreach ($lock['packages'] as $required) {
		if (!isset($required['name'], $required['version'])) {
			return false;
		}

		$package = $packages[$required['name']] ?? [];

		if (($package['version'] ?? null) !== $required['version']) {
			return false;
		}

		// Composer metapackages have no files or installation directory.
		if (($required['type'] ?? '') !== 'metapackage' &&
			(!isset($package['install-path']) || !is_dir($vendor . '/composer/' . $package['install-path']))) {
			return false;
		}
	}

	return true;
}

function prime_default_settings() : bool {
	global $settings;

	if (!is_array($settings)) {
		return false;
	}

	if (!isset($_SESSION['settings_primed'])) {
		$defaults = [];

		foreach ($settings as $tab_array) {
			if (cacti_sizeof($tab_array)) {
				foreach ($tab_array as $setting => $attributes) {
					if (isset($attributes['default'])) {
						$defaults[$setting] = $attributes['default'];
					} elseif (isset($attributes['items'])) {
						foreach ($attributes['items'] as $isetting => $iattributes) {
							if (isset($iattributes['default'])) {
								$defaults[$isetting] = $iattributes['default'];
							}
						}
					}
				}
			}
		}

		foreach (array_chunk($defaults, 250, true) as $chunk) {
			$placeholders = [];
			$params       = [];

			foreach ($chunk as $name => $value) {
				$placeholders[] = '(?, ?)';
				$params[]       = $name;
				$params[]       = $value;
			}

			if (!db_execute_prepared('INSERT IGNORE INTO settings
				(name, value) VALUES ' . implode(', ', $placeholders),
				$params)) {
				return false;
			}
		}
	}

	$_SESSION['settings_primed'] = true;

	return true;
}

function install_create_csrf_secret(string $file) : bool {
	$file = csrf_secret_file_path($file);

	if (!file_exists($file)) {
		if (is_resource_writable($file)) {
			/* Match csrf_get_secret(): the legacy HMAC secret must not be
			   created world-readable when the web server uses umask 0022. */
			$old_umask = umask(0027);

			try {
				$fh = fopen($file, 'w');

				if ($fh !== false) {
					fwrite($fh, csrf_get_secret());
					fclose($fh);
				} else {
					return false;
				}
			} finally {
				umask($old_umask);
			}

			return true;
		} else {
			return false;
		}
	}

	return true;
}

function install_unlink(string $file) : void {
	if (substr($file, 0, 1) != '/') {
		$full_file = CACTI_PATH_BASE . '/' . $file;
	} else {
		$full_file = $file;
	}

	$real_base = realpath(CACTI_PATH_BASE);
	$real_file = is_link($full_file) ? realpath(dirname($full_file)) : realpath($full_file);

	if ($real_base === false || $real_file === false || ($real_file !== $real_base && !str_starts_with($real_file, $real_base . DIRECTORY_SEPARATOR))) {
		log_install_high('file', "Not Unlinking file: $full_file due to it not being in the Cacti base path.");

		return;
	}

	if (file_exists($full_file) && is_writable($full_file)) {
		log_install_high('file', "Unlinking file: $full_file");

		unlink($full_file);
	} else {
		log_install_high('file', "Unlinking file: $full_file failed due to permission errors.");
	}
}

function install_rmdir(string $directory) : void {
	if (substr($directory, 0, 1) != '/') {
		$directory = CACTI_PATH_BASE . '/' . $directory;
	}

	$real_base = realpath(CACTI_PATH_BASE);
	$real_dir  = realpath($directory);

	if ($real_base === false || $real_dir === false || !str_starts_with($real_dir, $real_base . DIRECTORY_SEPARATOR)) {
		log_install_high('file', "Not Unlinking directory: $directory due to it not being in the Cacti base path.");

		return;
	}

	if (file_exists($directory) && is_writable($directory)) {
		log_install_high('file', "Unlinking directory: $directory");
		rmdir($directory);
	} else {
		log_install_high('file', "Unlinking directory: $directory failed due to permission errors.");
	}
}

/**
 * install_rmdir_recursive - Simple function to recursively remove a directory
 *  structure.
 *
 * @param string $directory  Directory name
 * @param bool   $del_parent True, and the directory and contents will be
 *                           removed.  Otherwise the directory will remain.
 */
function install_rmdir_recursive(string $directory, bool $del_parent = false) : void {
	if (substr($directory, 0, 1) != '/') {
		$directory = CACTI_PATH_BASE . '/' . $directory;
	}

	/* glob(..., GLOB_MARK) appends a directory separator to directory links.
	 * is_link() does not reliably recognize that spelling, so inspect the
	 * unmarked path before any directory or realpath operation can follow it. */
	$link_path = rtrim($directory, '/\\');

	// Never traverse a symbolic link.  Cleanup should remove the link itself,
	// not files in the directory to which it happens to point.
	if ($link_path !== '' && is_link($link_path)) {
		install_unlink($link_path);

		return;
	}

	$real_base = realpath(CACTI_PATH_BASE);
	$real_dir  = realpath($directory);

	if ($real_base === false || $real_dir === false || !str_starts_with($real_dir, $real_base . DIRECTORY_SEPARATOR)) {
		log_install_high('file', "Not Unlinking directory: $directory due to it not being in the Cacti base path.");

		return;
	}

	$files = glob($directory . '/{,.}[!.,!..]*',GLOB_MARK | GLOB_BRACE);

	if ($files === false) {
		return;
	}

	foreach ($files as $file) {
		if (is_dir($file)) {
			install_rmdir_recursive($file, true);
		} else {
			install_unlink($file);
		}
	}

	if ($del_parent) {
		install_rmdir($directory);
	}
}

function install_test_local_database_connection() : string|false {
	global $database_type, $database_hostname, $database_username, $database_password, $database_default,
	$database_type, $database_port, $database_retries, $database_ssl, $database_ssl_key,
	$database_ssl_cert, $database_ssl_ca, $database_ssl_capath, $database_ssl_verify_server_cert;

	if (!isset($database_ssl)) {
		$database_ssl        = false;
	}

	if (!isset($database_ssl_key)) {
		$database_ssl_key    = false;
	}

	if (!isset($database_ssl_cert)) {
		$database_ssl_cert   = false;
	}

	if (!isset($database_ssl_ca)) {
		$database_ssl_ca     = false;
	}

	if (!isset($database_ssl_capath)) {
		$database_ssl_capath = false;
	}

	if (!isset($database_ssl_verify_server_cert)) {
		$database_ssl_verify_server_cert = false;
	}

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
		$database_ssl_ca,
		$database_ssl_capath,
		$database_ssl_verify_server_cert
	);

	if (is_object($connection)) {
		db_close($connection);

		return json_encode(['status' => 'true']);
	} else {
		return json_encode(['status' => 'false']);
	}
}

function install_test_remote_database_connection() : string {
	global $rdatabase_type, $rdatabase_hostname, $rdatabase_username, $rdatabase_password, $rdatabase_default,
	$rdatabase_type, $rdatabase_port, $rdatabase_retries, $rdatabase_ssl, $rdatabase_ssl_key,
	$rdatabase_ssl_cert, $rdatabase_ssl_ca, $rdatabase_ssl_capath, $rdatabase_ssl_verify_server_cert;

	if (!isset($rdatabase_ssl)) {
		$rdatabase_ssl        = false;
	}

	if (!isset($rdatabase_ssl_key)) {
		$rdatabase_ssl_key    = false;
	}

	if (!isset($rdatabase_ssl_cert)) {
		$rdatabase_ssl_cert   = false;
	}

	if (!isset($rdatabase_ssl_ca)) {
		$rdatabase_ssl_ca     = false;
	}

	if (!isset($rdatabase_ssl_capath)) {
		$rdatabase_ssl_capath = false;
	}

	if (!isset($rdatabase_ssl_verify_server_cert)) {
		$rdatabase_ssl_verify_server_cert = false;
	}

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
		$rdatabase_ssl_ca,
		$rdatabase_ssl_capath,
		$rdatabase_ssl_verify_server_cert
	);

	if (is_object($connection)) {
		$version = db_fetch_cell('SELECT cacti FROM version', '', true, $connection);
		$result  = install_remote_database_version_result((string) $version, CACTI_VERSION);

		db_close($connection);

		return json_encode($result, JSON_THROW_ON_ERROR);
	} else {
		$message = __('Unable to connect to the main Cacti server.');

		return json_encode([
			'status'  => 'false',
			'message' => $message,
		], JSON_THROW_ON_ERROR);
	}
}

/**
 * Compare the primary database version with the remote poller's code version.
 *
 * @return array{status: string, message: string}
 */
function install_remote_database_version_result(string $primaryVersion, string $remoteVersion) : array {
	if (cacti_version_compare($primaryVersion, $remoteVersion, '<')) {
		return [
			'status'  => 'false',
			'message' => __('Test Failed! Remote version newer than Primary.  Main Primary at %s and Remote at %s.', $primaryVersion, $remoteVersion),
		];
	}

	return [
		'status'  => 'true',
		'message' => __('Check ran successfully.'),
	];
}

function install_test_temporary_table() : bool {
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

function db_install_execute(string $sql, array $params = [], bool $log = true) : int {
	$status = (db_execute_prepared($sql, $params, $log && empty($params), redact: true) ? DB_STATUS_SUCCESS : DB_STATUS_ERROR);

	if ($log) {
		db_install_add_cache($status, $sql, $params);
	}

	install_record_sql($sql);

	return $status;
}

/**
 * Synchronizes a table definition and records the result in the installer
 * upgrade-status ledger.
 *
 * @param string  $table         The table to synchronize
 * @param array   $data          The Cacti table definition
 * @param boolean $removecolumns Whether columns absent from the definition should be removed
 *
 * @return integer The installer database status
 */
function db_install_update_table(string $table, array $data, bool $removecolumns = false) : int {
	global $database_last_error;

	$database_last_error = false;

	install_record_columns($table, array_column($data['columns'] ?? [], 'name'));

	$status = db_update_table($table, $data, $removecolumns) ? DB_STATUS_SUCCESS : DB_STATUS_ERROR;
	$sql    = sprintf('Synchronize table definition for `%s`', str_replace('`', '``', $table));

	db_install_add_cache($status, $sql);

	return $status;
}

/**
 * Provides database fetch functions during install
 *
 * @param boolean $log
 */
function db_install_fetch_function(string $func, string $sql, array $params = [], bool $log = true) : array {
	global $database_last_error;

	$database_last_error = false;
	$data                = false;

	if (!is_callable($func)) {
		$status = DB_STATUS_ERROR;
	} elseif ($func == 'db_fetch_cell_prepared') {
		$data = $func($sql, $params, '', $log);
	} else {
		$data = $func($sql, $params, $log);
	}

	$status = $database_last_error != '' ? DB_STATUS_ERROR : DB_STATUS_SUCCESS;

	if ($log || $status === DB_STATUS_ERROR) {
		db_install_add_cache($status, $sql, $params);
	}

	return ['status' => $status, 'data' => $data];
}

/**
 * Run a statement outside the upgrade-status ledger, as db_execute() does,
 * and record any column it adds for the post-upgrade schema check.
 */
function db_install_record_execute(string $sql) : bool {
	install_record_sql($sql);

	return db_execute($sql);
}

/**
 * Remember that a migration asked for these columns of $table during this run.
 *
 * @param list<string> $columns
 */
function install_record_columns(string $table, array $columns) : void {
	global $install_recorded_columns;

	foreach ($columns as $column) {
		$install_recorded_columns[$table . '.' . $column] = true;
	}
}

/** Record the columns an ALTER TABLE statement adds. */
function install_record_sql(string $sql) : void {
	require_once CACTI_PATH_LIBRARY . '/Installer/SchemaRequirements.php';

	foreach (\Cacti\Installer\SchemaRequirements::addedColumns($sql) as $column) {
		[$table, $name] = explode('.', $column, 2);
		install_record_columns($table, [$name]);
	}
}

/**
 * The columns the migrations of this run asked to add, as table.column.
 *
 * @return list<string>
 */
function install_recorded_columns() : array {
	global $install_recorded_columns;

	return array_map('strval', array_keys($install_recorded_columns ?? []));
}

/** Forget the columns recorded by an earlier run in this process. */
function install_reset_recorded_columns() : void {
	global $install_recorded_columns;

	$install_recorded_columns = [];
}

function db_install_fetch_assoc(string $sql, array $params = [], bool $log = true) : array {
	return db_install_fetch_function('db_fetch_assoc_prepared', $sql, $params, $log);
}

function db_install_fetch_cell(string $sql, array $params = [], bool $log = true) : array {
	return db_install_fetch_function('db_fetch_cell_prepared', $sql, $params, $log);
}

function db_install_fetch_row(string $sql, array $params = [], bool $log = true) : array {
	return db_install_fetch_function('db_fetch_row_prepared', $sql, $params, $log);
}

function db_install_add_column(string $table, array $column, bool $ignore = true) : int {
	// Example: db_install_add_column ('plugin_config', array('name' => 'test' . rand(1, 200), 'type' => 'varchar (255)', 'NULL' => false));
	global $database_last_error;

	$status = DB_STATUS_SKIPPED;

	$sql = 'ALTER TABLE `' . $table . '` ADD COLUMN `' . $column['name'] . '`';

	install_record_columns($table, [$column['name']]);

	if (!db_table_exists($table)) {
		$database_last_error = 'Table \'' . $table . '\' missing, cannot add column \'' . $column['name'] . '\'';
		$status              = DB_STATUS_WARNING;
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

function db_install_change_column(string $table, array $column, bool $ignore = true) : int {
	// Example: db_install_add_column ('plugin_config', array('name' => 'test' . rand(1, 200), 'type' => 'varchar (255)', 'NULL' => false));
	global $database_last_error;
	$status = DB_STATUS_SKIPPED;

	if (!isset($column['old_name']) && isset($column['name'])) {
		$column['old_name'] = $column['name'];
	}

	$sql = 'ALTER TABLE `' . $table . '` CHANGE `' . $column['old_name'] . '` `' . $column['name'] . '`';

	install_record_columns($table, [$column['name']]);

	if (!db_table_exists($table)) {
		$database_last_error = 'Table \'' . $table . '\' missing, cannot change column \'' . $column['name'] . '\'';
		$status              = DB_STATUS_WARNING;
	} elseif ($column['old_name'] == $column['name'] || !db_column_exists($table, $column['name'], false)) {
		$status = db_change_column($table, $column, false) ? DB_STATUS_SUCCESS : DB_STATUS_ERROR;
	} elseif (db_column_exists($table, $column['old_name'], false)) {
		$status = DB_STATUS_WARNING;
	} elseif (!$ignore) {
		$status = DB_STATUS_SKIPPED;
	} else {
		$status = DB_STATUS_SUCCESS;
	}

	db_install_add_cache($status, $sql);

	return $status;
}

function db_install_add_key(string $table, string $type, string $key, mixed $columns, string $using = '') : int {
	if (!is_array($columns)) {
		$columns = [$columns];
	}

	$type = cacti_strtoupper($type);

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

function db_install_drop_key(string $table, string $type, string $key) : int {
	$type = cacti_strtoupper(str_ireplace('UNIQUE ', '', $type));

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

function db_install_drop_table(string $table) : int {
	$sql = 'DROP TABLE `' . $table . '`';

	$status = DB_STATUS_SKIPPED;

	if (db_table_exists($table, false)) {
		$status = db_install_execute($sql, [], false) ? DB_STATUS_SUCCESS : DB_STATUS_ERROR;
	}

	db_install_add_cache($status, $sql);

	return $status;
}

function db_install_rename_table(string $table, string $newname) : int {
	$sql = 'RENAME TABLE `' . $table . '` TO `' . $newname . '`';

	$status = DB_STATUS_SKIPPED;

	if (db_table_exists($table, false) && !db_table_exists($newname, false)) {
		$status = db_install_execute($sql, [], false) ? DB_STATUS_SUCCESS : DB_STATUS_ERROR;
	}

	db_install_add_cache($status, $sql);

	return $status;
}

function db_install_drop_column(string $table, string $column) : int {
	$sql = 'ALTER TABLE `' . $table . '` DROP `' . $column . '`';

	$status = DB_STATUS_SKIPPED;

	if (db_column_exists($table, $column, false)) {
		$status = db_remove_column($table, $column) ? DB_STATUS_SUCCESS : DB_STATUS_ERROR;
	}

	db_install_add_cache($status, $sql);

	return $status;
}

function db_install_add_cache(int $status, string $sql, mixed $params = null) : void {
	global $cacti_upgrade_version, $database_last_error, $database_upgrade_status;

	set_config_option('install_updated', microtime(true));

	$status_char  = '?';
	$status_array = [
		DB_STATUS_SKIPPED => '-',
		DB_STATUS_SUCCESS => '+',
		DB_STATUS_WARNING => '!',
		DB_STATUS_ERROR   => 'x',
	];

	if (array_key_exists($status, $status_array)) {
		$status_char = $status_array[$status];
	}

	print $status_char;

	if (!isset($database_upgrade_status)) {
		$database_upgrade_status = [];
	}

	// add query to upgrade results array by version to the cli global session
	if (!isset($database_upgrade_status[$cacti_upgrade_version])) {
		$database_upgrade_status[$cacti_upgrade_version] = [];
	}

	// Retain placeholders, never substitute parameter values into diagnostics.
	$sql      = clean_up_lines($sql);
	$actual   = is_array($params) ? count($params) : 0;
	$expected = substr_count($sql, '?');
	$error    = empty($database_last_error) ? '' : 'Database operation failed (error details omitted)';

	if ($actual !== $expected) {
		$sql .= "\n [[ WARNING: $expected parameters expected, $actual provided ]]";
	}

	$database_upgrade_status[$cacti_upgrade_version][] = ['status' => $status, 'sql' => $sql, 'error' => $error];

	$cacheFile = '';

	if (isset($database_upgrade_status['file'])) {
		$cacheFile = $database_upgrade_status['file'];
	}

	if (!empty($cacheFile)) {
		log_install_high('cache','<[version]> ' . $cacti_upgrade_version . ' <[status]> ' . $status . ' <[sql]> ' . clean_up_lines($sql) . ' <[error]> ' . $error);
		file_put_contents($cacheFile, '<[version]> ' . $cacti_upgrade_version . ' <[status]> ' . $status . ' <[sql]> ' . clean_up_lines($sql) . ' <[error]> ' . $error . PHP_EOL, FILE_APPEND);
	}
}

function find_search_paths(string $os = 'unix') : array {
	if ($os == 'win32') {
		$search_suffix = ';';
		$search_slash  = '\\';
		$search_paths  = [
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
		];
	} else {
		$search_suffix = ':';
		$search_slash  = '';
		$search_paths  = [
			'/bin',
			'/sbin',
			'/usr/bin',
			'/usr/sbin',
			'/usr/local/bin',
			'/usr/local/sbin',
			'/usr/local/spine/bin',
			'/usr/spine/bin'
		];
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

	if (!empty(CACTI_PATH_PHP)) {
		$search_paths = array_merge(explode($search_suffix, CACTI_PATH_PHP), $search_paths);
	}

	// Filter out any blank lines and then make sure those remaining are unique
	$search_paths = array_unique(array_filter($search_paths, function ($value) { return $value !== ''; }));

	return $search_paths;
}

function db_install_swap_setting(string $old_setting, string $new_setting) : void {
	$exists = db_install_fetch_cell('SELECT COUNT(*) FROM settings WHERE name = ?', [$new_setting]);

	if (empty($exists['data'])) {
		db_install_execute('UPDATE `settings` SET name = ? WHERE name = ?', [$new_setting, $old_setting]);
	} else {
		$old_value = db_install_fetch_cell('SELECT value FROM settings WHERE NAME = ?', [$old_setting]);
		db_install_execute('UPDATE `settings` SET value = ? WHERE name = ?', [$old_value['data'], $new_setting]);
		db_install_execute('DELETE FROM `settings` WHERE name = ?', [$old_setting]);
	}
}

function find_best_path(string $binary_name) : string {
	$search_paths = find_search_paths(CACTI_SERVER_OS);

	if (cacti_sizeof($search_paths)) {
		foreach ($search_paths as $path) {
			$desired_path = $path . '/' . $binary_name;

			if ((@file_exists($desired_path)) && (@is_readable($desired_path))) {
				return $desired_path;
			}
		}
	}

	return '';
}

function install_setup_get_templates() : array {
	// Reading every package costs about 50 ms and the installer asks several
	// times per request, so read them once. The set is fixed for a request.
	static $info = null;

	if ($info !== null) {
		return $info;
	}

	if (CACTI_WEB) {
		ini_set('zlib.output_compression', '0');
	}

	$templates = [
		'ACME.xml.gz',
		'AKCP_Device.xml.gz',
		'APC_InfraStruXure_InRow_CRAC.xml.gz',
		'APC_InfraStruXure_PDU.xml.gz',
		'Apache_Webserver.xml.gz',
		'ArubaOS_switch.xml.gz',
		'Aruba_Instant_AP_Cluster.xml.gz',
		'Aruba_OSCX_switch_6x00.xml.gz',
		'Aruba_Wireless_Controller.xml.gz',
		'BayTech_PDU.xml.gz',
		'Cacti_Stats.xml.gz',
		'Cisco_Router.xml.gz',
		'Citrix_NetScaler_VPX.xml.gz',
		'Clearpass_policy_manager.xml.gz',
		'ESXi_Device.xml.gz',
		'Fortigate.xml.gz',
		'HPE_iLO.xml.gz',
		'HPE_NimbleAlletra_storage.xml.gz',
		'Generic_SNMP_Device.xml.gz',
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
	];

	$path      = CACTI_PATH_INSTALL . '/templates';
	$info      = [];
	$canUnpack = (extension_loaded('simplexml') && extension_loaded('zlib'));

	foreach ($templates as $xmlfile) {
		if ($canUnpack) {
			// Loading Template Information from package
			$filename = "compress.zlib://$path/$xmlfile";

			$xml = file_get_contents($filename);

			if ($xml === false) {
				continue;
			}

			$xmlget = simplexml_load_string($xml);
			$data   = to_array($xmlget);

			if (is_array($data['info']['author'])) {
				$data['info']['author'] = '1';
			}

			if (is_array($data['info']['email'])) {
				$data['info']['email'] = '2';
			}

			if (is_array($data['info']['description'])) {
				$data['info']['description'] = '3';
			}

			if (is_array($data['info']['homepage'])) {
				$data['info']['homepage'] = '4';
			}

			$data['info']['filename'] = $xmlfile;
			$data['info']['name']     = $xmlfile;
			$info[]                   = $data['info'];
		} else {
			// Loading Template Information from package
			$shell_output       = shell_exec(cacti_escapeshellcmd((string) read_config_option('path_php_binary')) . ' -q ' . cacti_escapeshellarg(CACTI_PATH_CLI . '/import_package.php') . ' --filename=' . cacti_escapeshellarg("/$path/$xmlfile") . ' --info');
			$myinfo             = @json_decode($shell_output !== false && $shell_output !== null ? $shell_output : '', true) ?? [];
			$myinfo['filename'] = $xmlfile;
			$myinfo['name']     = $xmlfile;
			$info[]             = $myinfo;
		}
	}

	return $info;
}

function install_setup_get_tables() : array|false {
	// ensure all tables are utf8 enabled
	$db_tables = get_cacti_base_tables();

	if ($db_tables === false) {
		return false;
	}

	$table_statuses = array_rekey(db_fetch_assoc('SELECT TABLE_NAME AS Name,
		ENGINE AS Engine,
		TABLE_ROWS AS `Rows`,
		TABLE_COLLATION AS Collation,
		ROW_FORMAT AS Row_format
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = DATABASE()'), 'Name', ['Engine', 'Rows', 'Collation', 'Row_format']);

	$t = [];

	foreach ($db_tables as $table) {
		$table_status = $table_statuses[$table] ?? false;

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

		if (!is_array($table_status) || $collation != '' || $engine != '' || $row_format != '') {
			$t[$table]['Name']       = $table;
			$t[$table]['Collation']  = is_array($table_status) ? ($table_status['Collation'] ?? '') : '';
			$t[$table]['Engine']     = is_array($table_status) ? ($table_status['Engine'] ?? '') : '';
			$t[$table]['Rows']       = $rows;
			$t[$table]['Row_format'] = is_array($table_status) ? ($table_status['Row_format'] ?? '') : '';
		}
	}

	return $t;
}

function to_array(SimpleXMLElement|false|string|array $data) : mixed {
	if (is_object($data)) {
		$data = get_object_vars($data);
	}

	return (is_array($data)) ? array_map(__FUNCTION__, $data) : $data;
}

/**
 * Here, we define each name, default value, type, and path check for each value
 * we want the user to input. The "name" field must exist in the 'settings' table for
 * this to work. Cacti also uses different default values depending on what OS it is
 * running on.
 */

function install_tool_path(string $name, array $defaultPaths) : mixed {
	global $settings;

	$os = CACTI_SERVER_OS;

	if (!isset($defaultPaths[$os])) {
		return false;
	}

	$tool = [
		'friendly_name' => $name,
		'description'   => __('Path for %s', $name),
		'method'        => 'filepath',
		'max_length'    => 255,
		'default'       => ''
	];

	log_install_debug('file', "$name: Locations ($os), Paths: " . clean_up_lines(var_export($defaultPaths, true)));

	if (isset($settings) && isset($settings['path']) && isset($settings['path']['path_' . $name])) {
		$tool = $settings['path']['path_' . $name];
	} elseif (isset($settings) && isset($settings['mail']) && isset($settings['mail'][$name])) {
		$tool = $settings['mail'][$name];
	}

	$which_tool = '';

	if (config_value_exists('path_' . $name)) {
		$which_tool = read_config_option('path_' . $name, true);
		log_install_high('file', "Using config location: $which_tool");
	}

	$defaultPath = '';

	if (empty($which_tool) && isset($defaultPaths[$os])) {
		$defaultPath = $defaultPaths[$os];
		$basename    = basename($defaultPath);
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

function install_file_paths() : array {
	global $settings;

	$input = [];

	// PHP Binary Path
	$input['path_php_binary'] = install_tool_path('php_binary',
		[
			'unix'  => '/bin/php',
			'win32' => 'c:/php/php.exe'
		]
	);

	// Workaround to support xampp
	if (CACTI_SERVER_OS == 'win32') {
		$paths = ['c:/php/php.exe', 'd:/php/php.exe', 'c:/xampp/php/php.exe', 'd:/xampp/php/php.exe'];

		foreach ($paths as $path) {
			if (file_exists($path)) {
				$input['path_php_binary']['default'] = $path;

				break;
			}
		}
	}

	// Composer Binary Path, optional since packaged releases ship include/vendor
	$input['path_composer'] = install_tool_path('composer',
		[
			'unix'  => '/usr/local/bin/composer',
			'win32' => 'c:/composer/composer.bat'
		]
	);

	$input['path_composer']['install_optional'] = true;

	// RRDtool Binary Path
	$input['path_rrdtool'] = install_tool_path('rrdtool',
		[
			'unix'  => '/usr/bin/rrdtool',
			'win32' => 'c:/rrdtool/rrdtool.exe'
		]
	);

	// snmpwalk Binary Path
	$input['path_snmpwalk'] = install_tool_path('snmpwalk',
		[
			'unix'  => '/usr/bin/snmpwalk',
			'win32' => 'c:/usr/bin/snmpwalk.exe'
		]
	);

	// snmpget Binary Path
	$input['path_snmpget'] = install_tool_path('snmpget',
		[
			'unix'  => '/usr/bin/snmpget',
			'win32' => 'c:/usr/bin/snmpget.exe'
		]
	);

	// snmpbulkwalk Binary Path
	$input['path_snmpbulkwalk'] = install_tool_path('snmpbulkwalk',
		[
			'unix'  => '/usr/bin/snmpbulkwalk',
			'win32' => 'c:/usr/bin/snmpbulkwalk.exe'
		]
	);

	// snmpgetnext Binary Path
	$input['path_snmpgetnext'] = install_tool_path('snmpgetnext',
		[
			'unix'  => '/usr/bin/snmpgetnext',
			'win32' => 'c:/usr/bin/snmpgetnext.exe'
		]
	);

	// snmptrap Binary Path
	$input['path_snmptrap'] = install_tool_path('snmptrap',
		[
			'unix'  => '/usr/bin/snmptrap',
			'win32' => 'c:/usr/bin/snmptrap.exe'
		]
	);

	// fping Binary Path
	$input['path_fping'] = install_tool_path('fping',
		[
			'unix'  => '/usr/sbin/fping',
			'win32' => 'c:/fping/fping.exe'
		]
	);

	// sendmail Binary Path
	$input['settings_sendmail_path'] = install_tool_path('settings_sendmail_path',
		[
			'unix'  => '/usr/sbin/sendmail',
		]
	);

	// spine Binary Path
	$input['path_spine'] = install_tool_path('spine',
		[
			'unix'  => '/usr/local/spine/bin/spine',
			'win32' => 'c:/spine/bin/spine.exe'
		]
	);

	// Workaround to support *BSD systems
	if (CACTI_SERVER_OS == 'unix') {
		$paths = ['/usr/local/spine/bin/spine', '/usr/local/bin/spine'];

		foreach ($paths as $path) {
			if (file_exists($path)) {
				$input['path_spine']['default'] = $path;

				break;
			}
		}
	}

	$input['path_spine_config'] = $settings['path']['path_spine_config'];

	// log file path
	if (!config_value_exists('path_cactilog')) {
		$input['path_cactilog'] = $settings['path']['path_cactilog'];
	} else {
		$input['path_cactilog']            = $settings['path']['path_cactilog'];
		$input['path_cactilog']['default'] = read_config_option('path_cactilog');
	}

	if (empty($input['path_cactilog']['default'])) {
		$input['path_cactilog']['default'] = CACTI_PATH_LOG . '/cacti.log';
	}

	// stderr log file path
	if (!config_value_exists('path_cactilog')) {
		$input['path_stderrlog'] = $settings['path']['path_stderrlog'];

		if (empty($input['path_stderrlog']['default'])) {
			$input['path_stderrlog']['default'] = CACTI_PATH_LOG . '/cacti.stderr.log';
		}
	} else {
		$input['path_stderrlog']            = $settings['path']['path_stderrlog'];
		$input['path_stderrlog']['default'] = read_config_option('path_stderrlog');
	}

	// RRDtool Version
	if ((@file_exists($input['path_rrdtool']['default'])) && ((CACTI_SERVER_OS == 'win32') || (is_executable($input['path_rrdtool']['default'])))) {
		$input['rrdtool_version'] = $settings['general']['rrdtool_version'] ?? [];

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

function remote_update_config_file() : string {
	global $rdatabase_type, $rdatabase_hostname, $rdatabase_username,
	$rdatabase_password, $rdatabase_default, $rdatabase_type, $rdatabase_port, $rdatabase_retries,
	$rdatabase_ssl, $rdatabase_ssl_key, $rdatabase_ssl_cert, $rdatabase_ssl_ca, $rdatabase_ssl_capath, $rdatabase_ssl_verify_server_cert;

	global $database_type, $database_hostname, $database_username,
	$database_password, $database_default, $database_type, $database_port, $database_retries,
	$database_ssl, $database_ssl_key, $database_ssl_cert, $database_ssl_ca,
	$database_ssl_capath, $database_ssl_verify_server_cert;

	$failure     = '';
	$config_file = CACTI_PATH_INCLUDE . '/config.php';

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
		$rdatabase_ssl_ca,
		$rdatabase_ssl_capath,
		$rdatabase_ssl_verify_server_cert
	);

	if (is_object($connection)) {
		if (function_exists('gethostname')) {
			$hostname = gethostname();
		} else {
			$hostname = php_uname('n');
		}

		// Check for an existing poller
		$poller_id = db_fetch_cell_prepared('SELECT id
			FROM poller
			WHERE hostname = ?',
			[$hostname], '', true, $connection);

		if (empty($poller_id)) {
			$save['name']                  = __('New Poller');
			$save['hostname']              = $hostname;
			$save['dbdefault']             = $database_default;
			$save['dbhost']                = $database_hostname;
			$save['dbuser']                = $database_username;
			$save['dbpass']                = $database_password;
			$save['dbport']                = $database_port;
			$save['dbretries']             = $database_retries;
			$save['dbssl']                 = $database_ssl ? 'on' : '';
			$save['dbsslkey']              = $database_ssl_key;
			$save['dbsslcert']             = $database_ssl_cert;
			$save['dbsslca']               = $database_ssl_ca;
			$save['dbsslcapath']           = $database_ssl_capath;
			$save['dbsslverifyservercert'] = $database_ssl_verify_server_cert ? 'on' : '';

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
 * set_install_config_option - Set a config option into the local database only
 *
 * @param string $name  The name of the configuration setting as specified $settings array
 * @param mixed  $value The values to be saved
 */
function set_install_config_option(string $name, mixed $value) : void {
	global $local_db_cnn_id;

	// some additional extension checks
	switch($name) {
		case 'path_cactilog':
			$extension = pathinfo($value, PATHINFO_EXTENSION);

			if ($extension != 'log') {
				$value = CACTI_PATH_BASE . '/log/cacti.log';
			}

			break;
		case 'path_stderrlog':
			$extension = pathinfo($value, PATHINFO_EXTENSION);

			if ($extension != 'log') {
				$value = CACTI_PATH_BASE . '/log/cacti.stderr.log';
			}

			break;
	}

	if (is_object($local_db_cnn_id)) {
		db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', [$name, $value], false, $local_db_cnn_id);
	} else {
		set_config_option($name, $value);
	}
}

function import_colors() : bool {
	if (!file_exists(__DIR__ . '/colors.csv')) {
		return false;
	}

	$contents = file(__DIR__ . '/colors.csv');

	$colors = [];

	if (is_array($contents) && cacti_count($contents)) {
		foreach ($contents as $line) {
			$line = trim($line);

			if ($line == '') {
				continue;
			}

			$parts = str_getcsv($line, ',', '"', '');

			if (cacti_sizeof($parts) < 3) {
				continue;
			}

			$hex  = $parts[1];
			$name = $parts[2];

			if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
				continue;
			}

			$colors[$hex] = $name;
		}
	}

	foreach (array_chunk($colors, 250, true) as $chunk) {
		$placeholders = [];
		$params       = [];

		foreach ($chunk as $hex => $name) {
			$placeholders[] = '(?, ?, ?)';
			$params[]       = $name;
			$params[]       = $hex;
			$params[]       = 'on';
		}

		db_execute_prepared('INSERT INTO colors (name, hex, read_only) VALUES ' .
			implode(', ', $placeholders) . '
			ON DUPLICATE KEY UPDATE name = VALUES(name), read_only = VALUES(read_only)',
			$params);
	}

	return true;
}

function log_install_debug(string $section, string $text, bool $background = false) : void {
	log_install_and_file(POLLER_VERBOSITY_DEBUG, $text, $section, $background);
}

function log_install_low(string $section, string $text, bool $background = false) : void {
	log_install_and_file(POLLER_VERBOSITY_LOW, $text, $section, $background);
}

function log_install_medium(string $section, string $text, bool $background = false) : void {
	log_install_and_file(POLLER_VERBOSITY_MEDIUM, $text, $section, $background);
}

function log_install_high(string $section, string $text, bool $background = false) : void {
	log_install_and_file(POLLER_VERBOSITY_HIGH, $text, $section, $background);
}

function log_install_always(string $section, string $text, bool $background = false) : void {
	log_install_and_file(POLLER_VERBOSITY_NONE, $text, $section, $background);
}

function log_install_and_file(int $level, string $text, string $section = '', bool $background = false) : void {
	$level = log_install_level_sanitize($level);
	$name  = 'INSTALL:';

	if (!empty($section)) {
		$name = 'INSTALL-' . cacti_strtoupper($section) . ':';
	}

	cacti_log(log_install_level_name($level) . ': ' . $text, false, $name, $level);

	log_install_to_file($section, $text, FILE_APPEND, $level);

	if ($background) {
		set_config_option('install_updated', microtime(true));
	}
}

function log_install_section_level(string $section) : int {
	$log_level   = POLLER_VERBOSITY_NONE;
	$log_install = log_install_level('log_install', POLLER_VERBOSITY_NONE);
	$log_section = log_install_level('log_install_' . $section, POLLER_VERBOSITY_NONE);

	if ($log_install > $log_level) {
		$log_level = $log_install;
	}

	if ($log_section > $log_level) {
		$log_level = $log_section;
	}

	return $log_level;
}

function log_install_level(string $option, int $default_level) : int {
	$level = read_config_option($option, true);

	return log_install_level_sanitize($level, $default_level, $option);
}

// TODO: Why is option passed to this function?
function log_install_level_sanitize(mixed $level, int $default_level = POLLER_VERBOSITY_NONE, string $option = '') : int {
	if ($level === '' || $level === null || $level == 0) {
		$level = $default_level;
	}

	if ($level < POLLER_VERBOSITY_NONE) {
		print 'Level too low - "' . $level . '"' . PHP_EOL;
		$level = POLLER_VERBOSITY_NONE;
	} elseif ($level > POLLER_VERBOSITY_DEBUG) {
		print 'Level too high - "' . $level . '"' . PHP_EOL;
		$level = POLLER_VERBOSITY_DEBUG;
	}

	return $level;
}

function log_install_level_name(int $level) : string {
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

function log_install_to_file(string $section, string $data, int $flags = FILE_APPEND, int $level = POLLER_VERBOSITY_DEBUG, bool $force = false) : void {
	global $debug;
	$log_level = log_install_section_level($section);

	$can_log     = $level <= $log_level;
	$day         = date('Y-m-d');
	$time        = date('H:i:s');
	$levelname   = log_install_level_name($level);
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
		file_put_contents(CACTI_PATH_LOG . '/' . $logfile . '.log', sprintf($format_log1, $day, $time, $levelname, $data, PHP_EOL), $flags);
		file_put_contents(CACTI_PATH_LOG . '/install-complete.log', sprintf($format_log2, $day, $time, $sectionname, $levelname, $data, PHP_EOL), $flags);
	}
}

/**
 * repair_automation() - Repairs mangled automation graph rules based
 * upon the change in the way that Cacti imports the Graph Templates after
 * Cacti 1.2.4.
 */
function repair_automation() : void {
	log_install_always('', 'Repairing Automation Rules');

	$hash_array = [
		[
			'name'                 => 'Traffic 64 bit Server',
			'automation_id'        => 1,
			'snmp_query_graph_id'  => 9,
			'snmp_query_id'        => 1,
			'snmp_query_hash'      => 'd75e406fdeca4fcef45b8be3a9a63cbc',
			'snmp_query_graph_hash'=> 'ab93b588c29731ab15db601ca0bc9dec',
		],
		[
			'name'                 => 'Traffic 64 bit Server Linux',
			'automation_id'        => 2,
			'snmp_query_graph_id'  => 9,
			'snmp_query_id'        => 1,
			'snmp_query_hash'      => 'd75e406fdeca4fcef45b8be3a9a63cbc',
			'snmp_query_graph_hash'=> 'ab93b588c29731ab15db601ca0bc9dec',
		],
		[
			'name'                 => 'Disk Space',
			'automation_id'        => 3,
			'snmp_query_graph_id'  => 18,
			'snmp_query_id'        => 8,
			'snmp_query_hash'      => '9343eab1f4d88b0e61ffc9d020f35414',
			'snmp_query_graph_hash'=> '46c4ee688932cf6370459527eceb8ef3',
		]
	];

	foreach ($hash_array as $item) {
		$exists = db_fetch_row_prepared('SELECT *
			FROM automation_graph_rules
			WHERE id = ?
			AND name = ?',
			[
				$item['automation_id'],
				$item['name']
			]
		);

		if (cacti_sizeof($exists)) {
			$exists_snmp_query_id = db_fetch_cell_prepared('SELECT id
				FROM snmp_query
				WHERE hash = ?',
				[$item['snmp_query_hash']]);

			$exists_snmp_query_graph_id = db_fetch_cell_prepared('SELECT id
				FROM snmp_query_graph
				WHERE hash = ?',
				[$item['snmp_query_graph_hash']]);

			db_execute_prepared('UPDATE automation_graph_rules
				SET snmp_query_id = ?, graph_type_id = ?
				WHERE id = ?',
				[
					$exists_snmp_query_id,
					$exists_snmp_query_graph_id,
					$item['automation_id']
				]
			);
		}
	}
}

function install_full_sync() : array {
	include_once(CACTI_PATH_LIBRARY . '/poller.php');

	$pinterval = read_config_option('poller_interval');
	$gap_time  = $pinterval * 2;

	// counter arrays
	$failed    = [];
	$success   = [];
	$skipped   = [];
	$timeout   = [];

	$pollers = db_fetch_assoc('SELECT id, status, UNIX_TIMESTAMP() - UNIX_TIMESTAMP(last_update) AS gap
		FROM poller
		WHERE id > 1
		AND disabled = ""');

	log_install_always('sync', 'Found ' . cacti_sizeof($pollers) . ' poller(s) to sync');

	// Decide once whether this run replicates. The flag stops a rerun of the
	// installer from replicating again, so it is set after the loop: setting it
	// inside would make every poller after the first read it as already done.
	$replicate = read_config_option('disable_full_sync_on_upgrade') == '' && read_config_option('install_replicate', true) == '';
	$attempted = false;

	if (is_array($pollers) && cacti_sizeof($pollers)) {
		foreach ($pollers as $poller) {
			log_install_debug('sync', 'Poller ' . $poller['id'] . ' has a status of ' . $poller['status'] . ' with gap ' . $poller['gap']);

			if (($poller['status'] == POLLER_STATUS_NEW) ||
				($poller['status'] == POLLER_STATUS_DOWN) ||
				($poller['status'] == POLLER_STATUS_HEARTBEAT) ||
				($poller['status'] == POLLER_STATUS_RECOVERING) ||
				($poller['status'] == POLLER_STATUS_DISABLED)) {
				$skipped[] = $poller['id'];
			} elseif ($poller['gap'] < $gap_time) {
				log_install_medium('sync', 'Replicating to Poller ' . $poller['id']);

				if ($replicate) {
					$attempted = true;

					try {
						$replicated = replicate_out($poller['id']);
					} catch (Throwable $e) {
						// One collector must not fail the whole install, which has
						// already recorded its version by the time collectors are synced.
						log_install_always('sync', 'Replication to Poller ' . $poller['id'] . ' raised: ' . $e->getMessage());
						$replicated = false;
					}

					if ($replicated) {
						log_install_debug('sync', 'Completed replication to Poller ' . $poller['id']);
						$success[] = $poller['id'];

						db_execute_prepared('UPDATE poller
							SET last_sync = NOW()
							WHERE id = ?',
							[$poller['id']]);
					} else {
						log_install_debug('sync', 'Failed replication to Poller ' . $poller['id']);
						$failed[] = $poller['id'];
					}
				} else {
					log_install_low('sync', 'Database replication skipped for Poller ' . $poller['id']);
				}
			} else {
				$timeout[] = $poller['id'];
			}
		}
	}

	if ($attempted) {
		set_config_option('install_replicate', 1);
	}

	log_install_debug('sync', 'Success: ' . cacti_sizeof($success) . ', Failed: ' . cacti_sizeof($failed) . ', Skipped: ' . cacti_sizeof($skipped) . ', Total: ' . cacti_sizeof($pollers));

	return [
		'success' => $success,
		'failed'  => $failed,
		'skipped' => $skipped,
		'timeout' => $timeout,
		'total'   => cacti_sizeof($pollers)
	];
}

/**
 * Verify shipped columns with one metadata query, permitting site/plugin additions.
 *
 * A new installation must have every column cacti.sql declares. After an
 * upgrade, every column that the migrations of this run asked to add must
 * exist: db_install_add_column(), db_install_change_column(),
 * db_install_update_table(), db_install_execute() and
 * db_install_record_execute() record them as the migrations run, so columns
 * built in loops or from variables are included. Other missing columns were
 * already missing from the source installation, for example from tables an
 * old release created that no migration extends; they are logged as a warning
 * and returned in $drift instead of blocking the upgrade. A recorded column
 * blocks even when its whole table is missing: cli/upgrade_database.php has no
 * missing-table check, and the web installer reports missing tables first.
 *
 * @param bool         $upgrade whether the migrations of this run were recorded
 * @param list<string> $drift   set to the missing columns that do not block, as table.column
 */
function install_verify_schema_columns(bool $upgrade = false, array &$drift = []) : string {
	require_once CACTI_PATH_LIBRARY . '/Installer/SchemaRequirements.php';
	$schema = file_get_contents(CACTI_PATH_BASE . '/cacti.sql');

	if ($schema === false) {
		return __('Unable to read the shipped Cacti schema. Restore cacti.sql before retrying.');
	}

	try {
		$required = \Cacti\Installer\SchemaRequirements::fromSql($schema);
	} catch (InvalidArgumentException) {
		return __('The shipped Cacti schema is incomplete. Restore cacti.sql before retrying.');
	}

	$columns = db_fetch_assoc('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()');

	if (!is_array($columns)) {
		return __('Unable to read database column metadata after migration.');
	}

	$missing = $required->missing(array_values($columns));
	$drift   = [];

	if ($upgrade && $missing !== []) {
		$recorded = install_recorded_columns();
		$drift    = array_values(array_diff($missing, $recorded));
		$missing  = array_values(array_intersect($missing, $recorded));

		if ($drift !== []) {
			log_install_always('', 'WARNING: ' . __('Columns missing since before this upgrade, which no migration adds: %s', implode(', ', $drift)));
		}
	}

	return $missing === [] ? '' : __('The Cacti database schema is incomplete. Missing required columns: %s', implode(', ', $missing));
}

/**
 * Check provider parameters and existing users' provider mappings without exposing credentials.
 *
 * Returns a blocking error for configuration that cannot be trusted at login.
 * Mappings that already deny the affected logins go to $warnings instead,
 * so the upgrade completes and the administrator is told what to repair.
 *
 * @param array<string, list<int>> $warnings set to the provider and realm IDs needing repair
 */
function install_verify_authentication(array &$warnings = []) : string {
	require_once CACTI_PATH_LIBRARY . '/Installer/AuthenticationRequirements.php';
	$warnings  = [];
	$providers = db_fetch_assoc('SELECT id, type, enabled, parameters FROM login_providers');
	$realms    = db_fetch_assoc("SELECT DISTINCT realm FROM user_auth WHERE enabled = 'on' AND realm >= 1000");

	if (!is_array($providers) || !is_array($realms)) {
		return __('Unable to verify authentication configuration after migration.');
	}

	$checker  = new \Cacti\Installer\AuthenticationRequirements();
	$errors   = $checker->errors(array_values($providers));
	$warnings = $checker->warnings(array_values($providers), array_map('intval', array_column($realms, 'realm')));

	return $errors === [] ? '' : __('Authentication configuration needs recovery: %s', implode(' ', $errors));
}

/**
 * Messages for the problems an otherwise successful run left behind.
 *
 * @return list<string> translated messages, empty when there is nothing to report
 */
function install_completion_messages(\Cacti\Installer\CompletionWarnings $report) : array {
	$messages = [];

	foreach ($report->collectors as $state => $ids) {
		$messages[] = __('Collector synchronization needs attention (%s): IDs %s. Run a manual full synchronization after checking collector status.', $state, implode(', ', $ids));
	}

	if (isset($report->authentication['ldap_without_server'])) {
		$messages[] = __('LDAP Login Providers with no server configured: IDs %s. Their users cannot log in until a server is set under Configuration > Login Providers.', implode(', ', $report->authentication['ldap_without_server']));
	}

	if (isset($report->authentication['realms_without_provider'])) {
		$messages[] = __('Enabled users belong to login realms with no Login Provider: realms %s. They cannot log in until they are moved to an existing realm or the provider is recreated.', implode(', ', $report->authentication['realms_without_provider']));
	}

	return $messages;
}
