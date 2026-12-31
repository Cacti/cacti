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
 * Handles the do hook. Used as part of Cacti's lib functionality.
 *
 * @param string $name The name.
 *
 * @return array An array of results.
 */
function do_hook($name) {
	$data = func_get_args();
	$data = api_plugin_hook($name, $data);
	return $data;
}

/**
 * Handles the do hook function. Used as part of Cacti's lib functionality.
 *
 * @param string $name The name.
 * @param mixed $parm The parm.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function do_hook_function($name,$parm=NULL) {
	return api_plugin_hook_function($name, $parm);
}

/**
 * API helper that handles user realm auth. Used as part of Cacti's lib functionality.
 *
 * @param string $filename The filename.
 *
 * @return bool True on success, false otherwise.
 */
function api_user_realm_auth($filename = '') {
	return api_plugin_user_realm_auth($filename);
}

/**
 * Validates that a plugin hook callback belongs to an approved internal handler or
 * is a user-defined function declared inside the validated plugin directory.
 *
 * @param string $plugin_name The plugin directory name or 'internal'.
 * @param string $function_name The candidate PHP callback function name.
 *
 * @return bool True if the callback is permitted, false otherwise.
 */
function api_plugin_callback_is_allowed($plugin_name, $function_name) {
	$internal_callbacks = array('plugin_config_arrays' => true, 'plugin_draw_navigation_text' => true);

	if (!is_string($plugin_name) || !is_string($function_name) || $function_name === '') {
		return false;
	}

	if ($plugin_name === 'internal') {
		return isset($internal_callbacks[$function_name]);
	}

	if (!function_exists($function_name)) {
		return false;
	}

	$plugin_dir = cacti_plugin_path($plugin_name);
	if ($plugin_dir === false) {
		return false;
	}

	try {
		$rf = new \ReflectionFunction($function_name);
	} catch (\ReflectionException $e) {
		return false;
	}

	if ($rf->isInternal()) {
		return false;
	}

	$decl_file = $rf->getFileName();
	if (!is_string($decl_file) || $decl_file === '') {
		return false;
	}

	return cacti_path_is_within($decl_file, $plugin_dir);
}

/**
 * This function executes a hook. Used as part of Cacti's lib functionality.
 *
 * @param string $name Name of hook to fire.
 *
 * @return mixed $data.
 */
function api_plugin_hook($name) {
	global $config, $plugin_hooks, $plugins_integrated;

	static $hook_cache = array();

	$args = func_get_args();
	$ret = '';

	if (defined('IN_CACTI_INSTALL') || !db_table_exists('plugin_hooks')) {
		return $args;
	}

	if (!isset($hook_cache[$name])) {
		/* order the plugins by order */
		$result = db_fetch_assoc_prepared('SELECT ph.name, ph.file, ph.function
			FROM plugin_hooks AS ph
			LEFT JOIN plugin_config AS pc
			ON pc.directory = ph.name
			WHERE ph.status = 1
			AND hook = ?
			ORDER BY pc.id ASC',
			array($name),
			true
		);

		$hook_cache[$name] = $result;
	} else {
		$result = $hook_cache[$name];
	}

	if (!empty($result)) {
		foreach ($result as $hdata) {
			$plugin_name = $hdata['name'];
			$plugin_file = $hdata['file'];

			if (!in_array($plugin_name, $plugins_integrated, true)) {
				$plugin_func = $hdata['function'];
				$debounce    = 'mpf_' . $plugin_name . '_' . $plugin_func;

				if ($plugin_name !== 'internal') {
					$full_path = ($plugin_file !== '') ? cacti_plugin_path($plugin_name, $plugin_file) : false;

					if ($full_path === false || !is_file($full_path)) {
						cacti_log("ERROR: Attempted inclusion of invalid plugin file $plugin_file from $plugin_name with the hook name $name", false, 'SECURITY');
						continue;
					}

					if (is_file($full_path)) {
						include_once($full_path);
					}
				}

				if (function_exists($plugin_func)) {
					if (!api_plugin_callback_is_allowed($plugin_name, $plugin_func)) {
						cacti_log("ERROR: Blocked unauthorized plugin hook callback $plugin_func from $plugin_name for hook $name", false, 'SECURITY');
						continue;
					}

					api_plugin_run_plugin_hook($name, $plugin_name, $plugin_func, $args);
				} else if (debounce_run_notification($debounce)) {
					cacti_log(sprintf('WARNING: Function "%s" does not exist in %s/%s for hook "%s"' . PHP_EOL, $plugin_func, $plugin_name, $plugin_file, $name), false, 'PLUGIN', POLLER_VERBOSITY_MEDIUM);
				}
			}
		}
	}

	/* Variable-length argument lists have a slight problem when */
	/* passing values by reference. Pity. This is a workaround.  */
	return $args;
}

/**
 * API helper that handles plugin hook function. Used as part of Cacti's lib functionality.
 *
 * @param string $name The name.
 * @param mixed $parm The parm.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function api_plugin_hook_function($name, $parm = NULL) {
	global $config, $plugin_hooks, $plugins_integrated;

	static $hook_cache = array();

	$ret = $parm;

	if (defined('IN_CACTI_INSTALL') || !db_table_exists('plugin_hooks')) {
		return $ret;
	}

	if (!isset($hook_cache[$name])) {
		/* order the plugins by order */
		$result = db_fetch_assoc_prepared('SELECT ph.name, ph.file, ph.function
			FROM plugin_hooks AS ph
			LEFT JOIN plugin_config AS pc
			ON pc.directory = ph.name
			WHERE ph.status = 1
			AND hook = ?
			ORDER BY pc.id ASC',
			array($name),
			true
		);

		$hook_cache[$name] = $result;
	} else {
		$result = $hook_cache[$name];
	}

	if (empty($ret)) {
		$null_ret = true;
	} else {
		$null_ret = false;
	}

	if (!empty($result)) {
		foreach ($result as $hdata) {
			if (!in_array($hdata['name'], $plugins_integrated)) {
				$p[] = $hdata['name'];

				if ($hdata['name'] !== 'internal') {
					$plugin_include = ($hdata['file'] !== '') ? cacti_plugin_path($hdata['name'], $hdata['file']) : false;

					if ($plugin_include === false || !is_file($plugin_include)) {
						cacti_log("ERROR: Attempted inclusion of invalid plugin file {$hdata['file']} from {$hdata['name']} with the hook name $name", false, 'SECURITY');
						continue;
					}

					if (is_file($plugin_include)) {
						include_once($plugin_include);
					}
				}

				$function = $hdata['function'];

				if (function_exists($function)) {
					if (!api_plugin_callback_is_allowed($hdata['name'], $function)) {
						cacti_log("ERROR: Blocked unauthorized plugin hook callback $function from {$hdata['name']} for hook $name", false, 'SECURITY');
						continue;
					}

					if (is_array($ret)) {
						$is_array = true;
					} else {
						$is_array = false;
					}

					$ret = api_plugin_run_plugin_hook_function($name, $hdata['name'], $function, $ret);

					if (($is_array && !is_array($ret)) || ($ret == null && $null_ret === false)) {
						if (cacti_sizeof($result) > 1) {
							cacti_log(sprintf("WARNING: Plugin hook '%s' from Plugin '%s' must return the calling array or variable, and it is not doing so.  Please report this to the Plugin author.", $function, $hdata['name']), false, 'PLUGIN');
						}
					}
				}
			}
		}
	}

	/* Variable-length argument lists have a slight problem when */
	/* passing values by reference. Pity. This is a workaround.  */
	return $ret;
}

/**
 * API helper that handles plugin run plugin hook. Used as part of Cacti's lib functionality.
 *
 * @param string $hook The hook.
 * @param string $plugin The plugin.
 * @param string $function The function.
 * @param mixed $args The args.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function api_plugin_run_plugin_hook($hook, $plugin, $function, $args) {
	global $config, $menu;

	if ($config['poller_id'] > 1) {
		// Let's control the menu
		$orig_menu = $menu;

		$required_capabilities = array(
			// Poller related
			'poller_top'               => array('remote_collect'),              // Poller Top, api_plugin_hook
			'poller_bottom'            => array('remote_poller'),               // Poller execution, api_plugin_hook
			'update_host_status'       => array('remote_collect'),              // Processing poller output, api_plugin_hook
			'poller_output'            => array('remote_collect'),              // Poller output activities
			'poller_finishing'         => array('remote_collect'),              // Poller post processing, api_plugin_hook
			'poller_exiting'           => array('remote_collect'),              // Poller exception handling, api_plugin_hook

			// GUI Related
			'page_head'                => array('online_view', 'offline_view'), // Navigation, api_plugin_hook
			'top_header_tabs'          => array('online_view', 'offline_view'), // Top Tabs, api_plugin_hook
			'top_graph_header_tabs'    => array('online_view', 'offline_view'), // Top Tabs, api_plugin_hook
			'graph_buttons'            => array('online_view', 'offline_view'), // Buttons by graphs, api_plugin_hook
			'graphs_new_top_links'     => array('online_mgmt', 'offline_mgmt'), // Buttons by graphs, api_plugin_hook
			'page_head'                => array('online_view', 'offline_view')  // Content, api_plugin_hook
		);

		$plugin_capabilities = api_plugin_remote_capabilities($plugin);

		if ($plugin_capabilities === false) {
			$function($args);
		} elseif (api_plugin_hook_is_remote_collect($hook, $plugin, $required_capabilities)) {
			if (api_plugin_status_run($hook, $required_capabilities, $plugin_capabilities, $plugin)) {
				$function($args);
			}
		} elseif (isset($required_capabilities[$hook])) {
			if (api_plugin_status_run($hook, $required_capabilities, $plugin_capabilities, $plugin)) {
				$function($args);
			}
		} elseif ($config['connection'] == 'online' ||
			((api_plugin_has_capability($plugin, 'offline_mgmt') || api_plugin_has_capability($plugin, 'offline_view'))
			&& $config['connection'] != 'online')) {
			$function($args);
		} else {
			// Don't run as they are not required
		}

		// See if we need to restore the menu to original
		$remote_hooks = array(
			'config_arrays',
			'config_insert',
		);

		if (in_array($hook, $remote_hooks) && ($config['connection'] == 'offline' || $config['connection'] == 'recovery')) {
			if (!api_plugin_has_capability($plugin, 'offline_mgmt')) {
				if ($orig_menu !== $menu) {
					$menu = $orig_menu;
				}
			}
		}
	} else {
		$function($args);
	}

	return $args;
}

/**
 * API helper that handles plugin run plugin hook function. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $hook The hook.
 * @param string $plugin The plugin.
 * @param string $function The function.
 * @param mixed $ret The ret.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function api_plugin_run_plugin_hook_function($hook, $plugin, $function, $ret) {
	global $config;

	if ($config['poller_id'] > 1) {
		$required_capabilities = array(
			// Poller related
			'poller_output'            => array('remote_collect'),              // Processing poller output, api_plugin_hook_function
			'cacti_stats_update'       => array('remote_collect'),              // Updating Cacti stats

			// GUI Related
			'top_header'               => array('online_view', 'offline_view'), // Top Tabs, api_plugin_hook_function
			'top_graph_header'         => array('online_view', 'offline_view'), // Top Tabs, api_plugin_hook_function
			'rrd_graph_graph_options'  => array('online_view', 'offline_view'), // Buttons by graphs, api_plugin_hook_function
			'data_sources_table'       => array('online_mgmt', 'offline_mgmt'), // Buttons by graphs, api_plugin_hook_function

			'device_action_array'      => array('online_mgmt', 'offline_mgmt'), // Actions Dropdown, api_plugin_hook_function
			'data_source_action_array' => array('online_mgmt', 'offline_mgmt'), // Actions Dropdown, api_plugin_hook_function
			'graphs_action_array'      => array('online_mgmt', 'offline_mgmt'), // Actions Dropdown, api_plugin_hook_function
		);

		$plugin_capabilities = api_plugin_remote_capabilities($plugin);

		if ($plugin_capabilities === false) {
			// we will run if capabilities are not set
			$ret = $function($ret);
		} elseif (api_plugin_hook_is_remote_collect($hook, $plugin, $required_capabilities)) {
			// run if hook is remote_collect and we support it
			if (api_plugin_status_run($hook, $required_capabilities, $plugin_capabilities, $plugin)) {
				$ret = $function($ret);
			}
		} elseif (isset($required_capabilities[$hook])) {
			// run if hook is remote_collect and we support it
			if (api_plugin_status_run($hook, $required_capabilities, $plugin_capabilities, $plugin)) {
				$ret = $function($ret);
			}
		} else {
			$ret = $function($ret);
		}
	} else {
		$ret = $function($ret);
	}

	return $ret;
}

/**
 * API helper that handles plugin hook is remote collect. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $hook The hook.
 * @param string $plugin The plugin.
 * @param array $required_capabilities The required capabilities.
 *
 * @return bool True on success, false otherwise.
 */
function api_plugin_hook_is_remote_collect($hook, $plugin, $required_capabilities) {
	if (isset($required_capabilities[$hook])) {
		foreach($required_capabilities[$hook] as $capability) {
			if (strpos($capability, 'remote_collect') !== false) {
				return true;
			}
		}
	}

	return false;
}

/**
 * API helper that handles plugin get dependencies. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function api_plugin_get_dependencies($plugin) {
	$file = cacti_plugin_path($plugin, 'INFO');

	$returndeps = array();

	if ($file !== false && file_exists($file)) {
		$info = parse_ini_file($file, true, INI_SCANNER_RAW);

		if (isset($info['info']['requires']) && trim($info['info']['requires']) != '') {
			$parts = explode(' ', trim($info['info']['requires']));

			foreach ($parts as $p) {
				$vparts = explode(':', $p);
				if (isset($vparts[1])) {
					$returndeps[$vparts[0]] = $vparts[1];
				} else {
					$returndeps[$p] = true;
				}
			}

			return $returndeps;
		}
	}

	return false;
}

/**
 * API helper that handles plugin minimum version. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 * @param string $version The version.
 *
 * @return bool True on success, false otherwise.
 */
function api_plugin_minimum_version($plugin, $version) {
	if (strlen($version)) {
		$plugin_version = db_fetch_cell_prepared('SELECT version
			FROM plugin_config
			WHERE directory = ?',
			array($plugin));

		$result = cacti_version_compare($version, $plugin_version, '<=');
	} else {
		$plugin_version = '<not read>';
		$result = true;
	}

	return $result;
}

/**
 * API helper that handles plugin installed. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return bool True on success, false otherwise.
 */
function api_plugin_installed($plugin) {
	$plugin_data = db_fetch_row_prepared('SELECT directory, status
		FROM plugin_config
		WHERE directory = ?',
		array($plugin));

	if (cacti_sizeof($plugin_data)) {
		if ($plugin_data['status'] >= 1) {
			return true;
		}
	}

	return false;
}

/**
 * API helper that handles plugin remote capabilities. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function api_plugin_remote_capabilities($plugin) {
	global $config, $info_data;

	if ($plugin == 'internal') {
		return 'online_view:1 online_mgmt:1 offline_view:1 offline_mgmt:1 remote_collect:1';
	}

	$file = cacti_plugin_path($plugin, 'INFO');

	if (!isset($info_data[$plugin])) {
		if ($file !== false && file_exists($file)) {
			$info = parse_ini_file($file, true, INI_SCANNER_RAW);

			if (cacti_sizeof($info)) {
				$info_data[$plugin] = $info['info'];
			}
		}
	}

	if (isset($info_data[$plugin]) && isset($info_data[$plugin]['capabilities'])) {
		return $info_data[$plugin]['capabilities'];
	} else {
		return 'online_view:0 online_mgmt:0 offline_view:0 offline_mgmt:0 remote_collect:0';
	}

	return false;
}

/**
 * API helper that handles plugin has capability. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 * @param string $capability The capability.
 *
 * @return bool True on success, false otherwise.
 */
function api_plugin_has_capability($plugin, $capability) {
	$capabilities = api_plugin_remote_capabilities($plugin);

	if (strpos($capabilities, "$capability:1") !== false) {
		return true;
	} else {
		return false;
	}
}

/**
 * API helper that handles plugin status run. Used as part of Cacti's lib functionality.
 *
 * @param string $hook The hook.
 * @param array $required_capabilities The required capabilities.
 * @param string $plugin_capabilities The plugin capabilities.
 * @param string $plugin The plugin.
 *
 * @return bool True on success, false otherwise.
 */
function api_plugin_status_run($hook, $required_capabilities, $plugin_capabilities, $plugin = '') {
	global $config;

	$status = $config['connection'];

	if ($plugin == '') {
		cacti_log('WARNING: The function \'api_plugin_status_run\' API has changed.  Please add the $plugin attribute to the last position', false, 'PLUGIN');
		$plugin = 'Unknown';
	}

	// Don't run if not a supported hook
	if (!isset($required_capabilities[$hook])) {
		cacti_log(sprintf('WARNING: Not running hook %s for plugin %s as its not a supported Remote Hook', $hook, $plugin), false, 'PLUGIN');

		return false;
	}

	foreach($required_capabilities[$hook] as $capability) {
		if ($capability == 'remote_collect') {
			if (strpos($plugin_capabilities, "$capability:1") !== false) {
				return true;
			}
		} elseif ($capability == 'remote_poller') {
			if (strpos($plugin_capabilities, "$capability:1") !== false) {
				return true;
			}
		} elseif ($status == 'online' && strpos($capability, 'online') === false) {
			continue;
		} elseif (($status == 'offline' || $status == 'recovery') && strpos($capability, 'offline') === false) {
			continue;
		}

		if (strpos($plugin_capabilities, "$capability:1") !== false) {
			return true;
		}

		switch($capability) {
			case 'offline_view': // if the plugin has mgmt, it's assumed to have view
				if (strpos($plugin_capabilities, 'offline_mgmt:1') !== false) {
					return true;
				}

				break;
			case 'online_view': // if the plugin has mgmt, it's assumed to have view
				if (strpos($plugin_capabilities, 'offline_mgmt:1') !== false) {
					return true;
				}

				break;
			default:
				break;
		}
	}

	return false;
}

/**
 * API helper that handles plugin DB table create and update.
 * Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 * @param string $table The table.
 * @param array $data The data.
 *
 * @return void No value is returned.
 */
function api_plugin_db_table_create($plugin, $table, $data) {
	global $config;

	include_once($config['library_path'] . '/database.php');

	if (!db_is_safe_identifier($table)) {
		cacti_log('ERROR: Plugin table creation rejected an invalid table identifier.', false, 'PLUGIN');

		return;
	}

	if (!db_table_exists($table, false)) {
		if (db_table_create($table, $data)) {
			db_execute_prepared("REPLACE INTO plugin_db_changes
				(plugin, `table`, `column`, `method`)
				VALUES (?, ?, '', 'create')",
				[$plugin, $table]);
		} else {
			cacti_log(sprintf("ERROR: Plugin '%s' could not create table '%s'. Review the table definition and database errors.", $plugin, $table), false, 'PLUGIN');
		}
	} else {
		// Table already exists: refresh its schema to match the definition.
		// Do not record another 'create' change - plugin_db_changes has no
		// unique key, so a REPLACE here would duplicate the ownership record
		// on every call and could mark a pre-existing/shared table as
		// plugin-created, causing it to be dropped on uninstall.
		if (!db_update_table($table, $data, true)) {
			cacti_log(sprintf("ERROR: Plugin '%s' could not update table '%s'. Review the table definition and database errors.", $plugin, $table), false, 'PLUGIN');
		}
	}
}

/**
 * API helper that handles plugin drop table. Used as part of Cacti's lib functionality.
 *
 * @param string $table The table.
 *
 * @return void No value is returned.
 */
function api_plugin_drop_table($table) {
	if (!db_is_safe_identifier($table)) {
		return;
	}

	db_execute("DROP TABLE IF EXISTS `$table`");

	api_plugin_drop_remote_table($table);
}

/**
 * API helper that handles plugin DB changes remove. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return void No value is returned.
 */
function api_plugin_db_changes_remove($plugin) {
	$tables = db_fetch_assoc_prepared("SELECT `table`
		FROM plugin_db_changes
		WHERE plugin = ?
		AND method ='create'",
		array($plugin), false);

	if (cacti_count($tables)) {
		foreach ($tables as $table) {
			if (db_is_safe_identifier($table['table'])) {
				db_execute('DROP TABLE IF EXISTS `' . $table['table'] . '`;');
				api_plugin_drop_remote_table($table['table']);
			}
		}

		db_execute_prepared("DELETE FROM plugin_db_changes
			WHERE plugin = ?
			AND method ='create'",
			array($plugin), false);
	}

	$columns = db_fetch_assoc_prepared("SELECT `table`, `column`
		FROM plugin_db_changes
		WHERE plugin = ?
		AND method ='addcolumn'",
		array($plugin), false);

	if (cacti_count($columns)) {
		foreach ($columns as $column) {
			if (db_is_safe_identifier($column['table']) && db_is_safe_identifier($column['column'])) {
				db_execute('ALTER TABLE `' . $column['table'] . '` DROP `' . $column['column'] . '`');
			}
		}

		db_execute_prepared("DELETE FROM plugin_db_changes
			WHERE plugin = ?
			AND method = 'addcolumn'",
			array($plugin), false);
	}
}

/**
 * API helper that handles plugin DB add column. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 * @param string $table The table.
 * @param array $column The column.
 *
 * @return void No value is returned.
 */
function api_plugin_db_add_column($plugin, $table, $column) {
	global $config, $database_default;

	// Example: api_plugin_db_add_column ('thold', 'plugin_config',
	//	array('name' => 'test' . rand(1, 200), 'type' => 'varchar (255)', 'NULL' => false));

	include_once($config['library_path'] . '/database.php');

	if (!db_is_safe_identifier($table) || !db_is_safe_column_definition($column)) {
		return;
	}

	$result  = db_fetch_assoc('SHOW COLUMNS FROM `' . $table . '`');
	$columns = [];

	foreach ($result as $index => $arr) {
		$columns[] = $arr['Field'];
	}

	if (isset($column['name']) && !in_array($column['name'], $columns, true) && db_add_column($table, $column)) {
		db_execute_prepared("INSERT INTO plugin_db_changes
			(plugin, `table`, `column`, `method`)
			VALUES (?, ?, ?, 'addcolumn')",
			[$plugin, $table, $column['name']]);
	}
}

/**
 * API helper that handles plugin can install. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 * @param mixed &$message The message.
 *
 * @return bool True on success, false otherwise.
 */
function api_plugin_can_install($plugin, &$message) {
	$dependencies = api_plugin_get_dependencies($plugin);
	$message = '';
	$proceed = true;

	if (is_array($dependencies) && cacti_sizeof($dependencies)) {
		foreach($dependencies as $dependency => $version) {
			if (!api_plugin_installed($dependency)) {
				$message .= __('%s is required for %s, and it is not installed. ', ucwords($dependency), ucwords($plugin));

				$proceed = false;
			} else if (!api_plugin_minimum_version($dependency, $version)) {
				$message .= __('%s Version %s or above is required for %s. ', ucwords($dependency), $version, ucwords($plugin));

				$proceed = false;
			}
		}
	}

	return $proceed;
}

/**
 * List the installed plugins whose INFO file requires a plugin. plugin_config does not keep the
 * requirements, so they are read from each plugin's INFO file.
 *
 * @param string $plugin The plugin directory name.
 *
 * @return array The directories of the installed or enabled plugins that require it.
 */
function api_plugin_required_by($plugin) {
	$required_by = array();

	/* every status from 1 up is installed, as in api_plugin_installed(), including
	   Awaiting Configuration (2) and Awaiting Upgrade (3) */
	$installed = db_fetch_assoc('SELECT directory
		FROM plugin_config
		WHERE status >= 1
		ORDER BY directory');

	foreach ($installed as $row) {
		$dependencies = api_plugin_get_dependencies($row['directory']);

		if (is_array($dependencies) && array_key_exists($plugin, $dependencies)) {
			$required_by[] = $row['directory'];
		}
	}

	return $required_by;
}

/**
 * Include a plugin's setup.php. A parse error or exception in the file is logged and reported to
 * the user, so a broken plugin can not stop the page that installs, enables or uninstalls it.
 *
 * @param string $plugin The plugin directory name.
 *
 * @return bool|null True when loaded, false when the file failed to load, null when it is missing.
 */
function api_plugin_include_setup($plugin) {
	/* setup.php is included in this scope, and plugins read $config at file scope */
	global $config;

	$plugin_setup = cacti_plugin_path($plugin, 'setup.php');

	if ($plugin_setup === false || !file_exists($plugin_setup)) {
		return null;
	}

	try {
		include_once($plugin_setup);
	} catch (Throwable $e) {
		cacti_log(sprintf("ERROR: Plugin '%s' setup.php failed to load: %s in %s on line %d", $plugin, $e->getMessage(), $e->getFile(), $e->getLine()), false, 'PLUGIN');
		raise_message('plugin_setup_error', __('The setup.php of Plugin %s has errors and could not be loaded.  See the Cacti log for details.', $plugin), MESSAGE_LEVEL_ERROR);

		return false;
	}

	return true;
}

/**
 * API helper that handles plugin install. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return bool True on success, false otherwise.
 */
function api_plugin_install($plugin) {
	global $config;

	if (!defined('IN_CACTI_INSTALL')) {
		define('IN_CACTI_INSTALL', 1);
		define('IN_PLUGIN_INSTALL', 1);
	}

	$dependencies = api_plugin_get_dependencies($plugin);

	$proceed = api_plugin_can_install($plugin, $message);

	if (!$proceed) {
		$message = html_escape($message) . '<br><br>' . __esc('Plugin cannot be installed.');

		raise_message_html('dependency_check', $message, MESSAGE_LEVEL_ERROR);

		header('Location: plugins.php');

		exit;
	}

	if ($plugin !== 'internal') {
		if (api_plugin_include_setup($plugin) === false) {
			return false;
		}
	}

	$exists = db_fetch_assoc_prepared('SELECT id
		FROM plugin_config
		WHERE directory = ?',
		array($plugin), false);

	if (cacti_sizeof($exists)) {
		db_execute_prepared('DELETE FROM plugin_config
			WHERE directory = ?',
			array($plugin));
	}

	$name = $author = $webpage = $version = '';
	$function = 'plugin_' . $plugin . '_version';

	if (function_exists($function)){
		$info = $function();
		$name = $info['longname'];

		if (isset($info['homepage'])) {
			$webpage = $info['homepage'];
		} elseif (isset($info['webpage'])) {
			$webpage = $info['webpage'];
		} else {
			$webpage = 'Not Stated';
		}

		$author  = $info['author'];
		$version = $info['version'];
	} elseif (strpos($plugin, 'plugin_') !== false) {
		raise_message('directory_error', __('The Plugin directory \'%s\' needs to be renamed to remove \'plugin_\' from the name before it can be installed.', $plugin), MESSAGE_LEVEL_ERROR);
		return false;
	} else {
		raise_message('version_error', __('The Plugin in the directory \'%s\' does not include an version function \'%s()\'.  This function must exist for the plugin to be installed.', $plugin, $function), MESSAGE_LEVEL_ERROR);
		return false;
	}

	db_execute_prepared('INSERT INTO plugin_config
		(directory, name, author, webpage, version)
		VALUES (?, ?, ?, ?, ?)',
		array($plugin, $name, $author, $webpage, $version));

	$function = 'plugin_' . $plugin . '_install';
	if (function_exists($function)){
		try {
			$installed = $function();
		} catch (Throwable $e) {
			cacti_log(sprintf("ERROR: Plugin '%s' install hook threw %s.", $plugin, get_class($e)), false, 'PLUGIN');
			$installed = false;
		}

		// Legacy install hooks return null on success. Only strict false or
		// an exception signals failure; retain tables for diagnosis/recovery.
		if ($installed === false) {
			db_execute_prepared('UPDATE plugin_config
				SET status = 2
				WHERE directory = ?',
				array($plugin));

			api_plugin_disable_hooks_all($plugin);
			cacti_log(sprintf("ERROR: Plugin '%s' installation failed. Its hooks are disabled and it needs configuration.", $plugin), false, 'PLUGIN');
			raise_message('install_error', __('Plugin %s installation failed. Its hooks are disabled. Review the plugin setup and Cacti log before enabling it.', $plugin), MESSAGE_LEVEL_ERROR);

			return false;
		}

		$ready = api_plugin_check_config ($plugin);
		if ($ready) {
			// Set the plugin as "disabled" so it can go live
			db_execute_prepared('UPDATE plugin_config
				SET status = 4
				WHERE directory = ?',
				array($plugin));
		} else {
			// Set the plugin as "needs configuration"
			db_execute_prepared('UPDATE plugin_config
				SET status = 2
				WHERE directory = ?',
				array($plugin));
		}
	} else {
		raise_message('install_error', __('The Plugin in the directory \'%s\' does not include an install function \'%s()\'.  This function must exist for the plugin to be installed.', $plugin, $function), MESSAGE_LEVEL_ERROR);
		return false;
	}

	api_plugin_replicate_config();

	return true;
}

/**
 * API helper that handles plugin uninstall integrated. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function api_plugin_uninstall_integrated() {
	global $config, $plugin_hooks, $plugins_integrated;

	foreach($plugins_integrated as $plugin) {
		api_plugin_uninstall($plugin, false);
	}
}

/**
 * API helper that handles plugin hooks found. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function api_plugin_hooks_found($plugin) {
	return db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_hooks WHERE name = ?', array($plugin)) ? true:false;
}

/**
 * API helper that handles plugin realms found. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function api_plugin_realms_found($plugin) {
	return db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_realms WHERE plugin = ?', array($plugin)) ? true:false;
}

/**
 * API helper that handles plugin uninstall. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 * @param bool $tables The tables.
 *
 * @return void No value is returned.
 */
function api_plugin_uninstall($plugin, $tables = true) {
	global $config;

	$plugin_found = false;

	if ($plugin !== 'internal') {
		$loaded = api_plugin_include_setup($plugin);

		/* a broken setup.php is kept installed, so its own uninstall can run once it is fixed */
		if ($loaded === false) {
			return;
		}

		if ($loaded) {
			// Run the Plugin's Uninstall Function first
			$function = 'plugin_' . $plugin . '_uninstall';

			if (function_exists($function)) {
				$function();

				$plugin_found = true;
			}
		}
	}

	if (api_plugin_hooks_found($plugin)) {
		api_plugin_remove_hooks($plugin);
	}

	if (api_plugin_realms_found($plugin)) {
		api_plugin_remove_realms($plugin);
	}

	if ($plugin !== 'internal') {
		api_plugin_unregister_notification($plugin);
	}

	db_execute_prepared('DELETE FROM plugin_config
		WHERE directory = ?',
		array($plugin));

	if ($tables) {
		api_plugin_db_changes_remove($plugin);
	} else {
		db_execute_prepared('DELETE FROM plugin_db_changes
			WHERE plugin = ?',
			array($plugin));
	}

	if ($plugin_found) {
		api_plugin_replicate_config();
	}
}

/**
 * API helper that handles plugin check config. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return bool True on success, false otherwise.
 */
function api_plugin_check_config($plugin) {
	global $config;

	clearstatcache();

	if ($plugin !== 'internal') {
		$loaded = api_plugin_include_setup($plugin);

		if ($loaded) {
			$function = 'plugin_' . $plugin . '_check_config';

			if (function_exists($function)) {
				return $function();
			}

			return true;
		}
	}

	return false;
}

/**
 * API helper that handles plugin enable. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return void No value is returned.
 */
function api_plugin_enable($plugin) {
	$ready = api_plugin_check_config($plugin);

	if ($ready) {
		api_plugin_enable_hooks($plugin);

		db_execute_prepared('UPDATE plugin_config
			SET status = 1
			WHERE directory = ?',
			array($plugin));

		api_plugin_is_enabled($plugin, true);
	}
}

/**
 * API helper that handles plugin is enabled. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 * @param bool $force Bypass the per-request plugin status cache when true.
 *
 * @return bool True on success, false otherwise.
 */
function api_plugin_is_enabled($plugin, $force = false) {
	static $pstatus = [];

	if (!$force && isset($pstatus[$plugin])) {
		return $pstatus[$plugin];
	}

	$status = db_fetch_cell_prepared('SELECT status
		FROM plugin_config
		WHERE directory = ?',
		array($plugin), '', false);

	if ($status == '1') {
		$pstatus[$plugin] = true;

		return true;
	}

	$pstatus[$plugin] = false;

	return false;
}

/**
 * Finds the plugin a script belongs to when a symlink keeps its path from starting with the
 * plugins directory. Used as part of Cacti's lib functionality.
 *
 * The path the script was named by decides first. A real path alone goes to the deepest plugin
 * directory that holds it. When several plugins link to that one directory, an enabled one is
 * preferred: its page is the same file.
 *
 * @param string $filename The path of the script.
 * @param string $real_script The real path of the script.
 * @param string $real_base The real path of the plugins directory.
 * @param string|false $real_root The real path of the Cacti directory, or false when it is not known.
 *
 * @return string The plugin directory name, an empty string when no plugin holds the script, or
 *                '/', which names no plugin, when that cannot be determined.
 */
function api_plugin_find_linked_plugin($filename, $real_script, $real_base, $real_root) {
	/* Core pages in the Cacti directory need no search */
	if ($real_root !== false && in_array(dirname($real_script), [$real_root, $real_root . DIRECTORY_SEPARATOR . 'install'], true)) {
		return '';
	}

	/* Paths outside open_basedir raise a warning, but PHP cannot run a script there either */
	for ($directory = dirname($filename); $directory !== dirname($directory); $directory = dirname($directory)) {
		if (@realpath(dirname($directory)) === $real_base) {
			return basename($directory);
		}
	}

	$entries = @scandir($real_base);

	if ($entries === false) {
		/* A script outside the Cacti directory may belong to a disabled plugin */
		return $real_root !== false && str_starts_with($real_script, $real_root . DIRECTORY_SEPARATOR) ? '' : '/';
	}

	$found = '';
	$depth = 0;

	foreach (array_diff($entries, array('.', '..')) as $plugin) {
		$real_plugin = @realpath($real_base . '/' . $plugin);

		if ($real_plugin === false || !str_starts_with($real_script, $real_plugin . DIRECTORY_SEPARATOR)) {
			continue;
		}

		/* A link to a directory that holds Cacti would claim the core pages */
		if (str_starts_with($real_base, $real_plugin . DIRECTORY_SEPARATOR) || str_starts_with($real_root . DIRECTORY_SEPARATOR, $real_plugin . DIRECTORY_SEPARATOR)) {
			continue;
		}

		$length = strlen($real_plugin);

		if ($length > $depth || ($length === $depth && !api_plugin_is_enabled($found))) {
			$found = $plugin;
			$depth = $length;
		}
	}

	return $found;
}

/**
 * Extracts the plugin directory name when the current request executes a script inside the
 * plugins directory. Used as part of Cacti's lib functionality.
 *
 * @param string|null $script_filename Optional override for the path of the running script.
 * @param string|null $script_name Optional override for $_SERVER['SCRIPT_NAME'].
 * @param string|null $plugins_path Optional override for $config['base_path'] . '/plugins'.
 * @param string|null $url_path Optional override for $config['url_path'].
 *
 * @return string The plugin directory name, or an empty string for non-plugin scripts.
 */
function api_plugin_get_script_plugin($script_filename = null, $script_name = null, $plugins_path = null, $url_path = null) {
	global $config;

	$filename = $script_filename !== null ? (string) $script_filename : get_executed_script();
	$base     = $plugins_path !== null ? (string) $plugins_path : (!empty($config['base_path']) ? $config['base_path'] . '/plugins' : '');

	if ($filename !== '' && $base !== '') {
		$candidates = array(
			array(str_replace('\\', '/', $filename), str_replace('\\', '/', $base)),
		);

		$real_script = realpath($filename);
		$real_base   = realpath($base);

		if ($real_script !== false && $real_base !== false) {
			$candidates[] = array(str_replace('\\', '/', $real_script), str_replace('\\', '/', $real_base));
		}

		foreach ($candidates as $pair) {
			$prefix = rtrim($pair[1], '/') . '/';

			if (strpos($pair[0], $prefix) === 0) {
				$relative = substr($pair[0], strlen($prefix));
				$parts    = explode('/', ltrim($relative, '/'));

				if (isset($parts[1]) && $parts[0] !== '' && $parts[0] !== '.' && $parts[0] !== '..') {
					return $parts[0];
				}
			}
		}

		if ($real_script !== false && $real_base !== false) {
			$plugin = api_plugin_find_linked_plugin($filename, $real_script, $real_base, @realpath(dirname($base)));

			if ($plugin !== '') {
				return $plugin;
			}
		}
	}

	$name = $script_name !== null ? (string) $script_name : ((isset($_SERVER['SCRIPT_NAME']) && is_string($_SERVER['SCRIPT_NAME'])) ? $_SERVER['SCRIPT_NAME'] : '');

	if ($name !== '') {
		$base_url   = $url_path !== null ? (string) $url_path : (!empty($config['url_path']) ? (string) $config['url_path'] : '/');
		$url_prefix = rtrim(str_replace('\\', '/', $base_url), '/') . '/plugins/';
		$norm_name  = preg_replace('#/+#', '/', str_replace('\\', '/', $name));

		if (is_string($norm_name) && strpos($norm_name, $url_prefix) === 0) {
			$relative = substr($norm_name, strlen($url_prefix));
			$parts    = explode('/', ltrim($relative, '/'));

			if (isset($parts[1]) && $parts[0] !== '' && $parts[0] !== '.' && $parts[0] !== '..') {
				return $parts[0];
			}
		}
	}

	return '';
}

/**
 * Returns true when the given realm ID belongs to a non-internal, non-integrated plugin that is
 * currently disabled. Used as part of Cacti's lib functionality.
 *
 * @param int $realm_id The Cacti realm ID being authorized.
 * @param bool $force Bypass the per-request plugin status cache when true.
 *
 * @return bool
 */
function api_plugin_realm_is_disabled($realm_id, $force = false) {
	global $plugins_integrated;

	$realm_id = (int) $realm_id;

	if ($realm_id <= 100 || $realm_id >= 10000) {
		return false;
	}

	$plugin = db_fetch_cell_prepared('SELECT plugin
		FROM plugin_realms
		WHERE id = ?',
		array($realm_id - 100), '', false);

	if (!is_string($plugin) || $plugin === '' || $plugin === 'internal') {
		return false;
	}

	if (is_array($plugins_integrated) && in_array($plugin, $plugins_integrated, true)) {
		return false;
	}

	return !api_plugin_is_enabled($plugin, $force);
}

/**
 * Returns true when the current web request targets a disabled (or uninstalled) plugin, either
 * by script path inside the plugins directory or by plugin realm ID. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $realm_id The resolved realm ID for the current page.
 * @param string|null $script_filename Optional override for the path of the running script.
 * @param string|null $script_name Optional override for $_SERVER['SCRIPT_NAME'].
 * @param bool $force Bypass the per-request plugin status cache when true.
 *
 * @return bool
 */
function api_plugin_request_is_disabled($realm_id = 0, $script_filename = null, $script_name = null, $force = false) {
	global $plugins_integrated;

	$plugin = api_plugin_get_script_plugin($script_filename, $script_name);

	if ($plugin !== '' && $plugin !== 'internal' && (!is_array($plugins_integrated) || !in_array($plugin, $plugins_integrated, true))) {
		if (!api_plugin_is_enabled($plugin, $force)) {
			return true;
		}
	}

	return api_plugin_realm_is_disabled($realm_id, $force);
}

/**
 * API helper that handles plugin disable. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return void No value is returned.
 */
function api_plugin_disable($plugin) {
	api_plugin_disable_hooks($plugin);

	db_execute_prepared('UPDATE plugin_config
		SET status = 4
		WHERE directory = ?',
		array($plugin));

	api_plugin_is_enabled($plugin, true);

	api_plugin_replicate_config();
}

/**
 * API helper that handles plugin replicate config. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function api_plugin_replicate_config() {
	global $config;

	include_once($config['base_path'] . '/lib/poller.php');

	$gone_time = 2 * read_poller_interval();

	$pollers = array_rekey(
		db_fetch_assoc('SELECT
			id,
			UNIX_TIMESTAMP() - UNIX_TIMESTAMP(last_status) AS last_polled
			FROM poller
			WHERE id > 1
			AND disabled=""'),
		'id', 'last_polled'
	);

	if (cacti_sizeof($pollers)) {
		foreach($pollers as $poller_id => $last_polled) {
			if ($last_polled < $gone_time) {
				replicate_out($poller_id, 'plugins');
			}
		}
	}
}

/**
 * API helper that handles plugin drop remote table. Used as part of Cacti's lib functionality.
 *
 * @param string $table The table.
 *
 * @return void No value is returned.
 */
function api_plugin_drop_remote_table($table) {
	global $config;

	include_once($config['base_path'] . '/lib/poller.php');

	if (!db_is_safe_identifier($table)) {
		return;
	}

	$gone_time = 2 * read_poller_interval();

	$pollers = array_rekey(
		db_fetch_assoc('SELECT
			id,
			UNIX_TIMESTAMP() - UNIX_TIMESTAMP(last_status) AS last_polled
			FROM poller
			WHERE id > 1
			AND disabled=""'),
		'id', 'last_polled'
	);

	if (cacti_sizeof($pollers)) {
		foreach($pollers as $poller_id => $last_polled) {
			$rcnn_id = poller_connect_to_remote($poller_id);

			if ($rcnn_id !== false) {
				db_execute("DROP TABLE IF EXISTS `$table`", false, $rcnn_id);
			}
		}
	}
}

/**
 * API helper that handles plugin disable all. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return void No value is returned.
 */
function api_plugin_disable_all($plugin) {
	api_plugin_disable_hooks_all($plugin);

	db_execute_prepared('UPDATE plugin_config
		SET status = 4
		WHERE directory = ?',
		array($plugin));

	api_plugin_replicate_config();
}

/**
 * API helper that handles plugin moveup. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return void No value is returned.
 */
function api_plugin_moveup($plugin) {
	$id = db_fetch_cell_prepared('SELECT id
		FROM plugin_config
		WHERE directory = ?',
		array($plugin));

	if ($id !== false) {
		$prior_id = db_fetch_cell_prepared('SELECT MAX(id)
			FROM plugin_config
			WHERE id < ?',
			array($id));

		/* MAX() on an empty set returns NULL; without a guard, the UPDATE
		 * below would set id = NULL on the current plugin, which non-strict
		 * MariaDB/MySQL silently stores as 0, corrupting the primary key. */
		if ($prior_id !== null) {
			$temp_id = db_fetch_cell('SELECT MAX(id) FROM plugin_config') + 1;

			db_execute_prepared('UPDATE plugin_config SET id = ? WHERE id = ?', array($temp_id, $prior_id));
			db_execute_prepared('UPDATE plugin_config SET id = ? WHERE id = ?', array($prior_id, $id));
			db_execute_prepared('UPDATE plugin_config SET id = ? WHERE id = ?', array($id, $temp_id));
		}
	}

	api_plugin_replicate_config();
}

/**
 * API helper that handles plugin movedown. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return void No value is returned.
 */
function api_plugin_movedown($plugin) {
	$id = db_fetch_cell_prepared('SELECT id FROM plugin_config WHERE directory = ?', array($plugin));

	if ($id !== false) {
		$next_id = db_fetch_cell_prepared('SELECT MIN(id) FROM plugin_config WHERE id > ?', array($id));

		/* MIN() on an empty set returns NULL; same NULL->0 corruption risk as moveup. */
		if ($next_id !== null) {
			$temp_id = db_fetch_cell('SELECT MAX(id) FROM plugin_config') + 1;

			db_execute_prepared('UPDATE plugin_config SET id = ? WHERE id = ?', array($temp_id, $next_id));
			db_execute_prepared('UPDATE plugin_config SET id = ? WHERE id = ?', array($next_id, $id));
			db_execute_prepared('UPDATE plugin_config SET id = ? WHERE id = ?', array($id, $temp_id));
		}
	}

	api_plugin_replicate_config();
}

/**
 * API helper that handles plugin register hook. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 * @param string $hook The hook.
 * @param string $function The function.
 * @param string $file The file.
 * @param bool $enable The enable.
 *
 * @return bool True on success, false otherwise.
 */
function api_plugin_register_hook($plugin, $hook, $function, $file, $enable = false) {
	$status = 0;

	if (!api_plugin_valid_entrypoint($plugin, __FUNCTION__)) {
		return false;
	}

	$exists = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM plugin_hooks
		WHERE name = ?
		AND hook = ?',
		array($plugin, $hook), '', false);

	if (!$exists) {
		// enable the hooks if they are system level hooks to enable configuration
		$settings = array('config_settings', 'config_arrays', 'config_form');
		$status   = (!in_array($hook, $settings) ? 0 : 1);

		if ($enable) {
			$status = 1;
		}

		db_execute_prepared('INSERT INTO plugin_hooks
			(name, hook, `function`, file, status)
			VALUES (?, ?, ?, ?, ?)',
			array($plugin, $hook, $function, $file, $status));
	} else {
		if ($enable == true) {
			$status = 1;
		}

		// enable the hook automatically if other hooks are already enabled
		// for this plugin.
		if (!$status) {
			$exists = db_fetch_cell_prepared('SELECT COUNT(*)
				FROM plugin_hooks
				WHERE name = ?
				AND status = 1',
				array($plugin));

			if ($exists > 0) {
				$status = 1;
			}
		}

		db_execute_prepared('UPDATE plugin_hooks
			SET `function` = ?, `status` = ?,
			`file` = ?
			WHERE `name` = ?
			AND `hook` = ?',
			[$function, $status, $file, $plugin, $hook]);
	}

	api_plugin_replicate_config();
}

/**
 * API helper that handles plugin remove hooks. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return void No value is returned.
 */
function api_plugin_remove_hooks($plugin) {
	db_execute_prepared('DELETE FROM plugin_hooks
		WHERE name = ?',
		array($plugin));

	api_plugin_replicate_config();
}

/**
 * API helper that handles plugin enable hooks. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return void No value is returned.
 */
function api_plugin_enable_hooks($plugin) {
	db_execute_prepared('UPDATE plugin_hooks
		SET status = 1
		WHERE name = ?',
		array($plugin));

	api_plugin_replicate_config();
}

/**
 * API helper that handles plugin disable hooks. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return void No value is returned.
 */
function api_plugin_disable_hooks($plugin) {
	db_execute_prepared("UPDATE plugin_hooks
		SET status = 4
		WHERE name = ?
		AND hook != 'config_settings'
		AND hook != 'config_arrays'
		AND hook != 'config_form'",
		array($plugin));

	api_plugin_replicate_config();
}

/**
 * API helper that handles plugin disable hooks all. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return void No value is returned.
 */
function api_plugin_disable_hooks_all($plugin) {
	db_execute_prepared('UPDATE plugin_hooks
		SET status = 0
		WHERE name = ?',
		[$plugin]);

	api_plugin_replicate_config();
}

/**
 * API helper that handles plugin valid entrypoint. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 * @param string $function The function.
 *
 * @return bool True on success, false otherwise.
 */
function api_plugin_valid_entrypoint($plugin, $function) {
	// File-scope calls have no third frame and are not install entrypoints.
	$backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
	$caller    = $backtrace[2]['function'] ?? '';

	if (!preg_match('/(install|upgrade|setup)/i', $caller)) {
		cacti_log(sprintf('WARNING: Plugin \'%s\' is attempting to call \'%s\' improperly in function \'%s\'', $plugin, $function, $caller !== '' ? $caller : 'file scope'), false, 'PLUGIN');

		return false;
	}

	return true;
}

/**
 * API helper that handles plugin register realm. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 * @param string $file The file.
 * @param string $display The display.
 * @param mixed $admin The admin.
 *
 * @return bool True on success, false otherwise.
 */
function api_plugin_register_realm($plugin, $file, $display, $admin = true) {
	global $user_auth_realm_filenames;

	$files = explode(',', $file);

	if (!api_plugin_valid_entrypoint($plugin, __FUNCTION__)) {
		return false;
	}

	if ($plugin !== 'internal') {
		/* Skip only the reserved names so that one collision does not leave
		 * the plugin's other pages without a realm. */
		$registrable = array();

		foreach ($files as $tfile) {
			$tfile = trim($tfile);

			if ($tfile === '') {
				continue;
			}

			if ($tfile === 'plugins.php' || ($tfile !== 'index.php' && isset($user_auth_realm_filenames[$tfile]) && (int) $user_auth_realm_filenames[$tfile] <= 101)) {
				cacti_log(sprintf('WARNING: Plugin \'%s\' attempted to register reserved realm filename \'%s\'.  The file keeps its Cacti realm.', $plugin, $tfile), false, 'SECURITY');
				continue;
			}

			$registrable[] = $tfile;
		}

		if (!cacti_sizeof($registrable)) {
			cacti_log(sprintf('ERROR: Plugin \'%s\' realm \'%s\' has no filenames left to register.', $plugin, $display), false, 'SECURITY');
			return false;
		}

		$files = $registrable;
		$file  = implode(',', $files);
	}

	$params = array($plugin);
	$sql_where = '(';
	foreach($files as $tfile) {
		$sql_where .= ($sql_where != '(' ? ' OR ':'') .
			' (file = ? OR file LIKE ? ESCAPE \'!\' OR file LIKE ? ESCAPE \'!\' OR file LIKE ? ESCAPE \'!\')';
		$literal = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $tfile);
		array_push($params, $tfile, $literal . ',%', '%,' . $literal . ',%', '%,' . $literal);
	}
	$sql_where .= ')';

	$realm_ids = db_fetch_assoc_prepared("SELECT id
		FROM plugin_realms
		WHERE plugin = ?
		AND $sql_where",
		$params);

	if (cacti_sizeof($realm_ids) == 1) {
		$realm_id = $realm_ids[0]['id'];
	} elseif (cacti_sizeof($realm_ids) > 1) {
		$realm_id = $realm_ids[0]['id'];
		cacti_log('WARNING: Registering Realm for Plugin ' . $plugin . ' and Filenames ' . $file . ' is ambiguous.  Using first matching Realm.  Contact the plugin owner to resolve this issue.', false, 'PLUGIN');

		unset($realm_ids[0]);

		foreach ($realm_ids as $id) {
			$realm_info = db_fetch_row_prepared('SELECT *
				FROM plugin_realms
				WHERE id = ?',
				array($id['id']));

			if ($file == $realm_info['file']) {
				db_execute_prepared('UPDATE IGNORE user_auth_realm
					SET realm_id = ?
					WHERE realm_id = ?',
					array($realm_id+100, $realm_info['id']+100));

				db_execute_prepared('UPDATE IGNORE user_auth_group_realm
					SET realm_id = ?
					WHERE realm_id = ?',
					array($realm_id+100, $realm_info['id']+100));

				db_execute_prepared('DELETE FROM plugin_realms
					WHERE id = ?',
					array($realm_info['id']));
			} elseif (strpos($realm_info['file'], $file)) {
				if (substr($realm_info['file'], 0, strlen($file)) == $file) {
					$file = substr($file, strlen($file)-1);
				} else {
					$file = str_replace(',' . $file, '', $realm_info['file']);
					$file = str_replace(',,', ',', $file);
				}

				db_execute_prepared('UPDATE plugin_realms
					SET file = ?
					WHERE id = ?',
					array($file, $realm_info['id']));
			}
		}
	} else {
		$realm_id = false;
	}

	if ($realm_id === false) {
		db_execute_prepared('REPLACE INTO plugin_realms
			(plugin, file, display)
			VALUES (?, ?, ?)',
			array($plugin, $file, $display));

		if ($admin) {
			$realm_id = db_fetch_cell_prepared('SELECT id
				FROM plugin_realms
				WHERE plugin = ?
				AND file = ?',
				array($plugin, $file), '', false);

			$realm_id = $realm_id + 100;

			$user_ids[] = read_config_option('admin_user');
			if (isset($_SESSION['sess_user_id'])) {
				$user_ids[] = $_SESSION['sess_user_id'];
			}

			if (cacti_sizeof($user_ids)) {
				foreach($user_ids as $user_id) {
					db_execute_prepared('REPLACE INTO user_auth_realm
						(user_id, realm_id)
						VALUES (?, ?)',
						array($user_id, $realm_id));
				}
			}
		}
	} else {
		db_execute_prepared('UPDATE plugin_realms
			SET display = ?,
			file = ?
			WHERE id = ?',
			array($display, $file, $realm_id));
	}

	api_plugin_replicate_config();
}

/**
 * API helper that handles plugin remove realms. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return void No value is returned.
 */
function api_plugin_remove_realms($plugin) {
	$realms = db_fetch_assoc_prepared('SELECT id
		FROM plugin_realms
		WHERE plugin = ?',
		array($plugin), false);

	foreach ($realms as $realm) {
		$id = $realm['id'] + 100;
		db_execute_prepared('DELETE FROM user_auth_realm
			WHERE realm_id = ?',
			array($id));

		db_execute_prepared('DELETE FROM user_auth_group_realm
			WHERE realm_id = ?',
			array($id));
	}

	db_execute_prepared('DELETE FROM plugin_realms
		WHERE plugin = ?',
		array($plugin));

	api_plugin_replicate_config();
}

/**
 * API helper that handles plugin load realms. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function api_plugin_load_realms() {
	global $user_auth_realms, $user_auth_realm_filenames;

	$plugin_realms = db_fetch_assoc('SELECT pr.*, pc.status AS plugin_status
		FROM plugin_realms AS pr
		LEFT JOIN plugin_config AS pc
		ON pc.directory = pr.plugin
		ORDER BY pr.plugin, pr.display');

	if (cacti_sizeof($plugin_realms)) {
		foreach ($plugin_realms as $plugin_realm) {
			$is_internal     = ($plugin_realm['plugin'] === 'internal');
			$is_enabled      = $is_internal || (isset($plugin_realm['plugin_status']) && (int) $plugin_realm['plugin_status'] === 1);
			$target_realm_id = (int) $plugin_realm['id'] + 100;

			if ($is_enabled) {
				$plugin_files = explode(',', $plugin_realm['file']);
				$kept_files   = array();
				$reserved     = false;

				foreach($plugin_files as $plugin_file) {
					$plugin_file = trim($plugin_file);
					if ($plugin_file === '') {
						continue;
					}

					if (!$is_internal && isset($user_auth_realm_filenames[$plugin_file]) && (int) $user_auth_realm_filenames[$plugin_file] !== $target_realm_id) {
						if ((int) $user_auth_realm_filenames[$plugin_file] <= 101) {
							$reserved = true;
						}

						/* this runs in every request and poller process, so report each collision once a day */
						if (debounce_run_notification('realm_collision:' . $plugin_realm['plugin'] . ':' . $plugin_file, 86400)) {
							cacti_log(sprintf('WARNING: Plugin \'%s\' realm filename \'%s\' collides with an existing realm and was ignored.', $plugin_realm['plugin'], $plugin_file), false, 'SECURITY');
						}

						continue;
					}

					$kept_files[] = $plugin_file;

					$user_auth_realm_filenames[$plugin_file] = $target_realm_id;
				}

				/* A row stored before registration skipped reserved names keeps
				 * them until the plugin registers again.  Drop them here so the
				 * collision is not found on every load. */
				if ($reserved && cacti_sizeof($kept_files)) {
					db_execute_prepared('UPDATE plugin_realms
						SET file = ?
						WHERE id = ?',
						array(implode(',', $kept_files), $plugin_realm['id']));
				}
			}

			$user_auth_realms[$target_realm_id] = $plugin_realm['display'];
		}
	}
}

/**
 * API helper that handles plugin user realm auth. Used as part of Cacti's lib functionality.
 *
 * @param string $filename The filename.
 *
 * @return bool True on success, false otherwise.
 */
function api_plugin_user_realm_auth($filename = '') {
	global $user_auth_realm_filenames;
	/* list all realms that this user has access to */

	if ($filename != '' && isset($user_auth_realm_filenames[basename($filename)])) {
		$realm_id = (int) $user_auth_realm_filenames[basename($filename)];

		if (api_plugin_realm_is_disabled($realm_id)) {
			return false;
		}

		if (is_realm_allowed($realm_id)) {
			return true;
		}
	}

	return false;
}

/**
 * Requires the current user to hold a realm the plugin registered, or ends the request.
 *
 * include/auth.php authorizes each page by its file name against the realm the file
 * is registered in, and refuses a file that is in no realm, even to an administrator.
 * A plugin therefore registers every page it serves from its install function, and
 * again from its upgrade function so that existing installs gain new pages:
 *
 *   api_plugin_register_realm('example', 'example.php,example_ajax.php', __('View Example', 'example'), true);
 *   api_plugin_register_realm('example', 'example_admin.php', __('Manage Example', 'example'), true);
 *
 * Call this function where a page needs another of the plugin's realms than the one
 * its file is in, for instance before the management actions of a page that viewers
 * may open. A realm that the plugin did not register, or that belongs to a disabled
 * plugin, is refused to everyone and logged, so a missing registration fails closed.
 * Denial matches auth.php and the core pages that check a permission themselves: an
 * Ajax request gets 401 and a message, any other request is sent to
 * permission_denied.php.
 *
 * @param int|string $realm  A plugin realm id as is_realm_allowed() takes it, or a
 *                           file name registered with api_plugin_register_realm().
 * @param string     $plugin The directory name of the plugin that registered the realm.
 *
 * @return bool True when the user holds the realm. The request ends otherwise.
 */
function api_plugin_require_realm($realm, $plugin) {
	global $config, $user_auth_realm_filenames;

	if (is_int($realm)) {
		$realm_id = $realm;
	} else {
		$realm_id = (int) ($user_auth_realm_filenames[basename((string) $realm)] ?? 0);
	}

	$registered = $realm_id > 100 && db_fetch_cell_prepared('SELECT COUNT(*)
		FROM plugin_realms
		WHERE id = ?
		AND plugin = ?',
		array($realm_id - 100, $plugin)) > 0;

	if (!$registered) {
		cacti_log(sprintf('WARNING: Plugin \'%s\' requires realm \'%s\', which it has not registered', $plugin, $realm), false, 'AUTH');
	} elseif (!api_plugin_realm_is_disabled($realm_id) && is_realm_allowed($realm_id)) {
		return true;
	}

	raise_ajax_permission_denied();

	header('Location: ' . $config['url_path'] . 'permission_denied.php');

	exit;
}

/**
 * Handles the plugin config arrays. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function plugin_config_arrays() {
	global $config, $menu;

	if ($config['poller_id'] == 1 || $config['connection'] == 'online') {
		$menu[__('Configuration')]['plugins.php'] = __('Plugins');
	}

	$menu[__('Configuration')]['admin_notifications.php'] = __('Admin Notifications');

	api_plugin_load_realms();
}

/**
 * Handles the plugin draw navigation text. Used as part of Cacti's lib functionality.
 *
 * @param array $nav The nav.
 *
 * @return array An array of results.
 */
function plugin_draw_navigation_text($nav) {
	$nav['plugins.php:'] = array('title' => __('Plugins'), 'mapping' => 'index.php:', 'url' => 'plugins.php', 'level' => '1');
	$nav['admin_notifications.php:'] = array('title' => __('Admin Notifications'), 'mapping' => 'index.php:', 'url' => 'admin_notifications.php', 'level' => '1');
	$nav['admin_notifications.php:edit'] = array('title' => __('(Edit)'), 'mapping' => 'index.php:,admin_notifications.php:', 'url' => '', 'level' => '2');
	$nav['admin_notifications.php:actions'] = array('title' => __('Actions'), 'mapping' => 'index.php:,admin_notifications.php:', 'url' => '', 'level' => '2');

	return $nav;
}

/**
 * Registers an Administrative Notification Pattern for a plugin, so that it
 * is listed under Console > Configuration > Admin Notifications before it is
 * first raised.  Call debounce_run_notification() with an id the pattern
 * matches before sending the notification with admin_email().  A pattern
 * ending in '*', such as 'thold_breach:*', matches every id that begins with
 * the text before the '*', and each of those ids is debounced separately.
 * An administrator's changes to the name, interval and status are kept when
 * the plugin registers again.
 *
 * @param string $plugin The plugin name.
 * @param string $pattern The notification id, or a pattern ending in '*'.
 * @param string $name The English description of the notification.
 * @param int $frequency The default debounce interval in seconds, 0 to send every occurrence.
 * @param bool $enabled Whether the notification is sent by default.
 *
 * @return bool True when the notification is registered.
 */
function api_plugin_register_notification($plugin, $pattern, $name, $frequency = 0, $enabled = true) {
	if (!is_string($plugin) || !preg_match('/^[A-Za-z0-9_\-]+$/', $plugin) || $plugin === 'core' || $plugin === 'internal') {
		return false;
	}

	list($text, $match_type) = admin_notification_parse_pattern((string) $pattern);

	/* patterns Cacti raises are reserved, whether or not they are registered yet */
	if (admin_notification_is_reserved($text, $match_type)) {
		return false;
	}

	return admin_notification_register((string) $pattern, (string) $name, (int) $frequency, $plugin, (bool) $enabled, true);
}

/**
 * Removes a plugin's Administrative Notification Patterns, normally from its
 * uninstall function.  Cacti also removes them when the plugin is
 * uninstalled.
 *
 * @param string $plugin The plugin name.
 * @param string $pattern A single Notification Pattern, or empty for all of the plugin's patterns.
 *
 * @return void No value is returned.
 */
function api_plugin_unregister_notification($plugin, $pattern = '') {
	if (!is_string($plugin) || $plugin === 'internal') {
		return;
	}

	admin_notification_unregister($plugin, (string) $pattern);
}

/**
 * Handles the plugin is compatible. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin The plugin.
 *
 * @return array An array of results.
 */
function plugin_is_compatible($plugin) {
	$info_file = cacti_plugin_path($plugin, 'INFO');
	$info = ($info_file !== false) ? plugin_load_info_file($info_file) : false;

	if ($info !== false) {
		/* a broken INFO file or directory name is refused, as the Plugins page lists it */
		if (isset($info['status']) && $info['status'] == -3) {
			return array('compat' => false, 'requires' => __('Plugin directories can not include spaces'));
		} elseif (isset($info['status']) && $info['status'] == -2) {
			return array('compat' => false, 'requires' => __('Plugin directory is not correct.  Should be \'%s\' but is \'%s\'', strtolower($info['name']), $info['directory']));
		} elseif (!isset($info['compat']) || cacti_version_compare(CACTI_VERSION, $info['compat'], '<')) {
			return array('compat' => false, 'requires' => __('Requires: Cacti >= %s', $info['compat']));
		}
	} else {
		return array('compat' => false, 'requires' => __('Legacy Plugin'));
	}

	return array('compat' => true, 'requires' => __('Requires: Cacti >= %s', $info['compat']));
}

/**
 * Handles the plugin load info defaults. Used as part of Cacti's lib functionality.
 *
 * @param string $file The file.
 * @param mixed $info The info.
 * @param array $defaults The defaults.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function plugin_load_info_defaults($file, $info, $defaults = array()) {
	$result = $info;
	$dir    = @basename(@dirname($file));

	if (!is_array($defaults)) {
		$defaults = array();
	}

	if (!is_array($result)) {
		$result = array();
	}

	$info_fields = array(
		'name'         => ucfirst($dir),
		'requires'     => '',
		'longname'     => ucfirst($dir),
		'status'       => file_exists($file) ? 0 : -4,
		'version'      => __('Unknown'),
		'author'       => __('Unknown'),
		'homepage'     => isset($info['webpage']) ? $info['webpage'] : __('Not Stated'),
		'capabilities' => '',
		'directory'    => $dir,
	);

	$info_fields = $info_fields + $defaults;
	foreach ($info_fields as $name => $value) {
		if (!array_key_exists($name, $result)) {
			$result[$name] = $value;
		}
	}

	if (strstr($dir, ' ') !== false) {
		$result['status'] = -3;
	} elseif (strtolower($dir) != strtolower($result['name'])) {
		$result['status'] = -2;
	} elseif (!isset($result['compat']) || cacti_version_compare(CACTI_VERSION, $result['compat'], '<')) {
		$result['status'] = -1;
	}

	return $result;
}

/**
 * Removes rows left behind by plugins that are no longer installed. A plugin directory can
 * disappear without its uninstall ever running, and the rows keyed on that directory then outlive
 * it. The realm rows matter most: they carry user and group grants, and a later plugin taking the
 * same realm id would inherit them. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function plugin_clean_old_plugin_info() {
	db_execute_prepared('DELETE ph
		FROM plugin_hooks AS ph
		LEFT JOIN plugin_config AS pc
		ON ph.name = pc.directory
		WHERE pc.directory IS NULL
		AND ph.name != ?',
		array('internal'));

	db_execute_prepared('DELETE pd
		FROM plugin_db_changes AS pd
		LEFT JOIN plugin_config AS pc
		ON pd.plugin = pc.directory
		WHERE pc.directory IS NULL
		AND pd.plugin != ?',
		array('internal'));

	$realms = db_fetch_assoc_prepared('SELECT pr.id
		FROM plugin_realms AS pr
		LEFT JOIN plugin_config AS pc
		ON pr.plugin = pc.directory
		WHERE pc.directory IS NULL
		AND pr.plugin != ?',
		array('internal'));

	if (cacti_sizeof($realms)) {
		foreach($realms as $r) {
			$id = $r['id'] + 100;

			db_execute_prepared('DELETE FROM user_auth_realm WHERE realm_id = ?', array($id));
			db_execute_prepared('DELETE FROM user_auth_group_realm WHERE realm_id = ?', array($id));

			db_execute_prepared('DELETE FROM plugin_realms WHERE id = ?', array($r['id']));
		}
	}
}

/**
 * Handles the plugin load info file. Used as part of Cacti's lib functionality.
 *
 * @param string $file The file.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function plugin_load_info_file($file) {
	$info = false;
	if (file_exists($file)) {
		if (is_readable($file)) {
			$info = parse_ini_file($file, true, INI_SCANNER_RAW);
			if (cacti_sizeof($info) && array_key_exists('info', $info)) {
				$info = plugin_load_info_defaults($file, $info['info']);
			} else {
				cacti_log('WARNING: Loading plugin INFO file failed.  Parsing INI file failed.', false, 'WEBUI');
			}
		} else {
			cacti_log('WARNING: Loading plugin INFO file failed.  INFO file not readable.', false, 'WEBUI');
		}
	} else {
		cacti_log('WARNING: Loading plugin INFO file failed.  INFO file does not exist.', false, 'WEBUI');
	}

	return $info;
}
