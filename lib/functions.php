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
 * Takes a string of text, truncates it to $max_length and appends three periods onto the end.
 * Used as part of Cacti's lib functionality.
 *
 * @param string $text The string to evaluate.
 * @param int $max_length The maximum number of characters the string can contain before it is
 *   truncated.
 *
 * @return string The truncated string if len($text) is greater than $max_length, else the
 *   original string.
 */
function title_trim($text, $max_length) {
	if (strlen($text) > $max_length) {
		return mb_substr($text, 0, $max_length) . '...';
	} else {
		return $text;
	}
}

/**
 * A quick way to highlight text in a table from general filtering. Used as part of Cacti's lib
 * functionality.
 *
 * @param mixed $value The string to filter.
 * @param string $filter The search term to filter for.
 * @param string $href The href if you wish to have an anchor returned.
 *
 * @return string The filtered string.
 */
function filter_value($value, $filter, $href = '') {
	static $charset;

	if ($charset == '') {
		$charset = ini_get('default_charset');
	}

	if ($charset == '') {
		$charset = 'UTF-8';
	}

	if (empty($value)) {
		return $value;
	}

	$value =  htmlspecialchars($value, ENT_QUOTES, $charset, false);
	// Grave Accent character can lead to xss
	$value = str_replace('`', '&#96;', $value);

	if ($filter != '') {
		$value = preg_replace('#(' . preg_quote($filter) . ')#i', "<span class='filteredValue'>\\1</span>", $value);
	}

	if ($href != '') {
		/* Only permit http/https or scheme-relative/relative hrefs; drop any
		 * other link target. Decode character references the way a browser
		 * does, numeric ones explicitly so control code points are included,
		 * then remove control characters and spaces before testing. Anything
		 * that is not http/https and still has a ':' or '&' before its first
		 * '/', '?' or '#' is refused. */
		$scheme_test = $href;

		for ($decode = 0; $decode < 3; $decode++) {
			$decoded = preg_replace_callback('/&#(?:[xX]([0-9A-Fa-f]+)|([0-9]+));?/', function ($ref) {
				$code = ($ref[1] !== '') ? hexdec($ref[1]) : (int) $ref[2];

				/* a non-ASCII character can only make the scheme invalid, so
				 * stand in a character that is neither stripped nor a delimiter */
				return ($code < 0x80) ? chr($code) : '%';
			}, $scheme_test);

			$decoded = html_entity_decode($decoded, ENT_QUOTES | ENT_HTML5);

			if ($decoded === $scheme_test) {
				break;
			}

			$scheme_test = $decoded;
		}

		$scheme_test = preg_replace('/[\x00-\x20\x7F]+/', '', $scheme_test);
		$lead        = substr($scheme_test, 0, strcspn($scheme_test, '/?#'));

		if (!preg_match('#^https?://#i', $scheme_test) && (strpos($lead, ':') !== false || strpos($lead, '&') !== false)) {
			$href = '';
		}
	}

	if ($href != '') {
		$value = '<a class="linkEditMain" href="' . htmlspecialchars($href, ENT_QUOTES, $charset) . '">' . $value  . '</a>';
	}

	return $value;
}

/**
 * Deprecated - wrapper to set_user_setting(). Used as part of Cacti's lib functionality.
 *
 * @param string $config_name The name of the configuration setting as specified $settings array.
 * @param mixed $value The values to be saved.
 * @param mixed $user The user id, otherwise the session user.
 *
 * @return void No value is returned.
 *
 * @deprecated v1.0
 */
function set_graph_config_option($config_name, $value, $user = -1) {
	set_user_setting($config_name, $value, $user);
}

/**
 * Deprecated - wrapper to user_setting_exists. Used as part of Cacti's lib functionality.
 *
 * @param string $config_name The name of the configuration setting as specified $settings_user
 *   array in 'include/global_settings.php'.
 * @param int $user_id The id of the user to check the configuration value for.
 *
 * @return bool True if a value exists, false if a value does not exist.
 *
 * @deprecated v1.0
 */
function graph_config_value_exists($config_name, $user_id) {
	return user_setting_exists($config_name, $user_id);
}

/**
 * Deprecated - wrapper to read_default_user_setting. Used as part of Cacti's lib functionality.
 *
 * @param string $config_name The name of the configuration setting as specified $settings array
 *   in 'include/global_settings.php'.
 *
 * @return string The default value of the configuration option.
 *
 * @deprecated v1.0
 */
function read_default_graph_config_option($config_name) {
	return read_default_user_setting($config_name);
}

/**
 * Deprecated - finds the current value of a graph configuration setting. Used as part of Cacti's
 * lib functionality.
 *
 * @param string $config_name The name of the configuration setting as specified $settings_user
 *   array in 'include/global_settings.php'.
 * @param bool $force The force.
 *
 * @return string The current value of the graph configuration option.
 *
 * @deprecated v1.0
 */
function read_graph_config_option($config_name, $force = false) {
	return read_user_setting($config_name, false, $force);
}

/**
 * Sets/updates aLL user settings. Used as part of Cacti's lib functionality.
 *
 * @param mixed $user The user id, otherwise the session user.
 *
 * @return void No value is returned.
 */
function save_user_settings($user = -1) {
	global $settings_user;

	include_once(__DIR__ . '/user_setting_validation.php');

	if ($user == -1 || empty($user)) {
		$user = $_SESSION['sess_user_id'];
	}

	if (cacti_user_is_guest_account($user, get_guest_account())) {
		return;
	}

	foreach ($settings_user as $tab_short_name => $tab_fields) {
		foreach ($tab_fields as $field_name => $field_array) {
			/* Check every field with a numeric default value and reset it to default if the inputted value is not numeric  */
			if (isset($field_array['default']) && is_numeric($field_array['default']) && !is_numeric(get_nfilter_request_var($field_name))) {
				set_request_var($field_name, $field_array['default']);
			}

			if (isset($field_array['method'])) {
				if ($field_array['method'] == 'checkbox') {
					set_user_setting($field_name, (isset_request_var($field_name) ? 'on' : ''), $user);
				} elseif ($field_array['method'] == 'checkbox_group') {
					foreach ($field_array['items'] as $sub_field_name => $sub_field_array) {
						set_user_setting($sub_field_name, (isset_request_var($sub_field_name) ? 'on' : ''), $user);
					}
				} elseif ($field_array['method'] == 'textbox_password') {
					if (get_nfilter_request_var($field_name) != get_nfilter_request_var($field_name.'_confirm')) {
						$_SESSION['sess_error_fields'][$field_name] = $field_name;
						$_SESSION['sess_field_values'][$field_name] = get_nfilter_request_var($field_name);
						$errors[4] = 4;
					} elseif (isset_request_var($field_name)) {
						set_user_setting($field_name, get_nfilter_request_var($field_name), $user);
					}
				} elseif ((isset($field_array['items'])) && (is_array($field_array['items']))) {
					foreach ($field_array['items'] as $sub_field_name => $sub_field_array) {
						if (isset_request_var($sub_field_name)) {
							$validated_sub = cacti_validate_user_setting_value($sub_field_name, get_nfilter_request_var($sub_field_name), $sub_field_array);
							if ($validated_sub !== false) {
								set_user_setting($sub_field_name, $validated_sub, $user);
							}
						}
					}
				} elseif (isset_request_var($field_name)) {
					$field_value = get_nfilter_request_var($field_name);

					if (!cacti_user_setting_value_allowed($field_array, $field_value)) {
						continue;
					}

					$validated_val = cacti_validate_user_setting_value($field_name, $field_value, $field_array);
					if ($validated_val !== false) {
						set_user_setting($field_name, $validated_val, $user);
					} elseif (isset($field_array['default'])) {
						set_user_setting($field_name, $field_array['default'], $user);
					}
				}
			}
		}
	}
}

/**
 * Sets/updates a user setting with the given value. Used as part of Cacti's lib functionality.
 *
 * @param string $config_name The name of the configuration setting as specified $settings array.
 * @param mixed $value The values to be saved.
 * @param mixed $user The user id, otherwise the session user.
 *
 * @return void No value is returned.
 */
function set_user_setting($config_name, $value, $user = -1) {
	global $settings_user;

	if ($user == -1 && isset($_SESSION['sess_user_id'])) {
		$user = $_SESSION['sess_user_id'];
	}

	if ($user == -1) {
		if (isset($_SESSION['sess_user_id'])) {
			$mode = 'WEBUI';
		} else {
			$mode = 'POLLER';
		}

		cacti_log('NOTE: Attempt to set user setting \'' . $config_name . '\', with no user id: ' . cacti_debug_backtrace('', false, false, 0, 1), false, $mode, POLLER_VERBOSITY_MEDIUM);
	} elseif (db_table_exists('settings_user')) {
		if (strlen($config_name) > 255) {
			cacti_log("ERROR: User setting name '$config_name' is too long, will be truncated", false, 'SYSTEM');
		}

		db_execute_prepared('INSERT INTO settings_user
			(user_id, name, value) VALUES (?, ?, ?)
			ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
			array($user, $config_name, $value));

		unset($_SESSION['sess_user_config_array']);
		$settings_user[$config_name]['value'] = $value;
	}
}

/**
 * Determines if a value exists for the current user/setting specified. Used as part of Cacti's
 * lib functionality.
 *
 * @param string $config_name The name of the configuration setting as specified $settings_user
 *   array in 'include/global_settings.php'.
 * @param mixed $user_id The id of the user to check the configuration value for.
 *
 * @return bool True if a value exists, false if a value does not exist.
 */
function user_setting_exists($config_name, $user_id) {
	if (!db_table_exists('settings_user')) {
		return false;
	}

	/* not cached: the answer depends on the user as well as the name, and a setting can be saved or cleared later in the request */
	$value = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM settings_user
		WHERE name = ?
		AND user_id = ?',
		array($config_name, $user_id));

	return ($value !== false && $value > 0);
}

/**
 * If a value exists for the current user/setting specified, removes it. Used as part of Cacti's
 * lib functionality.
 *
 * @param string $config_name The name of the configuration setting as specified $settings_user
 *   array in 'include/global_settings.php'.
 * @param mixed $user The id of the user to check the configuration value for.
 *
 * @return void No value is returned.
 */
function clear_user_setting($config_name, $user = -1) {
	global $settings_user;

	if ($user == -1) {
		$user = $_SESSION['sess_user_id'];
	}

	if (db_table_exists('settings_user')) {
		db_execute_prepared('DELETE FROM settings_user
			WHERE name = ?
			AND user_id = ?',
			array($config_name, $user));
	}

	unset($_SESSION['sess_user_config_array']);
}

/**
 * Finds the default value of a user configuration setting. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $config_name The name of the configuration setting as specified $settings array
 *   in 'include/global_settings.php'.
 *
 * @return string The default value of the configuration option.
 */
function read_default_user_setting($config_name) {
	global $config, $settings_user;

	foreach ($settings_user as $tab_array) {
		if (isset($tab_array[$config_name]) && isset($tab_array[$config_name]['default'])) {
			return $tab_array[$config_name]['default'];
		} else {
			foreach ($tab_array as $field_array) {
				if (isset($field_array['items']) && isset($field_array['items'][$config_name]) && isset($field_array['items'][$config_name]['default'])) {
					return $field_array['items'][$config_name]['default'];
				}
			}
		}
	}
}

/**
 * Returns the value of a User Setting from the User Groups of a User. Used as part of
 * Cacti's lib functionality.
 *
 * A User Group's User Settings apply only to a User who may not keep custom User
 * Settings, that is when 'Allow this User to Keep Custom Graph Settings' is unchecked on
 * the User and 'Allow Users of this Group to keep custom User Settings' is unchecked on
 * every enabled User Group they belong to. Disabled User Groups are ignored. When more
 * than one User Group sets the value, the User Group with the lowest id whose value is
 * valid applies.
 *
 * @param string $config_name The name of the User Setting.
 * @param int    $user_id     The User to resolve the value for.
 *
 * @return string|false The User Group value, or false when no User Group value applies.
 */
function read_user_group_setting($config_name, $user_id) {
	static $custom_settings = array();

	$user_id = (int) $user_id;

	// every User may save their own horizontal scroll choice (auth_profile.php), so no group value applies
	if ($config_name === 'enable_hscroll') {
		return false;
	}

	if ($user_id <= 0 || !db_table_exists('settings_user_group')) {
		return false;
	}

	if (!isset($custom_settings[$user_id])) {
		$custom_settings[$user_id] = (bool) db_fetch_cell_prepared("SELECT COUNT(*)
			FROM user_auth AS ua
			LEFT JOIN user_auth_group_members AS uagm
			ON uagm.user_id = ua.id
			LEFT JOIN user_auth_group AS uag
			ON uag.id = uagm.group_id
			AND uag.enabled = 'on'
			WHERE ua.id = ?
			AND (ua.graph_settings = 'on' OR uag.graph_settings = 'on')",
			array($user_id));
	}

	if ($custom_settings[$user_id]) {
		return false;
	}

	$values = db_fetch_assoc_prepared("SELECT sug.value
		FROM settings_user_group AS sug
		INNER JOIN user_auth_group AS uag
		ON uag.id = sug.group_id
		INNER JOIN user_auth_group_members AS uagm
		ON uagm.group_id = uag.id
		WHERE uagm.user_id = ?
		AND uag.enabled = 'on'
		AND sug.name = ?
		ORDER BY uag.id",
		array($user_id, $config_name));

	if (!cacti_sizeof($values)) {
		return false;
	}

	if (!function_exists('cacti_user_setting_field')) {
		include_once(__DIR__ . '/user_setting_validation.php');
	}

	$field = cacti_user_setting_field($config_name);

	// a group value must pass the checks a user's own value passes, so an invalid one gives way to the next group
	foreach ($values as $value) {
		if ($field !== null) {
			$valid = cacti_validate_user_setting_value($config_name, $value['value'], $field);
		} elseif ($config_name === 'user_language' && !isset($GLOBALS['settings_user'])) {
			// the language is read before the settings are defined, so check it against the known locales instead
			$valid = isset($GLOBALS['lang2locale'][$value['value']]) ? $value['value'] : false;
		} else {
			return false;
		}

		if ($valid !== false) {
			return $valid;
		}
	}

	return false;
}

/**
 * Finds the current value of a graph configuration setting. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $config_name The name of the configuration setting as specified $settings_user
 *   array in 'include/global_settings.php'.
 * @param mixed $default The default value is none is set.
 * @param bool $force Pull the data from the database if true ignoring session.
 * @param mixed $user Assume this user's identity.
 *
 * @return mixed The current value of the user setting.
 */
function read_user_setting($config_name, $default = false, $force = false, $user = 0) {
	global $config;

	/* users must have cacti user auth turned on to use this, or the guest account must be active */
	if ($user == 0 && isset($_SESSION['sess_user_id'])) {
		$effective_uid = $_SESSION['sess_user_id'];
	} elseif (read_config_option('auth_method') == 0 || $user > 0) {
		/* first attempt to get the db setting for guest */
		if ($user == 0) {
			$effective_uid = db_fetch_cell("SELECT user_auth.id
				FROM settings
				INNER JOIN user_auth
				ON user_auth.username = settings.value
				WHERE settings.name = 'guest_user'");

			if ($effective_uid == '') {
				$effective_uid = 0;
			}
		} else {
			$effective_uid = $user;
		}

		$db_setting = read_user_group_setting($config_name, $effective_uid);

		if ($db_setting !== false) {
			$db_setting = array('value' => $db_setting);
		} elseif (db_table_exists('settings_user')) {
			$db_setting = db_fetch_row_prepared('SELECT value
				FROM settings_user
				WHERE name = ?
				AND user_id = ?',
				array($config_name, $effective_uid));
		}

		if (cacti_sizeof($db_setting)) {
			return $db_setting['value'];
		} elseif ($default !== false) {
			return $default;
		} else {
			return read_default_user_setting($config_name);
		}
	} else {
		$effective_uid = 0;
	}

	if (!$force) {
		if (isset($_SESSION['sess_user_config_array'])) {
			$user_config_array = $_SESSION['sess_user_config_array'];
		}
	}

	if (!isset($user_config_array[$config_name])) {
		$db_setting = read_user_group_setting($config_name, $effective_uid);

		if ($db_setting !== false) {
			$db_setting = array('value' => $db_setting);
		} elseif (db_table_exists('settings_user')) {
			$db_setting = db_fetch_row_prepared('SELECT value
				FROM settings_user
				WHERE name = ?
				AND user_id = ?',
				array($config_name, $effective_uid));
		}

		if (cacti_sizeof($db_setting)) {
			$user_config_array[$config_name] = $db_setting['value'];
		} elseif ($default !== false) {
			$user_config_array[$config_name] = $default;
		} else {
			$user_config_array[$config_name] = read_default_user_setting($config_name);
		}

		if (isset($_SESSION)) {
			$_SESSION['sess_user_config_array'] = $user_config_array;
		} else {
			$config['config_user_settings_array'] = $user_config_array;
		}
	}

	return $user_config_array[$config_name];
}

/**
 * Determines of a Cacti setting should be maintained on the Remote Data Collector separate from
 * the Main cacti server. Used as part of Cacti's lib functionality.
 *
 * @param string $config_name The name of the configuration setting as specified $settings array.
 *
 * @return bool True if the setting should be saved locally.
 */
function is_remote_path_setting($config_name) {
	global $config;

	if ($config['poller_id'] > 1 && (strpos($config_name, 'path_') !== false || strpos($config_name, '_path') !== false)) {
		return true;
	} else {
		return false;
	}
}

/**
 * Sets/updates a cacti config option with the given value. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $config_name The name of the configuration setting as specified $settings array.
 * @param mixed $value The values to be saved.
 * @param bool $remote Push the setting to the remote with the exception of path variables.
 *
 * @return void No value is returned.
 */
function set_config_option($config_name, $value, $remote = false) {
	global $config;

	include_once($config['base_path'] . '/lib/poller.php');

	if (strlen($config_name) > 255) {
		cacti_log("ERROR: Config option name '$config_name' is too long, will be truncated", false, 'SYSTEM');
	}

	db_execute_prepared('INSERT INTO settings
		(name, value) VALUES (?, ?)
		ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
		array($config_name, $value));

	if ($remote && !is_remote_path_setting($config_name)) {
		$gone_time = 2 * read_poller_interval();

		$pollers = array_rekey(
			db_fetch_assoc('SELECT id,
				UNIX_TIMESTAMP() - UNIX_TIMESTAMP(last_status) AS last_polled
				FROM poller
				WHERE id > 1
				AND disabled=""'),
			'id', 'last_polled'
		);

		$sql = 'INSERT INTO settings (name, value)
			VALUES (?, ?)
			ON DUPLICATE KEY UPDATE `value`= VALUES(`value`)';

		foreach($pollers as $p => $t) {
			if ($t > $gone_time) {
				raise_message('poller_' . $p, __('Settings save to Data Collector %d skipped due to heartbeat.', $p), MESSAGE_LEVEL_WARN);
			} else {
				$rcnn_id = poller_connect_to_remote($p);

				if ($rcnn_id) {
					if (db_execute_prepared($sql, array($config_name, $value), false, $rcnn_id) === false) {
						$rcnn_id = false;
					}
				}

				// check if we still have rcnn_id, if it's now become false, we had a problem
				if (!$rcnn_id) {
					raise_message('poller_' . $p, __('Settings save to Data Collector %d Failed.', $p), MESSAGE_LEVEL_ERROR);
				}
			}
		}
	}

	// Empty the cache, as long-running processes read changes of other processes after a write
	if ($config['is_web']) {
		$_SESSION['sess_config_array']  = array();
	} else {
		$config['config_options_array'] = array();
	}

	if (!empty($config['DEBUG_SET_CONFIG_OPTION'])) {
		file_put_contents(sys_get_temp_dir() . '/cacti-option.log', get_debug_prefix() . cacti_debug_backtrace($config_name, false, false, 0, 1) . "\n", FILE_APPEND);
	}
}

/**
 * Updates a Cacti setting only when its row already exists. Used as part of Cacti's lib
 * functionality.
 *
 * Use it for state that several processes share through the settings table, such as a
 * run marker that a finished process must not recreate after another process removed it.
 * The existence check and the update are one statement, so no other process can delete
 * the row in between.  Other processes read the value with
 * read_config_option($config_name, true).
 *
 * The write goes to this server's database only.  Use set_config_option() with $remote for
 * configuration that remote data collectors need.
 *
 * @param string $config_name The name of the setting.
 * @param mixed $value The value to store.
 *
 * @return bool True when the setting exists and now holds the value, false when it does
 *   not exist or the update failed.
 */
function set_config_option_if_exists(string $config_name, mixed $value) : bool {
	global $config;

	if (db_execute_prepared('UPDATE settings SET value = ? WHERE name = ?', [$value, $config_name]) === false) {
		return false;
	}

	// Cacti connects with FOUND_ROWS, so a row that already held the value counts.
	if (db_affected_rows() < 1) {
		return false;
	}

	// The next read loads the stored value instead of a stale cached one.
	if ($config['is_web']) {
		if (isset($_SESSION['sess_config_array']) && is_array($_SESSION['sess_config_array'])) {
			unset($_SESSION['sess_config_array'][$config_name]);
		}
	} elseif (isset($config['config_options_array']) && is_array($config['config_options_array'])) {
		unset($config['config_options_array'][$config_name]);
	}

	return true;
}

/**
 * Determines if a value exists for the current user/setting specified. Used as part of Cacti's
 * lib functionality.
 *
 * @param string $config_name The name of the configuration setting as specified $settings array
 *   in 'include/global_settings.php'.
 *
 * @return bool True if a value exists, false if a value does not exist.
 */
function config_value_exists($config_name) {
	static $config_values = array();

	/* Only a setting that was found is remembered: isset() is true for a cached
	 * false, which would hide a setting stored later in the same process (the
	 * installer stores the paths it is given, then reads them back). */
	if (empty($config_values[$config_name])) {
		$value = db_fetch_cell_prepared('SELECT COUNT(*) FROM settings WHERE name = ?', array($config_name));

		if ($value > 0) {
			$config_values[$config_name] = true;
		} else {
			$config_values[$config_name] = false;
		}
	}

	return $config_values[$config_name];
}

/**
 * Finds the default value of a Cacti configuration setting. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $config_name The name of the configuration setting as specified $settings array
 *   in 'include/global_settings.php'.
 *
 * @return mixed The default value of the configuration option.
 */
function read_default_config_option($config_name) {
	global $config, $settings;

	if (isset($settings) && is_array($settings)) {
		foreach ($settings as $tab_array) {
			if (isset($tab_array[$config_name]) && isset($tab_array[$config_name]['default'])) {
				return $tab_array[$config_name]['default'];
			} else {
				foreach ($tab_array as $field_array) {
					if (isset($field_array['items']) && isset($field_array['items'][$config_name]) && isset($field_array['items'][$config_name]['default'])) {
						return $field_array['items'][$config_name]['default'];
					}
				}
			}
		}
	}
}

/**
 * Handles the prime common config settings. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function prime_common_config_settings() {
	global $config;

	//$start = microtime(true);

	$common_settings = array(
		'auth_method',
		'auth_cache_enabled',
		'path_cactilog',
		'rrdtool_version',
		'log_verbosity',
		'log_destination',
		'default_image_format',
		'default_graph_width',
		'default_graph_height',
		'default_datechar',
		'default_date_format',
		'default_poller',
		'default_site',
		'i18n_language_support',
		'i18n_default_language',
		'reports_allow_ln',

		// Common page rendering
		'selective_debug',
		'selected_theme',
		'min_tree_width',
		'max_tree_width',
	);

	if ($config['is_web']) {
		$extra_settings = array(
			// Common all pages
			'force_https',
			'content_security_policy_script',
			'content_security_alternate_sources',
			'deletion_verification',

			// Common graphing
			'rrdtool_watermark',
			'realtime_cache_path',
			'path_rrdtool',
			'hide_disabled',
			'graph_watermark',
			'graph_dateformat',
			'font_method',
			'date',
			'boost_rrd_update_system_enable',
			'boost_rrd_update_max_records_per_select',
			'boost_rrd_update_enable',
			'boost_png_cache_enable',
			'remote_storage_method',
		);
	} else {
		$extra_settings = array(
			// Common polling
			'poller_interval',
			'snmp_version',
			'snmp_username',
			'snmp_timeout',
			'snmp_community',
			'snmp_auth_protocol',
			'snmp_security_level',
			'snmp_priv_protocol',
			'snmp_priv_passphrase',
			'snmp_port',
			'snmp_password',
			'snmp_retries',
			'device_threads',
			'max_get_size',
			'availability_method',
			'ping_method',
			'ping_port',
			'ping_retries',
			'ping_timeout',
			'path_snmpbulkwalk',
			'path_snmpwalk',
			'path_snmpget',
			'path_spine',

			// Common API
			'default_template',
			'delete_verification',

			// Thold
			'alert_bl_trigger',
			'alert_deadnotify',
			'alert_email',
			'alert_exempt',
			'alert_repeat',
			'alert_trigger',
			'base_url',
			'thold_alert_snmp_warning',
			'thold_alert_snmp_normal',
			'thold_alert_snmp',
			'thold_daemon_debug',
			'thold_disable_all',
			'thold_log_debug',
			'thold_send_text_only',
			'thold_show_datasource',
		);
	}

	$common_settings = array_merge($common_settings, $extra_settings);

	$settings = array_rekey(
		db_fetch_assoc_prepared('SELECT name, value
			FROM settings
			WHERE name IN (' . trim(str_repeat('?, ', cacti_sizeof($common_settings)),', ') . ')',
			$common_settings),
		'name', 'value'
	);

	if (isset($_SESSION['sess_config_array'])) {
		$sess = true;
	} else {
		$sess = false;
	}

	if (cacti_sizeof($settings)) {
		foreach($settings as $name => $value) {
			if ($sess) {
				$_SESSION['sess_config_array'][$name] = $value;
			} else {
				$config['config_options_array'][$name] = $value;
			}
		}
	}

	//$end = microtime(true);

	//cacti_log('The Total common load time:' . round($end - $start, 4));
}

/**
 * Finds the current value of a Cacti configuration setting. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $config_name The name of the configuration setting as specified as a key in
 *   $settings array in 'include/global_settings.php'.
 * @param bool $force Pull the data from the database if true ignoring session.  Use it
 *   to see a value that another process may have changed since this one cached it; the
 *   value read replaces the cached one.
 *
 * @return string|false The current value of the configuration option.
 */
function read_config_option($config_name, $force = false) {
	global $config, $database_hostname, $database_default, $database_port, $database_sessions;

	$loaded = false;

	if ($config['is_web']) {
		$sess = true;
		if (isset($_SESSION['sess_config_array'][$config_name])) {
			$loaded = true;
		}
	} else {
		$sess = false;
		if (isset($config['config_options_array'][$config_name])) {
			$loaded = true;
		}
	}

	if (!empty($config['DEBUG_READ_CONFIG_OPTION'])) {
		file_put_contents(sys_get_temp_dir() . '/cacti-option.log', get_debug_prefix() . cacti_debug_backtrace($config_name, false, false, 0, 1) . "\n", FILE_APPEND);
	}

	// Do we have a value already stored in the array, or
	// do we want to make sure we have the latest value
	// from the database?
	if (!$loaded || $force) {
		// We need to check against the DB, but lets assume default value
		// unless we can actually read the DB
		$value = read_default_config_option($config_name);

		if (!empty($config['DEBUG_READ_CONFIG_OPTION'])) {
			file_put_contents(sys_get_temp_dir() . '/cacti-option.log', get_debug_prefix() .
				" $config_name: " .
				' dh: ' . isset($database_hostname) .
				' dp: ' . isset($database_port) .
				' dd: ' . isset($database_default) .
				' ds: ' . isset($database_sessions["$database_hostname:$database_port:$database_default"]) .
				"\n", FILE_APPEND);

			if (isset($database_hostname) && isset($database_port) && isset($database_default)) {
				file_put_contents(sys_get_temp_dir() . '/cacti-option.log', get_debug_prefix() .
					" $config_name: [$database_hostname:$database_port:$database_default]\n", FILE_APPEND);
			}
		}

		// Are the database variables set, and do we have a connection??
		// If we don't, we'll only use the default value without storing
		// so that we can read the database version later.
		if (isset($database_hostname) && isset($database_port) && isset($database_default) &&
		    isset($database_sessions["$database_hostname:$database_port:$database_default"])) {

			// Get the database setting
			$db_result = db_fetch_row_prepared('SELECT value FROM settings WHERE name = ?', array($config_name), false);

			if (cacti_sizeof($db_result)) {
				$value = $db_result['value'];
			}

			// Store whatever value we have in the array
			if ($sess) {
				if (!isset($_SESSION['sess_config_array']) || !is_array($_SESSION['sess_config_array'])) {
					$_SESSION['sess_config_array'] = array();
				}

				$_SESSION['sess_config_array'][$config_name] = $value;
			} else {
				if (!isset($config['config_options_array']) || !is_array($config['config_options_array'])) {
					$config['config_options_array'] = array();
				}

				$config['config_options_array'][$config_name] = $value;
			}
		}
	} else {
		// We already have the value stored in the array and
		// we don't want to force a db read, so use the cached
		// version
		if ($sess) {
			$value = $_SESSION['sess_config_array'][$config_name];
		} else {
			$value = $config['config_options_array'][$config_name];
		}
	}

	return $value;
}

/**
 * Finds the Poller Interval in seconds. The stored value can be empty, text,
 * zero or negative, for example after a hand edit of the settings table. None
 * of those is an interval, so the default of the setting applies, which keeps
 * arithmetic and SQL built from the interval valid.
 *
 * @param bool $force Pull the data from the database, as read_config_option() does.
 *
 * @return int The Poller Interval, always greater than zero.
 */
function read_poller_interval($force = false) {
	$interval = (int) read_config_option('poller_interval', $force);

	return $interval > 0 ? $interval : 300;
}

/**
 * Checks the user settings and if the user selected theme is set, returns it otherwise returns
 * the system default. Used as part of Cacti's lib functionality.
 *
 * @return string The theme name.
 */
/**
 * cacti_user_setting_value_allowed - checks a value against the setting it is for
 *
 * A setting chosen from a fixed list accepts only values from that list.
 * Other kinds of setting are not restricted here.
 *
 * @param  array $setting - the setting's definition from $settings_user
 * @param  mixed $value   - the value to store
 *
 * @return bool  true when the value may be stored
 */
function cacti_user_setting_value_allowed($setting, $value) {
	if (isset($setting['method'], $setting['array']) && $setting['method'] == 'drop_array' && is_array($setting['array']) && cacti_sizeof($setting['array'])) {
		return (is_string($value) || is_int($value)) && isset($setting['array'][$value]);
	}

	return true;
}

/**
 * cacti_is_theme_name - checks that a value names an installed theme
 *
 * The name becomes part of file paths and of page output, so it must be a
 * plain directory name under include/themes that holds a main.css.
 *
 * @param  mixed $theme - the value to check
 *
 * @return bool  true when the value is the name of an installed theme
 */
function cacti_is_theme_name($theme) {
	global $config;

	if (!is_string($theme) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/D', $theme)) {
		return false;
	}

	return is_file($config['base_path'] . '/include/themes/' . $theme . '/main.css');
}

function get_selected_theme() {
	global $config, $themes;

	// shortcut if theme is set in session
	if (isset($_SESSION['selected_theme'])) {
		if (cacti_is_theme_name($_SESSION['selected_theme'])) {
			return $_SESSION['selected_theme'];
		}
	}

	// default to system selected theme
	$theme = read_config_option('selected_theme');

	// check for a pre-1.x cacti being upgraded
	if ($theme == '' && !db_table_exists('settings_user')) {
		return 'modern';
	}

	// figure out user defined theme
	if (isset($_SESSION['sess_user_id'])) {
		// fetch user defined theme, or the User Group theme for a User who may not keep their own
		$user_theme = read_user_group_setting('selected_theme', $_SESSION['sess_user_id']);

		if ($user_theme === false) {
			$user_theme = db_fetch_cell_prepared("SELECT value
				FROM settings_user
				WHERE name='selected_theme'
				AND user_id = ?",
				array($_SESSION['sess_user_id']), '', false);
		}

		// user has a theme
		if (!empty($user_theme)) {
			$theme = $user_theme;
		}
	}

	if (!cacti_is_theme_name($theme)) {
		// never hand back a name that failed the check, even when no other theme is found
		$theme = 'modern';

		foreach($themes as $t => $name) {
			if ($t != 'classic') {
				if (cacti_is_theme_name($t)) {
					$theme = $t;

					if (isset($_SESSION['sess_user_id'])) {
						db_execute_prepared('UPDATE settings_user
							SET value = ?
							WHERE user_id = ?
							AND name = "selected_theme"',
							array($theme, $_SESSION['sess_user_id']));
					}

					break;
				}
			}
		}
	}

	// update session
	$_SESSION['selected_theme'] = $theme;

	return $theme;
}

/**
 * Validates the value of a form field and Takes the appropriate action if the input is not valid.
 * Used as part of Cacti's lib functionality.
 *
 * @param string $field_value Value of the form field.
 * @param string $field_name Name of the $_POST field as specified in the HTML.
 * @param string $regexp_match (optionally) enter a regular expression to match the value against.
 * @param bool $allow_nulls Whether to allow an empty string as a value or not.
 * @param int $custom_message The ID of the message to raise upon an error which is defined in the
 *   $messages array in 'include/global_arrays.php'.
 *
 * @return string The original $field_value.
 */
function form_input_validate($field_value, $field_name, $regexp_match, $allow_nulls, $custom_message = 3) {
	global $messages;

	/* a field posted as name[]=x is never a valid single value, and it would
	 * reach preg_match() or the database as an array */
	if (is_array($field_value)) {
		$_SESSION['sess_field_values'][$field_name] = '';

		raise_message($custom_message);

		$_SESSION['sess_error_fields'][$field_name] = $field_name;

		return '';
	}

	/* write current values to the "field_values" array so we can retain them */
	$_SESSION['sess_field_values'][$field_name] = $field_value;

	if (($allow_nulls == true) && ($field_value == '')) {
		return $field_value;
	}

	if ($allow_nulls == false && $field_value == '') {
		if (read_config_option('log_validation') == 'on') {
			cacti_log("Form Validation Failed: Variable '$field_name' does not allow nulls and variable is null", false);
		}

		raise_message($custom_message);

		$_SESSION['sess_error_fields'][$field_name] = $field_name;
	} elseif ($regexp_match != '' && !preg_match('/' . $regexp_match . '/', $field_value)) {
		if (read_config_option('log_validation') == 'on') {
			cacti_log("Form Validation Failed: Variable '$field_name' with Value '$field_value' Failed REGEX '$regexp_match'", false);
			cacti_debug_backtrace('REGEX FAILURE');
		}

		raise_message($custom_message);

		$_SESSION['sess_error_fields'][$field_name] = $field_name;
	}

	return $field_value;
}

/**
 * The check of the dashes of a graph item: a list of numbers as RRDtool reads them, also .5 and 5.
 *
 * @param mixed $graph_type_id The type of the graph item.
 *
 * @return string The expression for form_input_validate(). It is empty for types without dashes, as
 *   their form hides the field but still sends it.
 */
function graph_item_dashes_regexp($graph_type_id) {
	$types = array(
		GRAPH_ITEM_TYPE_HRULE,
		GRAPH_ITEM_TYPE_VRULE,
		GRAPH_ITEM_TYPE_LINE1,
		GRAPH_ITEM_TYPE_LINE2,
		GRAPH_ITEM_TYPE_LINE3,
		GRAPH_ITEM_TYPE_LINESTACK
	);

	if (!in_array((int) $graph_type_id, $types, true)) {
		return '';
	}

	$decimal = '([0-9]+\.?[0-9]*|\.[0-9]+)([eE][-+]?[0-9]+)?';

	return '^ *' . $decimal . '(, *' . $decimal . ')*\z';
}

/**
 * The check of the value of a graph item: a TICK takes a fraction and the shift of a line or an area
 * takes whole seconds. The value of a rule can hold a variable, and other types do not use it.
 *
 * @param mixed $graph_type_id The type of the graph item.
 * @param mixed $shift The shift checkbox, 'on' when it is set.
 *
 * @return string The expression for form_input_validate(), empty when any value is accepted.
 */
function graph_item_value_regexp($graph_type_id, $shift) {
	$types = array(
		GRAPH_ITEM_TYPE_LINE1,
		GRAPH_ITEM_TYPE_LINE2,
		GRAPH_ITEM_TYPE_LINE3,
		GRAPH_ITEM_TYPE_LINESTACK,
		GRAPH_ITEM_TYPE_AREA,
		GRAPH_ITEM_TYPE_STACK
	);

	if ($graph_type_id == GRAPH_ITEM_TYPE_TIC) {
		return '^ *[-+]?([0-9]+\.?[0-9]*|\.[0-9]+)([eE][-+]?[0-9]+)? *\z';
	}

	if ($shift == 'on' && in_array((int) $graph_type_id, $types, true)) {
		return '^ *[-+]?[0-9]+ *\z';
	}

	return '';
}

/**
 * Determines if a request variable has changed between page loads. Used as part of Cacti's lib
 * functionality.
 *
 * @param mixed $request The request.
 * @param string $session The session.
 *
 * @return int True if the value changed between loads.
 */
function check_changed($request, $session) {
	if ((isset_request_var($request)) && (isset($_SESSION[$session]))) {
		if (get_nfilter_request_var($request) != $_SESSION[$session]) {
			return 1;
		}
	}
}

/**
 * Finds whether an error message has been raised and has not been outputted to the user. Used as
 * part of Cacti's lib functionality.
 *
 * @return bool Whether the messages array contains an error or not.
 */
function is_error_message() {
	global $config, $messages;

	if (isset($_SESSION['sess_error_fields']) && cacti_sizeof($_SESSION['sess_error_fields'])) {
		return true;
	} else {
		return false;
	}
}

/**
 * Get the level for the current message. Used as part of Cacti's lib functionality.
 *
 * @param array $current_message The current message.
 *
 * @return int Int.
 */
function get_message_level($current_message) {
	$current_level = MESSAGE_LEVEL_NONE;

	if (isset($current_message['level'])) {
		$current_level = $current_message['level'];
	} elseif (isset($current_message['type'])) {
		switch ($current_message['type']) {
			case 'error':
				$current_level = MESSAGE_LEVEL_ERROR;
				break;
			case 'info':
				$current_level = MESSAGE_LEVEL_INFO;
				break;
		}
	}

	return $current_level;
}

/**
 * Finds the level of the current message instance. Used as part of Cacti's lib functionality.
 *
 * @param mixed $current_message Message array the message instance.
 *
 * @return string A formatted message.
 */
function get_format_message_instance($current_message) {
	if (is_array($current_message)) {
		$fmessage = isset($current_message['message']) ? $current_message['message'] : __esc('Message Not Found.');
	} else {
		$fmessage = $current_message;
	}

	$level = get_message_level($current_message);

	switch ($level) {
		case MESSAGE_LEVEL_NONE:
			$message = '<span>' . $fmessage . '</span>';
			break;
		case MESSAGE_LEVEL_INFO:
			$message = '<span class="deviceUp">' . $fmessage . '</span>';
			break;
		case MESSAGE_LEVEL_WARN:
			$message = '<span class="deviceWarning">' . $fmessage . '</span>';
			break;
		case MESSAGE_LEVEL_ERROR:
			$message = '<span class="deviceDown">' . $fmessage . '</span>';
			break;
		case MESSAGE_LEVEL_CSRF:
			$message = '<span class="deviceDown">' . $fmessage . '</span>';
			break;
		default:
			$message = '<span class="deviceUnknown">' . $fmessage . '</span>';
			break;
	}

	return $message;
}

/**
 * Finds the message and returns its type. Used as part of Cacti's lib functionality.
 *
 * @return int The message type 'info', 'warn', 'error' or 'csrf'.
 */
function get_message_max_type() {
	global $messages;

	$level = MESSAGE_LEVEL_NONE;
	if (isset($_SESSION['sess_messages'])) {
		if (is_array($_SESSION['sess_messages'])) {
			foreach ($_SESSION['sess_messages'] as $current_message_id => $current_message) {
				$current_level = get_message_level($current_message);
				if ($current_level == MESSAGE_LEVEL_NONE && isset($messages[$current_message_id])) {
					$current_level = get_message_level($messages[$current_message_id]);
				}

				if ($current_level != $level && $level != MESSAGE_LEVEL_NONE) {
					$level = MESSAGE_LEVEL_MIXED;
				} else {
					$level = $current_level;
				}
			}
		}
	}

	return $level;
}

/**
 * Mark a message to be displayed to the user once display_output_messages() is called. Used as
 * part of Cacti's lib functionality.
 *
 * A custom $message is plain text and is HTML-escaped here, so callers pass unescaped text
 * (__() rather than __esc()). Use raise_message_html() only for trusted markup whose dynamic
 * parts the caller has already escaped. Predefined messages from $messages and session-keyed
 * messages are not escaped again. Text a caller already escaped with __esc() or html_escape()
 * is not encoded a second time.
 *
 * @param mixed $message_id The ID of the message to raise as defined in $messages in
 *   'include/global_arrays.php'.
 * @param string $message Plain text of the message to be displayed.
 * @param int $message_level Level of the message to be displayed.
 *
 * @return bool Bool.
 */
function raise_message($message_id, $message = '', $message_level = MESSAGE_LEVEL_NONE) {
	if (!empty($message)) {
		/* plugins written for the old behaviour pass markup or __esc() text; point the log at them */
		if (raise_message_has_markup($message)) {
			$caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0];

			cacti_log(sprintf('DEBUG: raise_message() was given markup or escaped text at %s:%d.  Pass plain text, or use raise_message_html() for trusted markup.', $caller['file'] ?? '?', $caller['line'] ?? 0), false, 'WEBUI', POLLER_VERBOSITY_DEBUG);
		}

		/* html_escape() returns '' for invalid UTF-8, e.g. a device name from SNMP */
		$message = html_escape(mb_scrub((string) $message, 'UTF-8'));
	}

	return raise_message_html($message_id, $message, $message_level);
}

/**
 * Whether a plain-text message looks like it carries HTML tags or character references, which
 * raise_message() will now display literally.
 *
 * @param string $message The message text.
 *
 * @return bool True if the text contains a common HTML tag or an entity.
 */
function raise_message_has_markup($message) {
	return preg_match('/<\/?(a|b|i|u|br|p|span|div|ul|ol|li|strong|em|code|pre|font|table|tr|td|th|img|hr|h[1-6])\b|&(#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]*);/i', (string) $message) === 1;
}

/**
 * Mark a message containing trusted HTML to be displayed to the user once
 * display_output_messages() is called. The caller must escape every dynamic value in $message.
 *
 * @param mixed $message_id The ID of the message to raise as defined in $messages in
 *   'include/global_arrays.php'.
 * @param string $message HTML of the message to be displayed.
 * @param int $message_level Level of the message to be displayed.
 *
 * @return bool Bool.
 */
function raise_message_html($message_id, $message = '', $message_level = MESSAGE_LEVEL_NONE) {
	global $config, $messages, $no_http_headers;

	// This function should always exist, if not its an invalid install
	if (function_exists('session_status')) {
		$need_session = (session_status() == PHP_SESSION_NONE) && (!isset($no_http_headers));
	} else {
		return false;
	}

	if (empty($message)) {
		if (array_key_exists($message_id, $messages)) {
			$predefined = $messages[$message_id];
			if (isset($predefined['message'])) {
				$message = $predefined['message'];
			} else {
				$message = $predefined;
			}

			if ($message_level == MESSAGE_LEVEL_NONE) {
				$message_level = get_message_level($predefined);
			}
		} elseif (isset($_SESSION[$message_id])) {
			$message = $_SESSION[$message_id];
			$message_level = MESSAGE_LEVEL_ERROR;
		} else {
			$message = __('Message Not Found.');
			$message_level = MESSAGE_LEVEL_ERROR;
		}
	}

	if ($need_session) {
		cacti_session_start();
	}

	/* text stored in place of the list is shown as one error, so keep it as an entry */
	if (isset($_SESSION['sess_messages']) && !is_array($_SESSION['sess_messages'])) {
		$_SESSION['sess_messages'] = empty($_SESSION['sess_messages']) ? array() : array('custom_error' => array('level' => MESSAGE_LEVEL_ERROR, 'message' => $_SESSION['sess_messages']));
	}

	if (!isset($_SESSION['sess_messages'])) {
		$_SESSION['sess_messages'] = array();
	}

	$_SESSION['sess_messages'][$message_id] = array('message' => $message, 'level' => $message_level);

	if ($need_session) {
		cacti_session_close();
	}
}

/**
 * Raises a message that will appear in the UI as the result of an server side error that can not
 * be captured normally. Used as part of Cacti's lib functionality.
 *
 * @param string $title The title for the dialog title bar.
 * @param string $header Header section for the message.
 * @param string $message The actual error message to display.
 *
 * @return void No value is returned.
 */
function raise_message_javascript($title, $header, $message) {
	?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>
	<?php $json_script_flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR; ?>
	var mixedReasonTitle = DOMPurify.sanitize(<?php print json_encode($title, $json_script_flags);?>);
	var mixedOnPage      = DOMPurify.sanitize(<?php print json_encode($header, $json_script_flags);?>);
	sessionMessage   = {
		message: DOMPurify.sanitize(<?php print json_encode($message, $json_script_flags);?>),
		level: MESSAGE_LEVEL_MIXED
	};

	$(function() {
		displayMessages();
	});
	</script>
	<?php

	exit;
}

/**
 * Displays all of the cached messages from the raise_message() function and clears the message
 * cache. Used as part of Cacti's lib functionality.
 *
 * @return mixed JSON encoded array of messages to be displayed to the user, false if no messages.
 */
function display_output_messages() {
	global $messages;

	$omessage      = array();
	$debug_message = debug_log_return('new_graphs');

	if ($debug_message != '') {
		$omessage['level']    = MESSAGE_LEVEL_NONE;
		$omessage['message'] = $debug_message;

		debug_log_clear('new_graphs');
	} elseif (isset($_SESSION['sess_messages'])) {
		if (!is_array($_SESSION['sess_messages'])) {
			$_SESSION['sess_messages'] = array('custom_error' => array('level' => 3, 'message' => $_SESSION['sess_messages']));
		}

		$omessage['level'] = get_message_max_type();

		foreach ($_SESSION['sess_messages'] as $current_message_id => $current_message) {
			$message = get_format_message_instance($current_message);

			if (!empty($message)) {
				$omessage['message'] = (isset($omessage['message']) && $omessage['message'] != '' ? $omessage['message'] . '<br>':'') . $message;
			} else {
				cacti_log("ERROR: Cacti Error Message Id '$current_message_id' Not Defined", false, 'WEBUI');
			}
		}
	}

	clear_messages();

	return json_encode($omessage);
}

/**
 * Displays a custom error message. This function raises a custom error message using the provided
 * message. Used as part of Cacti's lib functionality.
 *
 * @param string $message The error message to be displayed.
 *
 * @return void No value is returned.
 */
function display_custom_error_message($message) {
	raise_message('custom_error', $message);
}

/**
 * Clears the message cache. Used as part of Cacti's lib functionality.
 *
 * @return bool Returns false if the session_status function does not exist.
 */
function clear_messages() {
	// This function should always exist, if not its an invalid install
	if (function_exists('session_status')) {
		$need_session = (session_status() == PHP_SESSION_NONE) && (!isset($no_http_headers));
	} else {
		return false;
	}

	if ($need_session) {
		cacti_session_start();
	}

	kill_session_var('sess_error_fields');
	kill_session_var('sess_messages');

	if ($need_session) {
		cacti_session_close();
	}
}

/**
 * Kills a session variable using unset(). Used as part of Cacti's lib functionality.
 *
 * @param string $var_name The var name.
 *
 * @return void No value is returned.
 */
function kill_session_var($var_name) {
	unset($_SESSION[$var_name]);
}

/**
 * Forces session data into the session if the session was closed for some reason. Used as part of
 * Cacti's lib functionality.
 *
 * @return bool Bool.
 */
function force_session_data() {
	global $config;

	// This function should always exist, if not its an invalid install
	if (!function_exists('session_status')) {
		return false;
	} elseif (empty($config['is_web'])) {
		// The session settings only exist on the web; a CLI script has nothing to restore
		return false;
	} elseif (session_status() == PHP_SESSION_NONE) {
		$data = $_SESSION;

		cacti_session_start();

		$_SESSION = $data;

		cacti_session_close();
	}
}

/**
 * Changes an array in the form: '$arr[0] = array('id' => 23, 'name' => 'blah')' to the form '$arr
 * = array(23 => 'blah')'. Used as part of Cacti's lib functionality.
 *
 * @param array $array The original array to manipulate.
 * @param string $key The name of the key.
 * @param string $key_value The name of the key value.
 *
 * @return array The modified array.
 */
function array_rekey($array, $key, $key_value) {
	$ret_array = array();

	if (is_array($array)) {
		foreach ($array as $item) {
			$item_key = $item[$key];

			if (is_array($key_value)) {
				foreach ($key_value as $value) {
					$ret_array[$item_key][$value] = $item[$value];
				}
			} else {
				$ret_array[$item_key] = $item[$key_value];
			}
		}
	}

	return $ret_array;
}

/**
 * Returns the log filename. Used as part of Cacti's lib functionality.
 *
 * @return string String.
 */
function cacti_log_file() {
	global $config;
	$logfile        = read_config_option('path_cactilog');
	if ($logfile == '') {
		$logfile = $config['base_path'] . '/log/cacti.log';
	}
	$config['log_path'] = $logfile;
	return $logfile;
}

/**
 * Gets the selective log level for the current script Note that the results of this function are
 * cached internally so do not refresh if called again after updating the value. Used as part of
 * Cacti's lib functionality.
 *
 * @return mixed Mixed.
 */
function get_selective_log_level() {
	static $force_level = null;

	if ($force_level !== null) {
		return $force_level;
	}

	if (isset($_SERVER['PHP_SELF'])) {
		$current_file = basename($_SERVER['PHP_SELF']);
		$dir_name     = dirname($_SERVER['PHP_SELF']);
	} elseif (isset($_SERVER['SCRIPT_NAME'])) {
		$current_file = basename($_SERVER['SCRIPT_NAME']);
		$dir_name     = dirname($_SERVER['SCRIPT_NAME']);
	} elseif (isset($_SERVER['SCRIPT_FILENAME'])) {
		$current_file = basename($_SERVER['SCRIPT_FILENAME']);
		$dir_name     = dirname($_SERVER['SCRIPT_FILENAME']);
	} else {
		$current_file = basename(__FILE__);
		$dir_name     = __DIR__;
	}

	$force_level = '';
	$debug_files = read_config_option('selective_debug');
	if ($debug_files != '') {
		$files = explode(',', $debug_files);

		if (array_search($current_file, $files) !== false) {
			$force_level = POLLER_VERBOSITY_DEBUG;
		}
	}

	if (strpos($dir_name, 'plugins') !== false) {
		$debug_plugins = read_config_option('selective_plugin_debug');
		if ($debug_plugins != '') {
			$debug_plugins = explode(',', $debug_plugins);

			foreach($debug_plugins as $myplugin) {
				if (strpos($dir_name, DIRECTORY_SEPARATOR . $myplugin) !== false) {
					$force_level = POLLER_VERBOSITY_DEBUG;
					break;
				}
			}
		}
	}

	return $force_level;
}

/**
 * Logs a string to Cacti's log file or optionally to the browser. Used as part of Cacti's lib
 * functionality.
 *
 * @param mixed $string The string to append to the log file.
 * @param bool $output (bool) whether to output the log line to the browser using print() or not.
 * @param string $environ (string) tells from where the script was called from.
 * @param mixed $level (int) only log if above the specified log level.
 *
 * @return bool Bool.
 */
function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') {
	global $config, $database_log;

	static $start = null;

	if ($start == null) {
		$start = microtime(true);
	}

	if (!isset($database_log)) {
		$database_log = false;
	}

	if (trim($string) == '') {
		return false;
	}

	$last_log     = $database_log;
	$database_log = false;
	$force_level  = get_selective_log_level();
	$oprefix      = '';
	$omessage     = '';

	/* only log if the specific level is reached, developer debug is special low + specific devdbg calls */
	if ($force_level == '') {
		if ($level != '') {
			$logVerbosity = read_config_option('log_verbosity');
			if ($logVerbosity == POLLER_VERBOSITY_DEVDBG) {
				if ($level != POLLER_VERBOSITY_DEVDBG) {
					if ($level > POLLER_VERBOSITY_LOW) {
						$database_log = $last_log;
						return;
					}
				}
			} elseif ($level > $logVerbosity) {
				$database_log = $last_log;
				return;
			}
		}
	}

	cacti_system_zone_set();

	/* fill in the current date for printing in the log */
	if (defined('CACTI_DATE_TIME_FORMAT')) {
		$date = date(CACTI_DATE_TIME_FORMAT);
	} else {
		$date = date('Y-m-d H:i:s');
	}

	cacti_browser_zone_set();

	/* determine how to log data */
	$logdestination = read_config_option('log_destination');
	$logfile        = cacti_log_file();

	/* format the message */
	if ($environ == 'POLLER') {
		$prefix = "$date - " . $environ . ': Poller[' . $config['poller_id'] . '] PID[' . getmypid() . '] ';

		if ($output) {
			$oprefix = sprintf('Total[%3.4f] ', microtime(true) - $start);
		}
	} else {
		$prefix  = "$date - " . $environ . ' ';

		if ($output) {
			$oprefix = $prefix;
		}
	}

	/* Log to Logfile */
	$message = clean_up_lines($string) . PHP_EOL;

	if ($output) {
		$omessage = $oprefix . $message;
	}

	if (($logdestination == 1 || $logdestination == 2) && read_config_option('log_verbosity') != POLLER_VERBOSITY_NONE) {
		/* print the data to the log (append) */
		$fp = @fopen($logfile, 'a');

		if ($fp) {
			$message = $prefix . $message;
			@fwrite($fp, $message);
			fclose($fp);
		}
	}

	/* Log to Syslog/Eventlog */
	/* Syslog is currently Unstable in Win32 */
	if ($logdestination == 2 || $logdestination == 3) {
		$log_type = '';
		if (strpos($string, 'ERROR:') !== false) {
			$log_type = 'err';
		} elseif (strpos($string, 'WARNING:') !== false) {
			$log_type = 'warn';
		} elseif (strpos($string, 'STATS:') !== false) {
			$log_type = 'stat';
		} elseif (strpos($string, 'NOTICE:') !== false) {
			$log_type = 'note';
		}

		if ($log_type != '') {
			if ($config['cacti_server_os'] == 'win32') {
				openlog('Cacti', LOG_NDELAY | LOG_PID, LOG_USER);
			} else {
				openlog('Cacti', LOG_NDELAY | LOG_PID, LOG_SYSLOG);
			}

			if ($log_type == 'err' && read_config_option('log_perror')) {
				syslog(LOG_CRIT, $environ . ': ' . $string);
			} elseif ($log_type == 'warn' && read_config_option('log_pwarn')) {
				syslog(LOG_WARNING, $environ . ': ' . $string);
			} elseif (($log_type == 'stat' || $log_type == 'note') && read_config_option('log_pstats')) {
				syslog(LOG_INFO, $environ . ': ' . $string);
			}

			closelog();
		}
	}

	/* print output to standard out if required */
	if ($output == true && PHP_SAPI === 'cli') {
		print $omessage;
	}

	$database_log = $last_log;
}

/**
 * Emulates the tail function with PHP native functions. It is used in 0.8.6 to speed the viewing
 * of the Cacti log file, which can be problematic in the 0.8.6 branch.
 *
 * @param string $file_name (char constant) the name of the file to tail.
 * @param mixed $number_of_lines The number of lines.
 * @param mixed $message_type (int constant) the type of message to return.
 * @param mixed $filter (char) the filtering expression to search for.
 * @param mixed &$page_nr (int) the page we want to show rows for.
 * @param mixed &$total_rows (int) the total number of rows in the logfile.
 * @param mixed $matches (bool) match or does not match the filter.
 * @param string $exclude A Log Viewer Exclusion Regex; matching lines are left out and not counted.
 *
 * @return array Array.
 */
function tail_file($file_name, $number_of_lines, $message_type = -1, $filter = '', &$page_nr = 1, &$total_rows = 0, $matches = true, $exclude = '') {
	if (!file_exists($file_name)) {
		touch($file_name);
		return array();
	}

	if (!is_readable($file_name)) {
		return array(__('Error %s is not readable', $file_name));
	}

	/* the raw line only ever has the numeric device id, not its description; resolve
	 * ids once up front so the filter below can still match on the description */
	$host_descriptions = array();

	if ($filter != '') {
		$host_descriptions = array_rekey(db_fetch_assoc('SELECT id, description FROM host'), 'id', 'description');
	}

	$fp = fopen($file_name, 'r');

	$page_nr         = max(1, (int) $page_nr);
	$number_of_lines = max(1, (int) $number_of_lines);
	$exclude         = $exclude != '' ? clog_exclude_pattern($exclude) : false;

	/* Count all lines in the logfile */
	$total_rows = 0;
	while (($line = fgets($fp)) !== false) {
		if (determine_display_log_entry($message_type, $line, $filter, $matches, $host_descriptions) &&
			($exclude === false || !preg_match($exclude, $line))) {
			++$total_rows;
		}
	}

	// Reset the page count to 1 if the number of lines is exceeded
	if (($page_nr - 1) * $number_of_lines > $total_rows) {
		set_request_var('page', 1);
		$page_nr = 1;
	}

	/* rewind file pointer, to start all over */
	rewind($fp);

	$start = $total_rows - ($page_nr * $number_of_lines);
	$end   = $start + $number_of_lines;

	if ($start < 0) {
		$start = 0;
	}

	force_session_data();

	/* load up the lines into an array */
	$file_array = array();
	$i = 0;
	while (($line = fgets($fp)) !== false) {
		$display = determine_display_log_entry($message_type, $line, $filter, $matches, $host_descriptions);

		if ($display === false || ($exclude !== false && preg_match($exclude, $line))) {
			continue;
		}
		if ($i < $start) {
			++$i;
			continue;
		}
		if ($i >= $end) {
			break;
		}

		++$i;
		$file_array[$i] = $line;
	}

	fclose($fp);

	return $file_array;
}

/**
 * Function to determine if we display the line. Used as part of Cacti's lib functionality.
 *
 * @param int $message_type The message type.
 * @param string $line The line.
 * @param string $filter The literal search text.
 * @param bool $matches The matches.
 * @param array $host_descriptions Optional id => description map used to let $filter also
 *   match a device's description, since the raw line only contains its numeric id.
 *
 * @return mixed Should the entry be displayed.
 */
function determine_display_log_entry($message_type, $line, $filter, $matches = true, $host_descriptions = array()) {
	static $thold_enabled = null;

	if ($thold_enabled == null) {
		$thold_enabled = api_plugin_is_enabled('thold');
	}

	/* determine if we are to display the line */
	switch ($message_type) {
		case 1: // stats only
			$display = (strpos($line, 'STATS') !== false);

			break;
		case 2: // warnings only
			$display = (strpos($line, 'WARN') !== false);

			break;
		case 3: // warnings +
			$display = (strpos($line, 'WARN') !== false);

			if (!$display) {
				$display = (strpos($line, 'ERROR') !== false);
			}

			if (!$display) {
				$display = (strpos($line, 'DEBUG') !== false);
			}

			if (!$display) {
				$display = (strpos($line, ' SQL') !== false);
			}

			break;
		case 4: // errors only
			$display = (strpos($line, 'ERROR') !== false);

			break;
		case 5: // errors +
			$display = (strpos($line, 'ERROR') !== false);

			if (!$display) {
				$display = (strpos($line, 'DEBUG') !== false);
			}

			if (!$display) {
				$display = (strpos($line, ' SQL') !== false);
			}

			break;
		case 6: // debug only
			$display = (strpos($line, 'DEBUG') !== false && strpos($line, ' SQL ') === false);

			break;
		case 7: // sql calls only
			$display = (strpos($line, ' SQL ') !== false);

			break;
		case 8: // AutoM8 Only
			$display = (strpos($line, 'AUTOM8') !== false);

			break;
		case 9: // Non Stats
			$display = (strpos($line, 'STATS') === false);

			break;
		case 10: // Boost Only
			$display = (strpos($line, 'BOOST') !== false);

			break;
		case 11: // device events +
			$display = (strpos($line, 'HOST EVENT') !== false);

			if (!$display) {
				$display = (strpos($line, '] is recovering!') !== false);
			}

			if (!$display) {
				$display = (strpos($line, '] is down!') !== false);
			}

			break;
		case 12: // Assertions
			$display = (strpos($line, 'ASSERT FAILED') !== false);

			if (!$display) {
				$display = (strpos($line, 'Recache Event') !== false);
			}

			break;
		case -1: // all
			$display = true;

			break;
		default: // all other lines
			if ($thold_enabled) {
				if ($message_type == 99) {
					$display = (strpos($line, 'THOLD: Threshold') !== false);
				}
			} else {
				$display = true;
			}
	}

	/* match any lines that match the search string */
	if ($display === true && $filter != '') {
		$search_line = $line;

		if (cacti_sizeof($host_descriptions) && strpos($line, 'Device[') !== false) {
			// Device[] can hold a comma/space separated id list, matching clog_regex_device()
			$search_line = preg_replace_callback('/Device\[([, \d]+)\]/', function($dmatch) use ($host_descriptions) {
				$descriptions = array();

				foreach (preg_split('/[,\s]+/', trim($dmatch[1]), -1, PREG_SPLIT_NO_EMPTY) as $id) {
					if (isset($host_descriptions[$id])) {
						$descriptions[] = $host_descriptions[$id];
					}
				}

				return cacti_sizeof($descriptions) ? $dmatch[0] . ' (' . implode(', ', $descriptions) . ')' : $dmatch[0];
			}, $line);
		}

		$found = clog_search_matches($filter, $search_line, (bool) $matches);

		return $found === (bool) $matches ? $line : false;
	}

	return $display;
}

/**
 * Match a Log Viewer regex or fall back to literal text.
 */
function clog_search_matches($filter, $line, $include) {
	static $last_filter = null;
	static $pattern = null;

	if ($last_filter !== $filter) {
		require_once __DIR__ . '/clog_search.php';
		$pattern = CactiLogSearchPattern::compile($filter);
		$last_filter = $filter;
	}

	if ($pattern !== null) {
		$matched = $pattern->matches($line);

		if ($matched || !$include) {
			return $matched;
		}
	}

	return stripos($line, $filter) !== false;
}

/**
 * Compiles the Log Viewer Exclusion Regex.  A value that is already a complete
 * pattern with its own delimiters, such as '/AUTH/i' or '(Admin|Login)', is used
 * as it is, any other value is the body of the pattern.  Also used as the filter
 * of the setting.
 *
 * @param string $regex The Exclusion Regex.
 *
 * @return string|false The pattern to pass to preg_match(), or false when it is not valid.
 */
function clog_exclude_pattern($regex) {
	$regex = (string) $regex;

	foreach (array($regex, "\x01" . $regex . "\x01") as $pattern) {
		if ($regex !== '' && @preg_match($pattern, '') !== false) {
			return $pattern;
		}
	}

	return false;
}

/**
 * Combines a Device's own availability result with its Stream data, as its
 * Stream Availability asks.  With And, a Device whose own check passes is
 * down while its Stream data is silent; with Or, a Device whose own check
 * fails is up while its Stream data arrives.  A Stream state that is not
 * known yet changes nothing, and Stream Devices, whose status comes from
 * their Stream data alone, are left as they are.  Only the recorded status
 * changes: cmd.php and spine still collect from a Device whose own check
 * passes and skip one whose own check fails, so an And Device whose Stream
 * data stopped keeps its SNMP and script data sources.
 *
 * The Stream plugin refreshes stream_state_time with the state every polling
 * cycle.  A state older than $max_age, as when the plugin is disabled or its
 * poller stops, is not known either, so it cannot keep a Device down or up.
 *
 * @param int   $status  HOST_UP or HOST_DOWN, from the Device's own check.
 * @param array $host    The Device, with availability_method,
 *                       stream_availability, stream_state and stream_state_time.
 * @param int   $now     The current time.
 * @param int   $max_age How old, in seconds, a Stream state may be.
 *
 * @return array The status; the error to record when the Stream data made the
 *               Device down, otherwise ''; and whether the Stream data made it up.
 */
function host_stream_availability($status, $host, $now, $max_age) {
	$mode  = isset($host['stream_availability']) ? (int) $host['stream_availability'] : STREAM_AVAIL_NONE;
	$state = isset($host['stream_state']) ? (int) $host['stream_state'] : STREAM_STATE_UNKNOWN;
	$time  = isset($host['stream_state_time']) ? (int) $host['stream_state_time'] : 0;

	if (!isset($host['availability_method']) || $host['availability_method'] == AVAIL_STREAM || $time <= 0 || $now - $time > $max_age) {
		return array($status, '', false);
	}

	if ($mode == STREAM_AVAIL_AND && $status == HOST_UP && $state == STREAM_STATE_SILENT) {
		return array(HOST_DOWN, __('No Stream data has arrived within the Stream timeout'), false);
	}

	if ($mode == STREAM_AVAIL_OR && $status == HOST_DOWN && $state == STREAM_STATE_RECEIVING) {
		return array(HOST_UP, '', true);
	}

	return array($status, '', false);
}

/**
 * Updates the host table with information about its status. It will also output to the
 * appropriate log file when an event occurs. Used as part of Cacti's lib functionality.
 *
 * @param int $status (int constant) the status of the host (Up/Down).
 * @param int $host_id (int) the host ID for the results.
 * @param mixed &$ping (class array) results of the ping command.
 * @param int $ping_availability The availability of the ping.
 * @param bool $print_data_to_stdout Whether to print the data to the standard output.
 *
 * @return int HOST_UP or HOST_DOWN, the Device's own result combined with its Stream data.
 */
function update_host_status($status, $host_id, &$ping, $ping_availability, $print_data_to_stdout) {
	$issue_log_message   = false;
	$ping_failure_count  = read_config_option('ping_failure_count');
	$ping_recovery_count = read_config_option('ping_recovery_count');

	$host = db_fetch_row_prepared('SELECT * FROM host WHERE id = ?', array($host_id));

	/* a Stream state the Stream plugin has not refreshed for two polling cycles is not known */
	$poller_interval = (int) read_config_option('poller_interval');

	list($status, $stream_error, $stream_up) = host_stream_availability($status, $host, time(), 2 * ($poller_interval > 0 ? $poller_interval : 300));

	/* initialize fail and recovery dates correctly */
	if ($host['status_fail_date'] == '') {
		$host['status_fail_date'] = 0;
	} else {
		$host['status_fail_date'] = strtotime($host['status_fail_date']);
	}

	if ($host['status_rec_date'] == '') {
		$host['status_rec_date'] = 0;
	} else {
		$host['status_rec_date'] = strtotime($host['status_rec_date']);
	}

	if ($status == HOST_DOWN) {
		/* Set initial date down. BUGFIX */
		if (empty($host['status_fail_date'])) {
			$host['status_fail_date'] = time();
		}

		/* update total polls, failed polls and availability */
		$host['failed_polls']++;
		$host['total_polls']++;
		$host['availability'] = 100 * ($host['total_polls'] - $host['failed_polls']) / $host['total_polls'];

		/* determine the error message to display */
		if (($ping_availability == AVAIL_SNMP_AND_PING) || ($ping_availability == AVAIL_SNMP_OR_PING)) {
			if (($host['snmp_community'] == '') && ($host['snmp_version'] != 3)) {
				/* snmp version 1/2 without community string assume SNMP test to be successful
				   due to backward compatibility issues */
				$host['status_last_error'] = $ping->ping_response;
			} else {
				$host['status_last_error'] = $ping->snmp_response . ', ' . $ping->ping_response;
			}
		} elseif ($ping_availability == AVAIL_SNMP) {
			if (($host['snmp_community'] == '') && ($host['snmp_version'] != 3)) {
				$host['status_last_error'] = 'Device does not require SNMP';
			} else {
				$host['status_last_error'] = $ping->snmp_response;
			}
		} else {
			$host['status_last_error'] = $ping->ping_response;
		}

		if ($stream_error != '') {
			$host['status_last_error'] = $stream_error;
		}

		/* determine if to send an alert and update remainder of statistics */
		if ($host['status'] == HOST_UP) {
			/* increment the event failure count */
			$host['status_event_count']++;

			/* if it's time to issue an error message, indicate so */
			if ($host['status_event_count'] >= $ping_failure_count) {
				/* host is now down, flag it that way */
				$host['status'] = HOST_DOWN;

				$issue_log_message = true;

				$host['status_fail_date'] = time();

				$host['status_event_count'] = 0;
			}
		} elseif ($host['status'] == HOST_RECOVERING) {
			/* host is recovering, put back in failed state */
			$host['status_event_count'] = 1;
			$host['status'] = HOST_DOWN;
		} elseif ($host['status'] == HOST_UNKNOWN) {
			/* host was unknown and now is down */
			$host['status'] = HOST_DOWN;
			$host['status_event_count'] = 0;
		} else {
			$host['status_event_count']++;
		}
	} else {
		/* host is up.  Update total polls and availability */
		$host['total_polls']++;
		$host['availability'] = 100 * ($host['total_polls'] - $host['failed_polls']) / $host['total_polls'];

		if ((($ping_availability == AVAIL_SNMP_AND_PING) ||
			($ping_availability == AVAIL_SNMP_OR_PING) ||
			($ping_availability == AVAIL_SNMP)) &&
			(!is_numeric($ping->snmp_status))) {
			$ping->snmp_status = 0.000;
		}

		if ((($ping_availability == AVAIL_SNMP_AND_PING) ||
			($ping_availability == AVAIL_SNMP_OR_PING) ||
			($ping_availability == AVAIL_PING)) &&
			(!is_numeric($ping->ping_status))) {
			$ping->ping_status = 0.000;
		}

		/* determine the ping statistic to set and do so */
		if (($ping_availability == AVAIL_SNMP_AND_PING) ||
			($ping_availability == AVAIL_SNMP_OR_PING)) {
			if (($host['snmp_community'] == '') && ($host['snmp_version'] != 3)) {
				$ping_time = 0.000;
			} else {
				/* calculate the average of the two times */
				$ping_time = ($ping->snmp_status + $ping->ping_status) / 2;
			}
		} elseif ($ping_availability == AVAIL_SNMP) {
			if (($host['snmp_community'] == '') && ($host['snmp_version'] != 3)) {
				$ping_time = 0.000;
			} else {
				$ping_time = $ping->snmp_status;
			}
		} elseif ($ping_availability == AVAIL_NONE) {
			$ping_time = 0.000;
		} else {
			$ping_time = $ping->ping_status;
		}

		/* update times as required */
		// an Up the Stream data made has no response time of its own
		if (is_numeric($ping_time) && !$stream_up) {
			$host['cur_time'] = $ping_time;

			/* maximum time */
			if ($ping_time > $host['max_time']) {
				$host['max_time'] = $ping_time;
			}

			/* minimum time */
			if ($ping_time < $host['min_time']) {
				$host['min_time'] = $ping_time;
			}

			/* average time; an Or Device's Stream-only Ups count as polls without a response time, so its first measured one seeds the average */
			if (isset($host['stream_availability']) && $host['stream_availability'] == STREAM_AVAIL_OR && $host['avg_time'] == 0) {
				$host['avg_time'] = $ping_time;
			} else {
				$host['avg_time'] = (($host['total_polls'] - 1 - $host['failed_polls'])
					* $host['avg_time'] + $ping_time) / ($host['total_polls'] - $host['failed_polls']);
			}
		}

		/* the host was down, now it's recovering */
		if ($host['status'] == HOST_DOWN || $host['status'] == HOST_RECOVERING) {
			/* just up, change to recovering */
			if ($host['status'] == HOST_DOWN) {
				$host['status'] = HOST_RECOVERING;
				$host['status_event_count'] = 1;
			} else {
				$host['status_event_count']++;
			}

			/* if it's time to issue a recovery message, indicate so */
			if ($host['status_event_count'] >= $ping_recovery_count) {
				/* host is up, flag it that way */
				$host['status'] = HOST_UP;

				$issue_log_message = true;

				$host['status_rec_date']    = time();
				$host['status_event_count'] = 0;
			}
		} else {
			/* host was unknown and now is up */
			$host['status'] = HOST_UP;

			$host['status_event_count'] = 0;
		}
	}

	/* if the user wants a flood of information then flood them */
	if ($host['status'] == HOST_UP || $host['status'] == HOST_RECOVERING) {
		/* log ping result if we are to use a ping for reachability testing */
		if ($ping_availability == AVAIL_SNMP_AND_PING) {
			cacti_log("Device[$host_id] PING: " . $ping->ping_response, $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
			cacti_log("Device[$host_id] SNMP: " . $ping->snmp_response, $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
		} elseif ($ping_availability == AVAIL_SNMP) {
			if (($host['snmp_community'] == '') && ($host['snmp_version'] != 3)) {
				cacti_log("Device[$host_id] SNMP: Device does not require SNMP", $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
			} else {
				cacti_log("Device[$host_id] SNMP: " . $ping->snmp_response, $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
			}
		} else {
			cacti_log("Device[$host_id] PING: " . $ping->ping_response, $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
		}
	} else {
		if ($ping_availability == AVAIL_SNMP_AND_PING) {
			cacti_log("Device[$host_id] PING: " . $ping->ping_response, $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
			cacti_log("Device[$host_id] SNMP: " . $ping->snmp_response, $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
		} elseif ($ping_availability == AVAIL_SNMP) {
			cacti_log("Device[$host_id] SNMP: " . $ping->snmp_response, $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
		} else {
			cacti_log("Device[$host_id] PING: " . $ping->ping_response, $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
		}
	}

	/* if there is supposed to be an event generated, do it */
	if ($issue_log_message) {
		if ($host['status'] == HOST_DOWN) {
			cacti_log("Device[$host_id] ERROR: HOST EVENT: Device is DOWN Message: " . $host['status_last_error'], $print_data_to_stdout);
		} else {
			cacti_log("Device[$host_id] NOTICE: HOST EVENT: Device Returned FROM DOWN State: ", $print_data_to_stdout);
		}
	}

	db_execute_prepared('UPDATE host SET
		status = ?,
		status_event_count = ?,
		status_fail_date = FROM_UNIXTIME(?),
		status_rec_date = FROM_UNIXTIME(?),
		status_last_error = ?,
		min_time = ?,
		max_time = ?,
		cur_time = ?,
		avg_time = ?,
		total_polls = ?,
		failed_polls = ?,
		availability = ?
		WHERE id = ?
		AND deleted = ""',
		array(
			$host['status'],
			$host['status_event_count'],
			$host['status_fail_date'],
			$host['status_rec_date'],
			$host['status_last_error'],
			$host['min_time'],
			$host['max_time'],
			$host['cur_time'],
			$host['avg_time'],
			$host['total_polls'],
			$host['failed_polls'],
			$host['availability'],
			$host['id']
		)

	);

	return $status;
}

/**
 * Test whether a string represents a hexadecimal number, ignoring space and tab, and case
 * insensitive. Used as part of Cacti's lib functionality.
 *
 * @param string $result The string to test.
 *
 * @return bool Bool.
 */
function is_hexadecimal($result) {
	$hexstr = str_replace(array(' ', '-'), ':', trim($result));

	$parts = explode(':', $hexstr);
	foreach($parts as $part) {
		if (strlen($part) != 2) {
			return false;
		}
		if (ctype_xdigit($part) == false) {
			return false;
		}
	}

	return true;
}

/**
 * Removes the domain from a hostname. Used as part of Cacti's lib functionality.
 *
 * @param string $hostname The hostname for a device.
 *
 * @return string The stripped hostname.
 */
function strip_domain($hostname) {
	if (is_ipaddress($hostname)) {
		return $hostname;
	} elseif (read_config_option('strip_domain') == 'on') {
		$parts = explode('.', $hostname);

		return $parts[0];
	} else {
		return $hostname;
	}
}


/**
 * Determines if the result value is a mac address. Used as part of Cacti's lib functionality.
 *
 * @param string $result Some string to be evaluated.
 *
 * @return mixed Either to result is a mac address of not.
 */
function is_mac_address($result) {
	if (!defined('FILTER_VALIDATE_MAC')) {
		if (preg_match('/^([0-9a-f]{1,2}[\.:-]) {5}([0-9a-f]{1,2})$/i', $result)) {
			return true;
		} else {
			return false;
		}
	} else {
		return filter_var($result, FILTER_VALIDATE_MAC);
	}
}

/**
 * Determines if string is a hex value WARNING: The passed parameter may be altered by this
 * function. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$result The result.
 *
 * @return bool Bool.
 */
function is_hex_string(&$result) {
	if ($result == '') {
		return false;
	}

	$compare = strtolower($result);

	/* strip off the 'Hex:, Hex-, and Hex-STRING:'
	 * Hex- is considered due to the stripping of 'String:' in
	 * lib/snmp.php
	 */
	if (substr($compare, 0, 11) == 'hex-string:') {
		$check = trim(str_ireplace('hex-string:', '', $result));
	} elseif (substr($compare, 0, 4) == 'hex-') {
		$check = trim(str_ireplace('hex-', '', $result));
	} else {
		return false;
	}

	$parts = explode(' ', $check);

	/* assume if something is a hex string
	   it will have a length > 1 */
	if (cacti_sizeof($parts) == 1) {
		return false;
	}

	foreach($parts as $part) {
		if (strlen($part) != 2) {
			return false;
		}

		if (ctype_xdigit($part) == false) {
			return false;
		}
	}

	$result = $check;

	return true;
}

/**
 * Determines if the result value is valid or not. If not valid returns a "U". Used as part of
 * Cacti's lib functionality.
 *
 * @param mixed &$result The result from the poll, the result can be modified in the call.
 *
 * @return mixed Either to result is valid or not.
 */
function prepare_validate_result(&$result) {
	/* first trim the string */
	$result = trim($result, "'\"\n\r");

	/* clean off ugly non-numeric data */
	if (is_numeric($result)) {
		dsv_log('prepare_validate_result','data is numeric', POLLER_VERBOSITY_MEDIUM);

		return true;
	} elseif ($result == 'U') {
		dsv_log('prepare_validate_result', 'data is U', POLLER_VERBOSITY_MEDIUM);

		return true;
	} elseif (is_hexadecimal($result)) {
		dsv_log('prepare_validate_result', 'data is hex', POLLER_VERBOSITY_MEDIUM);

		return hexdec($result);
	} elseif (substr_count($result, ':') || substr_count($result, '!')) {
		/* looking for name value pairs */
		if (substr_count($result, ' ') == 0) {
			dsv_log('prepare_validate_result', 'data has no spaces', POLLER_VERBOSITY_MEDIUM);

			return true;
		} else {
			$delim_cnt = 0;

			if (substr_count($result, ':')) {
				$delim_cnt = substr_count($result, ':');
			} elseif (strstr($result, '!')) {
				$delim_cnt = substr_count($result, '!');
			}

			$space_cnt = substr_count(trim($result), ' ');

			dsv_log('prepare_validate_result', "data has $space_cnt spaces and $delim_cnt fields; this is " . (($space_cnt + 1 == $delim_cnt) ? '' : 'NOT ') . 'okay', POLLER_VERBOSITY_MEDIUM);

			return ($space_cnt+1 == $delim_cnt);
		}
	} else {
		$result = strip_alpha($result);

		if ($result === false) {
			$result = 'U';

			return false;
		} else {
			return true;
		}
	}
}

/**
 * Remove non-numeric data from a string and return the numeric part. Used as part of Cacti's lib
 * functionality.
 *
 * @param mixed $string The string to be evaluated.
 *
 * @return mixed Either the numeric value or false if not numeric.
 */
function strip_alpha($string) {
	/* strip all non numeric data */
	$string = trim(preg_replace('/[^0-9,.+-]/', '', $string));

	/* check the easy cases first */
	/* it has no delimiters, and no space, therefore, must be numeric */
	if (is_numeric($string) || is_float($string)) {
		return $string;
	} else {
		return false;
	}
}

/**
 * Takes a pathname are verifies it matches file name rules. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $path The pathname to be tested.
 *
 * @return bool Either true or false.
 */
function is_valid_pathname($path) {
	if (preg_match('/^([a-zA-Z0-9\_\.\-\\\:\/]+)$/', trim($path))) {
		return true;
	} else {
		return false;
	}
}

/**
 * Provides debug logging when tracing Graph/Data Source creation. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $message The message to output to the log.
 * @param mixed $data The data to be carried with the message.
 * @param int $level The level to log the dsv_log at or above.
 *
 * @return void No value is returned.
 */
function dsv_log($message, $data = null, $level = POLLER_VERBOSITY_LOW) {
	if (read_config_option('data_source_trace') == 'on') {
		/* mask the values before they are encoded, so keys and typed values are never rewritten */
		if (is_array($data)) {
			$data = json_encode(dsv_log_mask_values(dsv_log_redact($data)));
		} elseif ($data === null) {
			$data = 'NULL';
		} elseif (preg_match('/(^|[\s_])(' . implode('|', dsv_log_secret_fields()) . ')$/', (string) $message) && (string) $data !== '') {
			dsv_log_secrets(array((string) $data));

			$data = '********';
		} elseif (is_string($data)) {
			$data = dsv_log_mask($data);
		}

		cacti_log(dsv_log_mask((string) $message) . ' = ' . $data, false, 'DSTRACE', $level);
	}
}

/**
 * Masks every remembered credential in the string values of traced data, at any depth, and
 * leaves its keys and its boolean, numeric and null values as they are. Used as part of
 * Cacti's lib functionality.
 *
 * @param array $data The data to be traced.
 *
 * @return array The data with its string values masked.
 */
function dsv_log_mask_values($data) {
	foreach ($data as $key => $value) {
		if (is_array($value)) {
			$data[$key] = dsv_log_mask_values($value);
		} elseif (is_string($value)) {
			$data[$key] = dsv_log_mask($value);
		}
	}

	return $data;
}

/**
 * Returns the device and data input field names whose values are credentials, so the Data
 * Source trace never writes them to the Cacti log. Used as part of Cacti's lib functionality.
 *
 * @return array The field names.
 */
function dsv_log_secret_fields() {
	return array('snmp_community', 'snmp_password', 'snmp_priv_passphrase', 'snmp_auth_passphrase', 'password');
}

/**
 * Remembers the credentials the Data Source trace has seen, so a later trace line that carries
 * one inside a command line is masked too. Used as part of Cacti's lib functionality.
 *
 * @param array $add Credential values to remember.
 *
 * @return array The credential values remembered so far.
 */
function dsv_log_secrets($add = array()) {
	static $secrets = array();

	foreach ($add as $secret) {
		if (is_scalar($secret) && (string) $secret !== '') {
			$secrets[(string) $secret] = true;
		}
	}

	return array_keys($secrets);
}

/**
 * Replaces the credential values of a device row or data input field list, any other key that
 * cacti_is_sensitive_key() names a secret (such as a database password), and any New Graphs
 * custom data, with a mask before it is traced. Used as part of Cacti's lib functionality.
 *
 * @param array $data The data to be traced.
 *
 * @return array The data with its credentials masked.
 */
function dsv_log_redact($data) {
	$fields = dsv_log_secret_fields();

	/* a data input field row names its credential in type_code and carries it in value */
	$typed_secret = isset($data['type_code']) && is_string($data['type_code']) && in_array($data['type_code'], $fields, true);

	foreach ($data as $key => $value) {
		if ($key === 'custom_data') {
			/* custom data is keyed on field ids, so its credentials can not be told apart by name */
			$data[$key] = '********';
		} elseif (is_array($value)) {
			$data[$key] = dsv_log_redact($value);
		} elseif (($typed_secret && $key === 'value') || (is_string($key) && (in_array($key, $fields, true) || cacti_is_sensitive_key($key)))) {
			if (is_scalar($value) && (string) $value !== '') {
				dsv_log_secrets(array($value));

				$data[$key] = '********';
			}
		}
	}

	return $data;
}

/**
 * Masks every remembered credential that appears in a Data Source trace line, such as the
 * arguments of a script command. Values shorter than four characters are only masked where
 * they are named, as masking them everywhere would make the trace unreadable. Used as part of
 * Cacti's lib functionality.
 *
 * @param string $text The trace line.
 *
 * @return string The trace line with the credentials masked.
 */
function dsv_log_mask($text) {
	$secrets = array_filter(dsv_log_secrets(), function($secret) {
		return strlen($secret) >= 4;
	});

	/* the longest first, so a credential that contains another is masked whole */
	usort($secrets, function($a, $b) {
		return strlen($b) - strlen($a);
	});

	foreach ($secrets as $secret) {
		$text = str_replace(array($secret, trim((string) json_encode($secret), '"')), '********', $text);
	}

	return $text;
}

/**
 * Test_data_sources Tests all data sources to confirm that it returns valid data. This function
 * is used by automation to prevent the creation of graphs that will never generate data.
 *
 * @param int $graph_template_id The Graph Template to test.
 * @param int $host_id The Host to test.
 * @param int $snmp_query_id The SNMP query ID.
 * @param string $snmp_index The SNMP index.
 * @param array $values The values.
 *
 * @return boolean True or false.
 */
function test_data_sources($graph_template_id, $host_id, $snmp_query_id = 0, $snmp_index = '', $values = array()) {
	$data_template_ids = array_rekey(
		db_fetch_assoc_prepared('SELECT DISTINCT data_template_id
			FROM graph_templates_item AS gti
			INNER JOIN data_template_rrd AS dtr
			ON gti.task_item_id = dtr.id
			WHERE gti.hash != ""
			AND gti.local_graph_id = 0
			AND dtr.local_data_id = 0
			AND gti.graph_template_id = ?',
			array($graph_template_id)),
		'data_template_id', 'data_template_id'
	);

	$test_source = db_fetch_cell_prepared('SELECT test_source
		FROM graph_templates
		WHERE id = ?',
		array($graph_template_id));

	if (cacti_sizeof($data_template_ids) && $test_source == 'on') {
		foreach ($data_template_ids as $dt) {
			dsv_log('test_data_source', [ 'dt' => $dt, 'host_id' => $host_id, 'snmp_query_id' => $snmp_query_id, 'snmp_index' => $snmp_index, 'values' => $values]);

			if (!test_data_source($dt, $host_id, $snmp_query_id, $snmp_index, $values)) {
				return false;
			}
		}
	}

	return true;
}

/**
 * Test_data_source Tests a single data source to confirm that it returns valid data. This
 * function is used by automation to prevent the creation of graphs that will never generate data.
 *
 * @param int $data_template_id The Graph Template to test.
 * @param int $host_id The Host to test.
 * @param int $snmp_query_id The data query id.
 * @param string $snmp_index The data query index.
 * @param array $suggested_vals The suggested vals.
 *
 * @return boolean True or false.
 */
function test_data_source($data_template_id, $host_id, $snmp_query_id = 0, $snmp_index = '', $suggested_vals = array()) {
	global $called_by_script_server;

	$called_by_script_server = true;

	dsv_log('test_data_source', [ 'data_template_id' => $data_template_id, 'host_id' => $host_id, 'snmp_query_id' => $snmp_query_id, 'snmp_index' => $snmp_index, 'suggested_vals' => $suggested_vals]);

	$data_input = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . '
		di.id, di.type_id, dtd.id AS data_template_data_id,
		dtd.data_template_id, dtd.active, dtd.rrd_step, di.name
		FROM data_template_data AS dtd
		INNER JOIN data_input AS di
		ON dtd.data_input_id=di.id
		WHERE dtd.local_data_id = 0
		AND dtd.data_template_id = ?',
		array($data_template_id));

	dsv_log('data_input', $data_input);

	$host = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . ' *
		FROM host
		WHERE id = ?',
		array($host_id));

	dsv_log('host', $host);

	$data_template_data_id = 0;

	if (cacti_sizeof($data_input) && $data_input['active'] == 'on') {
		$data_template_data_id = $data_input['data_template_data_id'];
		/* we have to perform some additional sql queries if this is a 'query' */
		if (($data_input['type_id'] == DATA_INPUT_TYPE_SNMP_QUERY) ||
			($data_input['type_id'] == DATA_INPUT_TYPE_SCRIPT_QUERY) ||
			($data_input['type_id'] == DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER)) {

			$field = data_query_field_list($data_template_data_id);
			dsv_log('query field', $field);

			$params   = array();
			$params[] = $data_input['data_template_id'];

			if (isset($field['output_type']) && $field['output_type'] != '') {
				$output_type_sql = ' AND sqgr.snmp_query_graph_id = ?';
				$params[] = $field['output_type'];
			} else {
				$output_type_sql = '';
			}

			$outputs_sql = 'SELECT DISTINCT ' . SQL_NO_CACHE . "
				sqgr.snmp_field_name, dtr.id as data_template_rrd_id
				FROM snmp_query_graph_rrd AS sqgr
				INNER JOIN data_template_rrd AS dtr
				ON sqgr.data_template_rrd_id = dtr.id
				WHERE sqgr.data_template_id = ?
				AND dtr.local_data_id = 0
				$output_type_sql
				ORDER BY dtr.id";

			dsv_log('outputs_sql', $outputs_sql);
			dsv_log('outputs_params', $params);

			$outputs = db_fetch_assoc_prepared($outputs_sql, $params);

			dsv_log('outputs', $outputs);
		}

		if (($data_input['type_id'] == DATA_INPUT_TYPE_SCRIPT) ||
			($data_input['type_id'] == DATA_INPUT_TYPE_PHP_SCRIPT_SERVER)) {
			if ($data_input['type_id'] == DATA_INPUT_TYPE_PHP_SCRIPT_SERVER) {
				$action = POLLER_ACTION_SCRIPT_PHP;

				/* the Device - Uptime script reports the uptime the poller stored, which a device
				 * has only after its first poll, so ask the device for its sysUpTimeInstance */
				if (data_input_is_device_uptime($data_input['id'])) {
					$answered = test_data_source_device_uptime($host);

					dsv_log('sysUpTimeInstance', array('answered' => $answered));

					return $answered;
				}
			} else {
				$action = POLLER_ACTION_SCRIPT;
			}

			$script_path = get_full_test_script_path($data_template_id, $host_id);

			/* the command line carries the device credentials, so trace only what it runs */
			dsv_log('script', array(
				'data_input_id' => $data_input['id'],
				'data_input'    => $data_input['name'],
				'resolved'      => $script_path !== false
			));

			if ($script_path === false) {
				return false;
			}

			$num_output_fields_sql = 'SELECT ' . SQL_NO_CACHE . ' id
				FROM data_input_fields
				WHERE data_input_id = ?
				AND input_output = "out"
				AND update_rra="on"';

			dsv_log('num_output_fields_sql',$num_output_fields_sql);

			$num_output_fields = cacti_sizeof(db_fetch_assoc_prepared($num_output_fields_sql, array($data_input['id'])));

			dsv_log('num_output_fields', $num_output_fields);

			if ($num_output_fields == 1) {
				$data_template_rrd_id = db_fetch_cell_prepared('SELECT ' . SQL_NO_CACHE . ' id
					FROM data_template_rrd
					WHERE local_data_id = 0
					AND hash != ""
					AND data_template_id = ?',
					array($data_template_id));

				$data_source_item_name = get_data_source_item_name($data_template_rrd_id);
			} else {
				$data_source_item_name = '';
			}

			dsv_log('data_source_item_name', $data_source_item_name);

			/* a script reporting the change since its previous run, such as ss_net_snmp_disk_io,
			 * has nothing to report on its first run, so run it once more */
			for ($attempt = 1; $attempt <= 2; $attempt++) {
				dsv_log('script attempt', $attempt);

				if ($action == POLLER_ACTION_SCRIPT) {
					$output = shell_exec($script_path);
				} else {
					// Script server is a bit more complicated
					$php   = cacti_escapeshellcmd(read_config_option('path_php_binary'));
					$parts = explode(' ', $script_path);

					dsv_log('script file', $parts[0]);

					if (file_exists($parts[0])) {
						unset($parts[1]);

						$script = implode(' ', $parts);

						$output = shell_exec($php . ' -q ' . $script);

						/* a script that prints 0 reported a valid value */
						if (!is_string($output) || trim($output) === '') {
							$output = 'U';
						}
					} else {
						$output = 'U';

						break;
					}
				}

				if (is_numeric($output) || (trim((string) $output) != 'U' && strpos((string) $output, ':U') === false)) {
					break;
				}
			}

			/* a script diagnostic can repeat a credential, so trace only facts about the output */
			$length = strlen((string) $output);

			if (is_numeric($output)) {
				$valid = true;
			} elseif (trim((string) $output) == 'U' || strpos((string) $output, ':U') !== false) {
				$valid = false;
			} else {
				$valid = prepare_validate_result($output) !== false;
			}

			dsv_log('output', array('length' => $length, 'valid' => $valid));

			return $valid;
		} elseif ($data_input['type_id'] == DATA_INPUT_TYPE_SNMP) {
			/* get host fields first */
			$host_fields_sql = 'SELECT ' . SQL_NO_CACHE . ' dif.id, dif.type_code, did.value
				FROM data_input_fields AS dif
				LEFT JOIN data_input_data AS did
				ON dif.id=did.data_input_field_id
				WHERE (type_code LIKE "snmp_%" OR type_code IN("hostname","host_id"))
				AND did.data_template_data_id = ?
				AND did.value != ""';

			dsv_log('host_fields_sql', $host_fields_sql);
			dsv_log('host_fields_sql_params', ['data_template_data_id' => $data_template_data_id]);

			$host_fields = array_rekey(
				db_fetch_assoc_prepared($host_fields_sql,
					array($data_template_data_id)),
				'type_code', 'value'
			);

			dsv_log('SNMP host_fields', $host_fields);

			$data_template_data = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.id, dif.type_code, did.value
				FROM data_input_fields AS dif
				LEFT JOIN data_input_data AS did
				ON dif.id = did.data_input_field_id
				WHERE (type_code LIKE "snmp_%" OR type_code="hostname")
				AND did.data_template_data_id = ?',
				array($data_template_data_id));

			dsv_log('SNMP data_template_data', $data_template_data);

			if (cacti_sizeof($data_template_data)) {
				foreach ($data_template_data as $field) {
					$key   = $field['type_code'];
					$value = $field['value'];

					dsv_log('SNMP field', $field);
					dsv_log("SNMP value $key", $value);

					if (!empty($suggested_vals['custom_data'][$data_template_id][$field['id']])) {
						$value = $suggested_vals['custom_data'][$data_template_id][$field['id']];

						dsv_log("SNMP value replace suggested $key", $value);
					}

					if (!empty($value) && !isset($host_fields[$key])) {
						$host_fields[$key] = $value;

						dsv_log("SNMP value replace template $key", $value);
					}
				}
			}

			dsv_log('SNMP [updated] host_fields', $host_fields);

			$host = array_merge($host, $host_fields);

			dsv_log('SNMP [updated] host', $host);

			$session = cacti_snmp_session($host['hostname'], $host['snmp_community'], $host['snmp_version'],
				$host['snmp_username'], $host['snmp_password'], $host['snmp_auth_protocol'], $host['snmp_priv_passphrase'],
				$host['snmp_priv_protocol'], $host['snmp_context'], $host['snmp_engine_id'], $host['snmp_port'],
				$host['snmp_timeout'], $host['ping_retries'], $host['max_oids']);

			/* a session refused at setup fails the test, as a failed get does */
			$output = ($session === false ? false : cacti_snmp_session_get($session, $host['snmp_oid']));

			dsv_log('SNMP output', $output);

			if (!is_numeric($output)) {
				if (prepare_validate_result($output) === false) {
					return false;
				}
			}

			return true;
		} elseif ($data_input['type_id'] == DATA_INPUT_TYPE_SNMP_QUERY) {
			$snmp_queries = get_data_query_array($snmp_query_id);

			/* get host fields first */
			$host_fields = array_rekey(
				db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.id, dif.type_code, did.value
					FROM data_input_fields AS dif
					LEFT JOIN data_input_data AS did
					ON dif.id=did.data_input_field_id
					WHERE (type_code LIKE "snmp_%" OR type_code="hostname")
					AND did.data_template_data_id = ?
					AND did.value != ""', array($data_template_data_id)),
				'type_code', 'value'
			);

			dsv_log('SNMP_QUERY host_fields', $host_fields);

			$data_template_data = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.id, dif.type_code, did.value
				FROM data_input_fields AS dif
				LEFT JOIN data_input_data AS did
				ON dif.id=did.data_input_field_id
				WHERE (type_code LIKE "snmp_%" OR type_code="hostname")
				AND did.data_template_data_id = ?',
				array($data_template_data_id));

			dsv_log('SNMP_QUERY data_template_data', $data_template_data);

			if (cacti_sizeof($data_template_data)) {
				foreach ($data_template_data as $field) {
					$key   = $field['type_code'];
					$value = $field['value'];

					dsv_log('SNMP_QUERY field', $field);

					if (!empty($suggested_vals['custom_data'][$data_template_id][$field['id']])) {
						$value = $suggested_vals['custom_data'][$data_template_id][$field['id']];

						dsv_log("SNMP_QUERY value replace suggested $key", $value);
					}

					if (!empty($value) && !isset($host_fields[$key])) {
						$host_fields[$key] = $value;

						dsv_log("SNMP_QUERY value replace template $key", $value);
					}
				}
			}

			dsv_log('SNMP_QUERY [updated] host_fields', $host_fields);

			$host = array_merge($host, $host_fields);

			dsv_log('SNMP_QUERY [updated] host', $host);

			if (cacti_sizeof($outputs) && cacti_sizeof($snmp_queries)) {
				foreach ($outputs as $output) {
					/* Reset between iterations: an output without an
					 * 'oid' mapping must not inherit the previous
					 * iteration's value and validate against a stale
					 * OID. */
					unset($oid);

					if (isset($snmp_queries['fields'][$output['snmp_field_name']]['oid'])) {
						$oid = $snmp_queries['fields'][$output['snmp_field_name']]['oid'] . '.' . $snmp_index;

						if (isset($snmp_queries['fields'][$output['snmp_field_name']]['oid_suffix'])) {
							$oid .= '.' . $snmp_queries['fields'][$output['snmp_field_name']]['oid_suffix'];
						}
					}

					if (!empty($oid)) {
						$session = cacti_snmp_session($host['hostname'], $host['snmp_community'], $host['snmp_version'],
							$host['snmp_username'], $host['snmp_password'], $host['snmp_auth_protocol'], $host['snmp_priv_passphrase'],
							$host['snmp_priv_protocol'], $host['snmp_context'], $host['snmp_engine_id'], $host['snmp_port'],
							$host['snmp_timeout'], $host['ping_retries'], $host['max_oids']);

						/* a session refused at setup fails the test, as a failed get does */
						$output = ($session === false ? false : cacti_snmp_session_get($session, $oid));

						if (!is_numeric($output)) {
							if (prepare_validate_result($output) === false) {
								return false;
							}
						}

						return true;
					}
				}
			}
		} elseif (($data_input['type_id'] == DATA_INPUT_TYPE_SCRIPT_QUERY) ||
			($data_input['type_id'] == DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER)) {
			$script_queries = get_data_query_array($snmp_query_id);

			/* get host fields first */
			$host_fields = array_rekey(
				db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.id, dif.type_code, did.value
					FROM data_input_fields AS dif
					LEFT JOIN data_input_data AS did
					ON dif.id=did.data_input_field_id
					WHERE (type_code LIKE "snmp_%" OR type_code="hostname")
					AND did.data_template_data_id = ?
					AND did.value != ""', array($data_template_data_id)),
				'type_code', 'value'
			);

			dsv_log('SCRIPT host_fields', $host_fields);

			$data_template_fields = array_rekey(
				db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.id, dif.type_code, did.value
					FROM data_input_fields AS dif
					LEFT JOIN data_input_data AS did
					ON dif.id=did.data_input_field_id
					WHERE (type_code LIKE "snmp_%" OR type_code="hostname")
					AND did.data_template_data_id = ?
					AND did.value != ""', array($data_template_data_id)),
				'type_code', 'value'
			);

			$data_template_data = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.id, dif.type_code, did.value
				FROM data_input_fields AS dif
				LEFT JOIN data_input_data AS did
				ON dif.id=did.data_input_field_id
				WHERE (type_code LIKE "snmp_%" OR type_code="hostname")
				AND did.data_template_data_id = ?',
				array($data_template_data_id));

			dsv_log('SCRIPT data_template_data', $data_template_data);

			if (cacti_sizeof($data_template_data)) {
				foreach ($data_template_data as $field) {
					$key = $field['type_code'];
					$value = $field['value'];

					dsv_log('SCRIPT field', $field);

					if (!empty($suggested_vals['custom_data'][$data_template_id][$field['id']])) {
						$value = $suggested_vals['custom_data'][$data_template_id][$field['id']];

						dsv_log("SCRIPT value replace suggested $key", $value);
					}

					if (!empty($value) && !isset($host_fields[$key])) {
						$host_fields[$key] = $value;

						dsv_log("SCRIPT value replace template $key", $value);
					}
				}
			}

			dsv_log('SCRIPT [updated] host_fields', $host_fields);

			$host = array_merge($host, $host_fields);

			dsv_log('SCRIPT [updated] host', $host);

			if (cacti_sizeof($outputs) && cacti_sizeof($script_queries)) {
				foreach ($outputs as $output) {
					/* Reset between iterations: an output without a
					 * 'query_name' mapping must not validate against a
					 * stale $script_path from the previous iteration.
					 * $action is write-only in this loop (the post-guard
					 * read at isset($script_path) does not consult it),
					 * so it does not need a reset here.
					 * update_poller_cache() in lib/utility.php builds a
					 * poller_item that reads $action and therefore does
					 * reset it. */
					unset($script_path);

					if (isset($script_queries['fields'][$output['snmp_field_name']]['query_name'])) {
						$identifier = $script_queries['fields'][$output['snmp_field_name']]['query_name'];

						if ($data_input['type_id'] == DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER) {
							$action = POLLER_ACTION_SCRIPT;

							$prepend = '';
							if (isset($script_queries['arg_prepend']) && $script_queries['arg_prepend'] != '') {
								$prepend = $script_queries['arg_prepend'];
							}

							$query_path = get_script_query_path(trim($prepend . ' ' . $script_queries['arg_get'] . ' ' . $identifier . ' "' . $snmp_index . '"'), $script_queries['script_path'], $host_id);
							if ($query_path === false) {
								return false;
							}

							$script_path = cacti_escapeshellcmd(read_config_option('path_php_binary')) . ' -q ' . $query_path;
						} else {
							$action = POLLER_ACTION_SCRIPT;
							$script_path = get_script_query_path(trim((isset($script_queries['arg_prepend']) ? $script_queries['arg_prepend'] : '') . ' ' . $script_queries['arg_get'] . ' ' . $identifier . ' "' . $snmp_index . '"'), $script_queries['script_path'], $host_id);
						}
					}

					if (isset($script_path) && $script_path !== false) {
						$output = shell_exec($script_path);

						if (!is_numeric($output)) {
							/* as for scripts above, no output or a U output means the graph would never have data */
							if ($output === null || trim((string) $output) == 'U') {
								return false;
							} elseif (prepare_validate_result($output) === false) {
								return false;
							}
						}

						return true;
					}
				}
			}
		}
	}

	return false;
}

/**
 * Performs a single-pass, quote-aware substitution of <field> tokens in a
 * data-input command template using pre-escaped values. Used as part of Cacti's
 * lib functionality.
 *
 * Each <name> token in the ORIGINAL template is replaced at most once from the
 * supplied map; substituted values are never re-scanned, so a field whose value
 * contains another field's <token> cannot splice an already-escaped payload into
 * a neighbouring quoted region (second-order breakout, GHSA-fq9x-x3vf-3vf2).
 *
 * The quotes of the template are followed, so a resolved value - which
 * cacti_escapeshellarg() has already wrapped in its own quotes - is never left
 * sitting inside a quote the template introduced. A self-quoting value the
 * template wraps exactly ("<arg>" or '<arg>') simply sheds that pair; one embedded
 * anywhere else inside a quoted word ("prefix<arg>", "<arg>suffix", "<a><b>") has
 * the template's quoting briefly closed around the value, so $(...)/backticks in
 * the value cannot be re-interpreted by an outer double quote (GHSA-5v3j-wcrr-jxjg).
 *
 * A resolved value that is NOT self-quoting - the trusted path_* tokens resolve to
 * raw configuration values that the callers do not shell-escape - is substituted
 * in place so the template keeps its own quotes. That leaves a spaced path such as
 * "<path_php_binary>" validly quoted for the shell and leaves a bare
 * <path_cacti>/scripts/x.php unquoted for the PHP script server, which resolves the
 * first token as a filesystem path rather than through a shell.
 *
 * A template that holds a field has to fit a small grammar, see $patterns below:
 * plain words, quoted strings, $NAME, pipes, ; & && ||, simple redirects, if, for and
 * while, ( ) and { } around commands, and $(...) around commands of that kind. Each
 * form in it has one meaning in every shell. A field is an argument or the file of a
 * redirect: not a command name, not part of an assignment, and not an argument of a
 * shell command that evaluates it. A variable or $(...) can hold what a command made of
 * a field, so it is not a command name or a printf format either, and has to be quoted
 * in [ ]. Everything else, backticks included, declines the template as a whole.
 * What a command does with its arguments is up to the author of the template.
 *
 * @param string $template The command template containing <field> tokens.
 * @param array $escaped_values Map of field name => already-escaped value.
 *
 * @return string The template with all known tokens substituted once. Tokens
 *   that are unknown or have an empty value are removed. Empty if it is declined.
 */
function substitute_script_path($template, $escaped_values) {
	$template = (string) $template;

	// A placeholder that has no value, or an empty one, adds nothing to the
	// finished command. Remove it here first, so the text judged below is the
	// text the shell receives: it could otherwise join a backslash to the
	// character after it, or hide an operator such as >& or $(. Repeat until
	// stable because a removal can complete another one.
	do {
		$before   = $template;
		$template = (string) preg_replace_callback('/<([A-Za-z0-9_]+)>/', function ($match) use ($escaped_values) {
			return isset($escaped_values[$match[1]]) && (string) $escaped_values[$match[1]] !== '' ? $match[0] : '';
		}, $template);
	} while ($template !== $before);

	// Only quoted values need protection. A template with nothing but path
	// settings in it has no field, so it runs as its author wrote it.
	$hasField = false;
	$quoted   = [];
	$tokens   = [];

	foreach ($escaped_values as $name => $value) {
		$value = (string) $value;

		$tokens['<' . $name . '>'] = $value;
		$quoted[$name]             = strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0];

		if ($quoted[$name] && strpos($template, '<' . $name . '>') !== false) {
			$hasField = true;
		}
	}

	if (!$hasField) {
		return strtr($template, $tokens);
	}

	// Every pattern describes text that is accepted, so a pattern that does not
	// match, for whatever reason, declines the template. First: no control
	// characters, except for one carriage return at the end.
	if (preg_match('~\A(?:[^\x00-\x08\x0b-\x1f\x7f]|\r(?=\n*+\z))*+\z~u', $template) !== 1) {
		return '';
	}

	$name  = '(?:[A-Za-z]|_[A-Za-z0-9_])[A-Za-z0-9_]*+';
	$field = '<[A-Za-z0-9_]+>';

	// Variables that the shell calculates with when they are set, which can evaluate even
	// plain text, and variables that decide how the shell runs commands.
	$numbers = 'HISTCMD|OPTIND|PS4|S?RANDOM|SECONDS';
	$special = 'BASH\S*+|(?:DY)?LD_[A-Z0-9_]++|ENV|IFS|PATH|PROMPT_COMMAND|SHELLOPTS';

	$patterns = [
		// text outside quotes, inside double quotes and inside single quotes
		''         => '~\G(?:\{[a-z_]*+\}|[A-Za-z0-9_./:,@%+=\~^*?![\]#\r\x80-\xff-]|\\\\(?!' . $field . ')[\x20-\x7e])++~',
		'"'        => '~\G(?:(?!' . $field . ')[^"\\\\$`]|\\\\(?!' . $field . ')[^\n])++~',
		"'"        => '~\G(?:(?!' . $field . ')[^\'])++~',
		// $NAME, $1, ${NAME}, and ${NAME} with a plain default or a plain pattern to trim
		'variable' => '~\G\$(?:' . $name . '|[0-9](?![0-9])|\{' . $name . '(?:(?::?[-+]|\#\#?|%%?)[A-Za-z0-9_./:,@*-]*+)?\})~',
		// the process id (some shells read $$( as $ and $(...)), and a calculation with numbers only
		'number'   => '~\G\$(?:\$(?=[A-Za-z0-9_./ \t\r\n;|&)"-]|' . $field . '|\z)|\(\([0-9 +*/%-]++\)\))~',
		// a $ that is a character, as in C$ and "^text$", and $'\t'
		'dollar'   => '~\G\$(?:(?=[ \t\r\n;|&)/.,:]|\\\\\\\\|\z)|\'\\\\[nt]\')~',
		'dollar"'  => '~\G\$(?=[ /|),.:;%]|\\\\(?!' . $field . ')|"(?:[ \t\r\n;|&)]|\z))~',
		// {} and {a,b} as an argument
		'brace'    => '~\G\{[A-Za-z0-9_.,/-]*+\}(?=[ \t\n;|&)]|\z)~',
		'for'      => '~\Gfor[ \t]++(?!(?:' . $numbers . '|' . $special . ')[ \t])' . $name . '[ \t]++in(?=[ \t])~',
		// a file or string test without a field, in front of the next command
		'test'     => '~\G\[\[ ++-[defhrswxnzL] ++(?:"\$?[A-Za-z0-9_./-]++"|[A-Za-z0-9_./-]++) ++\]\](?= *+(?:&&|\|\||[;\n]|\z))~',
		'comment'  => '~\G\#[^\'"`$\\\\<>\n]*+(?=\n|\z)~',
		// descriptor to descriptor, both descriptors to a file, and descriptor to or from a file
		'copy'     => '~\G[0-9]*+[<>]&[0-9-](?!' . $field . ')(?=[ \t\n;|&)<>]|\z)~',
		'both'     => '~\G&>>?[ \t]*+[A-Za-z0-9_./-]++(?=[ \t]*+(?:[;\n)]|&&|\|\||\z))~',
		'redirect' => '~\G[0-9]*+(?!' . $field . ')(?:<>|>>|>\||<<<(?=[ \t"\'])|<(?=' . $field . '|[^<&])|>(?=[^>&|]))[ \t]*+~',
	];

	// Words in front of a command: the next word is still a command name.
	$prefix = ['!', 'if', 'then', 'elif', 'else', 'fi', 'while', 'until', 'do', 'done', 'time', 'exec', 'command'];

	// Words that are not followed here, and commands that run a text or calculate with
	// the value of a variable: bash keeps the last argument, so a field, in $_.
	$refused = ['.', 'alias', 'bind', 'builtin', 'case', 'compgen', 'complete', 'compopt', 'coproc', 'declare', 'enable',
		'eval', 'fc', 'for', 'function', 'let', 'local', 'mapfile', 'readarray', 'select', 'source', 'trap', 'typeset'];

	// Shell commands that can evaluate an argument. They are accepted, but not with a
	// field or an expansion. 'eval' stands for a command whose name is not known.
	$evaluates = ['eval', 'bg', 'disown', 'export', 'fg', 'getopts', 'hash', 'help', 'history', 'jobs', 'popd',
		'pushd', 'read', 'readonly', 'set', 'shift', 'shopt', 'unalias', 'unset', 'wait'];

	// The command that is being read:
	//   command   - its name, or null while the next word is a command name
	//   word      - the current word without its quotes, or null; "\0" is around an expansion
	//   field     - whether the word holds a field
	//   expansion - whether it holds a variable, $(...) or a wildcard, whose value is not known here
	//   split     - whether an expansion in it is not quoted, so it can be more than one word
	//   target    - whether it is the file of a redirect or a here-string
	//   known     - whether the word before this one is plain text
	$idle = ['word' => null, 'field' => false, 'expansion' => false, 'split' => false, 'target' => false];
	$new  = $idle + ['command' => null, 'known' => false];
	$now  = $new;

	// Judges the word that ends here. False declines the template.
	$finish = static function (array &$now) use ($idle, $prefix, $refused, $evaluates, $numbers, $special) {
		$last  = $now;
		$word  = (string) $last['word'];
		$plain = !$last['field'] && !$last['expansion'];
		$now   = $idle + $now;

		if ($last['word'] === null || $last['target']) {
			// what reads or writes a field has to be a command that does not evaluate it
			return ($last['word'] !== null) === $last['target'] &&
				($plain || ($last['command'] !== null && !in_array($last['command'], $evaluates, true)));
		}

		$now['known'] = $plain && $word !== '-v' && $word !== '-R';
		$rest         = ltrim($word, 'A..Za..z0..9_');
		$assignment   = strncmp($rest, '=', 1) === 0 || strncmp($rest, '+=', 2) === 0;

		if ($assignment || strncmp($word, 'BASH_FUNC_', 10) === 0) {
			// PATH=/opt/bin:$PATH adds to the old value, which is allowed
			$name  = substr($word, 0, strcspn($word, '+='));
			$other = str_replace(["\0$" . $name . "\0", "\0\${" . $name . "}\0"], '', $word);

			if (preg_match('~\A(?:' . $numbers . (strpbrk($other, "\0$") === false ? '' : '|' . $special) . ')\z~', $name) !== 0) {
				return false;
			}
		} elseif (in_array($last['command'], ['eval', 'getopts', 'read'], true) &&
			preg_match('~\A(?:-[A-Za-z]*)?(?:' . $numbers . '|' . $special . ')\z~', $word) !== 0) {
			return false;
		}

		if ($last['command'] === null) {
			if ($assignment || in_array($word, $prefix, true)) {
				return !$last['field'];
			}

			// behind an option, the next word can be the command name
			$now['command'] = strncmp($word, '-', 1) === 0 ? 'eval' : $word;

			// name[...] can be an array element, and a wildcard can stand for any name
			return $plain && ($word === '[' || strpbrk($word, '[]*?') === false) && !in_array($word, $refused, true);
		}

		if ($last['command'] === 'for') {
			return !$last['field'];
		}

		if ($last['command'] === '[' || $last['command'] === 'test') {
			// the argument after [ -v is evaluated, and an unquoted expansion can be -v and more
			return !$last['split'] && ($last['known'] || ($plain && strpos($word, '[') === false));
		}

		if ($last['command'] === 'printf') {
			// the format comes first; the name after printf -v is evaluated,
			// and it is only checked when it is a word of its own
			$now['command'] = strncmp($word, '-', 1) === 0 ? 'eval' : 'echo';

			// %n stores a number in the variable that the argument names
			return $plain && ($word === '-v' || strncmp($word, '-v', 2) !== 0) &&
				preg_match('~%[^A-Za-z]*+[hjlLtz]*+n~', str_replace('%%', '', $word)) === 0;
		}

		if ($last['command'] === 'export' && $assignment) {
			return !$last['field'];
		}

		return !in_array($last['command'], $evaluates, true) ||
			($plain && strpos($word, '[') === false && !in_array($word, $refused, true));
	};

	// Returns the text at the current position that a pattern accepts, or ''.
	$i     = 0;
	$match = static function ($pattern) use (&$i, $template, $patterns) {
		return preg_match($patterns[$pattern], $template, $m, 0, $i) === 1 ? $m[0] : '';
	};

	$out   = '';
	$quote = '';    // the open quote: '', '"' or "'"
	$outer = null;  // the command and the quote around $(...), which is followed one level deep
	$group = 0;     // the number of open subshells
	$len   = strlen($template);

	while ($i < $len) {
		$ch   = $template[$i];
		$next = $template[$i + 1] ?? '';
		$text = '';

		if ($ch === '\\' && $quote !== "'" && preg_match('/\G\\\\<([A-Za-z0-9_]+)>/', $template, $m, 0, $i) === 1) {
			// a backslash in front of a field would change the first quote of its value
			$out .= $quoted[$m[1]] ? '' : $ch;
			$i++;
			$ch = '<';
		}

		if ($ch === '<' && preg_match('/\G<([A-Za-z0-9_]+)>/', $template, $m, 0, $i) === 1 && array_key_exists($m[1], $escaped_values)) {
			$value = (string) $escaped_values[$m[1]];

			if ($quoted[$m[1]]) {
				// the value has its own quotes: close the quote of the template around it
				$out .= $quote . $value . $quote;

				$now['field'] = true;
				$now['word'] .= '';
			} elseif (preg_match('~\A(?! )[A-Za-z0-9_./:\\\\ ()@%+=,\~\x80-\xff-]++(?<!\\\\)\z~', $value) === 1 &&
				($outer === null || $quote !== '' || strpbrk($value, '()') === false)) {
				if (substr(rtrim($out, 'A..Za..z0..9_'), -1) === '$' && rtrim($value[0], 'A..Za..z0..9_') === '') {
					// it would become a part of $NAME
					return '';
				}

				// a path setting keeps the quotes of the template
				$out .= $value;

				$now['word'] .= $value;
			} else {
				return '';
			}

			$i += strlen($m[0]);

			continue;
		}

		if ($ch === '\\' && $next === "\n" && $quote !== "'") {
			// The shell removes these two, which can join the text around them. Do it
			// here, and only after a blank, where there is nothing to join.
			if (($quote === '' && $now['word'] !== null) || !in_array(substr($out, -1), [' ', "\t"], true)) {
				return '';
			}

			$i += 2;

			continue;
		}

		if ($quote !== '' && $ch === $quote) {
			$text  = $ch;
			$quote = '';
		} elseif ($ch === '$' && $quote !== "'") {
			if ($next === '(' && ($template[$i + 2] ?? '') !== '(') {
				if ($outer !== null) {
					return '';
				}

				$text             = '$(';
				$now['expansion'] = true;
				$now['split']     = $now['split'] || $quote === '';
				$now['word'] .= "\0(";
				$outer = [$now, $quote];
				$now   = $new;
				$quote = '';
			} elseif ($next === '?') {
				$text = '$?';
				$now['word'] .= '0';
			} elseif (($text = $match('variable')) !== '') {
				$now['expansion'] = true;
				$now['split']     = $now['split'] || $quote === '';
				$now['word'] .= "\0" . $text . "\0";
			} elseif ($outer === null) {
				// these have one meaning everywhere, but not inside $(...)
				$text = $match('number');
				$now['word'] .= $text === '' ? '$' : '0';

				if ($text === '') {
					$text = $match('dollar' . $quote);
				}
			}
		} elseif ($quote !== '') {
			$text = $match($quote);
			$now['word'] .= str_replace('\\', '', $text);
		} elseif ($ch === '"' || $ch === "'") {
			$now['word'] .= '';

			if (preg_match('/\G(["\'])<([A-Za-z0-9_]+)>\1/', $template, $m, 0, $i) === 1 && $quoted[$m[2]]) {
				// the value replaces the quotes of the template
				$out .= $escaped_values[$m[2]];
				$i += strlen($m[0]);

				$now['field'] = true;

				continue;
			}

			$text = $quote = $ch;
		} elseif ($ch === ' ' || $ch === "\t") {
			if ($now['word'] !== null && !$finish($now)) {
				return '';
			}

			$text = $ch;
		} elseif (strpos(";|&\n", $ch) !== false) {
			if (!$finish($now) || ($ch === "\n" && $outer !== null)) {
				return '';
			}

			// some shells read &>file as & and >file, so a command has to end after it
			$text = $ch === '&' && $next === '>' ? $match('both') : $ch;
			$now  = $new;
		} elseif ($ch === '(') {
			// a subshell in place of a command name; (( starts a calculation
			if ($outer === null && $next !== '(' && $now['command'] === null && $now['word'] === null && !$now['target']) {
				$text = $ch;
				$group++;
			}
		} elseif ($ch === ')') {
			if (!$finish($now) || ($outer === null && $group === 0)) {
				return '';
			}

			$text = $ch;

			if ($outer !== null) {
				[$now, $quote] = $outer;
				$outer         = null;
			} else {
				$now = $new;
				$group--;
			}
		} elseif (($now['word'] === null || $ch === '<' || $ch === '>') && ($text = $match('copy') . $match('redirect')) !== '') {
			// digits belong to the redirect only at the start of a word
			if (!$finish($now)) {
				return '';
			}

			$now['target'] = strpos($text, '&') === false;
		} elseif ($now['word'] === null && $ch === '#') {
			$text = $outer === null && !$now['target'] ? $match('comment') : '';
		} elseif ($ch === '{' || $ch === '}') {
			if ($now['word'] !== null || $now['target']) {
				return '';
			}

			if ($now['command'] !== null) {
				$text             = $match('brace');
				$now['expansion'] = true;
				$now['word']      = $text;
			} elseif ($next === '' || strpos($ch === '{' ? " \t\n" : " \t\n;|&)<>", $next) !== false) {
				// a word in front of a command; }# would be one word, not a comment
				$text = $ch;
			}
		} elseif ($now['word'] === null && $now['command'] === null && !$now['target'] && $outer === null && $ch === '[' && $next === '[') {
			$text = $match('test');
		} elseif ($now['word'] === null && $now['command'] === null && !$now['target'] && ($text = $match('for')) !== '') {
			$now['command'] = 'for';
		} else {
			$text        = $match('');

			if (strpbrk($text, '[*?') !== false && ($text !== '[' || $now['command'] !== null)) {
				// a wildcard can stand for another word
				$now['expansion'] = true;
			}

			$now['word'] .= str_replace('\\', '', $text);
		}

		if ($text === '') {
			return '';
		}

		$out .= $text;
		$i += strlen($text);
	}

	return $quote === '' && $outer === null && $group === 0 && $finish($now) ? $out : '';
}

/**
 * data_input_template_is_supported - checks whether a command can be built from the input string
 * of a Data Input Method once its fields have values
 *
 * @param string $input_string The input string of the Data Input Method
 *
 * @return bool True if substitute_script_path() accepts the input string, or if it is empty
 */
function data_input_template_is_supported($input_string) {
	$values = array('path_cacti' => 'path', 'path_snmpget' => 'path', 'path_php_binary' => 'path');

	preg_match_all('/<([A-Za-z0-9_]+)>/', $input_string, $matches);

	foreach ($matches[1] as $name) {
		$values += array($name => "'value'");
	}

	return trim($input_string) === '' || substitute_script_path($input_string, $values) !== '';
}

/**
 * log_unsupported_data_input - logs why no command could be built from the input string of a Data
 * Input Method. A site can have thousands of Data Sources that use one method, so each input string
 * is logged once per process, with the first item that needed it. Field values are never logged.
 *
 * @param array  $data_source The row with data_input_id, data_input_name and input_string
 * @param string $affected    The Data Source, or Data Template and Device, that needed the command
 *
 * @return void
 */
function log_unsupported_data_input($data_source, $affected) {
	static $logged = array();

	$id = (int) $data_source['data_input_id'];

	if (isset($logged[$id]) && $logged[$id] === $data_source['input_string']) {
		return;
	}

	$logged[$id] = $data_source['input_string'];

	if (trim((string) preg_replace('/<[A-Za-z0-9_]+>/', '', (string) $data_source['input_string'])) === '') {
		$reason = 'The input string gives an empty command.';
	} else {
		$reason = 'The input string uses shell syntax that is not supported together with input fields, such as backticks, $((...)) with variables or a variable as the command name.  Use $(...) for backticks.  Put double quotes around $(...) and variables in [ ] and test.  For anything else, put the command in a wrapper script and call that script from the input string.';
	}

	cacti_log(sprintf("WARNING: Data Input Method[%d] '%s' cannot run, first seen for %s.  %s", $id, str_replace(array("\r", "\n"), ' ', $data_source['data_input_name']), $affected, $reason), false);
}

/**
 * Tells whether a Data Input Method is the uptime statistic of the ss_hstats Script Server
 * function, as the Device - Uptime Data Template uses it. The method is matched on its input
 * string, the function and statistic it runs, so a copy or a re-import under another name or
 * hash matches as well. Used as part of Cacti's lib functionality.
 *
 * @param int $data_input_id The ID of the Data Input Method.
 *
 * @return bool True when the method reports the device uptime through ss_hstats.
 */
function data_input_is_device_uptime($data_input_id) {
	$input_string = db_fetch_cell_prepared('SELECT input_string
		FROM data_input
		WHERE id = ?',
		array($data_input_id));

	return is_string($input_string) && preg_match('#/scripts/ss_hstats\.php\s+ss_hstats\s+<host_id>\s+uptime$#', trim($input_string)) === 1;
}

/**
 * Tells whether a device answers an SNMP get of its sysUpTimeInstance, the value the poller stores
 * for the ss_hstats uptime statistic, or, when it does not, of an snmpEngineTime that
 * cacti_snmp_select_uptime() accepts, as cmd.php does. Used as part of Cacti's lib functionality.
 *
 * @param array $host The device row.
 *
 * @return bool True when the device returned a usable uptime.
 */
function test_data_source_device_uptime($host) {
	if (!cacti_sizeof($host) || empty($host['snmp_version'])) {
		return false;
	}

	$session = cacti_snmp_session($host['hostname'], $host['snmp_community'], $host['snmp_version'],
		$host['snmp_username'], $host['snmp_password'], $host['snmp_auth_protocol'], $host['snmp_priv_passphrase'],
		$host['snmp_priv_protocol'], $host['snmp_context'], $host['snmp_engine_id'], $host['snmp_port'],
		$host['snmp_timeout'], $host['ping_retries'], $host['max_oids']);

	if ($session === false) {
		return false;
	}

	$system_uptime = cacti_snmp_session_get($session, '.1.3.6.1.2.1.1.3.0');

	if (is_numeric($system_uptime)) {
		return true;
	}

	/* an agent without sysUpTimeInstance can report its snmpEngineTime, as cmd.php stores it */
	$engine_time = cacti_snmp_session_get($session, '.1.3.6.1.6.3.10.2.1.3.0');

	return cacti_snmp_select_uptime($system_uptime, $engine_time, null, true) !== false;
}

/**
 * Gets the full path to the script to execute to obtain data for a given data template for
 * testing. this function does not work on SNMP actions, only script-based actions. Used as part
 * of Cacti's lib functionality.
 *
 * @param int $data_template_id (int) the ID of the data template.
 * @param int $host_id The ID of the host device.
 *
 * @return string|false The full script path or (bool) false for an error.
 */
function get_full_test_script_path($data_template_id, $host_id) {
	global $config;

	$data_source = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . '
		dtd.id,
		dtd.data_input_id,
		di.name AS data_input_name,
		di.type_id,
		di.input_string
		FROM data_template_data AS dtd
		INNER JOIN data_input AS di
		ON dtd.data_input_id = di.id
		WHERE dtd.local_data_id = 0
		AND dtd.data_template_id = ?',
		array($data_template_id));

	if (!cacti_sizeof($data_source)) {
		return false;
	}

	$data = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . " dif.data_name, did.value
		FROM data_input_fields AS dif
		LEFT JOIN data_input_data AS did
		ON dif.id = did.data_input_field_id
		WHERE dif.data_input_id  = ?
		AND did.data_template_data_id = ?
		AND dif.input_output = 'in'",
		array($data_source['data_input_id'], $data_source['id']));

	$full_path = $data_source['input_string'];

	$host = db_fetch_row_prepared('SELECT * FROM host WHERE id = ?', array($host_id));

	$escaped_values = array();

	if (cacti_sizeof($data)) {
		foreach ($data as $item) {
			if (isset($host[$item['data_name']])) {
				/* the 'hostname' column is the only host field substituted here
				 * that is ever embedded in a shell_exec()'d command below; strip
				 * '%' from it so cmd.exe can't expand a crafted %VAR% hostname. */
				$value = cacti_escapeshellarg_cmd($host[$item['data_name']], true, $item['data_name'] == 'hostname');
			} elseif ($item['data_name'] == 'host_id' || $item['data_name'] == 'hostid') {
				$value = cacti_escapeshellarg($host['id']);
			} else {
				$value = cacti_escapeshellarg_cmd((string) $item['value']);
			}

			/* keep an empty field as an empty argument, as the poller command does */
			if ($value == '') {
				$value = "''";
			}

			$escaped_values[$item['data_name']] = $value;
		}
	}

	/* the well-known path tokens resolve to trusted configuration values; field
	 * names take precedence so behaviour matches the historical field-first order */
	$escaped_values += array(
		'path_cacti'      => $config['base_path'],
		'path_snmpget'    => read_config_option('path_snmpget'),
		'path_php_binary' => read_config_option('path_php_binary'),
	);

	/* single-pass substitution over the original template prevents a field whose
	 * value contains another field's <token> from re-injecting an escaped payload
	 * into an already-quoted region (GHSA-fq9x-x3vf-3vf2) */
	$full_path = substitute_script_path($full_path, $escaped_values);

	if ($full_path === '') {
		log_unsupported_data_input($data_source, sprintf('Data Template[%d] and Device[%d]', $data_template_id, $host_id));

		return false;
	}

	return $full_path;
}

/**
 * Gets the full path to the script to execute to obtain data for a given data source. this
 * function does not work on SNMP actions, only script-based actions. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $local_data_id (int) the ID of the data source.
 *
 * @return mixed The full script path or (bool) false for an error.
 */
function get_full_script_path($local_data_id) {
	global $config;

	$data_source = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . ' dtd.id, dtd.data_input_id,
		di.name AS data_input_name, di.type_id, di.input_string
		FROM data_template_data AS dtd
		INNER JOIN data_input AS di
		ON dtd.data_input_id = di.id
		WHERE dtd.local_data_id = ?',
		array($local_data_id));

	if (!cacti_sizeof($data_source)) {
		return false;
	}

	/* snmp-actions don't have paths */
	if (($data_source['type_id'] == DATA_INPUT_TYPE_SNMP) || ($data_source['type_id'] == DATA_INPUT_TYPE_SNMP_QUERY)) {
		return false;
	}

	$data = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . " dif.data_name, did.value
		FROM data_input_fields AS dif
		LEFT JOIN data_input_data AS did
		ON dif.id = did.data_input_field_id
		WHERE dif.data_input_id = ?
		AND did.data_template_data_id = ?
		AND dif.input_output = 'in'",
		array($data_source['data_input_id'], $data_source['id']));

	$full_path = $data_source['input_string'];

	$escaped_values = array();

	if (cacti_sizeof($data)) {
		foreach ($data as $item) {
			$value = cacti_escapeshellarg_cmd($item['value']);

			if ($value == '') {
				$value = "''";
			}

			$escaped_values[$item['data_name']] = $value;
		}
	}

	/* the well-known path tokens resolve to trusted configuration values; field
	 * names take precedence so behaviour matches the historical field-first order */
	$escaped_values += array(
		'path_cacti'      => $config['base_path'],
		'path_snmpget'    => read_config_option('path_snmpget'),
		'path_php_binary' => read_config_option('path_php_binary'),
	);

	/* single-pass substitution over the original template prevents a field whose
	 * value contains another field's <token> from re-injecting an escaped payload
	 * into an already-quoted region (GHSA-fq9x-x3vf-3vf2) */
	$full_path = substitute_script_path($full_path, $escaped_values);

	if ($full_path === '') {
		log_unsupported_data_input($data_source, sprintf('Data Source[%d]', $local_data_id));

		return false;
	}

	return $full_path;
}

/**
 * Gets the name of a data source item or generates a new one if one does not already exist. Used
 * as part of Cacti's lib functionality.
 *
 * @param int $data_template_rrd_id (int) the ID of the data source item.
 *
 * @return mixed The name of the data source item or an empty string for an error.
 */
function get_data_source_item_name($data_template_rrd_id) {
	if (empty($data_template_rrd_id)) {
		return '';
	}

	$data_source = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . '
		dtr.data_source_name, dtd.name
		FROM data_template_rrd AS dtr
		INNER JOIN data_template_data AS dtd
		ON dtr.local_data_id = dtd.local_data_id
		WHERE dtr.id = ?',
		array($data_template_rrd_id)
	);

	/* use the cacti ds name by default or the user defined one, if entered */
	if (empty($data_source['data_source_name'])) {
		/* limit input to 19 characters */
		$data_source_name = clean_up_name($data_source['name']);
		$data_source_name = substr(strtolower($data_source_name), 0, (19-strlen($data_template_rrd_id))) . $data_template_rrd_id;

		return $data_source_name;
	} else {
		return $data_source['data_source_name'];
	}
}

/**
 * Gets the full path to the .rrd file associated with a given data source. Used as part of
 * Cacti's lib functionality.
 *
 * @param int $local_data_id (int) the ID of the data source.
 * @param bool $expand_paths (bool) whether to expand the <path_rra> variable into its full path
 *   or not.
 *
 * @return string The full path to the data source or an empty string for an error.
 */
function get_data_source_path($local_data_id, $expand_paths) {
	global $config;
	static $data_source_path_cache = array();

	if (empty($local_data_id)) {
		return '';
	}

	/* the path with the <path_rra> variable and the expanded path are different values */
	$cache_key = $local_data_id . ($expand_paths ? ':expanded' : ':variable');

	if (isset($data_source_path_cache[$cache_key])) {
		return $data_source_path_cache[$cache_key];
	}

	$data_source = db_fetch_row_prepared('SELECT name, data_source_path
		FROM data_template_data AS dtd
		WHERE local_data_id = ?',
		array($local_data_id));

	if (cacti_sizeof($data_source)) {
		if (empty($data_source['data_source_path'])) {
			/* no custom path was specified */
			$data_source_path = generate_data_source_path($local_data_id);
		} elseif (!strstr($data_source['data_source_path'], '/')) {
			$data_source_path = '<path_rra>/' . $data_source['data_source_path'];
		} else {
			$data_source_path = $data_source['data_source_path'];
		}

		/* whether to show the "actual" path or the <path_rra> variable name (for edit boxes) */
		if ($expand_paths == true) {
			$data_source_path = str_replace('<path_rra>/', $config['rra_path'] . '/', $data_source_path);

			/* data_source_path is stored without path validation, so a custom
			 * value can hold a traversal or an absolute path and steer the RRD
			 * write outside the RRA directory (into the web root, for example).
			 * Contain it here, where every consumer resolves the path, and fall
			 * back to the generated location when it escapes. */
			if (!data_source_path_within_rra($data_source_path)) {
				cacti_log(sprintf('SECURITY: Data source %d has a data_source_path that escapes the RRA directory (%s).  Using the generated path instead.', $local_data_id, $data_source['data_source_path']), false, 'POLLER');

				$data_source_path = str_replace('<path_rra>/', $config['rra_path'] . '/', generate_data_source_path($local_data_id));
			}
		}

		$data_source_path_cache[$cache_key] = $data_source_path;

		return $data_source_path;
	}
}

/**
 * data_source_path_rra_names - the names that a stored path can have below the RRA directory
 *
 * A stored path can be relative, start with a placeholder or be absolute, and can
 * hold repeated slashes, "." or ".." parts, backslashes and surrounding blanks. All
 * spellings of one file give the same name. The file does not have to exist.
 *
 * @param string $path The stored data source path
 * @param string $root The RRA directory
 * @param string $base The Cacti installation directory
 *
 * @return array The names relative to the RRA directory. A path outside of it has none.
 */
function data_source_path_rra_names($path, $root, $base) {
	if (strpos($path, "\0") !== false) {
		return array();
	}

	$path     = str_replace(array('<path_rra>', '<path_cacti>'), array($root, $base), trim($path));
	$resolved = realpath($root);
	$names    = array();

	// Core joins a path with one or more slashes, so an empty or "." part does not change the file
	$clean = static function ($value) {
		$parts = array();

		foreach (explode('/', $value) as $part) {
			if ($part === '..') {
				array_pop($parts);
			} elseif ($part !== '' && $part !== '.') {
				$parts[] = $part;
			}
		}

		return ($value !== '' && $value[0] === '/' ? '/' : '') . implode('/', $parts);
	};

	$roots = array($clean(str_replace(DIRECTORY_SEPARATOR, '/', $root)));

	if ($resolved !== false) {
		$roots[] = $clean(str_replace(DIRECTORY_SEPARATOR, '/', $resolved));
	}

	$is_full  = static function ($value) {
		return preg_match('~^(?:/|[a-z]:)~i', $value) === 1;
	};

	$relative = static function ($value) use ($roots, $is_full) {
		foreach ($roots as $directory) {
			if (strncasecmp($value, $directory . '/', strlen($directory) + 1) === 0) {
				return substr($value, strlen($directory) + 1);
			}
		}

		return $is_full($value) ? '' : $value;
	};

	// A backslash separates directories on Windows and can be part of a name elsewhere
	foreach (array_unique(array($path, str_replace('\\', '/', $path))) as $value) {
		$value   = $clean($value);
		$names[] = $relative($value);

		if ($resolved === false || $value === '') {
			continue;
		}

		// The path can also reach the file through a link
		$full      = $is_full($value) ? $value : $roots[0] . '/' . $value;
		$slash     = (int) strrpos($full, '/');
		$directory = realpath(substr($full, 0, $slash) . '/');

		if ($directory !== false) {
			$file = $directory . substr($full, $slash);

			if (is_link($file)) {
				$file = (string) realpath($file);
			}
			$names[] = $relative($clean(str_replace(DIRECTORY_SEPARATOR, '/', $file)));
		}
	}

	return array_values(array_unique(array_filter($names, 'strlen')));
}

/**
 * data_source_path_within_rra - checks that an expanded RRD path stays in the RRA dir
 *
 * Containment is both lexical and realpath-based: the path must sit under the
 * configured RRA directory with no parent-reference segment, and no existing
 * ancestor segment may be a symlink that pivots the resolved location outside
 * the RRA tree. The final RRD file itself is allowed not to exist yet, mirroring
 * validate_relative_path_within()'s handling of not-yet-created files.
 *
 * @param string $path The expanded data source path
 *
 * @return bool True when the path resolves inside the RRA directory
 */
function data_source_path_within_rra($path) {
	global $config;

	if (!is_string($path) || $path === '' || strpos($path, "\0") !== false) {
		return false;
	}

	$base   = str_replace('\\', '/', $config['rra_path']);
	$target = str_replace('\\', '/', $path);

	if (strncmp($target, $base . '/', strlen($base) + 1) !== 0) {
		return false;
	}

	$parts = array();

	foreach (explode('/', substr($target, strlen($base) + 1)) as $segment) {
		if ($segment === '' || $segment === '.' || $segment === '..') {
			return false;
		}

		/* RRDtool splits its arguments on whitespace and quotes, so a file
		 * name holding either would be read as more than one argument */
		if (preg_match('/[\s\'"`]/', $segment)) {
			return false;
		}

		$parts[] = $segment;
	}

	/* realpath() re-stats every ancestor directory of the RRA root on each call;
	 * that root doesn't change within a process, so resolve it once and reuse it. */
	static $base_real_cache = array();

	if (!array_key_exists($config['rra_path'], $base_real_cache)) {
		$base_real_cache[$config['rra_path']] = realpath($config['rra_path']);
	}

	$base_real = $base_real_cache[$config['rra_path']];

	if ($base_real === false) {
		return false;
	}

	$walk             = $base_real;
	$deepest_existing = $base_real;

	foreach ($parts as $segment) {
		$walk .= '/' . $segment;

		/* file_exists() is false for dangling links; reject every link first. */
		if (is_link($walk)) {
			return false;
		}

		if (file_exists($walk)) {
			$deepest_existing = $walk;
		}
	}

	$resolved = realpath($deepest_existing);

	return $resolved !== false && cacti_path_is_within($resolved, $base_real);
}

/**
 * A case insensitive string replace. Used as part of Cacti's lib functionality.
 *
 * @param string $find Needle.
 * @param string $replace Replace needle with this.
 * @param string $string Haystack.
 *
 * @return string The original string with '$find' replaced by '$replace'.
 */
function stri_replace($find, $replace, $string) {
	$parts = explode(strtolower($find), strtolower($string));

	$pos = 0;

	$findLength = strlen($find);
	foreach ($parts as $key => $part) {
		$partLength = strlen($part);

		$parts[$key] = substr($string, $pos, $partLength);
		$pos += $partLength + $findLength;
	}

	return (join($replace, $parts));
}

/**
 * Runs a string through a regular expression designed to remove new lines and the spaces around
 * them. Used as part of Cacti's lib functionality.
 *
 * @param mixed $string The string to modify/clean.
 *
 * @return string The modified string.
 */
function clean_up_lines($string) {
	if ($string != '') {
		return preg_replace('/\s*[\r\n]+\s*/',' ', $string);
	} else {
		return $string;
	}
}

/**
 * Runs a string through a series of regular expressions designed to eliminate "bad" characters.
 * Used as part of Cacti's lib functionality.
 *
 * @param mixed $string The string to modify/clean.
 *
 * @return string The modified string.
 */
function clean_up_name($string) {
	if ($string != '') {
		$string = preg_replace('/[\s\.]+/', '_', $string);
		$string = preg_replace('/[^a-zA-Z0-9_]+/', '', $string);
		$string = preg_replace('/_{2,}/', '_', $string);
	}

	return $string;
}

/**
 * Clean_up_file name - runs a string through a series of regular expressions designed to
 * eliminate "bad" characters. Used as part of Cacti's lib functionality.
 *
 * @param mixed $string The string to modify/clean.
 *
 * @return string The modified string.
 */
function clean_up_file_name($string) {
	if ($string != '') {
		$string = preg_replace('/[\s\.]+/', '_', $string);
		$string = preg_replace('/[^a-zA-Z0-9_-]+/', '', $string);
		$string = preg_replace('/_{2,}/', '_', $string);
	}

	return $string;
}

/**
 * Takes any path and makes sure it contains the correct directory separators based on the current
 * operating system. Used as part of Cacti's lib functionality.
 *
 * @param mixed $path The path to modify.
 *
 * @return mixed The modified path.
 */
function clean_up_path($path) {
	global $config;

	if ($config['cacti_server_os'] == 'win32') {
		return str_replace('/', '\\', $path);
	}

	if ($config['cacti_server_os'] == 'unix' || read_config_option('using_cygwin') == 'on' || read_config_option('storage_location')) {
		return str_replace('\\', '/', $path);
	} else {
		return $path;
	}
}

/**
 * Test whether a string contains control characters. Used as part of Cacti's lib functionality.
 *
 * @param string $value String to test.
 *
 * @return bool True when a control character is present.
 */
function cacti_has_control_chars($value) {
	return preg_match('/[\x00-\x1F\x7F]/', (string) $value) === 1;
}

/**
 * Escape control characters before logging rejected values. Used as part of Cacti's lib
 * functionality.
 *
 * @param mixed $value Value to format for logs.
 *
 * @return string Log-safe representation.
 */
function cacti_log_safe_value($value) {
	$encoded = json_encode((string) $value);

	if ($encoded === false) {
		return '[unprintable]';
	}

	return $encoded;
}

/**
 * Validate a path before sending it to RRDtool stdin. Used as part of Cacti's lib functionality.
 *
 * @param string $path Path to validate.
 *
 * @return bool True when the path is safe for a single RRDtool stdin command.
 */
function cacti_rrdtool_valid_path($path) {
	return is_string($path) && $path !== '' && !cacti_has_control_chars($path);
}

/**
 * Validate a single RRDtool stdin path token. Used as part of Cacti's lib functionality.
 *
 * @param string $path Path token to validate.
 *
 * @return bool True when the path is safe as one whitespace-delimited token.
 */
function cacti_rrdtool_valid_path_token($path) {
	return cacti_rrdtool_valid_path($path) && preg_match('/\s/', $path) !== 1;
}

/**
 * Validate a numeric RRDtool DS bound. Used as part of Cacti's lib functionality.
 *
 * @param string $value Value to validate.
 *
 * @return bool True when the value is U or an RRDtool numeric value.
 */
function cacti_rrdtool_valid_bound($value) {
	$value = trim((string) $value);

	return $value === 'U' || preg_match('/^-?(?:[0-9]+(?:\.[0-9]*)?|[0-9]*\.[0-9]+)(?:[eE][+\-]?[0-9]+)?$/', $value) === 1;
}

/**
 * Validate an RRDtool data source name. Used as part of Cacti's lib functionality.
 *
 * @param string $name Data source name.
 *
 * @return bool True when valid for RRDtool DS syntax.
 */
function cacti_rrdtool_valid_ds_name($name) {
	return is_string($name) && preg_match('/^[a-zA-Z0-9_-]{1,19}\z/', $name) === 1;
}

/**
 * Validate an RRDtool update template. Used as part of Cacti's lib functionality.
 *
 * @param string $template Colon-delimited data source names.
 *
 * @return bool True when every template member is a safe DS name.
 */
function cacti_rrdtool_valid_ds_template($template) {
	if (!is_string($template) || $template === '' || cacti_has_control_chars($template)) {
		return false;
	}

	$parts = explode(':', $template);

	foreach ($parts as $part) {
		if (!cacti_rrdtool_valid_ds_name($part)) {
			return false;
		}
	}

	return true;
}

/**
 * Returns the title of a data source without using the title cache. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $local_data_id (int) the ID of the data source to get a title for.
 *
 * @return string The data source title.
 */
function get_data_source_title($local_data_id) {
	$data = db_fetch_row_prepared('SELECT
		dl.host_id, dl.snmp_query_id, dl.snmp_index, dl.data_template_id,
		dtd.name, dtd.id as template_id
		FROM data_local AS dl
		LEFT JOIN data_template_data AS dtd
		ON dtd.local_data_id = dl.id
		WHERE dl.id = ?',
		array($local_data_id));

	$title = 'Missing Datasource ' . $local_data_id;
	if (cacti_sizeof($data)) {
		if (strstr($data['name'], '|') !== false && $data['host_id'] > 0) {
			$data['name'] = substitute_data_input_data(strip_credential_variables($data['name']), '', $local_data_id);
			$title = expand_title($data['host_id'], $data['snmp_query_id'], $data['snmp_index'], $data['name']);
		} else {
			$title = $data['name'];
		}

		// Is the data source linked to a template?  If so, make sure we have a template on the
		// LEFT JOIN since it may not find one.  Also, we can't check that they are the same ID
		// ID yet because there are two, one with a 0 local_data_id (base template) and one with
		// this source's id (instance of template).
		if ($data['data_template_id'] && !$data['template_id']) {
			$title .= ' (Bad template "' . $data['data_template_id'] . '")';
		}
	}
	return $title;
}

/**
 * Returns the description of the device in cacti host table. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $host_id (int) the ID of the device to get a description for.
 *
 * @return mixed The device name.
 */
function get_device_name($host_id) {
	return db_fetch_cell_prepared('SELECT description FROM host WHERE id = ?', array($host_id));
}

/**
 * Returns the hex color value from the cacti colors table. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $color_id (int) the ID of the cacti color.
 *
 * @return mixed The hex color value.
 */
function get_color($color_id) {
	return db_fetch_cell_prepared('SELECT hex FROM colors WHERE id = ?', array($color_id));
}

/**
 * Returns the title of the graph using the title cache. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $local_graph_id (int) the ID of the graph to get the title for.
 *
 * @return mixed The graph title.
 */
function get_graph_title_cache($local_graph_id) {
	return db_fetch_cell_prepared('SELECT title_cache
		FROM graph_templates_graph
		WHERE local_graph_id = ?',
		array($local_graph_id));
}

/**
 * Returns the title of a graph without using the title cache. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $local_graph_id (int) the ID of the graph to get a title for.
 *
 * @return string The graph title.
 */
function get_graph_title($local_graph_id) {
	$graph = db_fetch_row_prepared('SELECT gl.host_id, gl.snmp_query_id,
		gl.snmp_index, gtg.local_graph_id, gtg.t_title, gtg.title
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_local AS gl
		ON gtg.local_graph_id = gl.id
		WHERE gl.id = ?',
		array($local_graph_id));

	if (cacti_sizeof($graph)) {
		if (strstr($graph['title'], '|') !== false && $graph['host_id'] > 0 && empty($graph['t_title'])) {
			$graph['title'] = substitute_data_input_data(strip_credential_variables($graph['title']), $graph, 0);
			return expand_title($graph['host_id'], $graph['snmp_query_id'], $graph['snmp_index'], $graph['title']);
		} else {
			return $graph['title'];
		}
	} else {
		return '';
	}
}

/**
 * Return the guest account as defined in the system if there is one, else return 0. Used as part
 * of Cacti's lib functionality.
 *
 * @return int The guest account if greater than 0.
 */
function get_guest_account() {
	$user = db_fetch_cell_prepared("SELECT id
		FROM user_auth
		WHERE (username = ? OR id = ?)
		AND enabled = 'on'",
		array(read_config_option('guest_user'), read_config_option('guest_user')));

	if (empty($user)) {
		return 0;
	} else {
		return $user;
	}
}

/**
 * Return the template account given a user. if a user is not given, provide the 'default'
 * template account. This function is hookable by third party plugins. Used as part of Cacti's lib
 * functionality.
 *
 * @param int|string $user Either the username or user_id of the user.
 *
 * @return int The template account if one exist for the user.
 */
function get_template_account($user = '') {
	if ($user == '') {
		// no username or user_id passed, use default functionality
		$user = db_fetch_cell_prepared('SELECT id
			FROM user_auth
			WHERE username = ? OR id = ?',
			array(read_config_option('user_template'), read_config_option('user_template')));

		if (empty($user)) {
			return 0;
		} else {
			return $user;
		}
	} else {
		$template = api_plugin_hook_function('get_template_account', $user);

		if ($template == $user) {
			// no plugin present, use default functionality
			$user = db_fetch_cell_prepared('SELECT id
				FROM user_auth
				WHERE username = ? OR id = ?',
				array(read_config_option('user_template'), read_config_option('user_template')));

			if (empty($user)) {
				return 0;
			} else {
				return $user;
			}
		} elseif ($template > 0) {
			// plugin present and returned account
			return $template;
		} else {
			// plugin present and returned no account
			return 0;
		}
	}
}

/**
 * Returns the username for the selected user. Used as part of Cacti's lib functionality.
 *
 * @param mixed $user_id (int) the ID of the user.
 *
 * @return mixed The username.
 */
function get_username($user_id) {
	return db_fetch_cell_prepared('SELECT username FROM user_auth WHERE id = ?', array($user_id));
}

/**
 * Returns the username of the running process. Used as part of Cacti's lib functionality.
 *
 * @return string The username.
 */
function get_execution_user() {
	if (function_exists('posix_getpwuid')) {
		$user_info = posix_getpwuid(posix_geteuid());

		return $user_info['name'];
	} else {
		return exec('whoami');
	}
}

/**
 * Creates a new data source path from scratch using the first data source item name and updates
 * the database with the new value. Used as part of Cacti's lib functionality.
 *
 * @param int $local_data_id (int) the ID of the data source to generate a new path for.
 *
 * @return mixed The new generated path.
 */
function generate_data_source_path($local_data_id) {
	global $config;

	static $extended_paths = false;
	static $pattern = false;

	if ($extended_paths === false) {
		$extended_paths = read_config_option('extended_paths');
	}

	if ($pattern === false) {
		$pattern = read_config_option('extended_paths_type');
	}

	/* try any prepend the name with the host description */
	$data = db_fetch_row_prepared('SELECT dl.host_id, h.description, dl.snmp_query_id
		FROM host AS h
		INNER JOIN data_local AS dl
		ON dl.host_id = h.id
		AND dl.id = ?',
		array($local_data_id));

	if (cacti_sizeof($data)) {
		$host_name     = $data['description'];
		$host_id       = $data['host_id'];
		$data_query_id = $data['snmp_query_id'];
	} else {
		$host_name     = 'undefinedhost';
		$host_id       = 0;
		$data_query_id = 0;
	}

	/* put it all together using the local_data_id at the end */
	if ($extended_paths == 'on') {
		$maxdirs = read_config_option('extended_paths_hashes');
		if (empty($maxdirs) || $maxdirs < 0 || !is_numeric($maxdirs)) {
			$maxdirs = 100;
		}

		$hash_id = $host_id % $maxdirs;

		if ($pattern == 'device' || $pattern == '') {
			$new_path = "<path_rra>/$host_id/$local_data_id.rrd";
		} elseif ($pattern == 'device_dq') {
			$new_path = "<path_rra>/$host_id/$data_query_id/$local_data_id.rrd";
		} elseif ($pattern == 'hash_device') {
			$new_path = "<path_rra>/$hash_id/$host_id/$local_data_id.rrd";
		} elseif ($pattern == 'hash_device_dq') {
			$new_path = "<path_rra>/$hash_id/$host_id/$data_query_id/$local_data_id.rrd";
		}
	} else {
		$host_part = strtolower(clean_up_file_name($host_name)) . '_';

		/* then try and use the internal DS name to identify it */
		$data_source_rrd_name = db_fetch_cell_prepared('SELECT data_source_name
			FROM data_template_rrd
			WHERE local_data_id = ?
			ORDER BY id
			LIMIT 1',
			array($local_data_id)
		);

		if (!empty($data_source_rrd_name)) {
			$ds_part = strtolower(clean_up_file_name($data_source_rrd_name));
		} else {
			$ds_part = 'ds';
		}

		$new_path = "<path_rra>/$host_part$ds_part" . '_' . "$local_data_id.rrd";
	}

	/* update our changes to the db */
	db_execute_prepared('UPDATE data_template_data SET data_source_path = ? WHERE local_data_id = ?', array($new_path, $local_data_id));

	return $new_path;
}

/**
 * Generate graph_best_cf - takes the requested consolidation function and maps against the list
 * of available consolidation functions for the consolidation functions and returns the most
 * appropriate. Typically, this will be the requested value. Used as part of Cacti's lib
 * functionality.
 *
 * @param mixed $local_data_id This needs to be mixed to accommodate special types that are null.
 * @param mixed $requested_cf The requested CF in the Graph.
 * @param int $ds_step The DS step.
 *
 * @return string The best cf to use.
 */
function generate_graph_best_cf($local_data_id, $requested_cf, $ds_step = 60) {
	static $best_cf = 1;

	if ($local_data_id <= 0) {
		return 1;
	}

	$avail_cf_functions = get_rrd_cfs($local_data_id);

	if (cacti_sizeof($avail_cf_functions)) {
		/* workaround until we have RRA presets in 0.8.8 */
		/* check through the cf's and get the best */
		/* if none was found, take the first */
		$best_cf = reset($avail_cf_functions);

		foreach($avail_cf_functions as $cf) {
			if ($cf == $requested_cf) {
				$best_cf = $requested_cf;
			}
		}
	} else {
		$best_cf = 1;
	}

	/* if you can not figure it out return average */
	return $best_cf;
}

/**
 * Reads the RRDfile and gets the RRAs stored in it. Used as part of Cacti's lib functionality.
 *
 * @param int $local_data_id The local data ID.
 *
 * @return array Of the CF functions.
 */
function get_rrd_cfs($local_data_id) {
	global $consolidation_functions;
	static $rrd_cfs = array();

	if (array_key_exists($local_data_id, $rrd_cfs)) {
		return $rrd_cfs[$local_data_id];
	}

	$cfs = array();

	$rrdfile = get_data_source_path($local_data_id, true);

	if (!cacti_rrdtool_valid_path($rrdfile)) {
		return $cfs;
	}

	$output = @rrdtool_execute("info $rrdfile", false, RRDTOOL_OUTPUT_STDOUT);

	/* search for
	 * 		rra[0].cf = 'LAST'
	 * or similar
	 */
	if ($output != '') {
		$output = explode("\n", $output);

		if (cacti_sizeof($output)) {
			foreach($output as $line) {
				if (substr_count($line, '.cf')) {
					$values = explode('=',$line);

					if (!in_array(trim($values[1], '" '), $cfs)) {
						$cfs[] = trim($values[1], '" ');
					}
				}
			}
		}
	}

	$new_cfs = array();

	if (cacti_sizeof($cfs)) {
		foreach($cfs as $cf) {
			switch($cf) {
			case 'AVG':
			case 'AVERAGE':
				$new_cfs[1] = array_search('AVERAGE', $consolidation_functions);
				break;
			case 'MIN':
				$new_cfs[2] = array_search('MIN', $consolidation_functions);
				break;
			case 'MAX':
				$new_cfs[3] = array_search('MAX', $consolidation_functions);
				break;
			case 'LAST':
				$new_cfs[4] = array_search('LAST', $consolidation_functions);
				break;
			}
		}
	}

	$rrd_cfs[$local_data_id] = $new_cfs;

	return $new_cfs;
}

/**
 * Takes a number and turns each digit into its letter-based counterpart for RRDtool DEF names (ex
 * 1 -> a, 2 -> b, etc). Used as part of Cacti's lib functionality.
 *
 * @param int $graph_item_id (int) the ID to generate a letter-based representation of.
 *
 * @return string A letter-based representation of the input argument.
 */
function generate_graph_def_name($graph_item_id) {
	$lookup_table = array('a','b','c','d','e','f','g','h','i','j');

	$result = '';
	$strValGII = strval($graph_item_id);
	for ($i=0; $i<strlen($strValGII); $i++) {
		$result .= $lookup_table[substr($strValGII, $i, 1)];
	}

	if (preg_match('/^(cf|cdef|def)$/', $result)) {
		return 'zz' . $result;
	} else {
		return $result;
	}
}

/**
 * Re-numbers the sequences of each field associated with a particular data input method based on
 * its position within the input string. Used as part of Cacti's lib functionality.
 *
 * @param string $string The input string that contains the field variables in a certain order.
 * @param int $data_input_id (int) the ID of the data input method.
 *
 * @return void No value is returned.
 */
function generate_data_input_field_sequences($string, $data_input_id) {
	global $config, $registered_cacti_names;

	if (preg_match_all('/<([_a-zA-Z0-9]+)>/', $string, $matches)) {
		$j = 0;
		for ($i=0; ($i < cacti_count($matches[1])); $i++) {
			if (in_array($matches[1][$i], $registered_cacti_names) == false) {
				$j++;

				db_execute_prepared("UPDATE data_input_fields
					SET sequence = ?
					WHERE data_input_id = ?
					AND input_output IN ('in')
					AND data_name = ?",
					array($j, $data_input_id, $matches[1][$i]));
			}
		}

		update_replication_crc(0, 'poller_replicate_data_input_fields_crc');
	}
}

/**
 * Takes a graph group (parent+children) and swaps it with another graph group. Used as part of
 * Cacti's lib functionality.
 *
 * @param int $graph_template_item_id (int) the ID of the (parent) graph item that was clicked.
 * @param array $graph_group_array (array) an array containing the graph group to be moved.
 * @param int $target_id (int) the ID of the (parent) graph item of the target group.
 * @param string $direction ('next' or 'previous') whether the graph group is to be swapped with
 *   group above or below the current group.
 *
 * @return void No value is returned.
 */
function move_graph_group($graph_template_item_id, $graph_group_array, $target_id, $direction) {
	$graph_item = db_fetch_row_prepared('SELECT local_graph_id, graph_template_id
		FROM graph_templates_item
		WHERE id = ?',
		array($graph_template_item_id));

	if (empty($graph_item['local_graph_id'])) {
		$sql_where = 'graph_template_id = ' . $graph_item['graph_template_id'] . ' AND local_graph_id = 0';
	} else {
		$sql_where = 'local_graph_id = ' . $graph_item['local_graph_id'];
	}

	/* get a list of parent+children of our target group */
	$target_graph_group_array = get_graph_group($target_id);

	/* if this "parent" item has no children, then treat it like a regular gprint */
	if (cacti_sizeof($target_graph_group_array) == 0) {
		if ($direction == 'next') {
			move_item_down('graph_templates_item', $graph_template_item_id, $sql_where);
		} elseif ($direction == 'previous') {
			move_item_up('graph_templates_item', $graph_template_item_id, $sql_where);
		}

		return;
	}

	/* start the sequence at '1' */
	$sequence_counter = 1;

	$graph_items = db_fetch_assoc_prepared("SELECT id, sequence
		FROM graph_templates_item
		WHERE $sql_where
		ORDER BY sequence");

	if (cacti_sizeof($graph_items)) {
		foreach ($graph_items as $item) {
			/* check to see if we are at the "target" spot in the loop; if we are, update the sequences and move on */
			if ($target_id == $item['id']) {
				if ($direction == 'next') {
					$group_array1 = $target_graph_group_array;
					$group_array2 = $graph_group_array;
				} elseif ($direction == 'previous') {
					$group_array1 = $graph_group_array;
					$group_array2 = $target_graph_group_array;
				}

				foreach ($group_array1 as $graph_template_item_id) {
					db_execute_prepared('UPDATE graph_templates_item
						SET sequence = ?
						WHERE id = ?',
						array($sequence_counter, $graph_template_item_id));

					/* propagate to ALL graphs using this template */
					if (empty($graph_item['local_graph_id'])) {
						db_execute_prepared('UPDATE graph_templates_item
							SET sequence = ?
							WHERE local_graph_template_item_id = ?',
							array($sequence_counter, $graph_template_item_id));
					}

					$sequence_counter++;
				}

				foreach ($group_array2 as $graph_template_item_id) {
					db_execute_prepared('UPDATE graph_templates_item
						SET sequence = ?
						WHERE id = ?',
						array($sequence_counter, $graph_template_item_id));

					/* propagate to ALL graphs using this template */
					if (empty($graph_item['local_graph_id'])) {
						db_execute_prepared('UPDATE graph_templates_item
							SET sequence = ?
							WHERE local_graph_template_item_id = ?',
							array($sequence_counter, $graph_template_item_id));
					}

					$sequence_counter++;
				}
			}

			/* make sure to "ignore" the items that we handled above */
			if ((!isset($graph_group_array[$item['id']])) && (!isset($target_graph_group_array[$item['id']]))) {
				db_execute_prepared('UPDATE graph_templates_item
					SET sequence = ?
					WHERE id = ?',
					array($sequence_counter, $item['id']));

				$sequence_counter++;
			}
		}
	}
}

/**
 * Returns an array containing each item in the graph group given a single graph item in that
 * group. Used as part of Cacti's lib functionality.
 *
 * @param int $graph_template_item_id (int) the ID of the graph item to return the group of.
 *
 * @return array (array) an array containing each item in the graph group.
 */
function get_graph_group($graph_template_item_id) {
	global $graph_item_types;

	$graph_item = db_fetch_row_prepared('SELECT graph_type_id, sequence, local_graph_id, graph_template_id
		FROM graph_templates_item
		WHERE id = ?',
		array($graph_template_item_id));

	$params[] = $graph_item['sequence'];

	if (empty($graph_item['local_graph_id'])) {
		$params[] = $graph_item['graph_template_id'];
		$sql_where = 'graph_template_id = ? AND local_graph_id = 0';
	} else {
		$params[] = $graph_item['local_graph_id'];
		$sql_where = 'local_graph_id = ?';
	}

	/* parents are LINE%, AREA%, and STACK%. If not return */
	if (!preg_match('/(LINE|AREA|STACK)/', $graph_item_types[$graph_item['graph_type_id']])) {
		return array();
	}

	$graph_item_children_array = array();

	/* put the parent item in the array as well */
	$graph_item_children_array[$graph_template_item_id] = $graph_template_item_id;

	$graph_items = db_fetch_assoc_prepared("SELECT id, graph_type_id, text_format, hard_return
		FROM graph_templates_item
		WHERE sequence > ?
		AND $sql_where
		ORDER BY sequence",
		$params);

	$is_hard = false;

	if (cacti_sizeof($graph_items)) {
		foreach ($graph_items as $item) {
			if ($is_hard) {
				return $graph_item_children_array;
			} elseif (strstr($graph_item_types[$item['graph_type_id']], 'GPRINT') !== false) {
				/* a child must be a GPRINT */
				$graph_item_children_array[$item['id']] = $item['id'];

				if ($item['hard_return'] == 'on') {
					$is_hard = true;
				}
			} elseif (strstr($graph_item_types[$item['graph_type_id']], 'COMMENT') !== false) {
				if (preg_match_all('/\|([0-9]{1,2}):(bits|bytes):(\d):(current|total|max|total_peak|all_max_current|all_max_peak|aggregate_max|aggregate_sum|aggregate_current|aggregate):(\d)?\|/', $item['text_format'], $matches, PREG_SET_ORDER)) {
					$graph_item_children_array[$item['id']] = $item['id'];
				} elseif (preg_match_all('/\|sum:(\d|auto):(current|total|atomic):(\d):(\d+|auto)\|/', $item['text_format'], $matches, PREG_SET_ORDER)) {
					$graph_item_children_array[$item['id']] = $item['id'];
				} else {
					/* if not a GPRINT or special COMMENT then get out */
					return $graph_item_children_array;
				}
			} else {
				/* if not a GPRINT or special COMMENT then get out */
				return $graph_item_children_array;
			}
		}
	}

	return $graph_item_children_array;
}

/**
 * Returns the ID of the next or previous parent graph item id. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $graph_template_item_id The ID of the current graph item.
 * @param string $direction ('next' or 'previous') whether to find the next or previous parent.
 *
 * @return int The ID of the next or previous parent graph item, or 0 when there is none, the
 *   item does not exist or $direction is neither 'next' nor 'previous'.
 */
function get_graph_parent($graph_template_item_id, $direction) {
	$graph_item = db_fetch_row_prepared('SELECT sequence, local_graph_id, graph_template_id
		FROM graph_templates_item
		WHERE id = ?',
		array($graph_template_item_id));

	/* an item that no longer exists has no parent to find */
	if (!cacti_sizeof($graph_item)) {
		return 0;
	}

	if ($direction == 'next') {
		$sql_operator = '>';
		$sql_order = 'ASC';
	} elseif ($direction == 'previous') {
		$sql_operator = '<';
		$sql_order = 'DESC';
	} else {
		return 0;
	}

	$params = array($graph_item['sequence']);

	if (empty($graph_item['local_graph_id'])) {
		$sql_where = 'graph_template_id = ? AND local_graph_id = 0';
		$params[]  = $graph_item['graph_template_id'];
	} else {
		$sql_where = 'local_graph_id = ?';
		$params[]  = $graph_item['local_graph_id'];
	}

	$next_parent_id = db_fetch_cell_prepared("SELECT id
		FROM graph_templates_item
		WHERE sequence $sql_operator ?
		AND graph_type_id IN (4, 5, 6, 7, 8, 20)
		AND $sql_where
		ORDER BY sequence $sql_order
		LIMIT 1",
		$params);

	if (empty($next_parent_id)) {
		return 0;
	} else {
		return $next_parent_id;
	}
}

/**
 * Builds a parameterized WHERE clause from an associative array. Used as part of Cacti's lib
 * functionality.
 *
 * @param array $filters Associative array of field => value pairs.
 * @param mixed &$params (byref) array to append parameter values to.
 *
 * @return string (string) the WHERE clause fragment, or '1=1' if filters is empty.
 */
function build_where_from_array($filters, &$params) {
	if (empty($filters)) {
		return '1=1';
	}

	$where = array();

	foreach ($filters as $field => $value) {
		if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $field)) {
			cacti_log('ERROR: Invalid field name in build_where_from_array: ' . $field, false, 'SECURITY');
			continue;
		}

		$where[]  = "`$field` = ?";
		$params[] = $value;
	}

	return implode(' AND ', $where);
}

/**
 * Returns the ID of the next or previous item id. Used as part of Cacti's lib functionality.
 *
 * @param string $tblname The table name that contains the target id.
 * @param string $field The field name that contains the target id.
 * @param int $startid (int) the current id.
 * @param string|array $lmt_query An SQL "where" clause to limit the query.
 * @param string $direction ('next' or 'previous') whether to find the next or previous item id.
 *
 * @return int (int) the ID of the next or previous item id.
 */
function get_item($tblname, $field, $startid, $lmt_query, $direction) {
	$params = array();

	if ($direction == 'next') {
		$sql_operator = '>';
		$sql_order = 'ASC';
	} elseif ($direction == 'previous') {
		$sql_operator = '<';
		$sql_order = 'DESC';
	}

	$current_sequence = db_fetch_cell_prepared("SELECT $field
		FROM $tblname
		WHERE id = ?",
		array($startid));

	$where_clause = '';

	if (is_array($lmt_query)) {
		$where_clause = build_where_from_array($lmt_query, $params);
	} else {
		$where_clause = $lmt_query;
	}

	$sql_query = "SELECT id FROM $tblname WHERE $field $sql_operator ? " .
		($where_clause != '' ? " AND $where_clause" : '') .
		" ORDER BY $field $sql_order LIMIT 1";

	array_unshift($params, $current_sequence);

	$new_item_id = db_fetch_cell_prepared($sql_query, $params);

	if (empty($new_item_id)) {
		return $startid;
	} else {
		return $new_item_id;
	}
}

/**
 * Returns the next available sequence id. Used as part of Cacti's lib functionality.
 *
 * @param mixed $id (int) the current id.
 * @param string $field The field name that contains the target id.
 * @param string $table_name The table name that contains the target id.
 * @param string $group_query An SQL "where" clause to limit the query.
 *
 * @return int (int) the next available sequence id.
 */
function get_sequence($id, $field, $table_name, $group_query) {
	if (empty($id)) {
		$params = array();

		if (is_array($group_query)) {
			$where_clause = build_where_from_array($group_query, $params);
		} else {
			$where_clause = $group_query;
		}

		$data = db_fetch_row_prepared("SELECT max($field)+1 AS seq
			FROM $table_name
			WHERE $where_clause", $params);

		if ($data['seq'] == '') {
			return 1;
		} else {
			return $data['seq'];
		}
	} else {
		$data = db_fetch_row_prepared("SELECT $field
			FROM $table_name
			WHERE id = ?",
			array($id));

		return $data[$field];
	}
}

/**
 * Checks that a row belongs to the parent that a request names, and tells the user when it does
 * not. A stale page can name a row that was deleted or that another parent owns. Used as part of
 * Cacti's lib functionality.
 *
 * @param string $table_name The table that contains the row.
 * @param int $item_id The id of the row.
 * @param array $parent The parent columns and their values.
 * @param string $message The translated message for the user.
 *
 * @return bool True when the row belongs to the parent.
 */
function item_belongs_to_parent($table_name, $item_id, $parent, $message) {
	$params = array();
	$where  = build_where_from_array($parent, $params);

	if (db_fetch_cell_prepared("SELECT COUNT(*) FROM $table_name WHERE $where AND id = ?", array_merge($params, array($item_id))) > 0) {
		return true;
	}

	raise_message('item_parent_mismatch', $message, MESSAGE_LEVEL_ERROR);

	return false;
}

/**
 * Moves an item down by swapping it with the item below it. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $table_name The table name that contains the target id.
 * @param int $current_id (int) the current id.
 * @param string $group_query An SQL "where" clause to limit the query.
 *
 * @return void No value is returned.
 */
function move_item_down($table_name, $current_id, $group_query = '') {
	$next_item = get_item($table_name, 'sequence', $current_id, $group_query, 'next');

	$sequence = db_fetch_cell_prepared("SELECT sequence
		FROM $table_name
		WHERE id = ?",
		array($current_id));

	$sequence_next = db_fetch_cell_prepared("SELECT sequence
		FROM $table_name
		WHERE id = ?",
		array($next_item));

	db_execute_prepared("UPDATE $table_name
		SET sequence = ?
		WHERE id = ?",
		array($sequence_next, $current_id));

	db_execute_prepared("UPDATE $table_name
		SET sequence = ?
		WHERE id = ?",
		array($sequence, $next_item));
}

/**
 * Moves an item down by swapping it with the item above it. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $table_name The table name that contains the target id.
 * @param int $current_id (int) the current id.
 * @param string $group_query An SQL "where" clause to limit the query.
 *
 * @return void No value is returned.
 */
function move_item_up($table_name, $current_id, $group_query = '') {
	$last_item = get_item($table_name, 'sequence', $current_id, $group_query, 'previous');

	$sequence = db_fetch_cell_prepared("SELECT sequence
		FROM $table_name
		WHERE id = ?",
		array($current_id));

	$sequence_last = db_fetch_cell_prepared("SELECT sequence
		FROM $table_name
		WHERE id = ?",
		array($last_item));

	db_execute_prepared("UPDATE $table_name
		SET sequence = ?
		WHERE id = ?",
		array($sequence_last, $current_id));

	db_execute_prepared("UPDATE $table_name
		SET sequence = ?
		WHERE id = ?",
		array($sequence, $last_item));
}

/**
 * Read one answer from an RRDtool process that takes its commands from a pipe.
 *
 * Each answer ends with a status line: 'OK u:...', or a bare 'OK' from an RRDtool built without
 * getrusage(), or 'ERROR:'. Output such as 'ds[LOOKUPS].index' also contains 'OK', so only a
 * complete line may end the read. Stopping early leaves the rest of the answer for the next command
 * to read.
 *
 * @param resource $pipe The non-blocking output pipe of RRDtool. It is closed when RRDtool does not
 *   answer, because a late answer would be read by the next command.
 * @param int $timeout The number of seconds to wait for more output.
 * @param string $consequence The sentence that is added to the log message when RRDtool does not answer.
 * @param string $environ The log environment of the caller.
 *
 * @return string|null The answer, or null when RRDtool did not answer in time.
 */
function cacti_rrdtool_read_answer($pipe, $timeout, $consequence, $environ) {
	$stdout   = '';
	$line     = '';
	$deadline = microtime(true) + $timeout;

	while (!feof($pipe)) {
		$wait = $deadline - microtime(true);

		if ($wait <= 0) {
			cacti_log(sprintf('ERROR: RRDtool did not respond within %d seconds.  %s', $timeout, $consequence), false, $environ);

			fclose($pipe);

			return null;
		}

		/* the pipe is non-blocking, so sleep until RRDtool writes */
		$read   = array($pipe);
		$write  = null;
		$except = null;

		if (stream_select($read, $write, $except, (int) $wait, (int) (fmod($wait, 1) * 1000000)) === false) {
			break;
		}

		if (!count($read)) {
			continue;
		}

		$chunk = fgets($pipe, 4096);

		if ($chunk === false || $chunk === '') {
			continue;
		}

		$deadline = microtime(true) + $timeout;
		$stdout  .= $chunk;
		$line    .= $chunk;

		if (substr($line, -1) != "\n") {
			continue;
		}

		if (rtrim($line, "\r\n") === 'OK' || strpos($line, 'OK u:') === 0 || strpos($line, 'ERROR:') === 0) {
			break;
		}

		$line = '';
	}

	return $stdout;
}

/**
 * Executes a command and puts each line of its output into an array. Used as part of Cacti's lib
 * functionality.
 *
 * @param string   $command_line The command to execute.
 * @param int|null $exit_code    Optional. Receives the exit code of the command.
 *
 * @return array (array) an array containing the command output.
 */
function exec_into_array($command_line, &$exit_code = null) {
	$out = array();
	$err = 0;
	exec($command_line,$out,$err);

	$exit_code = $err;

	return array_values($out);
}

/**
 * Determines the current web browser in use by the client. Used as part of Cacti's lib
 * functionality.
 *
 * @return string ('ie' or 'moz' or 'other').
 */
function get_web_browser() {
	if (!empty($_SERVER['HTTP_USER_AGENT'])) {
		if (stristr($_SERVER['HTTP_USER_AGENT'], 'Mozilla') && (!(stristr($_SERVER['HTTP_USER_AGENT'], 'compatible')))) {
			return 'moz';
		} elseif (stristr($_SERVER['HTTP_USER_AGENT'], 'MSIE')) {
			return 'ie';
		} else {
			return 'other';
		}
	} else {
		return 'other';
	}
}

/**
 * Provides a consistent login status page for all pages that use it. Used as part of Cacti's lib
 * functionality.
 *
 * @param bool $using_guest_account The using guest account.
 *
 * @return void No value is returned.
 */
function draw_login_status($using_guest_account = false) {
	global $config;

	$guest_account = get_guest_account();
	$auth_method   = read_config_option('auth_method');

	if (isset($_SESSION['sess_user_id']) && $_SESSION['sess_user_id'] === $guest_account) {
		api_plugin_hook('nav_login_before');

		print __('Logged in as') . " <span id='user' class='user usermenuup'>" . __('guest') . "</span></div><div><ul class='menuoptions' style='display:none;'>" . ($auth_method != 2 ? "<li><a href='" . $config['url_path'] . "index.php?login=true'>" . __('Login as Regular User') . '</a></li>' : "<li><a href='#'>" . __('Logged in a Guest') . '</a></li>');

		print "<li class='menuHr'><hr class='menu'></li>";
		print "<li id='userCommunity'><a href='https://forums.cacti.net' target='_blank' rel='noopener'>" . __('User Community') . '</a></li>';
		print "<li id='userDocumentation'><a href='https://github.com/Cacti/documentation/blob/develop/README.md' target='_blank' rel='noopener'>" . __('Documentation') . '</a></li>';

		/* Web Basic identities without an account are signed in as the guest account */
		if ($auth_method == 2 && auth_basic_logout_url() != '') {
			print "<li class='menuHr'><hr class='menu'></li>";
			print "<li><a href='" . html_escape($config['url_path'] . 'logout.php?action=logout&__csrf_magic=' . rawurlencode(csrf_get_tokens())) . "'>" . __('Logout') . '</a></li>';
		}

		print '</ul>';

		api_plugin_hook('nav_login_after');
	} elseif (isset($_SESSION['sess_user_id']) && $using_guest_account == false) {
		$user = db_fetch_row_prepared('SELECT username, password_change, realm
			FROM user_auth
			WHERE id = ?',
			array($_SESSION['sess_user_id']));

		api_plugin_hook('nav_login_before');

		print __('Logged in as') . " <span id='user' class='user usermenuup'>" . html_escape($user['username']) .
			"</span></div><div><ul class='menuoptions' style='display:none;'>";

		print "<li><a href='#' class='loggedInAs' style='display:none;'>" . __esc('Logged in as %s', $user['username']) . "</a></li><hr class='menu'>";

		print (is_realm_allowed(20) ? "<li><a href='" . html_escape($config['url_path'] . 'auth_profile.php?action=edit') . "'>" . __('Edit Profile') . '</a></li>':'');
		print ($user['password_change'] == 'on' && $user['realm'] == 0 ? "<li><a href='" . html_escape($config['url_path'] . 'auth_changepassword.php') . "'>" . __('Change Password') . '</a></li>':'');
		print ((is_realm_allowed(20) || ($user['password_change'] == 'on' && $user['realm'] == 0)) ? "<li class='menuHr'><hr class='menu'></li>":'');

		if (is_realm_allowed(28)) {
			print "<li id='userCommunity'><a href='https://forums.cacti.net' target='_blank' rel='noopener'>" . __('User Community') . '</a></li>';
			print "<li id='userDocumentation'><a href='https://github.com/Cacti/documentation/blob/develop/README.md' target='_blank' rel='noopener'>" . __('Documentation') . '</a></li>';
			print "<li class='menuHr'><hr class='menu'></li>";
		}

		if ($auth_method == 2) {
			/* Web Basic Single Logout also ends the identity provider session, so the link carries a request token */
			$logout_url = auth_basic_logout_url() != '' ? $config['url_path'] . 'logout.php?action=logout&__csrf_magic=' . rawurlencode(csrf_get_tokens()) : '';
		} elseif ($auth_method > 0) {
			$logout_url = $config['url_path'] . 'logout.php';
		} else {
			$logout_url = '';
		}

		print ($logout_url != '' ? "<li><a href='" . html_escape($logout_url) . "'>" . __('Logout') . '</a></li>':'');
		print '</ul>';

		api_plugin_hook('nav_login_after');
	}
}

/**
 * Determines the top header navigation text for the current page and displays it to. Used as part
 * of Cacti's lib functionality.
 *
 * @param string $type Either 'url' or 'title'.
 *
 * @return string Either the navigation text or title.
 */
function draw_navigation_text($type = 'url') {
	global $config, $navigation;

	$navigation      = api_plugin_hook_function('draw_navigation_text', $navigation);
	$current_page    = get_current_page();

	if (!isempty_request_var('action')) {
		get_filter_request_var('action', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([-a-zA-Z0-9_\s]+)$/')));
	}

	$current_action = (isset_request_var('action') ? get_request_var('action') : '');

	// find the current page in the big array
	if (isset($navigation[$current_page . ':' . $current_action])) {
		$current_array = $navigation[$current_page . ':' . $current_action];
	} else {
		// If it's not set in the array, then default to a generic title
		$current_array = array(
			'mapping' => 'index.php:',
			'title'   => ucwords(str_replace('_', ' ', basename(get_current_page(), '.php'))),
			'level'   => 0
		);
	}

	// Extract the full breadcrumb path from the current_array
	if (isset($current_array['mapping'])) {
		$current_mappings = explode(',', $current_array['mapping']);
	} else {
		$current_mappings = array();
	}

	$current_nav = "<ul id='breadcrumbs'>";
	$title       = '';
	$nav_count   = 0;

	// resolve all mappings to build the navigation string
	// this process is more simple than you might think
	// we don't care about history as the breadcrumb is
	// always based upon it's parent.
	foreach($current_mappings as $i => $breadcrumb) {
		$url = '';

		if (empty($breadcrumb)) {
			continue;
		}

		if ($i == 0) {
			// Always use the default for level == 0
			$url = $navigation[basename($breadcrumb)]['url'];

			if (basename($url) == 'graph_view.php') {
				continue;
			}
		} elseif (isset($current_array['url']) && $current_array['url'] != '') {
			// Where the user specified a non-blank URL
			$url = $current_array['url'];
		} else {
			// No 'url' was specified, so parse the breadcrumb path and use it
			$parts = explode(':', $breadcrumb);
			$url = $parts[0] . (isset($parts[1]) && $parts[1] != '' ? '?action=' . $parts[1]:'');
		}

		// Construct the list item and anchor from the 'url' if there was one.  There should always
		// be one.
		$current_nav .= "<li><a id='nav_$i' href='" . (empty($url) ? '#':html_escape($url)) . "'>";
		$current_nav .= html_escape(resolve_navigation_variables($navigation[basename($breadcrumb)]['title']));
		$current_nav .= '</a>' . (get_selected_theme() == 'classic' ? ' > ':'') . '</li>';
		$title .= html_escape(resolve_navigation_variables($navigation[basename($breadcrumb)]['title'])) . ' > ';

		$nav_count++;
	}

	// Add a title for the current level
	if ($nav_count) {
		// We've already appended the full path, not the end bit
		if (isset($current_array['title'])) {
			$current_nav .= "<li><a id='nav_$i' href='#'>" . html_escape(resolve_navigation_variables($current_array['title'])) . '</a></li>';
		}
	} else {
		// No breadcrumb was found for the current path, make one up
		$current_array = $navigation[$current_page . ':' . $current_action];
		$url = (isset($current_array['url']) ? $current_array['url']:'');

		if (isset($current_array['title'])) {
			$current_nav  .= "<li><a id='nav_$i' href='" . html_escape($url) . "'>" . html_escape(resolve_navigation_variables($current_array['title'])) . '</a></li>';
		}
	}

	// Handle Special Navigation Cases of Tree's and External Links
	if (isset_request_var('action') || get_nfilter_request_var('action') == 'tree_content') {
		$tree_id = 0;
		$leaf_id = 0;

		if (isset_request_var('node')) {
			$parts = explode('-', get_request_var('node'));

			// Check for tree anchor
			if (strpos(get_request_var('node'), 'tree_anchor') !== false) {
				$tree_id = $parts[1];
				$leaf_id = 0;
			} elseif (strpos(get_request_var('node'), 'tbranch') !== false) {
				// Check for branch
				$leaf_id = $parts[1];
				$tree_id = db_fetch_cell_prepared('SELECT graph_tree_id
					FROM graph_tree_items
					WHERE id = ?',
					array($leaf_id));
			}
		}

		/* a tree that is not published is not named, as the navigation does not list it */
		$published = $tree_id > 0 && db_fetch_cell_prepared("SELECT COUNT(*) FROM graph_tree WHERE id = ? AND enabled = 'on'", array($tree_id));

		if ($leaf_id > 0) {
			$leaf = db_fetch_row_prepared('SELECT host_id, title, graph_tree_id
				FROM graph_tree_items
				WHERE id = ?',
				array($leaf_id));

			/* an item or tree the user may not see is not named */
			if ($published && cacti_sizeof($leaf) && is_tree_item_allowed($leaf_id)) {
				if ($leaf['host_id'] > 0) {
					$leaf_name = db_fetch_cell_prepared('SELECT description
						FROM host
						WHERE id = ?',
						array($leaf['host_id']));
				} else {
					$leaf_name = $leaf['title'];
				}

				$tree_name = db_fetch_cell_prepared('SELECT name
					FROM graph_tree
					WHERE id = ?',
					array($leaf['graph_tree_id']));
			} else {
				$leaf_name = __('Leaf');
				$tree_name = '';
			}

			if (isset_request_var('hgd') && get_nfilter_request_var('hgd') != '') {
				$parts = explode(':', get_nfilter_request_var('hgd'));
				input_validate_input_number($parts[1]);

				if ($parts[0] == 'gt') {
					$leaf_sub = db_fetch_cell_prepared('SELECT name
						FROM graph_templates
						WHERE id = ?',
						array($parts[1]));
				} else {
					if ($parts[1] > 0) {
						$leaf_sub = db_fetch_cell_prepared('SELECT name
							FROM snmp_query
							WHERE id = ?',
							array($parts[1]));
					} else {
						$leaf_sub = __('Non Query Based');
					}
				}
			} else {
				$leaf_sub = '';
			}
		} else {
			$leaf_name = '';
			$leaf_sub  = '';

			if ($published && is_tree_allowed($tree_id)) {
				$tree_name = db_fetch_cell_prepared('SELECT name
					FROM graph_tree
					WHERE id = ?',
					array($tree_id));
			} else {
				$tree_name = '';
			}
		}

		$tree_title = $tree_name . ($leaf_name != '' ? ' (' . trim($leaf_name):'') . ($leaf_sub != '' ? ':' . trim($leaf_sub) . ')':($leaf_name != '' ? ')':''));

		if ($tree_title != '') {
			$current_nav .= "<li><a id='nav_title' href='#'>" . html_escape($tree_title) . '</a></li>';
		}
	} elseif ($current_page == 'link.php' && isset_request_var('id') &&
		cacti_sizeof($externalLinks = db_fetch_row_prepared('SELECT title, style FROM external_links WHERE id = ?', array(get_filter_request_var('id'))))) {
		/* only the External Link page itself is named after its link, the one link.php shows */
		$link_title = $externalLinks['title'];
		$style      = $externalLinks['style'];

		if ($style == 'CONSOLE') {
			$current_nav = "<ul id='breadcrumbs'>
				<li>
					<a id='nav_0' href='" . $config['url_path'] . "index.php'>" . __('Console') . '</a>' . (get_selected_theme() == 'classic' ? ' > ':'') .
				'</li>';

			$current_nav .= "<li><a id='nav_1' href='#'>" . __('Link %s', html_escape($link_title)) . '</a></li>';
		} else {
			$current_nav = "<ul id='breadcrumbs'><li><a id='nav_0'>" . html_escape($link_title) . '</a></li>';
		}

		$tree_title = '';
	} else {
		$tree_title = '';
	}

	// Finally create a navigation title
	if (isset($current_array['title'])) {
		$title .= html_escape(resolve_navigation_variables($current_array['title']) . ' ' . $tree_title);
	}

	/* an External Link page is named after its link */
	if (isset($link_title)) {
		$title .= html_escape($link_title);
	}

	$current_nav .= '</ul>';

	if ($type == 'url') {
		return $current_nav;
	} else {
		return $title;
	}
}

/**
 * Substitute any variables contained in the navigation text. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $text The text to substitute in.
 *
 * @return string The original navigation text with all substitutions made.
 */
function resolve_navigation_variables($text) {
	if (preg_match_all("/\|([a-zA-Z0-9_]+)\|/", $text, $matches)) {
		foreach($matches[1] as $i => $match) {
			switch ($match) {
				case 'current_graph_title':
					$local_graph_id = get_filter_request_var('local_graph_id');

					/* the title of a graph the user may not view is not shown */
					$graphTitle = is_graph_allowed($local_graph_id) ? get_graph_title($local_graph_id) : __('Graph');

					$text = str_replace('|' . $match . '|', $graphTitle, $text);
					break;
			}
		}
	}

	return $text;
}

/**
 * Returns a list of all RRAs referenced by a particular graph. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $local_graph_id (int) the ID of the graph to retrieve a list of RRAs for.
 * @param string $sql_where An additional sql_where clause to add toe the query.
 *
 * @return mixed (array) an array containing the name and id of each RRA found.
 */
function get_associated_rras($local_graph_id, $sql_where = '') {
	return db_fetch_assoc_prepared('SELECT DISTINCT ' . SQL_NO_CACHE . "
		dspr.id, dsp.step, dspr.steps, dspr.rows, dspr.name, dtd.rrd_step, dspr.timespan
		FROM graph_templates_item AS gti
		LEFT JOIN data_template_rrd AS dtr
		ON gti.task_item_id=dtr.id
		LEFT JOIN data_template_data AS dtd
		ON dtr.local_data_id = dtd.local_data_id
		LEFT JOIN data_source_profiles AS dsp
		ON dtd.data_source_profile_id=dsp.id
		LEFT JOIN data_source_profiles_rra AS dspr
		ON dsp.id=dspr.data_source_profile_id
		AND dtd.local_data_id != 0
		WHERE gti.local_graph_id = ?
		$sql_where
		ORDER BY dspr.steps",
		array($local_graph_id)
	);
}

/**
 * Returns the nearest defined timespan. Used for adding a default graph timespan for data source
 * profile rras.
 *
 * @param int $timespan (int) the timespan to fine a default for.
 *
 * @return int (int) the timespan to apply for the data source profile rra value.
 */
function get_nearest_timespan($timespan) {
	global $timespans;

	$last = end($timespans);

	foreach($timespans as $index => $name) {
		if ($timespan > $index) {
			$last = $index;
			continue;
		} elseif ($timespan == $index) {
			return $index;
		} else {
			return $last;
		}
	}

	return $last;
}

/**
 * Returns the full url, including args requested by the browser. Used as part of Cacti's lib
 * functionality.
 *
 * @return string The url requested by the browser.
 */
function get_browser_query_string() {
	if (!empty($_SERVER['REQUEST_URI'])) {
		return sanitize_uri($_SERVER['REQUEST_URI']);
	} else {
		return sanitize_uri(get_current_page() . (empty($_SERVER['QUERY_STRING']) ? '' : '?' . $_SERVER['QUERY_STRING']));
	}
}

/**
 * Returns the path of the script that is running. Used as part of Cacti's lib functionality.
 *
 * The path the server names is kept only when that file is one of the running
 * files, so a symlinked page keeps its own name and a page that a front
 * controller includes is still recognised. Otherwise the outermost running file
 * is returned. Paths that cannot be resolved never count as a match.
 *
 * @param string $named The script path the server names.
 * @param array $running The files that can be the page, outermost last.
 *
 * @return string The path, or an empty string when no file is known to be running.
 */
function resolve_executed_script($named, $running) {
	if ($named !== '' && !str_contains($named, "\0")) {
		$real = realpath($named);

		foreach ($running as $file) {
			if ($named === $file || ($real !== false && $real === realpath($file))) {
				return $named;
			}
		}
	}

	return $running === [] ? '' : $running[array_key_last($running)];
}

/**
 * Returns the files that can be the page of a request, outermost last. Used as part of
 * Cacti's lib functionality.
 *
 * The outermost file on the call stack is the page. A router script for PHP's
 * built-in server is itself outermost, so there the first file it includes
 * counts as well. Other files on the stack only help to build the page.
 *
 * @param array $trace A debug_backtrace() result.
 * @param bool $router Whether a router script may be running.
 *
 * @return array The files, or an empty array outside a page.
 */
function get_page_scripts($trace, $router) {
	$outer = end($trace);

	if (!isset($outer['file'])) {
		return array();
	}

	if ($router) {
		$includes = array('include', 'include_once', 'require', 'require_once');

		for ($i = count($trace) - 2; $i >= 0; $i--) {
			$file = $trace[$i]['file'] ?? $outer['file'];

			if ($file !== $outer['file'] && in_array($trace[$i + 1]['function'], $includes, true)) {
				return array($file, $outer['file']);
			}
		}
	}

	return array($outer['file']);
}

/**
 * Returns the path of the page script that is running. Used as part of Cacti's lib
 * functionality.
 *
 * SCRIPT_FILENAME comes from the web server and PHP does not always run the
 * file it names, so it is checked against the call stack. The included files
 * list is not used for this because it can start with an auto_prepend_file or
 * a router script. On the command line PHP sets SCRIPT_FILENAME itself.
 *
 * @return string The path, or an empty string when it is not known.
 */
function get_executed_script() {
	static $pages = array();

	$named = $_SERVER['SCRIPT_FILENAME'] ?? '';
	$named = is_string($named) ? $named : '';

	if (PHP_SAPI === 'cli') {
		return $named;
	}

	$found = get_page_scripts(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), PHP_SAPI === 'cli-server');

	/* PHP starts shutdown and output callbacks outside the page, so remember it */
	if ($found !== array()) {
		$pages = $found;
	}

	return resolve_executed_script($named, $pages);
}

/**
 * Returns the basename of the current page in a web server friendly way. Used as part of Cacti's
 * lib functionality.
 *
 * @param bool $basename Whether to return only the filename.
 *
 * @return string The basename of the current script file.
 */
function get_current_page($basename = true) {
	/* Name the file that is running: under some path configurations the server
	 * variables name another script. Access decisions depend on this, so a web
	 * request whose script is unknown gets no name at all. */
	if ($basename) {
		$script = get_executed_script();

		if ($script !== '') {
			return basename($script);
		}

		if (PHP_SAPI !== 'cli') {
			cacti_log('ERROR: unable to determine current_page');

			return false;
		}
	}

	if (isset($_SERVER['SCRIPT_NAME']) && $_SERVER['SCRIPT_NAME'] != '') {
		if ($basename) {
			return basename($_SERVER['SCRIPT_NAME']);
		} else {
			return $_SERVER['SCRIPT_NAME'];
		}
	} elseif (isset($_SERVER['SCRIPT_FILENAME']) && $_SERVER['SCRIPT_FILENAME'] != '') {
		if ($basename) {
			return basename($_SERVER['SCRIPT_FILENAME']);
		} else {
			return $_SERVER['SCRIPT_FILENAME'];
		}
	} else {
		cacti_log('ERROR: unable to determine current_page');
	}

	return false;
}

/**
 * Returns the current unique hash for a graph template. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $graph_template_id (int) the ID of the graph template to return a hash for.
 * @param string $sub_type (optional) return the hash for a particular subtype of this type.
 *
 * @return string A 128-bit, hexadecimal hash.
 */
function get_hash_graph_template($graph_template_id, $sub_type = 'graph_template') {
	switch ($sub_type) {
		case 'graph_template':
			$hash = db_fetch_cell_prepared('SELECT hash FROM graph_templates WHERE id = ?', array($graph_template_id));
			break;
		case 'graph_template_item':
			$hash = db_fetch_cell_prepared('SELECT hash FROM graph_templates_item WHERE id = ?', array($graph_template_id));
			break;
		case 'graph_template_input':
			$hash = db_fetch_cell_prepared('SELECT hash FROM graph_template_input WHERE id = ?', array($graph_template_id));
			break;
		default:
			return generate_hash();
			break;
	}

	if (preg_match('/[a-fA-F0-9]{32}/', $hash)) {
		return $hash;
	} else {
		return generate_hash();
	}
}

/**
 * Returns the current unique hash for a data template. Used as part of Cacti's lib functionality.
 *
 * @param int $data_template_id The ID of the data template to return a hash for.
 * @param string $sub_type (optional) return the hash for a particular subtype of this type.
 *
 * @return string A 128-bit, hexadecimal hash.
 */
function get_hash_data_template($data_template_id, $sub_type = 'data_template') {
	switch ($sub_type) {
		case 'data_template':
			$hash = db_fetch_cell_prepared('SELECT hash FROM data_template WHERE id = ?', array($data_template_id));
			break;
		case 'data_template_item':
			$hash = db_fetch_cell_prepared('SELECT hash FROM data_template_rrd WHERE id = ?', array($data_template_id));
			break;
		default:
			return generate_hash();
			break;
	}

	if (preg_match('/[a-fA-F0-9]{32}/', $hash)) {
		return $hash;
	} else {
		return generate_hash();
	}
}

/**
 * Returns the current unique hash for a data input method. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $data_input_id The ID of the data input method to return a hash for.
 * @param string $sub_type (optional) return the hash for a particular subtype of this type.
 *
 * @return string A 128-bit, hexadecimal hash.
 */
function get_hash_data_input($data_input_id, $sub_type = 'data_input_method') {
	switch ($sub_type) {
		case 'data_input_method':
			$hash = db_fetch_cell_prepared('SELECT hash FROM data_input WHERE id = ?', array($data_input_id));
			break;
		case 'data_input_field':
			$hash = db_fetch_cell_prepared('SELECT hash FROM data_input_fields WHERE id = ?', array($data_input_id));
			break;
		default:
			return generate_hash();
			break;
	}

	if (preg_match('/[a-fA-F0-9]{32}/', $hash)) {
		return $hash;
	} else {
		return generate_hash();
	}
}

/**
 * Returns the current unique hash for a cdef. Used as part of Cacti's lib functionality.
 *
 * @param int $cdef_id The ID of the cdef to return a hash for.
 * @param string $sub_type (optional) return the hash for a particular subtype of this type.
 *
 * @return string A 128-bit, hexadecimal hash.
 */
function get_hash_cdef($cdef_id, $sub_type = 'cdef') {
	if (!is_numeric($cdef_id)) {
		return generate_hash();
	}

	switch ($sub_type) {
		case 'cdef':
			$hash = db_fetch_cell_prepared('SELECT hash FROM cdef WHERE id = ?', array($cdef_id));
			break;
		case 'cdef_item':
			$hash = db_fetch_cell_prepared('SELECT hash FROM cdef_items WHERE id = ?', array($cdef_id));
			break;
		default:
			return generate_hash();
			break;
	}

	if (strlen($hash) == 32 && ctype_xdigit($hash)) {
		return $hash;
	} else {
		return generate_hash();
	}
}

/**
 * Returns the current unique hash for a gprint preset. Used as part of Cacti's lib functionality.
 *
 * @param int $gprint_id The ID of the gprint preset to return a hash for.
 *
 * @return string A 128-bit, hexadecimal hash.
 */
function get_hash_gprint($gprint_id) {
	$hash = db_fetch_cell_prepared('SELECT hash FROM graph_templates_gprint WHERE id = ?', array($gprint_id));

	if (strlen($hash) == 32 && ctype_xdigit($hash)) {
		return $hash;
	} else {
		return generate_hash();
	}
}

/**
 * Returns the current unique hash for a vdef. Used as part of Cacti's lib functionality.
 *
 * @param int $vdef_id The ID of the vdef to return a hash for.
 * @param string $sub_type Return the hash for a particular subtype of this type.
 *
 * @return string A 128-bit, hexadecimal hash.
 */
function get_hash_vdef($vdef_id, $sub_type = 'vdef') {
	switch ($sub_type) {
		case 'vdef':
			$hash = db_fetch_cell_prepared('SELECT hash FROM vdef WHERE id = ?', array($vdef_id));
			break;
		case 'vdef_item':
			$hash = db_fetch_cell_prepared('SELECT hash FROM vdef_items WHERE id = ?', array($vdef_id));
			break;
		default:
			return generate_hash();
			break;
	}

	if (strlen($hash) == 32 && ctype_xdigit($hash)) {
		return $hash;
	} else {
		return generate_hash();
	}
}

/**
 * Returns the current unique hash for a vdef. Used as part of Cacti's lib functionality.
 *
 * @param int $data_source_profile_id The ID of the data_source_profile to return a hash for.
 *
 * @return string A 128-bit, hexadecimal hash.
 */
function get_hash_data_source_profile($data_source_profile_id) {
	$hash = db_fetch_cell_prepared('SELECT hash FROM data_source_profiles WHERE id = ?', array($data_source_profile_id));

	if (strlen($hash) == 32 && ctype_xdigit($hash)) {
		return $hash;
	} else {
		return generate_hash();
	}
}

/**
 * Returns the current unique hash for a gprint preset. Used as part of Cacti's lib functionality.
 *
 * @param int $host_template_id The ID of the host template to return a hash for.
 *
 * @return string A 128-bit, hexadecimal hash.
 */
function get_hash_host_template($host_template_id) {
	$hash = db_fetch_cell_prepared('SELECT hash FROM host_template WHERE id = ?', array($host_template_id));

	if (strlen($hash) == 32 && ctype_xdigit($hash)) {
		return $hash;
	} else {
		return generate_hash();
	}
}

/**
 * Returns the current unique hash for a data query. Used as part of Cacti's lib functionality.
 *
 * @param int $data_query_id The ID of the data query to return a hash for.
 * @param string $sub_type Return the hash for a particular subtype of this type.
 *
 * @return string A 128-bit, hexadecimal hash.
 */
function get_hash_data_query($data_query_id, $sub_type = 'data_query') {
	switch ($sub_type) {
		case 'data_query':
			$hash = db_fetch_cell_prepared('SELECT hash FROM snmp_query WHERE id = ?', array($data_query_id));
			break;
		case 'data_query_graph':
			$hash = db_fetch_cell_prepared('SELECT hash FROM snmp_query_graph WHERE id = ?', array($data_query_id));
			break;
		case 'data_query_sv_data_source':
			$hash = db_fetch_cell_prepared('SELECT hash FROM snmp_query_graph_rrd_sv WHERE id = ?', array($data_query_id));
			break;
		case 'data_query_sv_graph':
			$hash = db_fetch_cell_prepared('SELECT hash FROM snmp_query_graph_sv WHERE id = ?', array($data_query_id));
			break;
		default:
			return generate_hash();
			break;
	}

	if (strlen($hash) == 32 && ctype_xdigit($hash)) {
		return $hash;
	} else {
		return generate_hash();
	}
}

/**
 * Returns the item type and cacti version in a hash format. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $type The type of item to represent ('graph_template','data_template',
 *   'data_input_method','cdef','vdef','gprint_preset','data_query','host_template').
 *
 * @return string A 24-bit hexadecimal hash (8-bits for type, 16-bits for version).
 */
function get_hash_version($type) {
	global $hash_type_codes, $cacti_version_codes, $config;

	return $hash_type_codes[$type] . $cacti_version_codes[CACTI_VERSION];
}

/**
 * Generates a new unique hash. Used as part of Cacti's lib functionality.
 *
 * @return string A 128-bit, hexadecimal hash.
 */
function generate_hash() {
	try {
		return bin2hex(random_bytes(16));
	} catch (Exception $e) {
		return md5(session_id() . microtime() . rand(0, 1000));
	}
}

/**
 * Creates a header item for breaking down the debug log. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $type The 'category' or type of debug message.
 * @param string $text Section header.
 * @param bool $allowcopy Allow clipboard copy details.
 *
 * @return void No value is returned.
 */
function debug_log_insert_section_start($type, $text, $allowcopy = false) {
	$copy_prefix = '';
	$copy_dataid = '';
	if ($allowcopy) {
		$uid = generate_hash();
		$copy_prefix   = '<div class=\'cactiTableButton debug\'><span><a class=\'linkCopyDark cactiTableCopy\' id=\'copyToClipboard' . $uid . '\'>' . __esc('Copy') . '</a></span></div>';
		$copy_dataid = ' id=\'clipboardData'.$uid.'\'';
		$copy_headerid = ' id=\'clipboardHeader'.$uid.'\'';
	}

	debug_log_insert($type, '<table class=\'cactiTable debug\'' . $copy_headerid . '><tr class=\'tableHeader\'><td>' . html_escape($text) . $copy_prefix . '</td></tr><tr><td style=\'padding:0px;\'><table style=\'display:none;\'' . $copy_dataid . '><tr><td><div style=\'font-family: monospace;\'>');
}

/**
 * Finalizes the header started with the start function. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $type The 'category' or type of debug message.
 *
 * @return void No value is returned.
 */
function debug_log_insert_section_end($type) {
	debug_log_insert($type, '</div></td></tr></table></td></tr></td></table>');
}

/**
 * Inserts a line of text into the debug log. Used as part of Cacti's lib functionality.
 *
 * @param string $type The 'category' or type of debug message.
 * @param string $text The actual debug message.
 *
 * @return void No value is returned.
 */
function debug_log_insert($type, $text) {
	global $config;

	if ($config['poller_id'] == 1 || isset($_SESSION)) {
		if (!isset($_SESSION['debug_log'][$type])) {
			$_SESSION['debug_log'][$type] = array();
		}

		array_push($_SESSION['debug_log'][$type], $text);
	} else {
		if (!isset($config['debug_log'][$type])) {
			$config['debug_log'][$type] = array();
		}

		array_push($config['debug_log'][$type], $text);
	}
}

/**
 * Clears the debug log for a particular category. Used as part of Cacti's lib functionality.
 *
 * @param string $type The 'category' to clear the debug log for. omitting this argument implies
 *   all categories.
 *
 * @return void No value is returned.
 */
function debug_log_clear($type = '') {
	if ($type == '') {
		kill_session_var('debug_log');
	} else {
		if (isset($_SESSION['debug_log'])) {
			unset($_SESSION['debug_log'][$type]);
		}
	}
}

/**
 * Returns the debug log for a particular category. NOTE: Escaping is done in the insert
 * functions. Used as part of Cacti's lib functionality.
 *
 * @param string $type The 'category' to return the debug log for.
 *
 * @return string The full debug log for a particular category.
 */
function debug_log_return($type) {
	$log_text = '';

	if ($type == 'new_graphs') {
		if (isset($_SESSION['debug_log'][$type])) {
			$log_text .= "<table style='width:100%;'>";

			foreach($_SESSION['debug_log'][$type] as $key => $val) {
				$log_text .= '<tr><td>' . $val . '</td></tr>';
			}

			$log_text .= '</table>';
		}
	} else {
		if (isset($_SESSION['debug_log'][$type])) {
			$log_text .= "<table style='width:100%;'>";

			foreach($_SESSION['debug_log'][$type] as $key => $val) {
				$log_text .= '<tr><td>' . $val . '</td></tr>';

				unset($_SESSION['debug_log'][$type][$key]);
			}

			$log_text .= '</table>';
		}
	}

	return $log_text;
}

/**
 * Cleans up a search string submitted by the user to be passed to the database. NOTE: some of the
 * code for this function came from the phpBB project. Used as part of Cacti's lib functionality.
 *
 * @param string $string The original raw search string.
 *
 * @return string The sanitized search string.
 */
function sanitize_search_string($string) {
	static $drop_char_match = array('(',')','^', '$', '<', '>', '`', '\'', '"', '|', ',', '?', '+', '[', ']', '{', '}', '#', ';', '!', '=', '*');
	static $drop_char_replace = array('','',' ', ' ', ' ', ' ', '', '', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ');

	/* Replace line endings by a space */
	$string = preg_replace('/[\n\r]/is', ' ', $string);

	/* HTML entities like &nbsp; */
	$string = preg_replace('/\b&[a-z]+;\b/', ' ', $string);

	/* Remove URL's */
	$string = preg_replace('/\b[a-z0-9]+:\/\/[a-z0-9\.\-]+(\/[a-z0-9\?\.%_\-\+=&\/]+)?/', ' ', $string);

	/* Filter out strange characters like ^, $, &, change "it's" to "its" */
	for($i = 0; $i < cacti_count($drop_char_match); $i++) {
		$string =  str_replace($drop_char_match[$i], $drop_char_replace[$i], $string);
	}

	return $string;
}

/**
 * Cleans up a URI, e.g. from REQUEST_URI and/or QUERY_STRING in case of XSS attack, expect the
 * result to be broken we do NOT sanitize in a way, that attacks are converted to valid HTML it is
 * ok, when the result is broken but the application stays alive. Percent-encoded characters stay
 * encoded, because decoding them changes the parameters of the uri. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $uri The uri to be sanitized.
 *
 * @return string The sanitized uri.
 */
function sanitize_uri($uri) {
	static $drop_char_match = array(
		'^', '$',
		'<', '>',
		'`', "'",
		'"', '[',
		']', '{',
		'}', ';',
		'!', '\\',
		"\0", "\r",
		"\n"
	);

	static $drop_char_replace = array(
		'', '',
		'', '',
		'', '',
		'', '',
		'', '',
		'', '',
		'', '',
		'', '',
		''
	);

	if (strpos($uri, 'graph_view.php')) {
		if (!strpos($uri, 'action=')) {
			$action = get_nfilter_request_var('action');

			/* Keep the view mode of the current page.  Any other action, such as
			 * 'login' from the login form, is not a view and gives an empty page. */
			if (in_array($action, array('tree', 'tree_content', 'list', 'preview'), true)) {
				$uri .= (strpos($uri, '?') ? '&':'?') . 'action=' . $action;
			}
		}
	}

	return str_replace($drop_char_match, $drop_char_replace, strip_tags($uri));
}

/**
 * Checks to see if a string is urlencoded. Used as part of Cacti's lib functionality.
 *
 * @param string $string The string to be validated.
 *
 * @return boolean True is the string is urlencoded otherwise false.
 */
function is_urlencoded($string) {
	if ($string != urldecode($string)) {
		return true;
	} else {
		return false;
	}
}

/**
 * Checks to see if a string is base64 encoded. Used as part of Cacti's lib functionality.
 *
 * @param string $data The string to be validated.
 *
 * @return boolean True is the string is base64 otherwise false.
 */
function is_base64_encoded($data) {
	// Perform a simple check first
	if (!preg_match('/^[a-zA-Z0-9\/\r\n+]*={0,2}$/', $data)) {
		return false;
	}

	// Now test with the built-in function
	$ndata = base64_decode($data, true);
	if ($ndata === false) {
		return false;
	}

	// Do a re-encode test and compare
	if (base64_encode($ndata) != $data) {
		return false;
	}

	return true;
}

/**
 * Cleans up a CDEF/VDEF string the CDEF/VDEF must have passed all magic string replacements
 * beforehand. Used as part of Cacti's lib functionality.
 *
 * @param string $cdef The CDEF/VDEF to be sanitized.
 *
 * @return string The sanitized CDEF/VDEF.
 */
function sanitize_cdef($cdef) {
	static $drop_char_match =   array('^', '$', '<', '>', '`', '\'', '"', '|', '[', ']', '{', '}', ';', '!');
	static $drop_char_replace = array( '', '',  '',  '',  '',  '',   '',  '',  '',  '',  '',  '',  '',  '');

	return str_replace($drop_char_match, $drop_char_replace, $cdef);
}

/**
 * Validates that a user-supplied filename resolves to a path within a given base directory to
 * guard against directory traversal and injection. Used as part of Cacti's lib functionality.
 *
 * @param string $filename The user-supplied filename.
 * @param string $base_dir The base directory the file must reside in.
 *
 * @return mixed The validated real path, or false if invalid.
 */
function validate_path_within($filename, $base_dir) {
	$filename = basename($filename);

	if ($filename === '' || $filename === '.' || $filename === '..') {
		return false;
	}

	$base_real = realpath($base_dir);

	if ($base_real === false) {
		return false;
	}

	return $base_real . '/' . $filename;
}

/**
 * Validate that a relative path resolves within a base directory. Allows subdirectory paths but
 * rejects '..' traversal components. Used as part of Cacti's lib functionality.
 *
 * @param string $path The user-supplied relative path.
 * @param string $base_dir The base directory the path must stay within.
 *
 * @return mixed The validated real path, or false if invalid.
 */
function validate_relative_path_within($path, $base_dir) {
	if (!is_string($path) || $path === '' || strpos($path, "\0") !== false) {
		return false;
	}

	$normalized = str_replace('\\', '/', $path);

	if ($normalized === '' || $normalized[0] === '/' || preg_match('/^[a-zA-Z]:\//', $normalized)) {
		return false;
	}

	$parts = array();

	foreach (explode('/', $normalized) as $part) {
		if ($part === '' || $part === '.' || $part === '..') {
			return false;
		}

		$parts[] = $part;
	}

	$base_real = realpath($base_dir);

	if ($base_real === false) {
		return false;
	}

	$candidate = $base_real . '/' . implode('/', $parts);

	/* Block symlink pivots under writable base paths. */
	$walk = $base_real;
	foreach ($parts as $part) {
		$walk .= '/' . $part;

		if (is_link($walk)) {
			return false;
		}
	}

	if (file_exists($candidate)) {
		$resolved = realpath($candidate);

		if ($resolved === false || !cacti_path_is_within($resolved, $base_real)) {
			return false;
		}
	} else {
		$parent = realpath(dirname($candidate));

		if ($parent === false || !cacti_path_is_within($parent, $base_real)) {
			return false;
		}
	}

	return $candidate;
}

/**
 * Verifies all selected items are numeric to guard against injection. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $items An array of serialized items from a post.
 *
 * @return array The sanitized selected items array.
 */
function sanitize_unserialize_selected_items($items) {
	if ($items != '') {
		$unstripped = stripslashes($items);

		// validate that sanitized string is correctly formatted
		if (preg_match('/^a:[0-9]+:{/', $unstripped) && !preg_match('/(^|;|{|})O:\+?[0-9]+:"/', $unstripped)) {
			/* a damaged or forged encoding is refused below, without a PHP warning */
			$items = @unserialize($unstripped, array('allowed_classes' => false));

			/* Bulk-action forms submit a list. Reject encodings that do not
			 * round-trip exactly, including bytes after the array. */
			if (is_array($items) && array_is_list($items) && serialize($items) === $unstripped) {
				foreach ($items as $item) {
					if (is_array($item)) {
						return false;
					} elseif (!is_numeric($item) && ($item != '')) {
						return false;
					}
				}
			} else {
				return false;
			}
		} else {
			return false;
		}
	} else {
		return false;
	}

	return $items;
}

/**
 * Handles the cacti escapeshellcmd. Used as part of Cacti's lib functionality.
 *
 * @param string $string The string.
 *
 * @return string The resulting string.
 */
function cacti_escapeshellcmd($string) {
	global $config;

	if ($string == '') {
		return $string;
	}

	if ($config['cacti_server_os'] == 'unix') {
		return escapeshellcmd($string);
	} else {
		$replacements = '#&;`|*?<>^()[]{}$\\';

		for ($i=0; $i < strlen($replacements); $i++) {
			$string = str_replace($replacements[$i], ' ', $string);
		}

		return $string;
	}
}

/**
 * Parses a single CLI argument of the form 'name' or 'name=value' into a
 * two element [name, value] pair. When no '=' is present the value is
 * returned as an empty string. Shared by Cacti's CLI and poller entry-point
 * scripts so the standard argument-parsing preamble is not duplicated across
 * them.
 *
 * @param string $parameter The raw CLI argument, e.g. '--type=boost' or '--force'.
 *
 * @return array A two element array of [name, value].
 */
function cacti_cli_parse_argument($parameter) {
	if (strpos($parameter, '=')) {
		return explode('=', $parameter, 2);
	}

	return array($parameter, '');
}

/**
 * Mimics escapeshellarg, even for windows. Used as part of Cacti's lib functionality.
 *
 * @param string $string The string to be escaped.
 * @param bool $quote True: do NOT remove quotes from result; false: do remove quotes.
 *
 * @return string The escaped [quoted|unquoted] string.
 */
function cacti_escapeshellarg($string, $quote = true) {
	global $config;

	if ($string == '') {
		return $string;
	}

	/* remove any carriage returns or line feeds from the argument */
	$string = str_replace(array("\n", "\r"), array('', ''), $string);

	/*
	 * we must use an apostrophe to escape community names under Unix in case the user uses
	 * characters that the shell might interpret. the ucd-snmp binaries on Windows flip out when
	 * you do this, but are perfectly happy with a quotation mark.
	 */
	if ($config['cacti_server_os'] == 'unix') {
		/* escapeshellarg() writes an apostrophe as '\'', which RRDtool's own
		 * command parser (rrdtool -) does not read: it has no backslash escape,
		 * so the next apostrophe ends the argument early.  '"'"' closes the
		 * quote, adds a double-quoted apostrophe and reopens it.  A POSIX shell
		 * and RRDtool both join those pieces into the same single argument.
		 * escapeshellarg() still runs first for its rejection of NUL bytes. */
		escapeshellarg($string);

		$string = "'" . str_replace("'", "'\"'\"'", $string) . "'";

		if ($quote) {
			return $string;
		} else {
			# remove first and last char
			return substr($string, 1, (strlen($string)-2));
		}
	} else {
		/**
		 * escapeshellarg takes care of different quotation for both linux and windows,
		 * but unfortunately, it blanks out percent signs
		 * we want to keep them, e.g. for GPRINT format strings
		 * so we need to create our own escapeshellarg
		 * on windows, command injection requires to close any open quotation first
		 * so we have to escape any quotation here
		 */
		/* cmd.exe toggles quoting on every double quote, with or without a
		 * preceding backslash, so embedded quotes are removed before the
		 * argument is wrapped. */
		if (substr_count($string, CACTI_ESCAPE_CHARACTER)) {
			$string = str_replace(CACTI_ESCAPE_CHARACTER, '', $string);
		}

		/* ... before we add our own quotation */
		if ($quote) {
			/* A trailing backslash must not escape the closing quote in the
			 * child's Windows argument parser. */
			$trailing = strlen($string) - strlen(rtrim($string, '\\'));
			$string  .= str_repeat('\\', $trailing);

			return CACTI_ESCAPE_CHARACTER . $string . CACTI_ESCAPE_CHARACTER;
		} else {
			return $string;
		}
	}
}

/**
 * Escape an argument that will reach cmd.exe on Windows. On Windows, exec()/shell_exec()/popen()
 * route through cmd.exe, which ignores the \" escape and toggles quote-state on every ", so
 * cacti_escapeshellarg() alone cannot stop the command operators & | ^ < > ( ). Device- and
 * request-supplied values that reach a Windows shell (SNMP fields, hostnames, data-input values)
 * never legitimately contain these, so strip them before quoting. On Unix this is exactly
 * cacti_escapeshellarg(). GHSA-rjvj-r52f-8v5q. Used as part of Cacti's lib functionality.
 *
 * @param string $string The value to place in a Windows command line.
 * @param bool $quote Whether to wrap the result in quotes.
 * @param bool $strip_env The strip ENV.
 *
 * @return string The escaped value.
 */
function cacti_escapeshellarg_cmd($string, $quote = true, $strip_env = false) {
	global $config;

	if ($config['cacti_server_os'] == 'win32') {
		$string = str_replace(array('"', '&', '|', '^', '<', '>', '(', ')'), '', $string);

		/* cmd.exe expands %VAR% even inside quotes. Only values that never
		 * legitimately contain a percent (a hostname or IP) may strip it; SNMP
		 * community and credential values can contain %, so callers opt in. */
		if ($strip_env) {
			$string = str_replace('%', '', $string);
		}
	}

	return cacti_escapeshellarg($string, $quote);
}

/**
 * Set a page refresh in Cacti through a callback. Used as part of Cacti's lib functionality.
 *
 * @param array $refresh An array containing the page, seconds, and logout.
 *
 * @return void Nill.
 */
function set_page_refresh($refresh) {
	if (isset($refresh['seconds'])) {
		$_SESSION['refresh']['seconds'] = $refresh['seconds'];
	}

	if (read_config_option('auth_cache_enabled') == 'on' && isset($_SESSION['cacti_remembers']) && $_SESSION['cacti_remembers'] == true) {
		$_SESSION['refresh']['logout'] = 'false';
	} elseif (isset($refresh['logout'])) {
		if ($refresh['logout'] == 'true' || $refresh['logout'] === true) {
			$_SESSION['refresh']['logout'] = 'true';
		} else {
			$_SESSION['refresh']['logout'] = 'false';
		}
	} else {
		$_SESSION['refresh']['logout'] = 'true';
	}

	if (isset($refresh['page'])) {
		$_SESSION['refresh']['page'] = $refresh['page'];
	}
}

/**
 * Handles the bottom footer. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function bottom_footer() {
	global $config, $no_session_write;

	include_once($config['base_path'] . '/include/global_session.php');

	if (!isset_request_var('header') || get_nfilter_request_var('header') == 'true') {
		include_once($config['base_path'] . '/include/bottom_footer.php');
	}

	/* we use this session var to store field values for when a save fails,
 	   this way we can restore the field's previous values. we reset it here, because
	   they only need to be stored for a single page
	*/
	kill_session_var('sess_field_values');

	/* make sure the debug log doesn't get too big */
	debug_log_clear();

	/* close the session */
	if (array_search(get_current_page(), $no_session_write) === false) {
		cacti_session_close();
	}

	/* close the database connection */
	db_close();
}

/**
 * Handles the top header. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function top_header() {
	global $config;

	if (!isset_request_var('header') || get_nfilter_request_var('header') == 'true') {
		include_once($config['base_path'] . '/include/top_header.php');
	}
}

/**
 * Handles the top graph header. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function top_graph_header() {
	global $config;
	if (!isset_request_var('header') || get_nfilter_request_var('header') == 'true') {
		include_once($config['base_path'] . '/include/top_graph_header.php');
	}
}

/**
 * Handles the general header. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function general_header() {
	global $config;
	if (!isset_request_var('header') || get_nfilter_request_var('header') == 'true') {
		include_once($config['base_path'] . '/include/top_general_header.php');
	}
}

/**
 * Handles the appendheadersuppression. Used as part of Cacti's lib functionality.
 *
 * @param mixed $url The URL.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function appendHeaderSuppression($url) {
	if (strpos($url, 'header=false') === false) {
		return $url . (strpos($url, '?') ? '&':'?') . 'header=false';
	}

	return $url;
}

/**
 * Handles the admin email. Used as part of Cacti's lib functionality.
 *
 * @param string $subject The subject.
 * @param string $message The message.
 *
 * The admin_alert hook receives the original subject/message and a versioned
 * event envelope. A plugin may return status accepted or already_accepted to
 * own delivery. Missing handlers, other results and exceptions use email.
 * Plugins own their delivery settings; core does not select a provider.
 *
 * @return void
 */
function admin_email($subject, $message) {
	global $config;
	static $dispatching = false;

	if (read_config_option('notify_admin') != 'on') {
		cacti_log('WARNING: Primary Admin account notifications disabled!  Unable to send administrative Email.', false, 'SYSTEM');
		return;
	}

	if (!$dispatching) {
		$dispatching = true;

		try {
			if (is_string($subject) && strlen($subject) <= 512
				&& is_string($message) && strlen($message) <= 16384
				&& (int) ($config['poller_id'] ?? 1) > 0) {
				$alert = array(
					'contract_version' => 1,
					'status'           => 'unhandled',
					'event_id'         => bin2hex(random_bytes(16)),
					'occurred_at'      => gmdate('Y-m-d\TH:i:s\Z'),
					'collector_id'     => (int) ($config['poller_id'] ?? 1),
					'subject'          => $subject,
					'message'          => $message,
				);
				$result = api_plugin_hook_function('admin_alert', $alert);

				if (is_array($result) && in_array($result['status'] ?? null, array('accepted', 'already_accepted'), true)) {
					return;
				}
			}
		} catch (Throwable $error) {
			// Keep email fallback available without logging another administrative alert.
		} finally {
			$dispatching = false;
		}
	}

	if (read_config_option('admin_user') > 0) {
		if (read_config_option('notify_admin') == 'on') {
			$admin_details = db_fetch_row_prepared('SELECT full_name, email_address
				FROM user_auth
				WHERE id = ?',
				array(read_config_option('admin_user')));

			if (cacti_sizeof($admin_details)) {
				$email = read_config_option('settings_from_email');
				$name  = read_config_option('settings_from_name');

				if ($name != '') {
					$from = "$name <$email>";
				} else {
					$from = $email;
				}

				if ($admin_details['email_address'] != '') {
					if ($admin_details['full_name'] != '') {
						$to = '"' . $admin_details['full_name'] . '" <' . $admin_details['email_address'] . '>';
					} else {
						$to = $admin_details['email_address'];
					}

					send_mail($to, $from, $subject, $message, '', '', true);
				} else {
					cacti_log('WARNING: Primary Admin account does not have an email address!  Unable to send administrative Email.', false, 'SYSTEM');
				}
			} else {
				cacti_log('WARNING: Primary Admin account set to an invalid user!  Unable to send administrative Email.', false, 'SYSTEM');
			}
		} else {
			cacti_log('WARNING: Primary Admin account notifications disabled!  Unable to send administrative Email.', false, 'SYSTEM');
		}
	} else {
		cacti_log('WARNING: Primary Admin account not set!  Unable to send administrative Email.', false, 'SYSTEM');
	}
}

/**
 * Handles the send mail. Used as part of Cacti's lib functionality.
 *
 * @param mixed $to The to.
 * @param mixed $from The from.
 * @param string $subject The subject.
 * @param string $body The body.
 * @param mixed $attachments The attachments.
 * @param mixed $headers The headers.
 * @param bool $html The HTML.
 *
 * @return string The resulting string.
 */
function send_mail($to, $from, $subject, $body, $attachments = '', $headers = '', $html = false) {
	if (!is_array($from)) {
		$name = '';

		if (empty($from)) {
			$email = read_config_option('settings_from_email');
			$name  = read_config_option('settings_from_name');

			if ($name != '') {
				$from = "$name <$email>";
			} else {
				$from = $email;
			}
		}

		if ($from != '' && strpos($from, '<') === false) {
			if ($name == '') {
				$full_name = db_fetch_cell_prepared('SELECT full_name
					FROM user_auth
					WHERE email_address = ?',
					array($from));

				if ($full_name != '') {
					$name = $full_name;

					$from = "$name <$from>";
				}
			}
		}

		if ($from != '') {
			return mailer($from, $to, '', '', '', $subject, $body, '', $attachments, $headers, $html);
		} else {
			return 'ERROR: From Email Address Not Set';
		}
	} else {
		return mailer($from, $to, '', '', '', $subject, $body, '', $attachments, $headers, $html);
	}
}

/**
 * Function to send mails to users. Used as part of Cacti's lib functionality.
 *
 * @param array|string $from Single contact (see below).
 * @param array|string $to Single or multiple contacts (see below).
 * @param null|array|string $cc None, single or multiple contacts (see below).
 * @param null|array|string $bcc None, single or multiple contacts (see below).
 * @param null|array|string $replyto None, single or multiple contacts (see below) note that this
 *   value is used when hitting reply (overriding the default of using from).
 * @param null|string $subject The email subject.
 * @param null|string $body The email body, in HTML format. If content_text is not set, the
 *   function will attempt to extract from the HTML format.
 * @param null|string $body_text The email body in TEXT format. If set, it will override the
 *   stripping tags method.
 * @param null|array|string $attachments The emails attachments as an array.
 * @param null|array $headers An array of name value pairs representing custom headers.
 * @param boolean $html If set to true, html is the default, otherwise text format will be used
 *   For contact parameters, they can accept arrays containing zero or more values in the forms of:
 *   1. A comma delimited string: 'email@email.com,email2@email.com,email3@email.com' Emails can
 *   also be as follows: "Your Name" <myemail@mydomain.com>, ... 2. An array of Emails and Names:
 *   array( 'email1@email.com' => 'My email', 'email2@email.com' => 'Your email', 'email3@email.com'
 *   => 'Whose email' ); 3. An array of arrays with keys of 'email' and 'name': array( array(
 *   'email' => 'email1@email.com', 'name' => 'My email' ), array( 'email' => 'email2@email.com',
 *   'name' => 'Your email' ), array( 'email' => 'email3@email.com', 'name' => 'Whose email' ) );
 *   The $from field will only use the first contact specified. If no contact is provided for
 *   $replyto then $from is used for that too. If $from is empty, it will default to cacti@<server>
 *   or if no server name can be found, it will use cacti@cacti.net. The $attachments parameter may
 *   either be a single string, or a list of attachments either as strings or an array. The array
 *   can have the following keys: filename : name of the file to attach (display name for graphs)
 *   display : displayed name of the attachment mime_type : MIME type to be set against the
 *   attachment. If blank or missing mailer will attempt to auto detect attachment : String
 *   containing attachment for image-based attachments (<GRAPH> or <GRAPH:#> activates graph mode
 *   and requires $body parameter is HTML containing one of those values) inline : Whether to attach
 *   'inline' (default for graph mode) or as 'attachment' (default for all others) encoding :
 *   Encoding type, normally base64.
 *
 * @return string String.
 */
function mailer($from, $to, $cc, $bcc, $replyto, $subject, $body, $body_text = '', $attachments = '', $headers = '', $html = true) {
	global $config, $cacti_locale, $mail_methods;

	require_once($config['include_path'] . '/vendor/phpmailer/src/Exception.php');
	require_once($config['include_path'] . '/vendor/phpmailer/src/PHPMailer.php');
	require_once($config['include_path'] . '/vendor/phpmailer/src/SMTP.php');

	$start_time = microtime(true);

	// Create the PHPMailer instance
	$mail = new PHPMailer\PHPMailer\PHPMailer;

	// Set a reasonable timeout of 5 seconds
	$timeout = read_config_option('settings_smtp_timeout');
	if (empty($timeout) || $timeout < 0 || $timeout > 300) {
		$mail->Timeout = 5;
	} else {
		$mail->Timeout = $timeout;
	}

	// Support SMTPUTF8
	$mail::$validator = 'eai';

	// Setup i18n
	$langparts = explode('-', $cacti_locale);
	if (file_exists($config['include_path'] . '/vendor/phpmailer/language/phpmailer.lang-' . $langparts[0] . '.php')) {
		$mail->setLanguage($langparts[0], $config['include_path'] . '/vendor/phpmailer/language/');
	}

	// Determine the Email send method
	$how = read_config_option('settings_how');
	if ($how < 0 || $how > 2) {
		$how = 0;
	}

	if ($how == 0) {
		$mail->isMail();
	} elseif ($how == 1) {
		$mail->Sendmail = read_config_option('settings_sendmail_path');
		$mail->isSendmail();
	} elseif ($how == 2) {
		$mail->isSMTP();
		$mail->Host = read_config_option('settings_smtp_host');
		$mail->Port = read_config_option('settings_smtp_port');

		if (read_config_option('settings_smtp_username') != '') {
			$mail->SMTPAuth = true;
			$mail->Username = read_config_option('settings_smtp_username');

			if (read_config_option('settings_smtp_password') != '') {
				$mail->Password = read_config_option('settings_smtp_password');
			}
		} else {
			$mail->SMTPAuth = false;
		}

		$secure = read_config_option('settings_smtp_secure');
		if (!empty($secure) && $secure != 'none') {
			if ($secure == 'tls') {
				$mail->SMTPSecure = $mail::ENCRYPTION_STARTTLS;
			} else {
				$mail->SMTPSecure = $mail::ENCRYPTION_SMTPS;
			}

			if (substr_count($mail->Host, ':') == 0) {
				$mail->Host = $secure . '://' . $mail->Host;
			}
		} else {
			$mail->SMTPAutoTLS = false;
			$mail->SMTPSecure = false;
		}
	}

	/* perform data substitution */
	if (strpos($subject, '|date_time|') !== false) {
		$date = read_config_option('date');
		if (!empty($date)) {
			$time = strtotime($date);
		} else {
			$time = time();
		}

		$subject = str_replace('|date_time|', date(CACTI_DATE_TIME_FORMAT, $time), $subject);
	}

	/*
	 * Set the from details using the variable passed in
	 * - if name is blank, use setting's name
	 * - if email is blank, use setting's email, otherwise default to
	 *   cacti@<server> or cacti@cacti.net if no known server name
	 */
	$from = parse_email_details($from, 1);

	// from name was empty, use value in settings
	if (empty($from['name'])) {
		$from['name'] = read_config_option('settings_from_name');
	}

	// from email was empty, use email in settings
	if (empty($from['email'])) {
		$from['email'] = read_config_option('settings_from_email');
	}

	if (empty($from['email'])) {
		if (isset($_SERVER['HOSTNAME'])) {
			$from['email'] = 'Cacti@' . $_SERVER['HOSTNAME'];
		} else {
			$from['email'] = 'Cacti@cacti.net';
		}
	}

	// Ensure name is never null — PHPMailer passes it to preg_replace()
	// which is deprecated for null in PHP 8.x.
	if (empty($from['name'])) {
		$from['name'] = 'Cacti';
	}

	$result = null;

	$fromText  = add_email_details(array($from), $result, array($mail, 'setFrom'));

	if ($result == false) {
		return record_mailer_error($fromText, $mail->ErrorInfo);
	}

	// Convert $to variable to proper array structure
	$to        = parse_email_details($to);
	$toText    = add_email_details($to, $result, array($mail, 'addAddress'));

	if ($result == false) {
		return record_mailer_error($toText, $mail->ErrorInfo);
	}

	$cc        = parse_email_details($cc);
	$ccText    = add_email_details($cc, $result, array($mail, 'addCC'));

	if ($result == false) {
		return record_mailer_error($ccText, $mail->ErrorInfo);
	}

	$bcc       = parse_email_details($bcc);
	$bccText   = add_email_details($bcc, $result, array($mail, 'addBCC'));

	if ($result == false) {
		return record_mailer_error($bccText, $mail->ErrorInfo);
	}

	// This is a failsafe, should never happen now
	if (!(cacti_sizeof($to) || cacti_sizeof($cc) || cacti_sizeof($bcc))) {
		cacti_log('ERROR: No recipient address set!!', false, 'MAILER');
		cacti_debug_backtrace('MAILER ERROR');

		return __('Mailer Error: No recipient address set!!<br>If using the <i>Test Mail</i> link, please set the <b>Alert e-mail</b> setting.');
	}

	$replyto   = parse_email_details($replyto);
	$replyText = add_email_details($replyto, $result, array($mail, 'addReplyTo'));

	if ($result == false) {
		return record_mailer_error($replyText, $mail->ErrorInfo);
	}

	$body = str_replace('<SUBJECT>', $subject,   $body);
	$body = str_replace('<TO>',      $toText,    $body);
	$body = str_replace('<CC>',      $ccText,    $body);
	$body = str_replace('<FROM>',    $fromText,  $body);
	$body = str_replace('<REPLYTO>', $replyText, $body);

	$body_text = str_replace('<SUBJECT>', $subject,   $body_text);
	$body_text = str_replace('<TO>',      $toText,    $body_text);
	$body_text = str_replace('<CC>',      $ccText,    $body_text);
	$body_text = str_replace('<FROM>',    $fromText,  $body_text);
	$body_text = str_replace('<REPLYTO>', $replyText, $body_text);

	// Set the subject
	$mail->Subject = $subject;

	// Support i18n
	$mail->CharSet = 'UTF-8';
	$mail->Encoding = 'base64';

	// Set the wordwrap limits
	$wordwrap = read_config_option('settings_wordwrap');
	if ($wordwrap == '') {
		$wordwrap = 76;
	} elseif ($wordwrap > 9999) {
		$wordwrap = 9999;
	} elseif ($wordwrap < 0) {
		$wordwrap = 76;
	}

	$mail->WordWrap = $wordwrap;
	$mail->setWordWrap();

	if (!$html) {
		$mail->ContentType = 'text/plain';
	} else {
		$mail->ContentType = 'text/html';
	}

	$i = 0;

	// Handle Graph Attachments
	if (!empty($attachments) && !is_array($attachments)) {
		$attachments = array('attachment' => $attachments);
	}

	if (is_array($attachments) && cacti_sizeof($attachments)) {
		$graph_mode = (substr_count($body, '<GRAPH>') > 0);
		$graph_ids = (substr_count($body, '<GRAPH:') > 0);

		$default_opts = array(
			// MIME type to be set against the attachment
			'mime_type'  => '',
			// Display name of the attachment
			'filename'    => '',
			// String containing attachment for image-based attachments
			'attachment' => '',
			// Whether to attach inline or as attachment
			'inline'     => ($graph_mode || $graph_ids) ? 'inline' : 'attachment',
			// Encoding type, normally base64
			'encoding'   => 'base64',
		);

		foreach($attachments as $attachment) {
			if (!is_array($attachment)) {
				$attachment = array('attachment' => $attachment);
			}

			foreach ($default_opts as $opt_name => $opt_default) {
				if (!array_key_exists($opt_name, $attachment)) {
					$attachment[$opt_name] = $opt_default;
				}
			}

			if (!empty($attachment['attachment'])) {
				/* get content id and create attachment */
				$cid = getmypid() . '_' . $i . '@' . 'localhost';

				/* the attachment is either a path or the data itself, such as a
				 * rendered graph.  Data containing a NUL byte cannot be a path, and
				 * PHP 8.6 file functions throw a ValueError when given one. */
				$may_be_path = strpos($attachment['attachment'], "\0") === false;

				if (empty($attachment['filename']) && $may_be_path && file_exists($attachment['attachment'])) {
					$attachment['filename'] = $attachment['attachment'];
				}

				/* attempt to attach */
				if (!($graph_mode || $graph_ids)) {
					if ($may_be_path && @file_exists($attachment['attachment'])) {
						$result = $mail->addAttachment($attachment['attachment'], $attachment['filename'], $attachment['encoding'], $attachment['mime_type'], $attachment['inline']);
					} else {
						$result = $mail->addStringAttachment($attachment['attachment'], $attachment['filename'], 'base64', $attachment['mime_type'], $attachment['inline']);
					}
				} else {
					if ($may_be_path && @file_exists($attachment['attachment'])) {
						$result = $mail->addEmbeddedImage($attachment['attachment'], $cid, $attachment['filename'], $attachment['encoding'], $attachment['mime_type'], $attachment['inline']);
					} else {
						$result = $mail->addStringEmbeddedImage($attachment['attachment'], $cid, $attachment['filename'], 'base64', $attachment['mime_type'], $attachment['inline']);
					}
				}

				if ($result == false) {
					cacti_log('ERROR: ' . $mail->ErrorInfo, false, 'MAILER');
					return $mail->ErrorInfo;
				}

				$i++;
				if ($graph_mode) {
					$body = str_replace('<GRAPH>', "<br><br><img src='cid:$cid'>", $body);
				} elseif ($graph_ids) {
					/* handle the body text */
					switch ($attachment['inline']) {
						case 'inline':
							$body = str_replace('<GRAPH:' . $attachment['local_graph_id'] . ':' . $attachment['timespan'] . '>', "<img src='cid:$cid' >", $body);
							break;
						case 'attachment':
							$body = str_replace('<GRAPH:' . $attachment['local_graph_id'] . ':' . $attachment['timespan'] . '>', '', $body);
							break;
					}
				}
			}
		}
	}

	/* process custom headers */
	if (is_array($headers) && cacti_sizeof($headers)) {
		foreach($headers as $name => $value) {
			$mail->addCustomHeader($name, $value);
		}
	}

	// Set both html and non-html bodies
	$brs = array('<br>', '<br />', '</br>');
	if ($html) {
		$body  = $body . '<br>';
	}

	if ($body_text == '') {
		$body_text = strip_tags(str_ireplace($brs, "\n", $body));
	}

	$mail->isHTML($html);
	$mail->Body = ($html ? $body : $body_text);
	if ($html && $body_text != '') {
		$mail->AltBody = $body_text;
	}

	$result   = $mail->send();
	$error    = $mail->ErrorInfo; //$result ? '' : $mail->ErrorInfo;
	$method   = $mail_methods[intval(read_config_option('settings_how'))];
	$rtype    = $result ? 'INFO' : 'WARNING';
	$rmsg     = $result ? 'successfully sent' : 'failed';
	$end_time = microtime(true);

	if ($error != '') {
		$message = sprintf("%s: Mail %s via %s from '%s', to '%s', cc '%s', bcc '%s', and took %2.2f seconds, Subject '%s'%s",
			$rtype, $rmsg, $method, $fromText, $toText, $ccText, $bccText, ($end_time - $start_time), $subject,
			", Error: $error");
	} else {
		$message = sprintf("%s: Mail %s via %s from '%s', to '%s', cc '%s', bcc '%s', and took %2.2f seconds, Subject '%s'",
			$rtype, $rmsg, $method, $fromText, $toText, $ccText, $bccText, ($end_time - $start_time), $subject);
	}

	cacti_log($message, false, 'MAILER');

	if ($result == false) {
		$backtrace = cacti_debug_backtrace($rtype);

		if ($backtrace != '') {
			cacti_log($backtrace, false, 'MAILER');
		}
	}

	return $error;
}

/**
 * Handles the record mailer error. Used as part of Cacti's lib functionality.
 *
 * @param string $retError The reterror.
 * @param string $mailError The mailerror.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function record_mailer_error($retError, $mailError) {
	$errorInfo = empty($retError) ? $mailError : $retError;
	cacti_log('ERROR: ' . $errorInfo, false, 'CMDPHP MAILER');
	cacti_debug_backtrace('MAILER ERROR');
	return $errorInfo;
}

/**
 * Handles the add email details. Used as part of Cacti's lib functionality.
 *
 * @param array $emails The emails.
 * @param mixed &$result The result.
 * @param callable $addFunc The addfunc.
 *
 * @return string The resulting string.
 */
function add_email_details($emails, &$result, callable $addFunc) {
	$arrText = array();

	foreach ($emails as $e) {
		if (!empty($e['email'])) {
			//if (is_callable($addFunc)) {
			if (!empty($addFunc)) {
				$result = $addFunc($e['email'], (string) $e['name']);
				if (!$result) {
					return '';
				}
			}

			$arrText[] = create_emailtext($e);
		} elseif (!empty($e['name'])) {
			$result = false;
			return 'Bad email format, name but no address: ' . $e['name'];
		}
	}

	$text = implode(',', $arrText);

	return $text;
}

/**
 * Parses the email details. Used as part of Cacti's lib functionality.
 *
 * @param mixed $emails The emails.
 * @param int $max_records The max records.
 * @param array $details The details.
 *
 * @return array An array of results.
 */
function parse_email_details($emails, $max_records = 0, $details = array()) {
	if (!is_array($emails)) {
		$emails = array($emails);
	}

	$update = array();

	foreach ($emails as $check_email) {
		if (!empty($check_email)) {
			if (!is_array($check_email)) {
				$emails = explode(',', $check_email);

				foreach($emails as $email) {
					$email_array = split_emaildetail($email);

					$details[$email_array['email']] = $email_array;
				}
			} else {
				// Case indexed array of Emails
				$has_name  = array_key_exists('name', $check_email);
				$has_email = array_key_exists('email', $check_email);

				if ($has_name || $has_email) {
					$name  = $has_name  ? $check_email['name']  : '';
					$email = $has_email ? $check_email['email'] : '';
				} else {
					$name  = array_key_exists(1, $check_email) ? $check_email[1] : '';
					$email = array_key_exists(0, $check_email) ? $check_email[0] : '';
				}

				$details[mb_strtolower($email)] = array('name' => $name, 'email' => mb_strtolower($email));
			}
		}
	}

	if ($max_records == 1) {
		$detail  = reset($details);
		$results = is_array($detail) ? $detail : array();
	} elseif ($max_records != 0 && $max_records < count($details)) {
		$results = array();

		foreach ($details as $d) {
			$results[] = $d;
			$max_records--;
			if ($max_records == 0) {
				break;
			}
		}
	} else {
		$results = $details;
	}

	return $results;
}

/**
 * Returns the filter keys settings.php checks a setting's value with before it saves it,
 * for example settings_filter(FILTER_VALIDATE_INT, array('min_range' => 1)).
 *
 * @param int $filter The filter_var() filter.
 * @param mixed $options The filter options, or the callback of FILTER_CALLBACK.
 *
 * @return array The 'filter' and 'options' keys of the setting.
 */
function settings_filter($filter, $options = array()) {
	return array('filter' => $filter, 'options' => array('options' => $options));
}

/**
 * Checks a comma separated list of Email addresses the way the mailer reads it:
 * each entry is an address, an address written as 'Name <address>', or a bare
 * local mailbox name for Sendmail.  Used as the filter of the Email settings.
 *
 * @param string $value The list to check.
 *
 * @return string|false The list when every entry is valid, otherwise false.
 */
function validate_email_list($value) {
	foreach (explode(',', (string) $value) as $email) {
		$email = trim($email);

		if (preg_match('/<([^<>]*)>$/', $email, $match)) {
			$email = trim($match[1]);
		}

		if (filter_var($email, FILTER_VALIDATE_EMAIL) === false && !preg_match('/^[A-Za-z0-9._-]+$/', $email)) {
			return false;
		}
	}

	return $value;
}

/**
 * Handles the split emaildetail. Used as part of Cacti's lib functionality.
 *
 * @param mixed $email The email.
 *
 * @return array An array of results.
 */
function split_emaildetail($email) {
	$rname = '';
	$rmail = '';

	if (!is_array($email)) {
		$email = trim($email);
	}

	/**
	 * Handle the special case where sendmail is being used
	 * without an email domain
	 */
	if (!is_array($email) && strpos($email, '@') === false) {
		return array('name' => '', 'email' => $email);
	}

	/**
	 * Handle the case where the Email is a string, but may
	 * include the name at the beginning of the Email.
	 */
	if (!is_array($email) && strpos($email, '@') !== false) {
		if (strpos($email, '<') !== false) {
			$parts = explode('<', $email);
			$name  = str_replace(array('"', "'"), array('', ''), $parts[0]);
			$email = str_replace('>', '', $parts[1]);

			return array('name' => $name, 'email' => $email);
		}
	}

	if (!is_array($email)) {
		/**
		 * Borrowing eai validation from PHPMailer
		 *
		 * @see https://html.spec.whatwg.org/#e-mail-state-(type=email)
		 * @see https://en.wikipedia.org/wiki/International_email
		 */
		$sPattern = '/^[-\p{L}\p{N}\p{M}.!#$%&\'*+\/=?^_`{|}~]+@[\p{L}\p{N}\p{M}](?:[\p{L}\p{N}\p{M}-]{0,61}' .
			'[\p{L}\p{N}\p{M}])?(?:\.[\p{L}\p{N}\p{M}]' .
			'(?:[-\p{L}\p{N}\p{M}]{0,61}[\p{L}\p{N}\p{M}])?)*$/usD';

		$valid = preg_match($sPattern, $email);

		if ($valid) {
			$rmail = $email;
			$rname = '';
		}
	} else {
		$rmail = $email[0];
		$rname = $email[1];
	}

	return array('name' => $rname, 'email' => mb_strtolower($rmail));
}

/**
 * Creates the emailtext. Used as part of Cacti's lib functionality.
 *
 * @param array $e The e.
 *
 * @return string The resulting string.
 */
function create_emailtext($e) {
	if (empty($e['email'])) {
		$text = '';
	} else {
		if (empty($e['name'])) {
			$text = $e['email'];
		} else {
			$text = $e['name'] . ' <' . $e['email'] . '>';
		}
	}

	return $text;
}

/**
 * Handles the ping mail server. Used as part of Cacti's lib functionality.
 *
 * @param string $host The host.
 * @param int $port The port.
 * @param string $user The user.
 * @param string $password The password.
 * @param int $timeout The timeout.
 * @param string $secure The secure.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function ping_mail_server($host, $port, $user, $password, $timeout = 10, $secure = 'none') {
	global $config;

    require_once($config['include_path'] . '/vendor/phpmailer/src/Exception.php');
    require_once($config['include_path'] . '/vendor/phpmailer/src/PHPMailer.php');
    require_once($config['include_path'] . '/vendor/phpmailer/src/SMTP.php');

	//Create a new SMTP instance
	$smtp = new PHPMailer\PHPMailer\SMTP;

	if (!empty($secure) && $secure != 'none') {
		if (substr_count($host, ':') == 0) {
			$host = $secure . '://' . $host;
		}
	}

	//Enable connection-level debug output
	$smtp->do_debug = 0;
	//$smtp->do_debug = SMTP::DEBUG_LOWLEVEL;

	$results = true;
	try {
		//Connect to an SMTP server
		if ($smtp->connect($host, $port, $timeout)) {
			//Say hello
			if ($smtp->hello(gethostbyname(gethostname()))) { //Put your host name in here
				//Authenticate
				if ($user != '') {
					if ($smtp->authenticate($user, $password)) {
						$results = true;
					} else {
						throw new Exception(__('Authentication failed: %s', $smtp->getLastReply()));
					}
				}
			} else {
				throw new Exception(__('HELO failed: %s', $smtp->getLastReply()));
			}
		} else {
			throw new Exception(__('Connect failed: %s', $smtp->getLastReply()));
		}
	} catch (Exception $e) {
		$results = __('SMTP error: ') . $e->getMessage();
		cacti_log($results);
	}

	//Whatever happened, close the connection.
	$smtp->quit(true);

	return $results;
}

/**
 * Handles the email test. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function email_test() {
	global $config;

	$message  =  __('This is a test message generated from Cacti.  This message was sent to test the configuration of your Mail Settings.') . '<br><br>';
	$message .= __('Your email settings are currently set as follows') . '<br><br>';
	$message .= '<b>' . __('Method') . '</b>: ';

	print __('Checking Configuration...<br>');

	$ping_results = true;
	$how          = read_config_option('settings_how');

	if ($how < 0 || $how > 2) {
		$how = 0;
	}

	if ($how == 0) {
		$mail = __('PHP\'s Mailer Class');
	} elseif ($how == 1) {
		$mail     = __('Sendmail') . '<br><b>' . __('Sendmail Path'). '</b>: ';
		$sendmail = read_config_option('settings_sendmail_path');
		$mail    .= html_escape($sendmail);
	} elseif ($how == 2) {
		print __('Method: SMTP') . '<br>';

		$mail = __('SMTP') . '<br>';

		$smtp_host     = read_config_option('settings_smtp_host');
		$smtp_port     = read_config_option('settings_smtp_port');
		$smtp_username = read_config_option('settings_smtp_username');
		$smtp_password = read_config_option('settings_smtp_password');
		$smtp_secure   = read_config_option('settings_smtp_secure');
		$smtp_timeout  = read_config_option('settings_smtp_timeout');

		$mail .= '<b>' . __('Device') . '</b>: ' . html_escape($smtp_host) . '<br>';
		$mail .= '<b>' . __('Port') . '</b>: ' . html_escape($smtp_port) . '<br>';

		if ($smtp_username != '' && $smtp_password != '') {
			$mail .= '<b>' . __('Authentication') . '</b>: true<br>';
			$mail .= '<b>' . __('Username') . '</b>: ' . html_escape($smtp_username) . '<br>';
			$mail .= '<b>' . __('Password') . '</b>: (' . __('Not Shown for Security Reasons') . ')<br>';
			$mail .= '<b>' . __('Security') . '</b>: ' . html_escape($smtp_secure) . '<br>';
		} else {
			$mail .= '<b>' . __('Authentication') . '</b>: false<br>';
		}

		if (read_config_option('settings_ping_mail') == 0) {
			$ping_results = ping_mail_server($smtp_host, $smtp_port, $smtp_username, $smtp_password, $smtp_timeout, $smtp_secure);

			print __('Ping Results:') . ' ' . ($ping_results == 1 ? __('Success'):html_escape($ping_results)) . '<br>';

			if ($ping_results != 1) {
				$mail .= '<b>' . __('Ping Results') . '</b>: ' . html_escape($ping_results) . '<br>';
			} else {
				$mail .= '<b>' . __('Ping Results') . '</b>: ' . __('Success') . '<br>';
			}
		} else {
			$ping_results = 1;
			$mail .= '<b>' . __('Ping Results') . '</b>: ' . __('Bypassed') . '<br>';
		}
	}

	$message .= $mail;
	$message .= '<br>';

	$errors = '';
	if ($ping_results == 1) {
		print __('Creating Message Text...') . '<br><br>';
		print '<center><table><tr><td>';
		print "<table style='width:100%;'><tr><td>$message</td><tr></table></table></center><br>";
		print __('Sending Message...') . '<br><br>';

		$global_alert_address = read_config_option('settings_test_email');

		$errors = send_mail($global_alert_address, '', __('Cacti Test Message'), $message, '', '', true);
		if ($errors == '') {
			$errors = __('Success!');
		}
	} else {
		print __('Message Not Sent due to ping failure.'). '<br><br>';
	}

	print '<center><table><tr><td>';
	print '<table><tr><td>' . html_escape($errors) . '</td><tr></table></table></center>';
}

/**
 * This function provides a good method of performing a rapid lookup of a DNS entry for a host so
 * long as you don't have to look far. Used as part of Cacti's lib functionality.
 *
 * @param string $ip The IP Address.
 * @param string $dns The DNS Server to use.
 * @param int $timeout The timeout in milliseconds.
 *
 * @return string String.
 */
function get_dns_from_ip ($ip, $dns, $timeout = 1000) {
	/* random transaction number (for routers etc to get the reply back) */
	$data = rand(10, 99);

	/* trim it to 2 bytes */
	$data = substr($data, 0, 2);

	/* create request header */
	$data .= "\1\0\0\1\0\0\0\0\0\0";

	/* split IP into octets */
	$octets = explode('.', $ip);

	// perform a quick error check
	if (cacti_count($octets) != 4) {
		return 'ERROR';
	}

	/* needs a byte to indicate the length of each segment of the request */
	for ($x=3; $x>=0; $x--) {
		switch (strlen($octets[$x])) {
		case 1: // 1 byte long segment
			$data .= "\1"; break;
		case 2: // 2 byte long segment
			$data .= "\2"; break;
		case 3: // 3 byte long segment
			$data .= "\3"; break;
		default: // segment is too big, invalid IP
			return 'ERROR';
		}

		/* and the segment itself */
		$data .= $octets[$x];
	}

	/* and the final bit of the request */
	$data .= "\7in-addr\4arpa\0\0\x0C\0\1";

	/* create UDP socket, an IPv6 server address needs brackets */
	$handle = @fsockopen('udp://' . cacti_format_ipv6_colon($dns), 53);

	if ($handle === false) {
		return $ip;
	}

	@stream_set_timeout($handle, floor($timeout/1000), ($timeout*1000)%1000000);
	@stream_set_blocking($handle, 1);

	/* send our request (and store request size so we can cheat later) */
	$requestsize = @fwrite($handle, $data);

	if ($requestsize === false) {
		@fclose($handle);

		return $ip;
	}

	/* get the response */
	$response = @fread($handle, 1000);

	/* check to see if it timed out */
	$info = @stream_get_meta_data($handle);

	/* close the socket */
	@fclose($handle);

	if ($info['timed_out']) {
		return 'timed_out';
	}

	/* more error handling */
	if ($response == '') { return $ip; }

	$host = get_dns_parse_ptr_response($response, $requestsize);

	if ($host != '') {
		return $host;
	}

	/* error - return the hostname */
	return strtoupper($ip);
}

/**
 * Extracts the hostname from the reply to a reverse (PTR) DNS query. The
 * reply echoes the query ahead of its answer, so the answer is located from
 * the size of the query rather than by walking the question section.
 *
 * @param string $response    The raw DNS reply.
 * @param int    $requestsize The size of the query that was sent.
 *
 * @return string The upper cased hostname, or '' when the reply carries no usable PTR answer.
 */
function get_dns_parse_ptr_response($response, $requestsize) {
	$length = strlen($response);

	/* the answer is a 2 byte compressed NAME followed by TYPE, CLASS, TTL and
	 * RDLENGTH; error replies such as REFUSED or SERVFAIL can be shorter than
	 * the query and carry no answer at all */
	if ($length < $requestsize + 12) {
		return '';
	}

	$answer = unpack('ntype/nclass/Nttl/nrdlength', substr($response, $requestsize + 2, 10));

	if ($answer === false || $answer['type'] != 12) {
		return '';
	}

	/* bound the hostname to the declared RDATA so a truncated record cannot
	 * borrow bytes from the next one */
	$host     = '';
	$position = $requestsize + 12;
	$end      = $position + $answer['rdlength'];

	if ($end > $length) {
		return '';
	}

	$segment = $position;

	while ($position < $end) {
		$len = ord($response[$position]);

		/* null terminated, return the hostname without the trailing '.' */
		if ($len == 0) {
			return strtoupper(substr($host, 0, -1));
		}

		/* the two top bits mark a compression pointer: the rest of the name
		 * stands earlier in the reply. A pointer must lead back before the
		 * part that holds it, so the loop always ends */
		if ($len >= 0xC0 && $position + 1 < $end) {
			$pointer = (($len & 0x3F) << 8) | ord($response[$position + 1]);

			if ($pointer >= $segment) {
				return '';
			}

			$segment  = $pointer;
			$position = $pointer;
			$end      = $length;

			continue;
		}

		/* labels are at most 63 bytes */
		if ($len > 63 || $position + 1 + $len > $end) {
			return '';
		}

		$host .= substr($response, $position + 1, $len) . '.';
		$position += $len + 1;
	}

	return '';
}

/**
 * Handles the poller maintenance. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function poller_maintenance () {
	global $config;

	$command_string = cacti_escapeshellcmd(read_config_option('path_php_binary'));

	// If its not set, just assume its in the path
	if (empty($command_string) || trim($command_string) == '') {
		$command_string = 'php';
	}

	$extra_args = ' -q ' . cacti_escapeshellarg($config['base_path'] . '/poller_maintenance.php');

	exec_background($command_string, $extra_args);
}

/**
 * Handles the clog admin. Used as part of Cacti's lib functionality.
 *
 * @return bool True on success, false otherwise.
 */
function clog_admin() {
	clog_authorized();

	if ($_SESSION['sess_clog_level'] == CLOG_PERM_ADMIN) {
		return true;
	} else {
		return false;
	}
}

/**
 * Handles the clog authorized. Used as part of Cacti's lib functionality.
 *
 * @return bool True on success, false otherwise.
 */
function clog_authorized() {
	if (isset($_SESSION['sess_user_id'])) {
		if (is_realm_allowed(18)) {
			$_SESSION['sess_clog_level'] = CLOG_PERM_ADMIN;
		} else {
			if (is_realm_allowed(19)) {
				$_SESSION['sess_clog_level'] = CLOG_PERM_USER;
			} else {
				$_SESSION['sess_clog_level'] = CLOG_PERM_NONE;
			}
		}
	} else {
		$_SESSION['sess_clog_level'] = CLOG_PERM_NONE;
	}

	if ($_SESSION['sess_clog_level'] == CLOG_PERM_USER) {
		return true;
	} elseif ($_SESSION['sess_clog_level'] == CLOG_PERM_ADMIN) {
		return true;
	} else {
		return false;
	}
}

/**
 * Handles the cacti debug backtrace. Used as part of Cacti's lib functionality.
 *
 * @param string $entry The entry.
 * @param bool $html The HTML.
 * @param bool $record The record.
 * @param int $limit The limit.
 * @param int $skip The skip.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function cacti_debug_backtrace($entry = '', $html = false, $record = true, $limit = 0, $skip = 0) {
	global $config;

	$skip = $skip >= 0 ? $skip : 1;
	$limit = $limit > 0 ? ($limit + $skip) : 0;

	$callers = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, $limit);
	while ($skip > 0) {
		array_shift($callers);
		$skip--;
	}

	$s='';
	foreach ($callers as $c) {
		if (isset($c['line'])) {
			$line = '[' . $c['line'] . ']';
		} else {
			$line = '';
		}

		if (isset($c['file'])) {
			$file = str_replace($config['base_path'], '', $c['file']) . $line;
		} else {
			$file = $line;
		}

		$func = $c['function'].'()';
		if (isset($c['class'])) {
			$func = $c['class'] . $c['type'] . $func;
		}

		$s = ($file != '' ? $file . ':':'') . "$func" . (empty($s) ? '' : ', ') . $s;
	}

	if (!empty($s)) {
		$s = ' (' . $s . ')';
	}

	if ($record) {
		if ($html) {
			print "<table style='width:100%;text-align:center;'><tr><td>$s</td></tr></table>\n";
		}

		cacti_log(trim("$entry Backtrace: " . clean_up_lines($s)), false);
	} else {
		if (!empty($entry)) {
			return trim("$entry Backtrace: " . clean_up_lines($s));
		} else {
			return trim(clean_up_lines($s));
		}
	}
}

/**
 * Given and array of numbers, calculate the Nth percentile, optionally, return an array of
 * numbers containing elements required for a whisker chart. Used as part of Cacti's lib
 * functionality.
 *
 * @param array $data An array of data.
 * @param mixed $percentile The Nth percentile to calculate. By default 95th.
 * @param bool $whisker If whisker is true, an array of values will be returned including 25th,
 *   median, 75th, and 90th percentiles.
 *
 * @return mixed Either the Nth percentile, the elements for a whisker chart, or false if there is
 *   insufficient data to determine.
 */
function calculate_percentiles($data, $percentile = 95, $whisker = false) {
	if ($percentile > 0 && $percentile < 1) {
		$p = $percentile;
	} elseif ($percentile >= 1 && $percentile <= 100) {
		$p = $percentile * .01;
	} else {
		return false;
	}

	$elements = cacti_sizeof($data);

	if (!$elements) {
		return false;
	}

	if ($whisker) {
		$tiles = array(
			'25th' => 0.25,
			'50th' => 0.50,
			'75th' => 0.75,
			'90th' => 0.90,
			'95th' => 0.95,
		);
	} else {
		$tiles = array(
			'custom' => $p
		);
	}

	$results = array();

	/* sort the array to return */
	sort($data);

	foreach($tiles as $index => $p) {
		/* calculate offsets into the array */
		$allindex    = ($elements - 1) * $p;
		$intvalindex = floor($allindex);
		$floatval    = $allindex - $intvalindex;

		if (!is_float($floatval)) {
			$ptile = $data[$intvalindex];
		} else {
			if ($elements > $intvalindex + 1) {
				$ptile = $floatval * ($data[$intvalindex + 1] - $data[$intvalindex]) + $data[$intvalindex];
			} else {
				$ptile = $data[$intvalindex];
			}
		}

		if ($index == 'custom') {
			return $ptile;
		} else {
			$results[$index] = $ptile;
		}
	}

	return $results;
}

/**
 * Retrieves the timeinstate. Used as part of Cacti's lib functionality.
 *
 * @param array $host The host.
 *
 * @return string The resulting string.
 */
function get_timeinstate($host) {
	$interval = read_poller_interval();
	if ($host['availability_method'] == 0) {
		$time = 0;
	} elseif (isset($host['instate'])) {
		$time = $host['instate'];
	} elseif ($host['status_event_count'] > 0 && ($host['status'] == 1 || $host['status'] == 2 || $host['status'] == 5)) {
		$time = $host['status_event_count'] * $interval;
	} elseif (strtotime($host['status_rec_date']) < 943916400 && ($host['status'] == 0 || $host['status'] == 3)) {
		$time = $host['total_polls'] * $interval;
	} elseif (strtotime($host['status_rec_date']) > 943916400) {
		$time = time() - strtotime($host['status_rec_date']);
	} elseif ($host['snmp_sysUpTimeInstance'] > 0) {
		$time = $host['snmp_sysUpTimeInstance']/100;
	} else {
		$time = 0;
	}

	if ($time > 2E13) {
		$time = 0;
	}

	return ($time > 0) ? get_daysfromtime($time) : __('N/A');
}

/**
 * Retrieves the uptime. Used as part of Cacti's lib functionality.
 *
 * @param array $host The host.
 *
 * @return string The resulting string.
 */
function get_uptime($host) {
	return ($host['snmp_sysUpTimeInstance'] > 0) ? get_daysfromtime(intval($host['snmp_sysUpTimeInstance']/100)) : __('N/A');
}

/**
 * Retrieves the daysfromtime. Used as part of Cacti's lib functionality.
 *
 * @param mixed $time The time.
 * @param bool $secs The secs.
 * @param string $pad The pad.
 * @param int $format The format.
 * @param bool $all The all.
 *
 * @return string The resulting string.
 */
function get_daysfromtime($time, $secs = false, $pad = '', $format = DAYS_FORMAT_SHORT, $all = false) {
	global $days_from_time_settings;

	// Work around stricter typing in PHP 8.1.2+
	if (is_float($time)) {
		$time = intval(ceil($time));
	}

	// Ensure we use an existing format or we'll end up with no text at all
	if (!isset($days_from_time_settings['text'][$format])) {
		$format = DAYS_FORMAT_SHORT;
	}

	$mods = $days_from_time_settings['mods'];
	$text = $days_from_time_settings['text'][$format];

	$result = '';
	foreach ($mods as $index => $mod) {
		if ($mod > 0 || $secs) {
			if ($time >= $mod) {
				if ($mod < 1 || !is_numeric($mod)) {
					$mod = 1;
				}
				$val   = floor($time/$mod);
				$time %= $mod;
			} else {
				$val   = 0;
			}

			if ($all || $val > 0) {
				$result .= padleft($pad, $val, 2) . $text['prefix'] . $text[$index] . $text['suffix'];
				$all = true;
			}
		}
	}

	return trim($result,$text['suffix']);
}

/**
 * Handles the padleft. Used as part of Cacti's lib functionality.
 *
 * @param string $pad The pad.
 * @param string $value The value.
 * @param int $min The min.
 *
 * @return string The resulting string.
 */
function padleft($pad = '', $value = '', $min = 2) {
	$result = "$value";
	if (strlen($result) < $min && $pad != '') {
		$result = str_pad($result, $min, $pad, STR_PAD_LEFT);
	}
	return $result;
}

/**
 * Retrieves the classic tabimage. Used as part of Cacti's lib functionality.
 *
 * @param string $text The text.
 * @param bool $down The down.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function get_classic_tabimage($text, $down = false) {
	global $config, $dejavu_paths;

	$images = array(
		false => 'tab_template_blue.gif',
		true  => 'tab_template_red.gif'
	);

	if ($text == '') {
		return false;
	}

	$text = strtolower($text);

	$possibles = array(
		array('DejaVuSans-Bold.ttf', 9, true),
		array('DejaVuSansCondensed-Bold.ttf', 9, false),
		array('DejaVuSans-Bold.ttf', 9, false),
		array('DejaVuSansCondensed-Bold.ttf', 9, false),
		array('DejaVuSans-Bold.ttf', 8, false),
		array('DejaVuSansCondensed-Bold.ttf', 8, false),
		array('DejaVuSans-Bold.ttf', 7, false),
		array('DejaVuSansCondensed-Bold.ttf', 7, true),
	);

	$y        = 30;
	$x        = 44;
	$wlimit   = 72;
	$wrapsize = 12;

	if (file_exists($config['base_path'] . '/images/' . $images[$down])) {
		foreach ($dejavu_paths as $dejavupath) {
			if (file_exists($dejavupath)) {
				$font_path = $dejavupath;
			}
		}

		$originalpath = getenv('GDFONTPATH');
		putenv('GDFONTPATH=' . $font_path);

		$template = imagecreatefromgif ($config['base_path'] . '/images/' . $images[$down]);

		$w = imagesx($template);
		$h = imagesy($template);

		$tab = imagecreatetruecolor($w, $h);
		imagecopy($tab, $template, 0, 0, 0, 0, $w, $h);

		$txcol = imagecolorat($tab, 0, 0);
		imagecolortransparent($tab,$txcol);

		$white = imagecolorallocate($tab, 255, 255, 255);
		$ttf_functions = function_exists('imagettftext') && function_exists('imagettfbbox');

		if ($ttf_functions) {
			foreach ($possibles as $variation) {
				$font     = $variation[0];
				$fontsize = $variation[1];

				$lines = array();

				// if no wrapping is requested, or no wrapping is possible...
				if ((!$variation[2]) || ($variation[2] && strpos($text,' ') === false)) {
					$bounds  = imagettfbbox($fontsize, 0, $font, $text);
					$w       = $bounds[4] - $bounds[0];
					$h       = $bounds[1] - $bounds[5];
					$realx   = $x - $w/2 -1;
					$lines[] = array($text, $font, $fontsize, $realx, $y);
					$maxw    = $w;
				} else {
					$texts = explode("\n", wordwrap($text, $wrapsize), 2);
					$line  = 1;
					$maxw  = 0;
					foreach ($texts as $txt) {
						$bounds  = imagettfbbox($fontsize, 0, $font, $txt);
						$w       = $bounds[4] - $bounds[0];
						$h       = $bounds[1] - $bounds[5];
						$realx   = $x - $w/2 -1;
						$realy   = $y - $h * $line + 3;
						$lines[] = array($txt, $font, $fontsize, $realx, $realy);
						if ($maxw < $w) {
							$maxw = $w;
						}

						$line--;
					}
				}

				if ($maxw < $wlimit) {
					break;
				}
			}
		} else {
			while ($text > '') {
				for ($fontid = 5; $fontid>0; $fontid--) {
					$fontw = imagefontwidth($fontid);
					$fonth = imagefontheight($fontid);
					$realx = ($w - ($fontw * strlen($text)))/2;
					$realy = ($h - $fonth - 5);

					// Since we can't use FreeType, lets use a fixed location
					$lines = array();
					$lines[] = array($text, $fontid, 0, $realx, $realy);

					if ($realx > 10 && $realy > 0) {
						break;
					}
				}

				if ($fontid == 0) {
					$spacer = strrpos($text,' ');
					if ($spacer === false) {
						$spacer = strlen($text) - 1;
					}
					$text = substr($text,0,$spacer);
				} else {
					break;
				}
			}
		}


		foreach ($lines as $line) {
			if ($ttf_functions) {
				imagettftext($tab, $line[2], 0, intval($line[3]), intval($line[4]), $white, $line[1], $line[0]);
			} else {
				imagestring($tab, $line[1], intval($line[3]), intval($line[4]), $line[0], $white);
			}
		}

		putenv('GDFONTPATH=' . $originalpath);

		imagetruecolortopalette($tab, true, 256);

		// generate the image an return the data directly
		ob_start();
		imagegif ($tab);
		$image = ob_get_contents();
		ob_end_clean();

		return ('data:image/gif;base64,' . base64_encode($image));
	} else {
		return false;
	}
}

/**
 * Handles the cacti OID numeric format. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function cacti_oid_numeric_format() {
	if (function_exists('snmp_set_oid_output_format')) {
		snmp_set_oid_output_format(SNMP_OID_OUTPUT_NUMERIC);
	} elseif (function_exists('snmp_set_oid_numeric_print')) {
		snmp_set_oid_numeric_print(true);
	}
}

/**
 * Handles the ignoreerrorhandler. Used as part of Cacti's lib functionality.
 *
 * @param string $message The message.
 *
 * @return bool True on success, false otherwise.
 */
function IgnoreErrorHandler($message) {
	global $snmp_error;

	$snmp_ignore = array(
		'No response from',
		'noSuchName',
		'No Such Object',
		'Error in packet',
		'This name does not exist',
		'End of MIB',
		'Timeout',
		'Unknown host',
		'Connection timed out',
		'Invalid object identifier',
		'Name or service not known',
		'USM generic error in file',
	);

	foreach ($snmp_ignore as $i) {
		if (stripos($message, $i) !== false) {
			$snmp_error = trim($message, "\\\n\t ");
			return true;
		}
	}

	$general_ignore = array(
		'unable to read from socket',  # ping.php line 387 socket refusal
		'Maximum execution time of',
		'transport read',
	);

	foreach ($general_ignore as $i) {
		if (stripos($message, $i) !== false) {
			return true;
		}
	}

	return false;
}

/**
 * Handles the cactierrorhandler. Used as part of Cacti's lib functionality.
 *
 * @param int $level The level.
 * @param string $message The message.
 * @param string $file The file.
 * @param int $line The line.
 * @param array $context The context.
 *
 * @return bool True on success, false otherwise.
 */
/**
 * Attribute errors only to files within the resolved Cacti plugins directory.
 * The first directory below that root owns nested vendor/plugin directories.
 */
function cacti_error_plugin($file) {
	global $config;
	$root = realpath($config['base_path'] . '/plugins');
	$path = realpath($file);

	if ($root === false || $path === false) {
		return '';
	}

	$root           = str_replace('\\', '/', $root) . '/';
	$path           = str_replace('\\', '/', $path);
	$prefix_matches = DIRECTORY_SEPARATOR === '\\'
		? strpos(strtolower($path), strtolower($root)) === 0
		: strpos($path, $root) === 0;

	if (!$prefix_matches) {
		return '';
	}

	$relative  = substr($path, strlen($root));
	$separator = strpos($relative, '/');

	if ($separator === false) {
		return '';
	}

	$plugin = substr($relative, 0, $separator);

	return preg_match('/^[A-Za-z0-9_-]+$/D', $plugin) ? $plugin : '';
}

function CactiErrorHandler($level, $message, $file, $line, $context = array()) {
	global $phperrors;

	if (defined('IN_CACTI_INSTALL')) {
		return true;
	}

	if (IgnoreErrorHandler($message)) {
		return true;
	}

	// Honor the @ operator: PHP 8 sets error_reporting() to a non-zero bitmask
	// that excludes the suppressed level rather than to 0 as PHP 7 did.
	if (!(error_reporting() & $level)) {
		return true;
	}

	$plugin = cacti_error_plugin($file);

	if ($level !== null && isset($phperrors[$level])) {
		$error  = 'PHP ' . $phperrors[$level] . ($plugin != '' ? " in  Plugin '$plugin'" : '') . ": $message in file: $file  on line: $line";
	} else {
		$error  = 'PHP Unknown Error' . ($plugin != '' ? " in  Plugin '$plugin'" : '') . ": $message in file: $file  on line: $line";
	}

	switch ($level) {
		case E_COMPILE_ERROR:
		case E_CORE_ERROR:
		case E_ERROR:
		case E_PARSE:
			cacti_log($error, false, 'ERROR');
			cacti_debug_backtrace('PHP ERROR PARSE', false, true, 0, 1);
			if ($plugin != '') {
				api_plugin_disable_all($plugin);
				cacti_log("ERRORS DETECTED - DISABLING PLUGIN '$plugin'");

				if (debounce_run_notification('plugin_disabled:' . $plugin, 0)) {
					admin_email(__('Cacti System Warning'), __('Cacti disabled plugin %s due to the following error: %s!  See the Cacti logfile for more details.', $plugin, $error));
				}
			}
			break;
		case E_RECOVERABLE_ERROR:
		case E_USER_ERROR:
			cacti_log($error, false, 'ERROR');
			cacti_debug_backtrace('PHP ERROR', false, true, 0, 1);
			break;
		case E_COMPILE_WARNING:
		case E_CORE_WARNING:
		case E_USER_WARNING:
		case E_WARNING:
			cacti_log($error, false, 'ERROR');
			cacti_debug_backtrace('PHP ERROR WARNING', false, true, 0, 1);
			break;
		case E_NOTICE:
		case E_USER_NOTICE:
			cacti_log($error, false, 'ERROR');
			cacti_debug_backtrace('PHP ERROR NOTICE', false, true, 0, 1);
			break;
		default:
			cacti_log($error, false, 'ERROR');
			cacti_debug_backtrace('PHP ERROR', false, true, 0, 1);
	}

	return false;
}

/**
 * Handles the cactishutdownhandler. Used as part of Cacti's lib functionality.
 *
 * @return bool True on success, false otherwise.
 */
function CactiShutdownHandler() {
	global $phperrors;
	$error = error_get_last();

	if (is_array($error)) {
		if (isset($error['message']) && IgnoreErrorHandler($error['message'])) {
			return true;
		}

		if (isset($error['type'])) {
			switch ($error['type']) {
				case E_ERROR:
				case E_CORE_ERROR:
				case E_COMPILE_ERROR:
				case E_CORE_WARNING:
				case E_COMPILE_WARNING:
				case E_PARSE:
					$plugin = cacti_error_plugin($error['file']);

					if ($error['type'] !== null && isset($phperrors[$error['type']])) {
						$message = 'PHP ' . $phperrors[$error['type']] .
							($plugin != '' ? " in  Plugin '$plugin'" : '') . ': ' . $error['message'] .
							' in file: ' .  $error['file'] . ' on line: ' . $error['line'];
					} else {
						$message = 'PHP Unknown Error' .
							($plugin != '' ? " in  Plugin '$plugin'" : '') . ': ' . $error['message'] .
							' in file: ' .  $error['file'] . ' on line: ' . $error['line'];
					}

					cacti_log($message, false, 'ERROR');
					cacti_debug_backtrace('PHP ERROR', false, true, 0, 1);

					if ($plugin != '') {
						api_plugin_disable_all($plugin);
						cacti_log("ERRORS DETECTED - DISABLING PLUGIN '$plugin'");

						if (debounce_run_notification('plugin_disabled:' . $plugin, 0)) {
							admin_email(__('Cacti System Warning'), __('Cacti disabled plugin %s due to the following error: %s!  See the Cacti logfile for more details.', $plugin, $message));
						}
					}
			}
		}
	}
}

/**
 * Enables device debug for a device if it is disabled. Used as part of Cacti's lib functionality.
 *
 * @param int $host_id The device id to search for.
 *
 * @return bool True on success, false otherwise.
 */
function enable_device_debug($host_id) {
	$device_debug = read_config_option('selective_device_debug', true);
	if ($device_debug != '') {
		$devices = explode(',', $device_debug);
		if (array_search($host_id, $devices) === false) {
			set_config_option('selective_device_debug', $device_debug . ',' . $host_id, true);
		}
	} else {
		set_config_option('selective_device_debug', $host_id, true);
	}
}

/**
 * Disables device debug for a device if it is enabled. Used as part of Cacti's lib functionality.
 *
 * @param int $host_id The device id to search for.
 *
 * @return bool True on success, false otherwise.
 */
function disable_device_debug($host_id) {
	$device_debug = read_config_option('selective_device_debug', true);
	if ($device_debug != '') {
		$devices = explode(',', $device_debug);
		foreach($devices as $key => $device) {
			if ($device == $host_id) {
				unset($devices[$key]);
				break;
			}
		}
		set_config_option('selective_device_debug', implode(',', $devices), true);
	}
}

/**
 * Determines if device debug is enabled for a device. Used as part of Cacti's lib functionality.
 *
 * @param int $host_id The device id to search for.
 *
 * @return bool True or false.
 */
function is_device_debug_enabled($host_id) {
	$device_debug = read_config_option('selective_device_debug', true);
	if ($device_debug != '') {
		$devices = explode(',', $device_debug);
		if (array_search($host_id, $devices) !== false) {
			return true;
		}
	}

	return false;
}

/**
 * Call the remote data collector with the correct URI. Used as part of Cacti's lib functionality.
 *
 * @param int $poller_id - string - The hostname.
 * @param string $url String - The URL to query.
 * @param string $logtype The log type for logging messages (default: 'WEBUI').
 *
 * @return mixed The results in raw form.
 *
 * @throws Throwable If an error occurs during the Remote Agent request.
 */
function call_remote_data_collector($poller_id, $url, $logtype = 'WEBUI') {
	$hostname = db_fetch_cell_prepared('SELECT hostname
		FROM poller
		WHERE id = ?',
		array($poller_id));

	$ipaddress = $hostname;

	if (!is_ipaddress($hostname)) {
		$ipaddress = gethostbyname($hostname);

		if (!is_ipaddress($ipaddress)) {
			if (debounce_run_notification('poller_down:' . $poller_id)) {
				cacti_log(sprintf('WARNING: PollerID:%s has an invalid hostname:%s.  It is not reachable via DNS!', $poller_id, $hostname), false, $logtype);

				admin_email(__('Cacti System Warning'), __('WARNING: PollerID:%s has an invalid hostname:%s.  Is it not reachable via DNS!', $poller_id, $hostname));
			}

			return '';
		}
	}

	// Validate URL is a relative path to prevent SSRF
	if (strpos($url, '://') !== false || strpos($url, '@') !== false || strpos($url, '../') !== false || (strlen($url) > 0 && $url[0] !== '/')) {
		cacti_log('ERROR: Invalid URL passed to call_remote_data_collector: ' . $url, false, 'SECURITY');
		return '';
	}

	/* Loopback, link-local and other reserved addresses are not Data Collectors.
	 * Private ranges stay allowed, collectors normally live on internal networks. */
	if (filter_var($ipaddress, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) === false) {
		cacti_log(sprintf('ERROR: Refusing Remote Data Collector request for PollerID:%s, hostname:%s is a reserved address.', $poller_id, $hostname), false, 'SECURITY');

		return '';
	}

	$fgc_contextoption = get_default_contextoption();

	/* Connect to the address that was checked, so the name is not resolved a
	 * second time. The name still goes in the Host header and is the name the
	 * certificate is checked against. */
	if ($ipaddress != $hostname) {
		$headers = isset($fgc_contextoption['http']['header']) ? $fgc_contextoption['http']['header'] : array();

		if (!is_array($headers)) {
			$headers = array(rtrim($headers, "\r\n"));
		}

		$headers[] = 'Host: ' . $hostname;

		$fgc_contextoption['http']['header']   = $headers;
		$fgc_contextoption['ssl']['peer_name'] = $hostname;
	}

	$fgc_context = stream_context_create($fgc_contextoption);

	if (filter_var($ipaddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
		$ipaddress = '[' . $ipaddress . ']';
	}

	$output = remote_agent_read_response(get_url_type() . '://' . $ipaddress . $url, $fgc_context);

	if ($output === false) {
		cacti_log(sprintf('WARNING: PollerID:%s did not return a successful response within the size limit.', $poller_id), false, $logtype);

		return '';
	}

	return $output;
}

/**
 * Reads the reply to a Remote Data Collector request. A reply that is not a 2xx response, or
 * that is larger than the limit, is a failed request. Used as part of Cacti's lib functionality.
 *
 * @param string $url The URL to request.
 * @param resource $context The stream context for the request.
 * @param int $max_bytes The largest reply that is accepted.
 *
 * @return string|false The reply, or false when the request failed.
 */
function remote_agent_read_response($url, $context, $max_bytes = REMOTE_AGENT_MAX_RESPONSE_BYTES) {
	if (!preg_match('/^https?:\/\//i', $url)) {
		return false;
	}

	$output = file_get_contents($url, false, $context, 0, $max_bytes + 1);

	if (version_compare(PHP_VERSION, '8.4.0', '>=')) {
		$http_response_header = http_get_last_response_headers();
	}

	$status = 0;

	if (isset($http_response_header) && is_array($http_response_header)) {
		$status = remote_agent_http_status($http_response_header);
	}

	if ($output === false || strlen($output) > $max_bytes || $status < 200 || $status >= 300) {
		return false;
	}

	return $output;
}

/**
 * Returns the status of the last response in a list of HTTP response header lines. Used as part
 * of Cacti's lib functionality.
 *
 * @param array $headers The response header lines.
 *
 * @return int The HTTP status, or 0 when there is none.
 */
function remote_agent_http_status(array $headers) {
	$status = 0;

	foreach ($headers as $header) {
		if (is_string($header) && preg_match('/^HTTP\/\S+\s+([1-5][0-9]{2})(?:\s|$)/i', $header, $matches)) {
			$status = (int) $matches[1];
		}
	}

	return $status;
}

/**
 * Determines if remote communications are over http or https for remote services. Used as part of
 * Cacti's lib functionality.
 *
 * @return string Http or https.
 */
function get_url_type() {
	if (read_config_option('force_https') == 'on') {
		return 'https';
	} else {
		return 'http';
	}
}

/**
 * Sets default context options for self-signed SSL related protocols if necessary. Allows plugins
 * to add additional header information to fulfill system setup related requirements like the
 * usage of Web Single Login cookies for example. Used as part of Cacti's lib functionality.
 *
 * @param int|bool $timeout A numeric timeout value, or null if not set.
 *
 * @return array An array to a context.
 */
function get_default_contextoption($timeout = false) {
	$fgc_contextoption = array();

	if ($timeout === false) {
		$timeout = read_config_option('remote_agent_timeout');
	}

	if (!is_numeric($timeout) || empty($timeout) || $timeout <= 0) {
		$timeout = 5;
	}

	$protocol = get_url_type();

	if (in_array($protocol, array('ssl', 'https', 'ftps'))) {
		$fgc_contextoption = array(
			'ssl' => array(
				'verify_peer'       => read_config_option('allow_unsafe_https') != 'on' ? true : false,
				'verify_peer_name'  => read_config_option('allow_unsafe_https') != 'on' ? true : false,
				'allow_self_signed' => read_config_option('allow_unsafe_https') == 'on' ? true : false,
			)
		);
	}

	/* PHP reads the request options of an https request from the 'http' key too */
	if ($protocol == 'https' || $protocol == 'http') {
		$fgc_contextoption['http'] = array(
			'timeout'         => $timeout,
			'ignore_errors'   => true,
			'follow_location' => 0,
			'max_redirects'   => 0
		);
	}

	$fgc_contextoption = api_plugin_hook_function('fgc_contextoption', $fgc_contextoption);

	return $fgc_contextoption;
}

/**
 * This utility will repair system data input methods when they are detected on the system. Used
 * as part of Cacti's lib functionality.
 *
 * @param string $step The step.
 *
 * @return void Null.
 */
function repair_system_data_input_methods($step = 'import') {
	$system_hashes = array(
		'3eb92bb845b9660a7445cf9740726522', // Get SNMP Data
		'bf566c869ac6443b0c75d1c32b5a350e', // Get SNMP Data (Indexed)
		'80e9e4c4191a5da189ae26d0e237f015', // Get Script Data (Indexed)
		'332111d8b54ac8ce939af87a7eac0c06', // Get Script Server Data (Indexed)
	);

	$good_field_hashes = array(
		'3eb92bb845b9660a7445cf9740726522' => array( // Get SNMP Data (1)
			'92f5906c8dc0f964b41f4253df582c38', // IP Address
			'012ccb1d3687d3edb29c002ea66e72da', // SNMP Version
			'32285d5bf16e56c478f5e83f32cda9ef', // SNMP Community
			'fc64b99742ec417cc424dbf8c7692d36', // SNMP Port
			'ad14ac90641aed388139f6ba86a2e48b', // SNMP Username
			'9c55a74bd571b4f00a96fd4b793278c6', // SNMP Password
			'20832ce12f099c8e54140793a091af90', // SNMP Authentication Protocol
			'c60c9aac1e1b3555ea0620b8bbfd82cb', // SNMP Privacy Passphrase
			'feda162701240101bc74148415ef415a', // SNMP Privacy Protocol
			'4276a5ec6e3fe33995129041b1909762'  // SNMP OID
		),
		'bf566c869ac6443b0c75d1c32b5a350e' => array( // Get SNMP Data (Indexed) (2)
			'617cdc8a230615e59f06f361ef6e7728', // IP Address
			'b5c23f246559df38662c255f4aa21d6b', // SNMP Version
			'acb449d1451e8a2a655c2c99d31142c7', // SNMP Community
			'c1f36ee60c3dc98945556d57f26e475b', // SNMP Port
			'f4facc5e2ca7ebee621f09bc6d9fc792', // SNMP Username
			'1cc1493a6781af2c478fa4de971531cf', // SNMP Password
			'2cf7129ad3ff819a7a7ac189bee48ce8', // SNMP Authentication Protocol
			'6b13ac0a0194e171d241d4b06f913158', // SNMP Privacy Passphrase
			'3a33d4fc65b8329ab2ac46a36da26b72', // SNMP Privacy Protocol
			'6027a919c7c7731fbe095b6f53ab127b', // Index Type
			'cbbe5c1ddfb264a6e5d509ce1c78c95f', // Index Value
			'e6deda7be0f391399c5130e7c4a48b28'  // Output Type ID
		),
		'80e9e4c4191a5da189ae26d0e237f015' => array( // Get Script Data (Indexed) 11
			'd39556ecad6166701bfb0e28c5a11108', // Index Type
			'3b7caa46eb809fc238de6ef18b6e10d5', // Index Value
			'74af2e42dc12956c4817c2ef5d9983f9', // Output Type ID
			'8ae57f09f787656bf4ac541e8bd12537'  // Output Value
		),
		'332111d8b54ac8ce939af87a7eac0c06' => array( // Get Script Server Data (Indexed) 12
			'172b4b0eacee4948c6479f587b62e512', // Index Type
			'30fb5d5bcf3d66bb5abe88596f357c26', // Index Value
			'31112c85ae4ff821d3b288336288818c', // Output Type ID
			'5be8fa85472d89c621790b43510b5043'  // Output Value
		)
	);

	foreach($good_field_hashes as $hash => $field_hashes) {
		$data_input_id = db_fetch_cell_prepared('SELECT id FROM data_input WHERE hash = ?', array($hash));

		if (!empty($data_input_id)) {
			$bad_hashes = db_fetch_assoc_prepared('SELECT *
				FROM data_input_fields
				WHERE hash NOT IN ("' . implode('","', $field_hashes) . '")
				AND hash != ""
				AND data_input_id = ?',
				array($data_input_id));

			if (cacti_sizeof($bad_hashes)) {
				cacti_log(strtoupper($step) . ' NOTE: Repairing ' . cacti_sizeof($bad_hashes) . ' Damaged data_input_fields', false);

				foreach($bad_hashes as $bhash) {
					$good_field_id = db_fetch_cell_prepared('SELECT id
						FROM data_input_fields
						WHERE hash != ?
						AND data_input_id = ?
						AND data_name = ?',
						array($bhash['hash'], $data_input_id, $bhash['data_name']));

					if (!empty($good_field_id)) {
						cacti_log("Data Input ID $data_input_id Bad Field ID is " . $bhash['id'] . ', Good Field ID: ' . $good_field_id, false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);

						cacti_log('Executing Data Input Data Check', false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);

						// Data Input Data
						$bad_mappings = db_fetch_assoc_prepared('SELECT *
							FROM data_input_data
							WHERE data_input_field_id = ?',
							array($bhash['id']));

						if (cacti_sizeof($bad_mappings)) {
							cacti_log(strtoupper($step) . ' NOTE: Found ' . cacti_sizeof($bad_mappings) . ' Damaged data_input_fields', false);
							foreach($bad_mappings as $mfid) {
								$good_found = db_fetch_cell_prepared('SELECT COUNT(*)
									FROM data_input_data
									WHERE data_input_field_id = ?
									AND data_template_data_id = ?',
									array($good_field_id, $mfid['data_template_data_id']));

								if ($good_found > 0) {
									cacti_log('Good Found for ' . $mfid['data_input_field_id'] . ', Fixing', false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);

									db_execute_prepared('DELETE FROM data_input_data
										WHERE data_input_field_id = ?
										AND data_template_data_id = ?',
										array($mfid['data_input_field_id'], $mfid['data_template_data_id']));
								} else {
									cacti_log('Good NOT Found for ' . $mfid['data_input_field_id'] . ', Fixing', false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);

									db_execute_prepared('UPDATE data_input_data
										SET data_input_field_id = ?
										WHERE data_input_field_id = ?
										AND data_template_data_id = ?',
										array($good_field_id, $mfid['data_input_field_id'], $mfid['data_template_data_id']));
								}
							}
						} else {
							cacti_log('No Bad Data Input Data Records', false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);
						}

						// Data Template RRD
						cacti_log('Executing Data Template RRD Check', false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);

						$bad_mappings = db_fetch_assoc_prepared('SELECT *
							FROM data_template_rrd
							WHERE data_input_field_id = ?',
							array($bhash['id']));

						if (cacti_sizeof($bad_mappings)) {
							cacti_log(strtoupper($step) . ' NOTE: Found ' . cacti_sizeof($bad_mappings) . ' Damaged data_template_rrd', false);

							foreach($bad_mappings as $mfid) {
								$good_found = db_fetch_cell_prepared('SELECT COUNT(*)
									FROM data_template_rrd
									WHERE data_input_field_id = ?
									AND id = ?',
									array($good_field_id, $mfid['id']));

								if ($good_found > 0) {
									cacti_log('Good Found for ' . $mfid['data_input_field_id'] . ', Fixing', false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);

									db_execute_prepared('DELETE FROM data_template_rrd
										WHERE data_input_field_id = ?
										AND id = ?',
										array($mfid['data_input_field_id'], $mfid['id']));
								} else {
									cacti_log('Good NOT Found for ' . $mfid['data_input_field_id'] . ', Fixing', false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);

									db_execute_prepared('UPDATE data_template_rrd
										SET data_input_field_id = ?
										WHERE data_input_field_id = ?
										AND id = ?',
										array($good_field_id, $mfid['data_input_field_id'], $mfid['id']));
								}
							}
						} else {
							cacti_log('No Bad Data Template RRD Records', false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);
						}

						db_execute_prepared('DELETE FROM data_input_fields WHERE hash = ?', array($bhash['hash']));
					} elseif ($bhash['hash'] == '35637c344d84d8aa3a4dc50e4a120b3f')  {
						$data_input_field_id = db_fetch_cell_prepared('SELECT *
							FROM data_input_fields
							WHERE hash = ?',
							array('35637c344d84d8aa3a4dc50e4a120b3f'));

						if ($data_input_field_id > 0) {
							db_execute_prepared('DELETE FROM data_input_fields
								WHERE id = ?',
								array($data_input_field_id));

							db_execute_prepared('DELETE FROM data_input_data
								WHERE data_input_field_id = ?',
								array($data_input_field_id));
						}
					} else {
						cacti_log('WARNING: Could not find Cacti default matching hash for unknown system hash "' . $bhash['hash'] . '" for ' . $data_input_id . '.  No repair performed.');
					}
				}
			}
		} else {
			cacti_log("Could not find hash '" . $hash . "' for Data Input", false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);
		}
	}
}

if (isset($config['cacti_server_os']) && $config['cacti_server_os'] == 'win32' && !function_exists('posix_kill')) {
	if (!defined('SIGTERM')) {
		define('SIGTERM', 15);
	}

	if (!defined('SIGKILL')) {
		define('SIGKILL', 9);
	}

	if (!defined('SIGHUP')) {
		define('SIGHUP', 1);
	}

	if (!defined('SIGINT')) {
		define('SIGINT', 2);
	}

	/**
	 * Handles the posix kill. Used as part of Cacti's lib functionality.
	 *
	 * @param int $pid The PID.
	 * @param int $signal The signal.
	 *
	 * @return bool True on success, false otherwise.
	 */
	function posix_kill($pid, $signal = SIGTERM) {
		$wmi   = new COM('winmgmts:{impersonationLevel=impersonate}!\\\\.\\root\\cimv2');
		$procs = $wmi->ExecQuery("SELECT ProcessId FROM Win32_Process WHERE ProcessId='" . $pid . "'");

		if (cacti_sizeof($procs)) {
			if ($signal == 0) {
				return true;  // The process is running
			} elseif ($signal == SIGTERM || $signal == SIGINT || $signal == SIGKILL) {
				foreach($procs as $proc) {
					$proc->Terminate();
				}
			} elseif ($signal == SIGHUP) {
				cacti_log("WARNING: SIGHUP Signal for pid: $pid is not supported on Windows", false, 'POLLER');
			} else {
				cacti_log("WARNING: Unknown Signal Number $signal in posix_kill", false, 'POLLER');
				return false;
			}
		} elseif ($signal == 0) {
			return false;
		} else {
			return true;
		}
	}
}

/**
 * Determines whether ipaddress. Used as part of Cacti's lib functionality.
 *
 * @param string $ip_address The IP address.
 *
 * @return bool True on success, false otherwise.
 */
function is_ipaddress($ip_address = '') {
	if (!is_string($ip_address) || $ip_address === '') {
		return false;
	}

	/* Strip IPv6 Scope ID (Zone Index) for validation, as
	   filter_var rejects valid link-local addresses like fe80::1%eth0.
	   The zone is an interface name or number on an IPv6 address, the
	   same rule as Net_Ping::is_ipaddress(). */
	$clean_ip = $ip_address;
	$has_zone = false;
	if (strpos($clean_ip, '%') !== false) {
		$parts = explode('%', $clean_ip, 2);
		$clean_ip = $parts[0];
		if (preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $parts[1]) !== 1) {
			return false;
		}
		$has_zone = true;
	}

	/* check for ipv4/v6 */
	if (function_exists('filter_var')) {
		$flags = $has_zone ? FILTER_FLAG_IPV6 : 0;
		if (filter_var($clean_ip, FILTER_VALIDATE_IP, $flags) !== false) {
			return true;
		} else {
			return false;
		}
	} elseif (@inet_pton($clean_ip) !== false) {
		if ($has_zone && strpos($clean_ip, ':') === false) {
			return false;
		}
		return true;
	} else {
		return false;
	}
}

/**
 * Date_time_format create a format string for date/time. Used as part of Cacti's lib
 * functionality.
 *
 * @return string Returns date time format.
 */
function date_time_format() {
	$datechar = array(
		GDC_HYPHEN => '-',
		GDC_SLASH  => '/',
		GDC_DOT    => '.'
	);

	/* setup date format, using the setting defaults when nothing has been saved yet */
	$date_fmt        = read_config_option('default_date_format');
	$dateCharSetting = read_config_option('default_datechar');

	if ($date_fmt === null || $date_fmt === '') {
		$date_fmt = GD_Y_MO_D;
	}

	if ($dateCharSetting === null || $dateCharSetting === '' || !isset($datechar[$dateCharSetting])) {
		$dateCharSetting = GDC_HYPHEN;
	}

	$datecharacter = $datechar[$dateCharSetting];

	switch ((int) $date_fmt) {
		case GD_MO_D_Y:
			return 'm' . $datecharacter . 'd' . $datecharacter . 'Y H:i:s';
		case GD_MN_D_Y:
			return 'M' . $datecharacter . 'd' . $datecharacter . 'Y H:i:s';
		case GD_D_MO_Y:
			return 'd' . $datecharacter . 'm' . $datecharacter . 'Y H:i:s';
		case GD_D_MN_Y:
			return 'd' . $datecharacter . 'M' . $datecharacter . 'Y H:i:s';
		case GD_Y_MO_D:
			return 'Y' . $datecharacter . 'm' . $datecharacter . 'd H:i:s';
		case GD_Y_MN_D:
			return 'Y' . $datecharacter . 'M' . $datecharacter . 'd H:i:s';
		default:
			return 'Y' . $datecharacter . 'm' . $datecharacter . 'd H:i:s';
	}
}

/**
 * Get_cacti_version Generic function to get the cacti version. Used as part of Cacti's lib
 * functionality.
 *
 * @return string The string version.
 *
 * @deprecated 1.3
 */
function get_cacti_version() {
	static $version = '';

	if ($version == '') {
		$version = trim(db_fetch_cell('SELECT cacti FROM version LIMIT 1'));
	}

	return $version;
}

/**
 * Get_cacti_version_text Return the cacti version text including beta moniker. Used as part of
 * Cacti's lib functionality.
 *
 * @param bool $include_version The include version.
 *
 * @return string The string version.
 */
function get_cacti_version_text($include_version = true) {
	if ($include_version) {
		return trim(__('Version %s %s', CACTI_VERSION, (defined('CACTI_VERSION_BETA') ? __('- Beta %s', constant('CACTI_VERSION_BETA')):'')));
	} else {
		return trim(__('%s %s', CACTI_VERSION, (defined('CACTI_VERSION_BETA') ? __('- Beta %s', constant('CACTI_VERSION_BETA')):'')));
	}
}

/**
 * Get_cacti_cli_version() {. Used as part of Cacti's lib functionality.
 *
 * @return string The resulting string.
 */
function get_cacti_cli_version() {
	$dbversion = get_cacti_version();
	$version = get_cacti_version_text(false);
	return $version . ' (DB: ' . $dbversion . ')';
}

/**
 * Compare Cacti version numbers. Used as part of Cacti's lib functionality.
 *
 * @param string $version1 The version1.
 * @param string $version2 The version2.
 * @param string $operator The operator.
 *
 * @return bool The result of the comparison.
 */
function cacti_version_compare($version1, $version2, $operator = '>') {
	if ($version1 == 'new_install') {
		$version1 = CACTI_VERSION;
	}

	$length   = max(cacti_sizeof(explode('.', $version1)), cacti_sizeof(explode('.', $version2)));
	$version1 = version_to_decimal($version1, $length);
	$version2 = version_to_decimal($version2, $length);

	switch ($operator) {
		case '<':
			if ($version1 < $version2) {
				return true;
			}
			break;
		case '<=':
			if ($version1 <= $version2) {
				return true;
			}
			break;
		case '>=':
			if ($version1 >= $version2) {
				return true;
			}
			break;
		case '>':
			if ($version1 > $version2) {
				return true;
			}
			break;
		case '==':
			if ($version1 == $version2) {
				return true;
			}
			break;
		default:
			return version_compare($version1, $version2, $operator);
	}
	return false;
}

/**
 * Convert version string to decimal. Used as part of Cacti's lib functionality.
 *
 * @param string $version Version to convert.
 * @param int $length Length of output.
 *
 * @return int|string Int|string.
 *
 * @deprecated 1.3.0 Use version_to_bits instead
 * @phpstan-return ($hex is true ? string : int)
 */
function version_to_decimal($version, $length = 1) {
	$newver = '';
	$minor  = '';

	$parts = explode('.', $version);
	foreach($parts as $part) {
		if (is_numeric($part)) {
			$part = substr('00' . $part, -2);
			$newver .= $part;
		} else {
			$minor = substr($part, -1);
			$major = substr($part, 0, strlen($part)-1);
			$major = substr('00' . $major, -2);
			$newver .= $major;
		}
	}

	if (cacti_sizeof($parts) < $length) {
		$i = cacti_sizeof($parts);
		while($i < $length) {
			$newver .= '00';
			$i++;
		}
	}

	if ($minor != '') {
		$int = ord($minor);
	} else {
		$int = 0;
	}

	return @hexdec($newver) * 1000 + $int;
}

/**
 * Obtains the dns information for a host. Used as part of Cacti's lib functionality.
 *
 * @param string $hostname The hostname.
 * @param mixed $type The type.
 *
 * @return mixed Mixed.
 */
function cacti_gethostinfo($hostname, $type = DNS_ALL) {
	return dns_get_record($hostname, $type);
}

/**
 * A ip/ipv6 replacement for php's gethostbyname function. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $hostname The hostname.
 * @param mixed $type The type.
 *
 * @return string The hostname.
 */
function cacti_gethostbyname($hostname, $type = '') {
	if ($type == '') {
		$type = DNS_A + DNS_AAAA;
	}

	if ($type != DNS_AAAA) {
		$host = gethostbyname($hostname);
		if ($host !== $hostname) {
			return $host;
		}
	}

	$return = cacti_gethostinfo($hostname, $type);

	if (cacti_sizeof($return)) {
		foreach($return as $record) {
			switch($record['type']) {
			case 'A':
				return $record['ip'];
				break;
			case 'AAAA':
				return $record['ipv6'];
				break;
			}
		}
	}

	return $hostname;
}

/**
 * Retrieves the nonsystem data input. Used as part of Cacti's lib functionality.
 *
 * @param int $data_input_id The data input ID.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function get_nonsystem_data_input($data_input_id) {
	global $hash_system_data_inputs;

	$diid = db_fetch_cell_prepared('SELECT id FROM data_input
		WHERE hash NOT IN ("' . implode('","', $hash_system_data_inputs) . '")
		AND id = ?',
		array($data_input_id));

	return $diid;
}

/**
 * Retrieves the rrdtool version. Used as part of Cacti's lib functionality.
 *
 * @param bool $force The force.
 *
 * @return string The resulting string.
 */
function get_rrdtool_version($force = false) {
	static $version = '';

	if ($version == '' || $force) {
		$version = str_replace('rrd-', '', str_replace('.x', '.0', read_config_option('rrdtool_version', $force) ?: read_default_config_option('rrdtool_version') ?: '1.5.0' ));
	}

	return $version;
}

/**
 * Retrieve the installed RRDtool capability level used by the installer.
 *
 * @return string|false The resulting string.
 */
function get_installed_rrdtool_version() {
	global $rrdtool_versions;

	$version = get_rrdtool_binary_version();

	return $version === false ? false : get_supported_rrdtool_version($version, $rrdtool_versions);
}

/**
 * Read the exact release from the configured binary. Refresh when its path changes.
 * Cache failed detection too, so repeated checks do not spawn another process.
 *
 * @param bool $force Retry detection after replacing the binary at the same path.
 * @return string|false The exact release, or false when detection fails.
 */
function get_rrdtool_binary_version($force = false) {
	static $path = null;
	static $version = false;

	$rrdtool = read_config_option('path_rrdtool');

	if ($force || $path !== $rrdtool) {
		$path = $rrdtool;
		$version = false;

		if (!empty($rrdtool)) {
			$shell = shell_exec(cacti_escapeshellarg($rrdtool) . ' -v 2>&1');

			if ($shell && preg_match('/^RRDtool ([0-9]+\.[0-9]+\.[0-9]+)(?:\s|$)/', $shell, $matches)) {
				$version = $matches[1];
			}
		}
	}

	return $version;
}

/**
 * Map a binary release to a configured capability level without losing its
 * exact version or returning a value absent from the installer's dropdown.
 *
 * @param string $installed_version The exact release reported by RRDtool.
 * @param array $supported_versions Supported capability levels and labels.
 * @return string|false The supported level, or false below the supported floor.
 */
function get_supported_rrdtool_version($installed_version, $supported_versions) {
	$version = false;

	foreach ($supported_versions as $supported_version => $label) {
		if (cacti_version_compare($supported_version, $installed_version, '<=')) {
			$version = $supported_version;
		}
	}

	return $version;
}

/**
 * Retrieves the MD5 hash. Used as part of Cacti's lib functionality.
 *
 * @param string $path The path.
 *
 * @return string The resulting string.
 */
function get_md5_hash($path) {
	$md5 = 0;

	if (db_table_exists('poller_resource_cache')) {
		$md5 = db_fetch_cell_prepared('SELECT md5sum
			FROM poller_resource_cache
			WHERE `path` = ?',
			array($path));
	}

	if (empty($md5)) {
		if (file_exists($path)) {
			$md5 = md5_file($path);
		} elseif (file_exists(__DIR__ . '/../' . $path)) {
			$md5 = md5_file(__DIR__ . '/../' . $path);
		}
    }

	return $md5;
}

/**
 * Retrieves the include relpath. Used as part of Cacti's lib functionality.
 *
 * @param string $path The path.
 *
 * @return string The resulting string.
 */
function get_include_relpath($path) {
	global $config;
	$basePath = rtrim($config['base_path'],'/') . '/';

	$npath = '';
	if (file_exists($path)) {
		$npath = str_replace($basePath, '', $path);
	} elseif (file_exists($basePath . $path)) {
		$npath = $path;
	} elseif (debounce_run_notification('missing:' . $path)) {
		$npath = str_replace($basePath, '', $path);

		cacti_log(sprintf('WARNING: Key Cacti Include File %s missing.  Please locate and replace this file', $config['base_path'] . '/' . $npath), false, 'WEBUI');

		admin_email(__('Cacti System Warning'), __('WARNING:  Key Cacti Include File %s missing.  Please locate and replace this file', $config['base_path'] . '/' . $npath));
	}

	return $npath;
}

/**
 * Formatted output of javascript include with MD5 hash for uniqueness. Used as part of Cacti's
 * lib functionality.
 *
 * @param string $path Path to include.
 * @param boolean $async Load asynchronously.
 *
 * @return string String.
 */
function get_md5_include_js($path, $async = false) {
	global $config;

	$relpath = get_include_relpath($path);
	if (empty($relpath)) {
		return '';
	}

	if ($async) {
		return '<script type=\'text/javascript\' ' . CactiSecureHeaders::getNonceAttribute() . ' src=\'' . $config['url_path'] . $relpath . '?' . get_md5_hash($path) . '\' async></script>' . PHP_EOL;
	} else {
		return '<script type=\'text/javascript\' ' . CactiSecureHeaders::getNonceAttribute() . ' src=\'' . $config['url_path'] . $relpath . '?' . get_md5_hash($path) . '\'></script>' . PHP_EOL;
	}
}

/**
 * Formatted output of stylesheet include with MD5 hash for uniqueness. Used as part of Cacti's
 * lib functionality.
 *
 * @param string $path Path to include.
 *
 * @return string String.
 */
function get_md5_include_css($path) {
	global $config;

	$relpath = get_include_relpath($path);
	if (empty($relpath)) {
		return '';
	}

	return '<link href=\''. $config['url_path'] . $relpath . '?' . get_md5_hash($relpath) . '\' type=\'text/css\' rel=\'stylesheet\'>' . PHP_EOL;
}

/**
 * Determines whether resource writable. Used as part of Cacti's lib functionality.
 *
 * @param string $path The path.
 *
 * @return bool True on success, false otherwise.
 */
function is_resource_writable($path) {
	if (empty($path)) {
		return false;
	}

	if ($path[strlen($path)-1] == '/') {
		return is_resource_writable($path . uniqid(mt_rand()) . '.tmp');
	}

	if (file_exists($path)) {
		if (($f = @fopen($path, 'a'))) {
			fclose($f);

			return true;
		}

		return false;
	}

	if (($f = @fopen($path, 'w'))) {
		fclose($f);
		unlink($path);

		return true;
	}

	return false;
}

/**
 * Recursively change ownership of files/directories. It should be noted that this function exits
 * on the first failure that it finds and returns false. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $path Path to be updated.
 * @param string|integer $uid String or integer of user to set.
 * @param string|integer $gid String or integer of group to set.
 *
 * @return bool Bool.
 */
function recursive_chown($path, $uid, $gid) {
	$d = opendir($path);

	if ($d === false) {
		return false;
	}

	while (($file = readdir($d)) !== false) {
		$fullpath = $path . '/' . $file;

		/* a link can lead to a file outside of the path */
		if ($file == '.' || $file == '..' || is_link($fullpath)) {
			continue;
		}

		if (is_dir($fullpath)) {
			$success = recursive_chown($fullpath, $uid, $gid);
		} else {
			$success = chown($fullpath, $uid) && chgrp($fullpath, $gid);
		}

		if (!$success) {
			closedir($d);

			return false;
		}
	}

	closedir($d);

	return chown($path, $uid) && chgrp($path, $gid);
}

/**
 * Verifies that a theme exists. If the theme does exist return its name, otherwise returns the
 * default theme. Used as part of Cacti's lib functionality.
 *
 * @param string|null $theme The theme.
 * @param string $defaultTheme The defaulttheme.
 *
 * @return string String.
 */
function get_validated_theme($theme, $defaultTheme) {
	global $config;
	if (isset($theme) && strlen($theme)) {
		$themePath = $config['base_path'] . '/include/themes/' . $theme . '/main.css';
		if (file_exists($themePath)) {
			return $theme;
		}
	}

	return $defaultTheme;
}

/**
 * ****************** THIS FUNCTION DOESN'T APPEAR TO BE USED ANYWHERE *********************
 * Verifies that a language exists. If the language does exist, returns its name, otherwise
 * returns the default language.
 *
 * @param string $language The language.
 * @param string $defaultLanguage The defaultlanguage.
 *
 * @return string String.
 */
function get_validated_language($language, $defaultLanguage) {
	if (isset($language) && strlen($language)) {
		return $language;
	}

	return $defaultLanguage;
}

/**
 * Attempts to return the currently running user via a number of methods. Used as part of Cacti's
 * lib functionality.
 *
 * @return string String.
 */
function get_running_user() {
	global $config;

	static $tmp_user = '';

	if (empty($tmp_user)) {
		if (function_exists('posix_geteuid')) {
			$tmp_user = posix_getpwuid(posix_geteuid())['name'];
		}
	}

	if (empty($tmp_user)) {
		$tmp_file = tempnam(sys_get_temp_dir(), 'uid'); $f_owner = '';

		if (is_resource_writable($tmp_file)) {
			if (file_exists($tmp_file)) {
				unlink($tmp_file);
			}

			file_put_contents($tmp_file, 'cacti');

			$f_owner = fileowner($tmp_file);
			$f_source = 'file';

			if (file_exists($tmp_file)) {
				unlink($tmp_file);
			}
		}

		if (empty($f_owner) && function_exists('posix_getuid')) {
			$f_owner = posix_getuid();
			$f_source = 'posix';
		}

		if (!empty($f_owner) && function_exists('posix_getpwuid1')) {
			$f_array = posix_getpwuid($f_owner);
			if (isset($f_array['name'])) {
				$tmp_user = $f_array['name'];
			}
		}

		if (empty($tmp_user)) {
			exec('id -nu', $o, $r);
			if ($r == 0) {
				$tmp_user = trim($o['0']);
			}
		}

		/* Code left here for future development, don't think it is right ***
		 *
		if (empty($tmp_user) && !empty($f_owner) && is_readable('/etc/passwd'))
		{
			exec(sprintf('grep :%s: /etc/passwd | cut -d: -f1', (int) $uid), $o, $r);
			if ($r == 0) {
				$tmp_user = 'passwd-' . trim($o['0']);
			}
		}
		 */

		// Easy way first
		if (empty($tmp_user)) {
			$user = get_current_user();
			if ($user != '') {
				$tmp_user = $user;
			}
		}

		// Fallback method
		if (empty($tmp_user)) {
			$user = getenv('USERNAME');
			if ($user != '') {
				$tmp_user = $user;
			}

			if (empty($tmp_user)) {
				$user = getenv('USER');
				if ($user != '') {
					$tmp_user = $user;
				}
			}
		}
	}

	return (empty($tmp_user) ? 'apache' : $tmp_user);
}

/**
 * Returns a string for debugging purposes. Used as part of Cacti's lib functionality.
 *
 * @return string String.
 */
function get_debug_prefix() {
	$dateTime = new DateTime('NOW');
	$dateTime = $dateTime->format('Y-m-d H:i:s.u');

	return sprintf('<[ %s | %7d ]> -- ', $dateTime, getmypid());
}

/**
 * Gets the current client addr This function relies on an administrator to set the appropriate
 * proxy headers that are allowed in the `config.php` include. When $trusted_proxies lists any
 * address, the headers count only in requests from a listed proxy. Used as part of Cacti's lib
 * functionality.
 *
 * @return string|false String|false.
 */
function get_client_addr() {
	global $config, $allowed_proxy_headers;

	$proxy_headers = (isset($config['proxy_headers']) ? $config['proxy_headers'] : []);

	if ($proxy_headers === true) {
		$proxy_headers = $allowed_proxy_headers;
	} elseif (is_array($proxy_headers) && is_array($allowed_proxy_headers)) {
		$proxy_headers = array_intersect($proxy_headers, $allowed_proxy_headers);
	}

	if (!is_array($proxy_headers)) {
		$proxy_headers = [];
	}

	if (!empty($config['trusted_proxies']) && is_array($config['trusted_proxies'])) {
		return cacti_proxied_client_addr($proxy_headers, $config['trusted_proxies']);
	}

	if (!in_array('REMOTE_ADDR', $proxy_headers)) {
		$proxy_headers[] = 'REMOTE_ADDR';
	}

	$client_addr = false;
	foreach ($proxy_headers as $header) {
		if (!empty($_SERVER[$header])) {
			$header_ips = explode(',', $_SERVER[$header]);
			foreach ($header_ips as $header_ip) {
				/* proxies separate the addresses with ', ' */
				$header_ip = trim($header_ip);

				if (!empty($header_ip)) {
					if (!filter_var($header_ip, FILTER_VALIDATE_IP)) {
						cacti_log('ERROR: Invalid remote client IP Address found in header (' . $header . ').', false, 'AUTH', POLLER_VERBOSITY_DEBUG);
					} else {
						$client_addr = $header_ip;
						cacti_log('DEBUG: Using remote client IP Address found in header (' . $header . '): ' . $client_addr . ' (' . $_SERVER[$header] . ')', false, 'AUTH', POLLER_VERBOSITY_DEBUG);
						break 2;
					}
				}
			}
		}
	}

	return $client_addr;
}

/**
 * Gets the client address of a request when $trusted_proxies is in use. Each proxy appends the
 * address it saw to the forwarded header, so the header is read from its end: the first address
 * that is not a listed proxy is the client, and what precedes it came from the client itself. A
 * header with an entry that is not an address is skipped. Used as part of Cacti's lib
 * functionality.
 *
 * @param array $headers The forwarded headers that config.php allows, as $_SERVER keys.
 * @param array $trusted The configured $trusted_proxies entries.
 *
 * @return string|false The client address, or false when the web server reports none.
 */
function cacti_proxied_client_addr($headers, $trusted) {
	$remote = isset($_SERVER['REMOTE_ADDR']) ? trim($_SERVER['REMOTE_ADDR']) : '';

	if (!filter_var($remote, FILTER_VALIDATE_IP)) {
		return false;
	}

	if (!cacti_https_proxy_trusted($remote, $trusted)) {
		return $remote;
	}

	foreach ($headers as $header) {
		if ($header == 'REMOTE_ADDR' || empty($_SERVER[$header])) {
			continue;
		}

		foreach (array_reverse(explode(',', $_SERVER[$header])) as $address) {
			$address = trim($address);

			if ($address === '') {
				continue;
			}

			if (!filter_var($address, FILTER_VALIDATE_IP)) {
				cacti_log('ERROR: Invalid remote client IP Address found in header (' . $header . ').', false, 'AUTH', POLLER_VERBOSITY_DEBUG);

				continue 2;
			}

			if (!cacti_https_proxy_trusted($address, $trusted)) {
				cacti_log('DEBUG: Using remote client IP Address found in header (' . $header . '): ' . $address . ' (' . $_SERVER[$header] . ')', false, 'AUTH', POLLER_VERBOSITY_DEBUG);

				return $address;
			}
		}
	}

	return $remote;
}

/**
 * Extracts all the base Cacti tables from the cacti.sql file in the base Cacti directory. Used as
 * part of Cacti's lib functionality.
 *
 * @return array An array of results.
 */
function get_cacti_base_tables() {
	global $config;

	$base_tables = array();

	if (file_exists($config['base_path'] . '/cacti.sql')) {
		$schema = file($config['base_path'] . '/cacti.sql');
	} else {
		return $base_tables;
	}

	if (cacti_sizeof($schema)) {
		foreach($schema as $line) {
			if (strpos($line, 'CREATE TABLE') !== false) {
				$table = str_replace(array('CREATE TABLE', '`', '(', ' '), '', $line);
				$base_tables[] = trim($table);
			}
		}
	}

	return $base_tables;
}

/**
 * Handles the cacti pton. Used as part of Cacti's lib functionality.
 *
 * @param string $ipaddr The ipaddr.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function cacti_pton($ipaddr) {
	// Strip out the netmask, if there is one.
	$subnet_pos = strpos($ipaddr, '/');
	if ($subnet_pos) {
		$subnet = substr($ipaddr, $subnet_pos+1);
		$ipaddr = substr($ipaddr, 0, $subnet_pos);
	} else {
		$subnet = null; // No netmask present
	}

	// Convert address to packed format
	$addr = @inet_pton($ipaddr);
	if ($addr === false) {
		return false;
	}

	// Maximum netmask length = same as packed address
	$len = 8*strlen($addr);

	if (!empty($subnet)) {
		if (!is_numeric($subnet)) {
			return false;
		} elseif ($subnet > $len) {
			return false;
		}
	}

	if (!is_numeric($subnet)) {
		$subnet=$len;
	} else {
		$subnet=(int)$subnet;
	}

	// Create a hex expression of the subnet mask
	$mask=str_repeat('f',$subnet>>2);
	switch($subnet&3) {
		case 3:
			$mask.='e';
			break;
		case 2:
			$mask.='c'; break;
		case 1:
			$mask.='8'; break;
	}
	$mask=str_pad($mask,$len>>2,'0');

	// Packed representation of netmask
	$mask=pack('H*',$mask);

	$result = array('ip' => $addr, 'subnet' => $mask);
	return $result;
}

/**
 * Handles the cacti ntop. Used as part of Cacti's lib functionality.
 *
 * @param mixed $addr The addr.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function cacti_ntop($addr) {
	if (empty($addr)) {
		return false;
	}

	if (is_array($addr)) {
		foreach ($addr as $ip) {
			$addr = $ip;
			break;
		}
	}
	return @inet_ntop($addr);
}

/**
 * Handles the cacti ntoc. Used as part of Cacti's lib functionality.
 *
 * @param string $subnet The subnet.
 * @param bool $ipv6 The ipv6.
 *
 * @return int The resulting integer value.
 */
function cacti_ntoc($subnet, $ipv6 = false) {
	$result = false;
	$count = 0;
	foreach(str_split($subnet) as $char) {
		$i = ord($char);
		while (($i & 128) == 128) {
			$count++;
			$i = ($i << 1) % 256;
		}
	}

	return $count;
}

/**
 * Handles the cacti ptoa. Used as part of Cacti's lib functionality.
 *
 * @param string $title The title.
 * @param string $addr The addr.
 *
 * @return void No value is returned.
 */
function cacti_ptoa($title, $addr) {
	// Let's display it as hexadecimal format
	foreach(str_split($addr) as $char) {
		print str_pad(dechex(ord($char)),2,'0',STR_PAD_LEFT);
	}
}

/**
 * Encodes a PHP value for direct inclusion in JavaScript, such as an inline
 * <script> block or a JavaScript event attribute.  The JSON_HEX_* flags turn
 * <, >, &, ' and " into \uXXXX escapes, so a translated string or other value
 * can neither close the script block nor break out of the surrounding quotes.
 * Used as part of Cacti's lib functionality.
 *
 * @param mixed $value The value to encode
 *
 * @return string The JavaScript-safe JSON literal, or null if encoding fails
 */
function cacti_js_encode(mixed $value) : string {
	$encoded = json_encode(
		$value,
		JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
	);

	if ($encoded === false) {
		return 'null';
	}

	// U+2028 and U+2029 are valid JSON but are line terminators in JavaScript;
	// left literal by JSON_UNESCAPED_UNICODE they break an inline <script> parse.
	return str_replace(["\u{2028}", "\u{2029}"], ['\\u2028', '\\u2029'], $encoded);
}

/**
 * Sanitzes a string for inclusion in a CSV file to prevent formula injection. Used as part of
 * Cacti's lib functionality.
 *
 * @param mixed $value (string) The string to be sanitized.
 *
 * @return string (string) The sanitized string.
 */
function cacti_csv_safe($value) {
	if (!is_string($value) && !is_numeric($value)) {
		return $value;
	}

	$value = (string)$value;

	// Strip leading whitespace and control characters that spreadsheets
	// skip before a formula-start trigger (OWASP CSV injection): the ASCII
	// ones, then whole UTF-8 no-break spaces and byte-order marks, which are
	// matched as complete sequences so other characters keep their bytes.
	$trimmed = $value;

	do {
		$before  = $trimmed;
		$trimmed = ltrim($trimmed, " \t\n\r\0\x0B\f");

		foreach (array("\xC2\xA0", "\xEF\xBB\xBF") as $prefix) {
			if (strncmp($trimmed, $prefix, strlen($prefix)) === 0) {
				$trimmed = (string)substr($trimmed, strlen($prefix));
			}
		}
	} while ($trimmed !== $before);

	if (is_numeric($trimmed)) {
		return $value;
	}

	// Tab and CR are formula-start triggers themselves, so check them on the
	// raw first character, which the strip above removes.
	if ($value !== '' && in_array($value[0], array("\t", "\r"), true)) {
		return "'" . $value;
	}

	if ($trimmed !== '' && in_array($trimmed[0], array('=', '+', '-', '@'), true)) {
		return "'" . $value;
	}

	return $value;
}

/**
 * Writes a single RFC-4180 CSV row after applying spreadsheet formula protection
 * to each cell via cacti_csv_safe().
 *
 * @param resource $handle Open stream resource to write the CSV row to.
 * @param array    $fields Raw field values for the row.
 *
 * @return int|false Bytes written by fputcsv(), or false on failure.
 */
function cacti_csv_write_row($handle, array $fields) {
	if (!is_resource($handle)) {
		return false;
	}

	$safe = array();

	foreach ($fields as $field) {
		if ($field === null) {
			$safe[] = '';
		} else {
			$safe[] = (string) cacti_csv_safe($field);
		}
	}

	// fputcsv() writes a lone empty field as a blank line, which CSV readers
	// skip or read back as null; quote it so the record keeps its field.
	if ($safe === array('')) {
		return fwrite($handle, '""' . "\n");
	}

	if (PHP_VERSION_ID >= 70400) {
		return fputcsv($handle, $safe, ',', '"', '');
	}

	return fputcsv($handle, $safe);
}

/**
 * Normalizes and validates a CSV header row for CLI device imports.
 *
 * @param array       $raw_header Raw header fields read from the CSV file.
 * @param array       $allowed_map Map of allowed CSV column names.
 * @param string|null $error      Populated with the CLI error message on failure.
 *
 * @return array|false Normalized header array on success, false on validation error.
 */
function cacti_csv_parse_header(array $raw_header, array $allowed_map, ?string &$error = null) {
	if (empty($raw_header)) {
		$error = 'ERROR: file is empty or has no header row.';
		return false;
	}

	$header = array_map('trim', $raw_header);

	if (isset($header[0]) && substr($header[0], 0, 3) === "\xEF\xBB\xBF") {
		$header[0] = substr($header[0], 3);
	}

	if ($header[0] !== 'id') {
		$error = "ERROR: the first CSV column must be 'id'.";
		return false;
	}

	if (count(array_unique($header)) !== count($header)) {
		$error = 'ERROR: CSV column names must be unique.';
		return false;
	}

	foreach ($header as $column) {
		if (!isset($allowed_map[$column])) {
			$error = "ERROR: Unknown CSV column '$column'.";
			return false;
		}
	}

	return $header;
}

/**
 * Validates and converts a single parsed CSV device row.
 *
 * @param array       $row             Parsed CSV row fields.
 * @param array       $header          Normalized CSV header names.
 * @param array       $map             Column-to-override key map.
 * @param int         $line            1-based CSV line number.
 * @param array       $seen_ids        Map of seen device IDs for duplicate detection.
 * @param callable    $id_validator    Callback returning true if device ID is valid.
 * @param callable    $value_converter Callback converting (column, value) or returning false.
 * @param string|null $fatal_error     Populated on fatal row-level errors.
 * @param string|null $warning         Populated when a row is skipped with a warning.
 *
 * @return array Status record: ['status' => 'empty'|'fatal'|'skip'|'ok', ...].
 */
function cacti_csv_validate_device_row(array $row, array $header, array $map, int $line, array &$seen_ids, callable $id_validator, callable $value_converter, ?string &$fatal_error = null, ?string &$warning = null) : array {
	$fatal_error = null;
	$warning     = null;

	if (count($row) === 1 && ($row[0] === null || trim((string) $row[0]) === '')) {
		return array('status' => 'empty');
	}

	if (count($row) !== count($header)) {
		$fatal_error = "ERROR: CSV line $line has " . count($row) . ' field(s); expected ' . count($header) . '.';
		return array('status' => 'fatal');
	}

	$overrides = array();
	$device_id = '';

	foreach ($header as $index => $column) {
		$value = trim((string) $row[$index]);

		if ($column === 'id') {
			if (!$id_validator($value)) {
				$fatal_error = "ERROR: Invalid device id on line $line: ($value)";
				return array('status' => 'fatal');
			}

			if (isset($seen_ids[$value])) {
				$fatal_error = "ERROR: Duplicate device id on line $line: ($value)";
				return array('status' => 'fatal');
			}

			$seen_ids[$value] = true;
			$device_id        = $value;
			continue;
		}

		if ($value === '') {
			continue;
		}

		$converted = $value_converter($column, $value);
		if ($converted === false) {
			$warning = "WARNING: skipping line $line due to invalid value for column '$column'.";
			return array('status' => 'skip');
		}

		$overrides[$map[$column]] = $converted;
	}

	if ($device_id === '') {
		$warning = "WARNING: skipping line $line - missing device id.";
		return array('status' => 'skip');
	}

	return array(
		'status'    => 'ok',
		'device_id' => $device_id,
		'overrides' => $overrides,
	);
}

/**
 * Guard against shell metacharacters smuggled into a data_input.input_string template. The
 * placeholder syntax is <field_name>, never <;rm -rf /;>, so any character outside a placeholder
 * that could be interpreted by a shell is taken as a command-injection attempt. The same regex
 * gates both the GUI save path (data_input.php) and XML/package import (lib/import.php) so the
 * two cannot drift. However, for backward compatibility, we check the setting of allow unsafe
 * metacharacters for administrators that may have historically used simple commands for data
 * input methods including things like ps -ef | grep string | wc -l which have been historically
 * allowed, but are unsafe for web applications. Otherwise, the following are blocked: ; & | ` $ \
 * ' " < > ( ) { } and every control character except tab, which includes newline, carriage-return,
 * NUL and DEL. Tab stays allowed as an argument separator. These cover the original set plus
 * single-quote, double-quote, redirect operators (<>), and subshell delimiters ((){}), which were
 * absent before and allowed bypass payloads such as /bin/sh -c 'id' or cmd > /tmp/x. Placeholder
 * names match [a-zA-Z0-9_]+, the same grammar that generate_data_input_field_sequences() and
 * get_full_script_path() use, so
 * digit-suffixed tokens such as <arg1> and <host_id2> are recognised. Paired surrounding quotes
 * ("<x>" or '<x>') are stripped together with the placeholder so that legitimate shell-arg
 * quoting in templates such as <path_cacti>/scripts/x.php "<reason>" is preserved.
 *
 * @param string $input_string The candidate input_string template.
 *
 * @return bool True if the value is safe to persist.
 */
function cacti_input_string_is_safe($input_string) {
	if ($input_string === '' || $input_string === null) {
		return true;
	}

	$bare = preg_replace(
		'/"<[a-zA-Z0-9_]+>"|\'<[a-zA-Z0-9_]+>\'|<[a-zA-Z0-9_]+>/',
		'',
		$input_string
	);

	// Never allow redirects regardless of metachars setting
	if (strpos($bare, '>') !== false || strpos($bare, '<') !== false) {
		return false;
	}

	// If the Cacti admin permit's unsafe metachars short circuit here
	if (read_config_option('allow_unsafe_metachars') == 'on') {
		return true;
	}

	return !preg_match('/[;&|`$\\\\\'"<>(){}\x00-\x08\x0a-\x1f\x7f]/', $bare);
}

/**
 * Resolve the id of the device whose hostname a cacti_exec() invocation applies to. The binary
 * SNMP paths bracket an IPv6 address for the Net-SNMP target, so the transport brackets are
 * stripped from the lookup key, as the device stores the address without them. Used as part of
 * Cacti's lib functionality.
 *
 * @param string $hostname The hostname that the exec applies to.
 *
 * @return int The device id, or 0 when there is no hostname or no such device.
 */
function cacti_exec_host_id(string $hostname): int {
	$hostname = preg_replace('/^\[([^\]]+)\]$/', '$1', $hostname);

	if ($hostname === '' || !function_exists('db_fetch_cell_prepared')) {
		return 0;
	}

	return (int) db_fetch_cell_prepared('SELECT id
		FROM host
		WHERE hostname = ?
		AND deleted = ""
		LIMIT 1',
		array($hostname));
}

/**
 * Build a credential-redacted, human-readable description of a cacti_exec() invocation for
 * logging. The values following -c, -A and -X (SNMP community string and SNMPv3 auth/priv
 * passphrases) are replaced with [REDACTED] so secrets never reach the log. When the hostname
 * the exec applies to resolves to a device, the line is prefixed with Device[id] so Cacti's log
 * filtering and description resolution work the same way they do for poller output. Used as part
 * of Cacti's lib functionality.
 *
 * @param string $binary The executable path.
 * @param array $args The ordered argument list passed to cacti_exec().
 * @param string $hostname The hostname that the exec applies to, or '' when it applies to none.
 *
 * @return string A single-line, secret-free description safe for cacti_log().
 */
function cacti_exec_log_describe($binary, array $args, string $hostname = '') {
	$parts       = array();
	$redact_next = false;

	foreach ($args as $arg) {
		$arg = (string) $arg;

		if ($redact_next) {
			$parts[]     = '[REDACTED]';
			$redact_next = false;
			continue;
		}

		/*
		 * -c (community), -A (auth passphrase) and -X (priv passphrase) carry secrets. Net-SNMP
		 * accepts the value either split from its flag (-c secret) or attached to it (-csecret),
		 * so redact both forms rather than trusting only the split form cacti_exec() generates.
		 */
		if ($arg === '-c' || $arg === '-A' || $arg === '-X') {
			$parts[]     = $arg;
			$redact_next = true;
			continue;
		}

		if (preg_match('/^-[cAX]./', $arg)) {
			$parts[] = substr($arg, 0, 2) . '[REDACTED]';
			continue;
		}

		$parts[] = $arg;
	}

	$host_id = cacti_exec_host_id($hostname);
	$prefix  = $host_id > 0 ? 'Device[' . $host_id . '] ' : '';

	return $prefix . trim($binary . ' ' . implode(' ', $parts));
}

/**
 * Run an external command via proc_open with a discrete argv array. No shell is involved: the
 * argv array is passed directly to execve(), so shell metacharacters in argument values are
 * inert. Callers must still validate argument semantics (e.g. rrdtool DEF lines) themselves. This
 * is the argv-array counterpart to exec_with_timeout() in lib/poller.php, which accepts a
 * pre-built shell string. Use cacti_exec() when the binary and arguments are known separately;
 * use exec_with_timeout() when migrating legacy shell_exec() callers that already assemble the
 * command string. The argv-array form of proc_open has been available since PHP 7.4, so it is
 * used unconditionally on the PHP 8.2 1.2.x floor without a version gate. Used as part of Cacti's
 * lib functionality.
 *
 * @param string $binary Path to the executable. Must not start with '-'.
 * @param array $args Ordered argument strings (not shell-escaped).
 * @param array& $output Array &$output Receives stdout lines on success; empty array on empty
 *   output.
 * @param string $hostname The hostname applied to.
 * @param mixed $timeout False for 4 hour timeout or seconds before the process is killed (default
 *   30).
 *
 * @return int Exit code, or 255 on spawn failure, error with binary or timeout.
 */
function cacti_exec($binary, array $args = array(), array &$output = array(), $hostname = '', $timeout = 30) {
	$log  = true;

	// Ensure buffers flush automatically
	if (PHP_SAPI === 'cli') {
		ini_set('implicit_flush', true);
	}

	// Warnings for a device are only logged when it is debugged or the log level asks for them
	if ($hostname !== '') {
		$host_id = cacti_exec_host_id($hostname);

		if ($host_id > 0) {
			$log_level = read_config_option('spine_log_level') ?? 0;

			if (is_device_debug_enabled($host_id)) {
				$log = true;
			} elseif ($log_level < 2) {
				$log = false;
			}
		}
	}

	// Blocking assumes a timeout of 4 hours
	if ($timeout === false) {
		$timeout  = 3600 * 4;
	}

	if (!is_string($binary) || trim($binary) === '') {
		return 255;
	}

	if (strpos(trim($binary), '-') === 0) {
		cacti_log('ERROR: cacti_exec() rejected binary starting with dash: ' . $binary, false, 'SYSTEM');
		return 255;
	}

	$argv = array_merge(array($binary), array_values($args));

	$descriptors = array(
		0 => array('pipe', 'r'),
		1 => array('pipe', 'w'),
		2 => array('pipe', 'w'),
	);

	$process = proc_open($argv, $descriptors, $pipes);

	if (!is_resource($process)) {
		if ($log) {
			cacti_log('WARNING: ' . cacti_exec_log_describe($binary, $args, $hostname) . ' failed to spawn (cacti_exec)', false, 'SYSTEM');
		}

		return 255;
	}

	fclose($pipes[0]);
	stream_set_blocking($pipes[1], false);
	stream_set_blocking($pipes[2], false);

	$stdout    = '';
	$stderr    = '';
	$budget    = (int) round(((float) $timeout) * 1000000);
	$remaining = $budget;
	$exit      = null;

	while ($remaining > 0) {
		$read   = array($pipes[1], $pipes[2]);
		$write  = array();
		$except = array();

		/* $timeout is a maximum idle gap, not a total runtime cap: the budget
		 * refills whenever the child produces output, so a long but actively
		 * streaming response (a large snmpbulkwalk) is never killed mid-stream and
		 * is only reaped after a genuine silent stall. Split the budget into whole
		 * seconds + microseconds and never sleep a fixed slice, so a child that
		 * answers in 2ms returns in 2ms rather than waiting out a floor. */
		$sec   = (int) ($remaining / 1000000);
		$usec  = $remaining % 1000000;
		$start = microtime(true);
		@stream_select($read, $write, $except, $sec, $usec);

		$chunk_out = (string) stream_get_contents($pipes[1]);
		$chunk_err = (string) stream_get_contents($pipes[2]);
		$stdout   .= $chunk_out;
		$stderr   .= $chunk_err;

		$status = proc_get_status($process);

		/* proc_get_status() returns false on a dead handle. Preserve a valid
		 * exitcode while it is observable because a later status read or
		 * proc_close() can return -1 after the child has already been reaped. Do
		 * not leave the loop merely because the pipes reached EOF: a child can be
		 * mid-reap for a few milliseconds after its output ends, and reading its
		 * status in that window reports it still running, so keep polling until it
		 * actually stops rather than mistaking the gap for a timeout. */
		if (!is_array($status) || empty($status['running'])) {
			if (is_array($status) && isset($status['exitcode']) && $status['exitcode'] >= 0) {
				$exit = (int) $status['exitcode'];
			}

			break;
		}

		if ($chunk_out !== '' || $chunk_err !== '') {
			/* Output refills the idle budget; only a silent stretch counts down. */
			$remaining = $budget;
		} else {
			/* No output this pass. Yield briefly so an EOF or non-blocking pipe
			 * cannot peg a CPU and so a just-terminated child has time to be reaped
			 * before the next status read, then charge the whole idle slice (select
			 * wait + yield) against the countdown so a genuinely silent child still
			 * times out. */
			usleep(2000);
			$remaining -= (int) ((microtime(true) - $start) * 1000000);
		}
	}

	$stdout .= (string) stream_get_contents($pipes[1]);
	$stderr .= (string) stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	$status = proc_get_status($process);

	if (is_array($status) && !empty($status['running'])) {
		if (isset($status['pid']) && function_exists('posix_kill')) {
			posix_kill($status['pid'], 9);
		}

		proc_terminate($process, 9);
		proc_close($process);

		if ($log) {
			cacti_log('WARNING: ' . cacti_exec_log_describe($binary, $args, $hostname) . ' timed out after ' . $timeout . 's (cacti_exec)', false, 'SYSTEM');
		}

		return 1;
	}

	if ($exit === null && is_array($status) && isset($status['exitcode']) && $status['exitcode'] >= 0) {
		$exit = (int) $status['exitcode'];
	}

	$close_exit = proc_close($process);

	if ($exit === null) {
		$exit = $close_exit;
	}

	if (!empty($stderr) && $log) {
		cacti_log('WARNING: ' . cacti_exec_log_describe($binary, $args, $hostname) . ' stderr: ' . trim($stderr) . ' (cacti_exec)', false, 'SYSTEM', POLLER_VERBOSITY_LOW);
	}

	$stdout  = rtrim($stdout, "\n");
	$output  = ($stdout === '') ? array() : explode("\n", $stdout);

	return $exit;
}

/**
 * Run a command and return stdout as a single string. Convenience wrapper around cacti_exec() for
 * callers that previously used shell_exec() and expect a string return value.
 *
 * @param string $binary The binary.
 * @param array $args The args.
 * @param string $hostname The hostname applied to.
 * @param int $timeout The timeout.
 *
 * @return string|false Stdout on exit code 0, false on failure.
 */
function cacti_exec_string($binary, array $args = array(), string $hostname = '', int $timeout = 30) {
	$output = array();
	$exit   = cacti_exec($binary, $args, $output, $hostname, $timeout);

	return ($exit === 0) ? implode("\n", $output) : false;
}

/**
 * Handles the cacti sizeof. Used as part of Cacti's lib functionality.
 *
 * @param mixed $array The array.
 *
 * @return int The resulting integer value.
 */
function cacti_sizeof($array) {
	return ($array === false || !is_array($array)) ? 0 : sizeof($array);
}

/**
 * Handles the cacti count. Used as part of Cacti's lib functionality.
 *
 * @param mixed $array The array.
 *
 * @return int The resulting integer value.
 */
function cacti_count($array) {
	return ($array === false || !is_array($array)) ? 0 : count($array);
}

/**
 * Determines whether function enabled. Used as part of Cacti's lib functionality.
 *
 * @param string $name The name.
 *
 * @return bool True on success, false otherwise.
 */
function is_function_enabled($name) {
	return function_exists($name) &&
		!in_array($name, array_map('trim', explode(',', (string) ini_get('disable_functions'))), true);
}

/**
 * Determines whether page AJAX. Used as part of Cacti's lib functionality.
 *
 * @return bool True on success, false otherwise.
 */
function is_page_ajax() {
	if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest' ) {
		return true;
	}

	return false;
}

/**
 * Handles the raise AJAX permission denied. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function raise_ajax_permission_denied() {
	if (is_page_ajax()) {
		header('HTTP/1.1 401 ' . __('Permission Denied'));
		print __('You are not permitted to access this section of Cacti.') . '  ' . __('If you feel that this is an error. Please contact your Cacti Administrator.');
		exit;
	}
}

/**
 * Create a Cacti session from the settings set by the administrator. Used as part of Cacti's lib
 * functionality.
 *
 * @param bool $regenerate If you are logging in for the first time, regenerate the token.
 *
 * @return bool Null.
 */
function cacti_session_start($regenerate = false) {
	global $config;

	/* initialize php session */
	if (!function_exists('session_name')) {
		die('PHP Session Management is missing, please install PHP Session module');
	}

	if (session_status() === PHP_SESSION_NONE) {
		$session_restart = '';

		session_name($config['cacti_session_name']);
	} else {
		$session_restart = 're';
	}

	if ($regenerate) {
		$session_data = cacti_session_regenerate();
	}

	if (session_status() === PHP_SESSION_NONE) {
		$session_result = session_start($config['cookie_options']);
	} else {
		$session_result = true;
	}

	/* restore the session data after regeneration */
	if ($regenerate) {
		$_SESSION = $session_data;
	}

	if (!$session_result) {
		cacti_log('Session "' . session_id() . '" ' . $session_restart . 'start failed! ' . cacti_debug_backtrace('', false, false, 0, 1), false, 'WARNING:');
	}
}

/**
 * This function will regenerate a session token in cases where the user logs in for the first
 * time, or their session token has existed too long. We forcibly destroy old session data as it
 * will remove the entry from the Cacti sessions table immediately thus reducing the number of
 * inactive sessions in the sessions table. Used as part of Cacti's lib functionality.
 *
 * @return array The prior sessions data.
 */
function cacti_session_regenerate() {
	if (session_status() === PHP_SESSION_ACTIVE) {
		$session_data = $_SESSION;
		session_regenerate_id(true);

		return $session_data;
	}

	return array();
}

/**
 * Closes the open Cacti session if it is open it can be re-opened afterwards in the case after a
 * long running query. Used as part of Cacti's lib functionality.
 *
 * @return void Null.
 */
function cacti_session_close() {
	session_write_close();
}

/**
 * Tests an address against the trusted proxy list. Entries may be a plain IPv4 or IPv6 address
 * or a CIDR range such as 10.0.0.0/8. Addresses are compared in binary form, so equivalent IPv6
 * spellings match, while an IPv4-mapped IPv6 address never matches a bare IPv4 entry. A
 * malformed entry matches nothing. Used as part of Cacti's lib functionality.
 *
 * @param mixed $address The address to test, normally REMOTE_ADDR.
 * @param mixed $trusted The configured $trusted_proxies entries.
 *
 * @return bool True when the address matches a trusted entry.
 */
function cacti_https_proxy_trusted($address, $trusted) {
	if (!is_string($address) || $address === '' || !is_array($trusted)) {
		return false;
	}

	$address_bin = @inet_pton($address);

	foreach ($trusted as $entry) {
		if (!is_string($entry)) {
			continue;
		}

		$entry = trim($entry);

		if ($entry === '') {
			continue;
		}

		$slash  = strpos($entry, '/');
		$prefix = null;

		if ($slash !== false) {
			$bits = substr($entry, $slash + 1);

			if (!preg_match('/^[0-9]{1,3}$/', $bits)) {
				continue;
			}

			$prefix = (int) $bits;
			$entry  = substr($entry, 0, $slash);
		}

		$entry_bin = @inet_pton($entry);

		if ($address_bin === false || $entry_bin === false) {
			continue;
		}

		/* 4 bytes for IPv4, 16 for IPv6: never match across families */
		if (strlen($address_bin) !== strlen($entry_bin)) {
			continue;
		}

		$width = strlen($address_bin) * 8;

		if ($prefix === null) {
			$prefix = $width;
		} elseif ($prefix > $width) {
			continue;
		}

		$bytes = intdiv($prefix, 8);
		$rest  = $prefix % 8;

		if (substr($address_bin, 0, $bytes) !== substr($entry_bin, 0, $bytes)) {
			continue;
		}

		if ($rest > 0) {
			$mask = (0xff << (8 - $rest)) & 0xff;

			if ((ord($address_bin[$bytes]) & $mask) !== (ord($entry_bin[$bytes]) & $mask)) {
				continue;
			}
		}

		return true;
	}

	return false;
}

/**
 * Determines whether the browser reached Cacti over HTTPS. Direct TLS is read from
 * $_SERVER['HTTPS'], where an unset, empty, 'off' or '0' value means plain HTTP. TLS that ends at
 * a reverse proxy counts only when $proxy_headers is enabled. When $trusted_proxies lists any
 * address, the request must also come from one of them; from anyone else X-Forwarded-Proto and
 * X-Forwarded-Ssl are client input. An empty $trusted_proxies keeps the earlier behaviour of
 * honouring the forwarded headers whenever $proxy_headers is enabled. With several hops, the proto
 * added by the nearest proxy (the rightmost value) decides. Used as part of Cacti's lib
 * functionality.
 *
 * @return bool True when the connection is HTTPS.
 */
function cacti_is_https() {
	global $config;

	if (isset($_SERVER['HTTPS'])) {
		$https = strtolower(trim((string) $_SERVER['HTTPS']));

		if ($https !== '' && $https !== 'off' && $https !== '0') {
			return true;
		}
	}

	if (empty($config['proxy_headers'])) {
		return false;
	}

	$trusted = (isset($config['trusted_proxies']) && is_array($config['trusted_proxies'])) ? $config['trusted_proxies'] : array();

	if (cacti_sizeof($trusted)) {
		$remote = isset($_SERVER['REMOTE_ADDR']) ? trim((string) $_SERVER['REMOTE_ADDR']) : '';

		if (!cacti_https_proxy_trusted($remote, $trusted)) {
			return false;
		}
	}

	/* An explicit proto decides; X-Forwarded-Ssl is the fallback for
	 * proxies that send only that header. */
	$proto = isset($_SERVER['HTTP_X_FORWARDED_PROTO']) ? explode(',', (string) $_SERVER['HTTP_X_FORWARDED_PROTO']) : array('');
	$proto = strtolower(trim(end($proto)));

	if ($proto !== '') {
		return ($proto === 'https');
	}

	$ssl = isset($_SERVER['HTTP_X_FORWARDED_SSL']) ? strtolower(trim((string) $_SERVER['HTTP_X_FORWARDED_SSL'])) : '';

	return ($ssl === 'on');
}

/**
 * Destroys the login current session. Used as part of Cacti's lib functionality.
 *
 * @return void Null.
 */
function cacti_session_destroy() {
	session_unset();
	session_destroy();
}

/**
 * Allows for settings an arbitrary cookie name and value used for CSRF protection.
 *
 * @param mixed $session The session.
 * @param mixed $val The val.
 *
 * @return void Null.
 */
function cacti_cookie_set($session, $val) {
	global $config;

	if (isset($config['cookie_options']['cookie_domain'])) {
		$domain = $config['cookie_options']['cookie_domain'];
	} else {
		$domain = '';
	}

	$secure = cacti_is_https();

	if (version_compare(PHP_VERSION, '7.3', '>=')) {
		$options = array(
			'path'     => $config['url_path'],
			'expires'  => time() + 3600,
			'domain'   => $domain,
			'secure'   => $secure,
			'httponly' => true,
			'samesite' => 'Strict'
		);

		setcookie($session, $val, $options);
	} else {
		setcookie($session, $val, time() + 3600, $config['url_path'], $domain, $secure, true);
	}
}

/**
 * Clears the Cacti and the 'keep me logged in' cookies. Used as part of Cacti's lib
 * functionality.
 *
 * @return void Null.
 */
function cacti_cookie_logout() {
	global $config;

	if (isset($config['cookie_options']['cookie_domain'])) {
		$domain = $config['cookie_options']['cookie_domain'];
	} else {
		$domain = '';
	}

	$secure = cacti_is_https();

	if (version_compare(PHP_VERSION, '7.3', '>=')) {
		$options = array(
			'path'     => $config['url_path'],
			'expires'  => time() - 3600,
			'domain'   => $domain,
			'secure'   => $secure,
			'httponly' => true,
			'samesite' => 'Strict'
		);

		setcookie(session_name(), '', $options);
		setcookie('cacti_remembers', '', $options);
	} else {
		setcookie(session_name(), '', time() - 3600, $config['url_path'], $domain, $secure, true);
		setcookie('cacti_remembers', '', time() - 3600, $config['url_path'], $domain, $secure, true);
	}

	unset($_COOKIE[$config['cacti_session_name']]);
}

/**
 * Sets the cacti 'keep me logged in' cookie. Used as part of Cacti's lib functionality.
 *
 * @param string $user The user.
 * @param int $realm The realm.
 * @param string $nssecret The nssecret.
 *
 * @return void Null.
 */
function cacti_cookie_session_set($user, $realm, $nssecret) {
	global $config;

	if (isset($config['cookie_options']['cookie_domain'])) {
		$domain = $config['cookie_options']['cookie_domain'];
	} else {
		$domain = '';
	}

	$secure = cacti_is_https();

	$_SESSION['cacti_remembers'] = true;

	if (version_compare(PHP_VERSION, '7.3', '>=')) {
		$options = array(
			'path'     => $config['url_path'],
			'expires'  => time() + (86400*30),
			'domain'   => $domain,
			'secure'   => $secure,
			'httponly' => true,
			'samesite' => 'Strict'
		);

		setcookie('cacti_remembers', $user . ',' . $realm . ',' . $nssecret, $options);
	} else {
		setcookie('cacti_remembers', $user . ',' . $realm . ',' . $nssecret, time() + (86400*30), $config['url_path'], $domain, $secure, true);
	}
}

/**
 * Logs out of Cacti and the remember me session. Used as part of Cacti's lib functionality.
 *
 * @return void Null.
 */
function cacti_cookie_session_logout() {
	global $config;

	if (isset($config['cookie_options']['cookie_domain'])) {
		$domain = $config['cookie_options']['cookie_domain'];
	} else {
		$domain = '';
	}

	$secure = cacti_is_https();

	if (version_compare(PHP_VERSION, '7.3', '>=')) {
		$options = array(
			'path'     => $config['url_path'],
			'expires'  => time() - 3600,
			'domain'   => $domain,
			'secure'   => $secure,
			'httponly' => true,
			'samesite' => 'Strict'
		);

		setcookie('cacti_remembers', '', $options);
	} else {
		setcookie('cacti_remembers', '', time() - 3600, $config['url_path'], $domain, $secure, true);
	}
}

/**
 * Set the PHP timezone to the browsers timezone if enabled. Used as part of Cacti's lib
 * functionality.
 *
 * @return void Null.
 */
function cacti_browser_zone_set() {
	if (cacti_browser_zone_enabled()) {
		if (isset($_SESSION['sess_browser_php_tz'])) {
			ini_set('date.timezone', $_SESSION['sess_browser_php_tz']);
			putenv('TZ=' . $_SESSION['sess_browser_system_tz']);
		}
	}
}

/**
 * Set the PHP timezone to the systems timezone. Used as part of Cacti's lib functionality.
 *
 * @return void Null.
 */
function cacti_system_zone_set() {
	if (cacti_browser_zone_enabled()) {
		if (isset($_SESSION['sess_php_tz'])) {
			ini_set('date.timezone', $_SESSION['sess_php_tz']);
			putenv('TZ=' . $_SESSION['sess_system_tz']);
		}
	}
}

/**
 * Handles the cacti browser zone enabled. Used as part of Cacti's lib functionality.
 *
 * @return bool True on success, false otherwise.
 */
function cacti_browser_zone_enabled() {
	$system_setting = read_config_option('client_timezone_support');

	if (empty($system_setting)) {
		return false;
	} else {
		$user_setting = read_user_setting('client_timezone_support', '0');

		if (empty($user_setting)) {
			return false;
		}

		return true;
	}
}

/**
 * Returns the MySQL time zone names that contain a search term, for the time zone autocomplete
 * of the Site and Data Collector forms. mysql.time_zone_name is stored as utf8mb3, which can not
 * be compared with a 4-byte character, and no zone name has one, so such a term or one that is
 * not valid UTF-8 matches nothing. Used as part of Cacti's lib functionality.
 *
 * @param string $term The text the user typed.
 *
 * @return array The matching zones as label and value pairs.
 */
function cacti_time_zone_matches($term) {
	if (!is_string($term) || preg_match('/[\x{10000}-\x{10FFFF}]/u', $term) !== 0) {
		return array();
	}

	return db_fetch_assoc_prepared('SELECT Name AS label, Name AS `value`
		FROM mysql.time_zone_name
		WHERE Name LIKE ?
		ORDER BY Name
		LIMIT ' . read_config_option('autocomplete_rows'),
		array('%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $term) . '%'));
}

/**
 * Given an offset in minutes, attempt to set a PHP date.timezone. There are some oddballs that we
 * have to accommodate. Used as part of Cacti's lib functionality.
 *
 * @param mixed $gmt_offset The gmt offset.
 *
 * @return void Null.
 */
function cacti_time_zone_set($gmt_offset) {
	if (!cacti_browser_zone_enabled()) {
		return;
	}

	$hours     = floor($gmt_offset / 60);
	$remaining = $gmt_offset % 60;

	if (!isset($_SESSION['sess_php_tz'])) {
		$_SESSION['sess_php_tz']    = ini_get('date.timezone');
		$_SESSION['sess_system_tz'] = getenv('TZ');
	}

	$zone = timezone_name_from_abbr('', $gmt_offset);

	if ($remaining == 0) {
		putenv('TZ=GMT' . ($hours > 0 ? '-':'+') . abs($hours));

		$sys_offset = 'GMT' . ($hours > 0 ? '-':'+') . abs($hours);

		if ($zone !== false) {
			$php_offset = $zone;
			ini_set('date.timezone', $zone);
		} else {
			// Adding the rounding function as some timezones are Etc/GMT+5.5 which is
			// not supported in PHP yet.
			$php_offset = 'Etc/GMT' . ($hours > 0 ? '-':'+') . abs(round($hours));
			ini_set('date.timezone', 'Etc/GMT' . ($hours > 0 ? '-':'+') . abs(round($hours)));
		}

		$_SESSION['sess_browser_system_tz'] = $sys_offset;
		$_SESSION['sess_browser_php_tz']    = $php_offset;
	} else {
		$time = ($hours > 0 ? '-':'+') . abs($hours) . ':' . substr('00' . $remaining, -2);

		if ($zone === false) {
			switch($time) {
				case '+3:30':
					$zone = 'IRST';
					break;
				case '+4:30':
					$zone = 'IRDT';
					break;
				case '+5:30':
					$zone = 'IST';
					break;
				case '+5:45':
					$zone = 'NPT';
					break;
				case '+6:30':
					$zone = 'CCT';
					break;
				case '+9:30':
					$zone = 'ACST';
					break;
				case '+10:30':
					$zone = 'ACDT';
					break;
				case '+8:45':
					$zone = 'ACWST';
					break;
				case '+12:45':
					$zone = 'CHAST';
					break;
				case '+13:45':
					$zone = 'CHADT';
					break;
				case '-3:30':
					$zone = 'NST';
					break;
				case '-2:30':
					$zone = 'NDT';
					break;
				case '-9:30':
					$zone = 'MART';
					break;
			}

			if ($zone !== false) {
				$zone = timezone_name_from_abbr($zone);
			}
		}

		$php_offset = $zone;
		$sys_offset = 'GMT' . $time;

		putenv('TZ=GMT' . $time);

		if ($zone != '') {
			ini_set('date.timezone', $zone);
		}

		$_SESSION['sess_browser_system_tz'] = $sys_offset;
		$_SESSION['sess_browser_php_tz']    = $php_offset;
	}
}

/**
 * Returns the debounce intervals an administrator can choose for an
 * Administrative Notification, in seconds.  An interval of 0 sends every
 * occurrence.
 *
 * @return array Interval seconds keyed to their display text.
 */
function admin_notification_intervals() {
	return array(
		0      => __('Always Notify'),
		600    => __('%d Minutes', 10),
		1200   => __('%d Minutes', 20),
		1800   => __('%d Minutes', 30),
		3600   => __('1 Hour'),
		7200   => __('%d Hours', 2),
		14400  => __('%d Hours', 4),
		28800  => __('%d Hours', 8),
		43200  => __('%d Hours', 12),
		86400  => __('1 Day'),
		604800 => __('1 Week'),
	);
}

/**
 * Returns the known core Administrative Notifications, so that each one is
 * listed before it is first raised.  A pattern that ends in '*' matches every
 * notification id that begins with the text before the '*'.
 *
 * @return array Notification Patterns keyed to their English description and default debounce interval.
 */
function admin_notification_known() {
	return array(
		'poller_heartbeat_*'          => array('Data Collector in Heartbeat Mode', 1800),
		'poller_down:*'               => array('Data Collector Hostname Not Resolvable', 7200),
		'poller_out_of_sync:*'        => array('Data Collector Out of Sync with the Poller Interval', 0),
		'poller_overrun_processes:*'  => array('Data Collector Processes Overrunning the Polling Cycle', 0),
		'poller_output_not_empty:*'   => array('Data Collector Poller Output Table Not Empty', 0),
		'poller_spine_path_invalid:*' => array('Data Collector Spine Path Invalid', 0),
		'poller_max_runtime:*'        => array('Data Collector Maximum Runtime Exceeded', 0),
		'poller_run_takeover:*'       => array('Data Collector Earlier Run Ended by the Next Start', 3600),
		'poller_cycle_exceeded:*'     => array('Data Collector Polling Cycle Exceeded the Poller Interval', 0),
		'poller_interval_mismatch'    => array('Data Source Step Lower than the Poller Interval', 0),
		'boost_auto_enabled'          => array('Boost Enabled Automatically for Multiple Data Collectors', 0),
		'boost_overrun'               => array('Boost Poller Overrun Detected', 0),
		'boost_shared_rrd_path'       => array('Boost Found Data Sources Sharing an RRD File', 0),
		'boost_failure:queue'         => array('Boost Processing Failure', 86400),
		'boost_failure:urgent'        => array('Boost Processing Failure Needing Urgent Attention', 300),
		'cactid_started:*'            => array('Cacti Daemon Started', 0),
		'cactid_terminated:*'         => array('Cacti Daemon Terminated', 0),
		'db_offline'                  => array('Main Cacti Database Offline or in Recovery', 7200),
		'missing:*'                   => array('Key Cacti Include File Missing', 7200),
		'page_error_*'                => array('Cacti Page Generated a Fatal Error', 7200),
		'plugin_disabled:*'           => array('Plugin Disabled Due to an Error', 0),
		'mpf_*'                       => array('Plugin Hook Function Missing', 7200),
		'realm_collision:*'           => array('Plugin Realm Filename Collision', 86400),
		'ldap_search_account'         => array('LDAP Search Account Rejected or Not Configured', 3600),
		'ldap_directory_error'        => array('LDAP Directory Unreachable or Misconfigured', 3600),
	);
}

/**
 * Splits a Notification Pattern into the text it matches and how it matches.
 * A trailing '*' matches every id that begins with the text, otherwise the
 * id must match exactly.  An id too long to store is matched by its start.
 *
 * @param string $pattern The Notification Pattern.
 *
 * @return array The text to match, and 'prefix' or 'exact'.
 */
function admin_notification_parse_pattern($pattern) {
	$pattern = trim((string) $pattern);

	if (substr($pattern, -1) == '*') {
		return array(substr(rtrim($pattern, '*'), 0, 255), 'prefix');
	}

	if (strlen($pattern) > 255) {
		return array(substr($pattern, 0, 255), 'prefix');
	}

	return array($pattern, 'exact');
}

/**
 * Returns the Notification Pattern as it is shown and entered.
 *
 * @param string $pattern The text the pattern matches.
 * @param string $match_type 'prefix' or 'exact'.
 *
 * @return string The pattern, ending in '*' when it matches by prefix.
 */
function admin_notification_format_pattern($pattern, $match_type) {
	return $pattern . ($match_type == 'prefix' ? '*' : '');
}

/**
 * Finds the known core Administrative Notification an id belongs to.
 *
 * @param string $id The notification id.
 *
 * @return array|false The Notification Pattern, English description and default interval, or false.
 */
function admin_notification_known_entry($id) {
	$id = (string) $id;

	foreach (admin_notification_known() as $pattern => $details) {
		list($text, $match_type) = admin_notification_parse_pattern($pattern);

		if (($match_type == 'exact' && $id === $text) || ($match_type == 'prefix' && strncmp($id, $text, strlen($text)) === 0)) {
			return array('pattern' => $pattern, 'name' => $details[0], 'frequency' => $details[1]);
		}
	}

	return false;
}

/**
 * Returns the id of the Data Collector this process runs on.
 *
 * @return int The poller id, 1 for the main Cacti server.
 */
function admin_notification_poller_id() {
	global $config;

	return (int) ($config['poller_id'] ?? 1);
}

/**
 * Returns the database connection the Administrative Notifications use.  A
 * remote Data Collector that is online uses the main Cacti database, so that
 * the settings, totals and Reset of Console > Configuration > Admin
 * Notifications apply to it.  Otherwise, including a remote Data Collector
 * that is offline, the default connection is used.
 *
 * @return mixed The connection, or false for the default connection.
 */
function admin_notification_db() {
	global $config, $remote_db_cnn_id;

	/* an upgrade works on the database it upgrades */
	if (defined('IN_CACTI_INSTALL')) {
		return false;
	}

	if (($config['poller_id'] ?? 1) > 1 && ($config['connection'] ?? '') == 'online' && is_object($remote_db_cnn_id)) {
		return $remote_db_cnn_id;
	}

	return false;
}

/**
 * Returns the key of a notification id in admin_notifications_state.  It is
 * an index key, not a security control.
 *
 * @param string $id The notification id.
 *
 * @return string A 32 character key.
 */
function admin_notification_hash($id) {
	return hash('xxh128', (string) $id);
}

/**
 * Reports whether a plugin pattern would capture an id Cacti raises: one a
 * core pattern matches, or a prefix that covers a core pattern.  Patterns
 * compare without regard to case, as the database compares them.
 *
 * @param string $text The text of the pattern.
 * @param string $match_type 'exact' or 'prefix'.
 *
 * @return bool True when the pattern is reserved for Cacti.
 */
function admin_notification_is_reserved($text, $match_type) {
	$text = strtolower((string) $text);

	if (admin_notification_known_entry($text) !== false) {
		return true;
	}

	if ($match_type == 'prefix') {
		foreach (array_keys(admin_notification_known()) as $known) {
			$known_text = strtolower(admin_notification_parse_pattern($known)[0]);

			if (strncmp($known_text, $text, strlen($text)) === 0) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Reports whether the Administrative Notification tables are present.  They
 * are absent while the code is newer than the database, during an upgrade.
 *
 * @param bool $reset Forget the cached answers.
 *
 * @return bool True when the tables exist.
 */
function admin_notifications_available($reset = false) {
	static $available = array();

	if ($reset) {
		$available = array();
	}

	$db  = admin_notification_db();
	$key = is_object($db) ? 'main' : 'default';

	if (!isset($available[$key])) {
		/* asked directly, as db_table_exists() keeps an answer from before an upgrade created the tables */
		$available[$key] = db_fetch_cell("SHOW TABLES LIKE 'admin_notifications'", '', false, $db) && db_fetch_cell("SHOW TABLES LIKE 'admin_notifications_state'", '', false, $db);
	}

	return $available[$key];
}

/**
 * Determines what raised a notification: the directory name of the plugin
 * whose file called debounce_run_notification(), or core.
 *
 * @param array $trace A backtrace whose first frame is the call to debounce_run_notification().
 *
 * @return string The plugin name, or 'core'.
 */
function admin_notification_caller_source($trace) {
	$file = str_replace('\\', '/', (string) ($trace[0]['file'] ?? ''));

	if ($file !== '' && preg_match('#/plugins/([A-Za-z0-9_\-]+)/#', $file, $matches)) {
		return $matches[1];
	}

	return 'core';
}

/**
 * Reports whether the name and pattern of a notification are fixed, and it
 * can not be deleted: those Cacti registers itself.
 *
 * @param array $notification The admin_notifications row.
 *
 * @return bool True for a registered core notification.
 */
function admin_notification_is_fixed($notification) {
	return ($notification['source'] ?? '') == 'core' && ($notification['discovered'] ?? '') != 'on';
}

/**
 * Registers an Administrative Notification Pattern if it is not yet
 * registered.  A pattern another source already owns is left alone, unless
 * it was only discovered and the administrator has not changed it.
 * Settings an administrator has changed are never replaced.
 *
 * @param string $pattern The notification id, or a pattern ending in '*' that matches every id beginning with it.
 * @param string $name The English description, empty for 'Discovered Debounce'.
 * @param int $frequency The debounce interval in seconds, 0 to send every occurrence.
 * @param string $source 'core' or the plugin name.
 * @param bool $enabled Whether the notification is sent.
 * @param bool $replace Replace the name and interval of a registration the administrator has not changed.
 * @param bool $discovered The pattern is an id discovered when it was raised, rather than a registration.
 *
 * @return bool True when the pattern is registered to the source.
 */
function admin_notification_register($pattern, $name = '', $frequency = 0, $source = 'core', $enabled = true, $replace = false, $discovered = false) {
	list($text, $match_type) = admin_notification_parse_pattern($pattern);

	if ($text === '' || !admin_notifications_available()) {
		return false;
	}

	$db     = admin_notification_db();
	$name   = substr($name === '' ? 'Discovered Debounce' : (string) $name, 0, 128);
	$source = substr((string) $source, 0, 64);

	db_execute_prepared('INSERT IGNORE INTO admin_notifications
		(pattern, match_type, name, source, enabled, frequency, discovered)
		VALUES (?, ?, ?, ?, ?, ?, ?)',
		array($text, $match_type, $name, $source, $enabled ? 'on' : '', max(0, (int) $frequency), $discovered ? 'on' : ''),
		true, $db);

	if (db_affected_rows($db) > 0) {
		return true;
	}

	$existing = db_fetch_row_prepared('SELECT id, source, discovered, custom
		FROM admin_notifications
		WHERE pattern = ?
		AND match_type = ?',
		array($text, $match_type), true, $db);

	if (!is_array($existing) || !cacti_sizeof($existing)) {
		return false;
	}

	$unclaimed = $existing['discovered'] == 'on' && $existing['custom'] != 'on';

	/* a pattern core or another plugin owns is never taken over */
	if ($existing['source'] != $source && !($unclaimed && !$discovered)) {
		return false;
	}

	if ($replace && !$discovered) {
		db_execute_prepared('UPDATE admin_notifications
			SET name = IF(custom = "on", name, ?),
				frequency = IF(custom = "on", frequency, ?),
				source = ?,
				discovered = ""
			WHERE id = ?',
			array($name, max(0, (int) $frequency), $source, $existing['id']),
			true, $db);
	}

	return true;
}

/**
 * Registers every known core Administrative Notification that is not yet
 * registered.
 *
 * @return void No value is returned.
 */
function admin_notification_register_known() {
	foreach (admin_notification_known() as $pattern => $details) {
		admin_notification_register($pattern, $details[0], $details[1], 'core');
	}
}

/**
 * Finds the Administrative Notification Pattern that matches an id.  An
 * exact pattern is preferred, then the longest matching prefix.
 *
 * @param string $id The notification id.
 *
 * @return array The id, enabled and frequency of the pattern, or an empty array.
 */
function admin_notification_find($id) {
	$notification = db_fetch_row_prepared('SELECT id, enabled, frequency
		FROM admin_notifications
		WHERE (match_type = "exact" AND pattern = ?)
		OR (match_type = "prefix" AND pattern != "" AND LEFT(?, CHAR_LENGTH(pattern)) = pattern)
		ORDER BY match_type = "exact" DESC, CHAR_LENGTH(pattern) DESC
		LIMIT 1',
		array((string) $id, (string) $id), true, admin_notification_db());

	return is_array($notification) ? $notification : array();
}

/**
 * Decides whether an Administrative Notification is sent now.  The id is
 * matched to its Notification Pattern, whose status and debounce interval
 * an administrator sets under Console > Configuration > Admin
 * Notifications.  An id that no pattern matches is registered as a
 * 'Discovered Debounce' with the caller's interval.  Each id is debounced
 * separately, so a notification for one Data Collector does not suppress
 * the same notification for another.
 *
 * @param mixed $id The notification id.
 * @param int $frequency The debounce interval in seconds used when the id is first registered.  0 sends every occurrence.
 *
 * @return bool True when the notification should be sent, false otherwise.
 */
function debounce_run_notification($id, $frequency = 7200) {
	$id = (string) $id;

	if (!admin_notifications_available()) {
		return debounce_run_notification_legacy($id, $frequency);
	}

	$db           = admin_notification_db();
	$now          = time();
	$notification = admin_notification_find($id);

	if (!cacti_sizeof($notification)) {
		$known = admin_notification_known_entry($id);

		if ($known !== false) {
			admin_notification_register($known['pattern'], $known['name'], $known['frequency'], 'core');
		} else {
			$source = admin_notification_caller_source(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1));

			admin_notification_register($id, '', $frequency, $source, true, false, true);
		}

		$notification = admin_notification_find($id);

		/* the database is unavailable, so keep the notification flowing */
		if (!cacti_sizeof($notification)) {
			return true;
		}
	}

	db_execute_prepared('UPDATE admin_notifications
		SET total_logged = total_logged + 1, last_logged = ?
		WHERE id = ?',
		array($now, $notification['id']), true, $db);

	$hash      = admin_notification_hash($id);
	$frequency = (int) $notification['frequency'];

	/* a remote Data Collector that can not reach the main database keeps its counts for poller_recovery.php to send */
	$pending = ($db === false && admin_notification_poller_id() > 1) ? 1 : 0;

	/* every id the pattern matches is recorded, so its instances can be counted */
	$recorded = db_execute_prepared('INSERT INTO admin_notifications_state
		(hash, notification_id, instance, last_logged, pending_logged)
		VALUES (?, ?, ?, ?, ?)
		ON DUPLICATE KEY UPDATE notification_id = VALUES(notification_id), last_logged = VALUES(last_logged),
			pending_logged = pending_logged + VALUES(pending_logged)',
		array($hash, $notification['id'], substr($id, 0, 1024), $now, $pending), true, $db);

	if ($notification['enabled'] != 'on') {
		return false;
	}

	/* an id whose state could not be written sends, as a failed lookup does */
	if ($recorded === false) {
		return true;
	}

	/* claim the send atomically, so concurrent processes send it once per interval */
	$claimed = db_execute_prepared('UPDATE admin_notifications_state
		SET last_sent = ?
		WHERE hash = ?
		AND (? <= 0 OR last_sent = 0 OR CAST(last_sent AS SIGNED) < CAST(? AS SIGNED) - ?)',
		array($now, $hash, $frequency, $now, $frequency), true, $db);

	/* a claim that could not be written sends, as a failed lookup does */
	$send = $frequency <= 0 || $claimed === false || db_affected_rows($db) > 0;

	if ($send) {
		db_execute_prepared('UPDATE admin_notifications
			SET total_sent = total_sent + 1, last_sent = ?
			WHERE id = ?',
			array($now, $notification['id']), true, $db);

		if ($pending) {
			db_execute_prepared('UPDATE admin_notifications_state
				SET pending_sent = pending_sent + 1
				WHERE hash = ?',
				array($hash), true, $db);
		}
	}

	return $send;
}

/**
 * Removes Administrative Notification Patterns, and the debounce state of
 * their ids.
 *
 * @param array $ids The admin_notifications ids.
 *
 * @return void No value is returned.
 */
function admin_notification_delete($ids) {
	$ids = array_values(array_filter(array_map('intval', (array) $ids)));

	if (!cacti_sizeof($ids)) {
		return;
	}

	$db     = admin_notification_db();
	$sql_in = implode(',', array_fill(0, cacti_sizeof($ids), '?'));

	db_execute_prepared("DELETE FROM admin_notifications_state
		WHERE notification_id IN ($sql_in)",
		$ids, true, $db);

	db_execute_prepared("DELETE FROM admin_notifications
		WHERE id IN ($sql_in)",
		$ids, true, $db);
}

/**
 * Removes the Administrative Notification Patterns a plugin registered or
 * that were discovered from its files.
 *
 * @param string $source The plugin name.
 * @param string $pattern A single Notification Pattern, or empty for all of them.
 *
 * @return void No value is returned.
 */
function admin_notification_unregister($source, $pattern = '') {
	if ($source === '' || $source === 'core' || !admin_notifications_available()) {
		return;
	}

	$db = admin_notification_db();

	if ($pattern !== '') {
		list($text, $match_type) = admin_notification_parse_pattern($pattern);

		$ids = db_fetch_assoc_prepared('SELECT id
			FROM admin_notifications
			WHERE BINARY source = ?
			AND pattern = ?
			AND match_type = ?',
			array($source, $text, $match_type), true, $db);
	} else {
		$ids = db_fetch_assoc_prepared('SELECT id
			FROM admin_notifications
			WHERE BINARY source = ?',
			array($source), true, $db);
	}

	admin_notification_delete(is_array($ids) ? array_column($ids, 'id') : array());
}

/**
 * The settings based debounce used until the database is upgraded with the
 * admin_notifications table.
 *
 * @param mixed $id The ID.
 * @param int $frequency The frequency.
 *
 * @return bool True on success, false otherwise.
 */
function debounce_run_notification_legacy($id, $frequency = 7200) {
	$key = 'debounce_' . md5($id);

	/* debounce admin emails */
	$last = read_config_option($key);
	$now  = time();

	/* one-time migration: for ids short enough that the pre-md5 key
	   (substr('debounce_' . $id, 0, 50)) was never truncated, fall back to that
	   legacy key so an existing debounce window is still honored. A truncated
	   (long) id can not be identified from the legacy key, so those windows reset. */
	if ($last == '' && strlen('debounce_' . $id) <= 50) {
		$last = read_config_option('debounce_' . $id);
	}

	/* default to unset */
	$last_timestamp = '';

	if ($last != '' && is_numeric($last)) {
		$last_timestamp = $last;
	} elseif ($last != '') {
		$last = json_decode($last, true);

		/* a stored payload with a missing or non-numeric timestamp is treated as
		   unset, so the subtraction below can not TypeError on PHP 8 */
		if (isset($last['timestamp']) && is_numeric($last['timestamp'])) {
			$last_timestamp = $last['timestamp'];
		}
	}

	if (empty($last_timestamp) || $now - $last_timestamp > $frequency) {
		$current = array(
			'id'        => $id,
			'timestamp' => $now,
			'frequency' => $frequency
		);

		$encoded = json_encode($current);

		/* settings.value is varchar(4096); the id here is only a human-readable
		   diagnostic (the md5 key is authoritative), so trim it if a very long id
		   would overflow the column and fail the write. */
		if ($encoded === false || strlen($encoded) > 4096) {
			$current['id'] = substr((string) $id, 0, 512);
			$encoded       = json_encode($current);

			if ($encoded === false) {
				$current['id'] = '';
				$encoded       = json_encode($current);
			}
		}

		set_config_option($key, $encoded);

		return true;
	}

	return false;
}

/**
 * Handles the cacti unserialize. Used as part of Cacti's lib functionality.
 *
 * @param string $strobj The strobj.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function cacti_unserialize($strobj) {
	if ($strobj === null || $strobj === '') {
		return false;
	}

	return @unserialize($strobj, array('allowed_classes' => false));
}

/**
 * Handles the cacti format ipv6 colon. Used as part of Cacti's lib functionality.
 *
 * @param string $address The address.
 *
 * @return string The resulting string.
 */
function cacti_format_ipv6_colon($address) {
	if (strpos((string) $address, '[') !== false) {
		return $address;
	}

	/* validate a link-local address without its zone index, fe80::1%eth0 */
	$ip_only = (string) $address;

	if (preg_match('/^(.+)%[A-Za-z0-9_.-]+$/', $ip_only, $matches)) {
		$ip_only = $matches[1];
	}

	if (!filter_var($ip_only, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
		return $address;
	}

	if (strpos($address, ':') !== false) {
		return '[' . $address . ']';
	}

	return($address);
}

/**
 * Check whether a candidate path resolves to a location inside a given base directory. Both paths
 * are resolved via realpath() so symlinks and relative components are handled. Windows notes: -
 * comparison is case-insensitive (NTFS is case-preserving but not case-sensitive). - both
 * backslashes and forward slashes are normalised to '/' before the comparison. - the long-path
 * prefixes "\\?\" and "\\?\UNC\" that realpath may return for deep trees or UNC shares are
 * stripped so a candidate returned in extended form still matches a base in classic form (and
 * vice versa). - UNC shares ("\\server\share\path") are supported. The leading "\\" is preserved
 * as "//" after slash normalisation so the prefix check still discriminates "//server/share" from
 * "//server/shareX". Used as part of Cacti's lib functionality.
 *
 * @param string $candidate The path to test.
 * @param string $base The base directory that must contain it.
 *
 * @return bool True when $candidate is strictly inside $base.
 */
function cacti_path_is_within($candidate, $base) {
	/* realpath() throws a ValueError for a NUL byte */
	if (!is_string($candidate) || strpos($candidate, "\0") !== false) {
		return false;
	}

	$resolved = realpath($candidate);

	if ($resolved === false) {
		return false;
	}

	$base_resolved = realpath($base);

	if ($base_resolved === false) {
		return false;
	}

	if (DIRECTORY_SEPARATOR === '\\') {
		$resolved      = cacti_normalize_windows_path($resolved);
		$base_resolved = cacti_normalize_windows_path($base_resolved);
	}

	return strpos($resolved, $base_resolved . '/') === 0 || $resolved === $base_resolved;
}

/**
 * Internal helper for cacti_path_is_within. Lowercases the path for case-insensitive comparison,
 * converts all backslashes to forward slashes, strips Windows long-path prefixes (\\?\UNC\
 * becomes \\, \\?\ is removed), and trims trailing slashes. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $path A path already passed through realpath().
 *
 * @return string Normalised path suitable for strpos comparison.
 */
function cacti_normalize_windows_path($path) {
	$lower = strtolower((string) $path);

	/* Long-path prefixes. Strip \\?\UNC\ first so the remaining \\ is
	 * preserved for UNC share comparison; then strip bare \\?\ (which
	 * only wraps drive-letter paths for filesystem APIs). */
	if (strpos($lower, '\\\\?\\unc\\') === 0) {
		$lower = '\\\\' . substr($lower, 8);
	} elseif (strpos($lower, '\\\\?\\') === 0) {
		$lower = substr($lower, 4);
	}

	$lower = str_replace('\\', '/', $lower);

	/* Drop trailing slashes except for a lone '/' (drive-root case). */
	if (strlen($lower) > 1) {
		$lower = rtrim($lower, '/');
	}

	return $lower;
}

/**
 * Redirect to the default if the HTTP_REFERER is empty. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $default The default to redirect to unless.
 *
 * @return void No value is returned.
 */
function cacti_header($default = 'index.php') {
	$save_url = validate_redirect_url($_SERVER['HTTP_REFERER'] ?? $default, $default);

	header('Location: ' . $save_url);
	exit;
}

/**
 * Redirect to a validated URL. Uses validate_redirect_url() to ensure the target is safe before
 * sending the Location header. Falls back to $default when the URL is empty or fails validation.
 * Used as part of Cacti's lib functionality.
 *
 * @param string $url Target URL (empty to use HTTP_REFERER).
 * @param string $default Fallback URL when input is empty or invalid.
 * @param int $status HTTP status code for the redirect.
 *
 * @return void (exits after sending the header).
 */
function cacti_redirect($url = '', $default = 'index.php', $status = 302) {
	$safe_url = validate_redirect_url(
		!empty($url) ? $url : (isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : $default),
		$default
	);

	header('Location: ' . $safe_url, true, $status);
	exit;
}

/**
 * Replace sensitive values in an associative array. Walks the array recursively and replaces any
 * value whose key matches a known sensitive name (password, token, community, etc.) with
 * '[REDACTED]'. Safe for logging request data or debug dumps. Used as part of Cacti's lib
 * functionality.
 *
 * @param mixed $data Array to redact (non-arrays returned unchanged).
 *
 * @return mixed The redacted copy.
 */
function cacti_redact_sensitive($data) {
	if (!is_array($data)) {
		return $data;
	}

	$redacted = array();

	foreach ($data as $key => $value) {
		$redacted[$key] = cacti_is_sensitive_key($key)
			? '[REDACTED]'
			: (is_array($value) ? cacti_redact_sensitive($value) : $value);
	}

	return $redacted;
}

/**
 * Returns true if the given key name suggests the value holds a secret (password, token, SNMP
 * community, etc.). Exposed so callers that log a single "$key => $value" pair (for example the
 * poller cache diff log) can redact without building an intermediate array. Used as part of
 * Cacti's lib functionality.
 *
 * @param mixed $key The key.
 *
 * @return bool True on success, false otherwise.
 */
function cacti_is_sensitive_key($key) {
	static $sensitive_keys = array(
		'password', 'pass', 'snmp_password', 'snmp_priv_passphrase',
		'snmp_auth_passphrase', 'rsa_private_key', 'secret',
		'auth_key', 'priv_key', 'token', 'cookie', 'community',
		'snmp_community', 'specific_password', 'ldap_password',
	);

	$lower = strtolower((string) $key);

	foreach ($sensitive_keys as $sk) {
		if ($lower === $sk || strpos($lower, $sk) !== false) {
			return true;
		}
	}

	return false;
}

/**
 * Returns '[REDACTED]' if the key is sensitive, otherwise returns the original value. Companion
 * to cacti_redact_sensitive for scalar log statements. Used as part of Cacti's lib functionality.
 *
 * @param mixed $key The key.
 * @param mixed $value The value.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function cacti_redact_value($key, $value) {
	return cacti_is_sensitive_key($key) ? '[REDACTED]' : $value;
}

/**
 * Execute a callback with a temporary file, then clean up. Creates a temp file via tempnam(),
 * passes its path to $callback, and deletes the file in a finally block regardless of exceptions.
 * Used as part of Cacti's lib functionality.
 *
 * @param string $prefix Prefix for the temp filename.
 * @param callable $callback Receives the temp file path as its argument.
 *
 * @return mixed The return value of $callback, or false on tempnam failure.
 */
function cacti_temp_file($prefix, $callback) {
	$path = tempnam(sys_get_temp_dir(), $prefix);

	if ($path === false) {
		cacti_log('ERROR: cacti_temp_file: tempnam failed', false, 'SYSTEM');
		return false;
	}

	try {
		$result = call_user_func($callback, $path);
	} finally {
		@unlink($path);
	}

	return $result;
}

/**
 * Returns the requested theme name iff it names a real directory under include/themes/ that
 * contains an rrdtheme.php file. Otherwise returns the configured default theme. Root-cause
 * mitigation for LFI via the graph_theme request parameter. basename() on the request value is
 * not sufficient because an attacker who can place files at predictable paths (plugin uploads,
 * session files, log rotation) can satisfy a basename + is_dir check with an attacker-controlled
 * directory. This helper builds the allowlist from the filesystem once per request (cached
 * statically) and rejects anything that is not a genuine shipped theme. Applies to:
 * GHSA-rm7p-qcqm-x5m6 (unauth LFI via graph_theme + rrdtool IPC) GHSA-cx5r-8q6h-r772 (pre-auth
 * LFI via graph_theme). Used as part of Cacti's lib functionality.
 *
 * @param string $requested The raw value from the request.
 *
 * @return string A validated theme name safe for path concatenation.
 */
function cacti_validate_theme($requested) {
	global $config;
	static $valid_themes = null;

	$default = read_config_option('selected_theme');

	if (empty($default)) {
		$default = 'modern';
	}

	if ($valid_themes === null) {
		$valid_themes = array();
		$themes_dir   = $config['base_path'] . '/include/themes';

		if (is_dir($themes_dir)) {
			$entries = scandir($themes_dir);

			if ($entries !== false) {
				foreach ($entries as $entry) {
					if ($entry === '.' || $entry === '..') {
						continue;
					}

					$full = $themes_dir . '/' . $entry;

					if (is_dir($full) && is_file($full . '/rrdtheme.php')) {
						$valid_themes[$entry] = true;
					}
				}
			}
		}
	}

	$requested = basename((string) $requested);

	return isset($valid_themes[$requested]) ? $requested : $default;
}

/**
 * Escape a value for safe insertion into a specific HTML / JS / URL / CSS context. Different
 * contexts require different escape rules. Using the wrong escape (e.g., htmlspecialchars for a
 * JavaScript string) leaves exploitable holes. This helper picks the right primitive per context
 * and fails closed when an unknown context is passed. Root-cause mitigation for context-confusion
 * XSS: GHSA-7gx8-f5q4-86mv (tooltip HTML attr via SNMP description) GHSA-m544-32jr-54xw (JS
 * string via session referer in auth_profile) GHSA-6233-v5hc-6gvf (HTML element via Report Tree
 * titles) GHSA-977w-79m7-xjc4 (HTML element via SNMP data in graph export) GHSA-cfhh-pwvx-gp5g
 * (reflected XSS via rfilter PCRE differential) Usage: print cacti_html_context_escape($value,
 * CACTI_ESC_ELEMENT); print "<a title='" . cacti_html_context_escape($v, CACTI_ESC_ATTR) . "'>";
 * print "var x = '" . cacti_html_context_escape($v, CACTI_ESC_JS_STRING) . "';"; print "<a
 * href='?q=" . cacti_html_context_escape($v, CACTI_ESC_URL) . "'>";. Used as part of Cacti's lib
 * functionality.
 *
 * @param mixed $value The value to escape.
 * @param string $context One of CACTI_ESC_* constants.
 *
 * @return string The escaped value safe for the given context.
 */
function cacti_html_context_escape($value, $context) {
	$value = (string) $value;

	switch ($context) {
		case CACTI_ESC_ELEMENT:
		case CACTI_ESC_ATTR:
			// htmlspecialchars with ENT_QUOTES is safe for both element
			// content and both ' / " quoted attribute values.
			return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

		case CACTI_ESC_JS_STRING:
			// Emit a JSON-encoded string literal body (without the
			// surrounding quotes). Caller supplies the delimiting quotes.
			// JSON_HEX_TAG/APOS/QUOT/AMP keep the result safe inside <script>
			// tags and inside HTML attributes that contain JS.
			$flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE;
			$json  = json_encode($value, $flags);

			if ($json === false) {
				// Fail closed on encode failure.
				return '';
			}

			// Strip the surrounding double quotes; caller owns the delimiters.
			return substr($json, 1, -1);

		case CACTI_ESC_URL:
			// rawurlencode per RFC 3986 (spaces as %20, not +).
			return rawurlencode($value);

		case CACTI_ESC_CSS:
			// Only allow safe chars; escape everything else as \XX hex.
			// Keeps attacker out of style="expression(...)", url(...), etc.
			return preg_replace_callback('/[^a-zA-Z0-9\-\_]/', function ($m) {
				return '\\' . bin2hex($m[0]) . ' ';
			}, $value);

		default:
			// Unknown context — fail closed by escaping aggressively as
			// HTML element content. Preserves safety, alerts on misuse via
			// visibly escaped output.
			return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}
}

/**
 * Returns $column if it exactly matches an entry in $allowed (strict comparison), otherwise
 * returns $default or the first allowlist entry. Root-cause mitigation for ORDER BY SQL injection
 * via unsanitized sort_column request parameters. The allowlist may contain: - bare column names:
 * 'name', 'hostname', 'time' - fully-qualified names: 'h.description', 'dl.host_id' - function
 * expressions: 'INET_ATON(hostname)', 'LENGTH(description)' Callers pass the exact SQL fragment
 * they want to allow. Matching is strict (===), case-sensitive, and whitespace-sensitive. Request
 * values that don't match any allowlist entry fall through to $default. Example (with function
 * expression): $col = cacti_validate_sort_column( get_request_var('sort_column'),
 * array('description', 'hostname', 'INET_ATON(hostname)'), 'description' ); Applies to GHSA-3p6w,
 * GHSA-84q3, GHSA-gp82 and future ORDER BY reports. Used as part of Cacti's lib functionality.
 *
 * @param string $column Requested sort column.
 * @param array $allowed Allowlist of acceptable SQL fragments.
 * @param string $default Fallback when $column is not in $allowed.
 *
 * @return string Safe SQL fragment.
 */
function cacti_validate_sort_column(string $column, array $allowed, string $default = '') : string {
	if (in_array($column, $allowed, true)) {
		return $column;
	}

	return $default !== '' ? $default : (count($allowed) > 0 ? $allowed[0] : 'id');
}

/**
 * Look up a drp_action key in an actions array and return the matching label, html_escape()'d and
 * ready for direct output. The key is used only for the array lookup, so a non-scalar or unknown
 * key yields $default. Plugin hooks (api_plugin_hook_function) may substitute labels containing
 * HTML, so the result is escaped here; callers output it directly without a second html_escape().
 *
 * @param array $actions Associative array mapping drp_action values to labels.
 * @param mixed $drp_action The drp_action key to look up; non-scalar keys yield $default.
 * @param string $default Label to return when the key is absent from the array.
 *
 * @return string The html_escape()'d matched label, or $default.
 */
function escape_page_action(array $actions, $drp_action, string $default = ''): string {
	if (!is_string($drp_action) && !is_int($drp_action)) {
		return $default;
	}

	return html_escape(isset($actions[$drp_action]) ? $actions[$drp_action] : $default);
}

/**
 * Tests whether an address is publicly routable, for cacti_http() callers that must not reach
 * internal services. Loopback, private (RFC 1918, ULA), link-local, shared address space
 * (100.64.0.0/10), unspecified, multicast, reserved, benchmarking, documentation and the other
 * IANA special-purpose ranges are refused. IPv6 is accepted only from global unicast 2000::/3.
 * An IPv4-mapped, IPv4-translated or NAT64 (64:ff9b::/96) address is judged by the IPv4 address
 * it carries. IPv4-compatible (::/96) and 6to4 (2002::/16) addresses are refused whatever they
 * carry, since both are deprecated. The rules match the develop branch's address guard. Used as
 * part of Cacti's lib functionality.
 *
 * @param string $ip An IPv4 or IPv6 address literal, without brackets.
 *
 * @return bool True when the address may be connected to.
 */
function cacti_http_is_public_address($ip) {
	$binary = @inet_pton((string) $ip);

	if ($binary === false) {
		return false;
	}

	if (strlen($binary) === 16) {
		// mapped ::ffff:0:0/96, translated ::ffff:0:0:0/96 and NAT64 64:ff9b::/96 connect to the IPv4 tail
		if (cacti_https_proxy_trusted($ip, array('::ffff:0:0/96', '::ffff:0:0:0/96', '64:ff9b::/96'))) { // NOSONAR special-purpose ranges to refuse, not hosts to connect to
			return cacti_http_is_public_address((string) inet_ntop(substr($binary, 12, 4)));
		}

		$special = array(
			'::/96', '100::/64', '100:0:0:1::/64', '64:ff9b:1::/48', '2001::/23', '2001:db8::/32', // NOSONAR special-purpose ranges to refuse, not hosts to connect to
			'2002::/16', '3fff::/20', '5f00::/16', 'fc00::/7', 'fe80::/10', 'ff00::/8', // NOSONAR special-purpose ranges to refuse, not hosts to connect to
		);

		if (!cacti_https_proxy_trusted($ip, array('2000::/3')) || cacti_https_proxy_trusted($ip, $special)) { // NOSONAR special-purpose ranges to refuse, not hosts to connect to
			return false;
		}
	} else {
		$special = array(
			'0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', // NOSONAR special-purpose ranges to refuse, not hosts to connect to
			'192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', // NOSONAR special-purpose ranges to refuse, not hosts to connect to
			'198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4', // NOSONAR special-purpose ranges to refuse, not hosts to connect to
		);

		if (cacti_https_proxy_trusted($ip, $special)) {
			return false;
		}
	}

	return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

/**
 * Tests whether a URL host is a plain DNS name or an address literal. Percent-encoding, non-ASCII
 * bytes, numeric shorthand such as 2130706433 or 0177.0.0.1 and IPv6 zone ids are refused, since
 * they can be read one way when checked and another way when connected. Internationalized names
 * must be given in their ASCII (xn--) form. Used as part of Cacti's lib functionality.
 *
 * @param string $host The host from parse_url(); an IPv6 literal keeps its brackets.
 *
 * @return bool True when the host is in a canonical spelling.
 */
function cacti_http_is_canonical_host($host) {
	$host = (string) $host;

	if (substr($host, 0, 1) === '[' || substr($host, -1) === ']') {
		return strlen($host) > 2 && $host[0] === '[' && substr($host, -1) === ']'
			&& filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
	}

	if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
		return true;
	}

	if (strlen($host) > 253 || preg_match('/^[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?(\.[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?)*$/iD', $host) !== 1) {
		return false;
	}

	// a final label that is a number in any base is an address to the resolver, not a name
	$last = substr($host, (int) strrpos('.' . $host, '.'));

	return preg_match('/^(0x[0-9a-f]*|[0-9]+)$/iD', $last) !== 1;
}

/**
 * Looks up a name's addresses for cacti_http_public_addresses(). IPv4 addresses come from the
 * system resolver, so names set in the hosts file resolve as they do for any other request; IPv6
 * addresses come from DNS. One family failing does not lose the other. Used as part of Cacti's
 * lib functionality.
 *
 * @param string $name The name to look up.
 *
 * @return array Records in the dns_get_record() shape, with an 'ip' or 'ipv6' key.
 */
function cacti_http_lookup($name) {
	$records = array();

	foreach (@gethostbynamel($name) ?: array() as $ip) {
		$records[] = array('type' => 'A', 'ip' => $ip);
	}

	return array_merge($records, @dns_get_record($name, DNS_AAAA) ?: array());
}

/**
 * Resolves a URL host once and returns its addresses when every one of them is public. A host
 * that answers with both a public and an internal address is refused as a whole. Used as part of
 * Cacti's lib functionality.
 *
 * @param string $host The host from parse_url(); an IPv6 literal keeps its brackets.
 * @param callable|null $lookup Returns dns_get_record() style records for a name; null uses
 *                              cacti_http_lookup(). Tests pass their own so no DNS query is made.
 *
 * @return array The public addresses, or an empty array when there are none or any is not public.
 */
function cacti_http_public_addresses($host, $lookup = null) {
	$bare = trim((string) $host, '[]');

	if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
		$ips = array($bare);
	} else {
		$lookup  = ($lookup === null) ? 'cacti_http_lookup' : $lookup;
		$records = @call_user_func($lookup, $bare);
		$ips     = array();

		foreach (is_array($records) ? $records : array() as $record) {
			if (isset($record['ip'])) {
				$ips[] = $record['ip'];
			} elseif (isset($record['ipv6'])) {
				$ips[] = $record['ipv6'];
			}
		}
	}

	foreach ($ips as $ip) {
		if (!cacti_http_is_public_address($ip)) {
			return array();
		}
	}

	return $ips;
}

/**
 * Rewrites a cacti_http() request so it connects to an address that was already checked, rather
 * than resolving the name a second time when connecting. The name still goes in the Host header
 * and is the name the TLS certificate is checked against. This is the pattern the Remote Data
 * Collector requests use. Used as part of Cacti's lib functionality.
 *
 * @param array $parts The parse_url() parts of the requested URL.
 * @param string $ip The checked address to connect to.
 * @param array $options The stream context options built for the request.
 *
 * @return array The URL to open and the stream context options to open it with.
 */
function cacti_http_pin_request(array $parts, $ip, array $options) {
	$scheme = strtolower($parts['scheme']);
	$port   = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
	$target = (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) ? '[' . $ip . ']' : $ip;

	$url  = $scheme . '://' . $target . ':' . $port;
	$url .= isset($parts['path']) ? $parts['path'] : '/';
	$url .= isset($parts['query']) ? '?' . $parts['query'] : '';

	$options['http']['header'] .= 'Host: ' . $parts['host'] . (isset($parts['port']) ? ':' . $port : '') . "\r\n";

	if ($scheme === 'https') {
		$options['ssl']['peer_name'] = trim($parts['host'], '[]');
	}

	return array($url, $options);
}

/**
 * Opens the first of a list of requests that gets a response. A request that gets no response
 * at all, because the address cannot be reached, falls through to the next one; a request that
 * gets any HTTP response, including an error status, ends the list. Used as part of Cacti's lib
 * functionality.
 *
 * @param array $targets Pairs of the URL to open and its stream context options.
 * @param mixed &$headers By-ref response headers of the request that answered, or an empty array.
 *
 * @return string|false The response body, or false when no request got a response.
 */
function cacti_http_open(array $targets, &$headers) {
	$headers = array();
	$body    = false;

	foreach ($targets as [$target, $options]) {
		function_exists('http_clear_last_response_headers') && http_clear_last_response_headers();

		// Before PHP 8.4 the HTTP wrapper writes the response into this local variable.
		$http_response_header = array();
		$body = @file_get_contents($target, false, stream_context_create($options));

		$headers = function_exists('http_get_last_response_headers') ? (array) http_get_last_response_headers() : $http_response_header;

		if (!empty($headers)) {
			return $body;
		}
	}

	return $body;
}

/**
 * SSRF-hardened HTTP GET. Wraps file_get_contents() with a stream context that enables TLS peer
 * verification, disables redirect-following, and rejects non-http(s) schemes. Callers may pass an
 * optional host allowlist; if set, only matching hostnames pass. Used as part of Cacti's lib
 * functionality.
 *
 * With the 'deny_private' option, the host must be spelled canonically, carry no user name or
 * password, and resolve only to public addresses (see cacti_http_is_public_address()); the request
 * is then pinned to each checked address in turn until one answers. The option is off by default because data input scripts
 * use this function to reach devices on the local network.
 *
 * The request never goes through a proxy: PHP's http stream wrapper ignores the http_proxy family
 * of environment variables, and an explicit context does not inherit a proxy set with
 * stream_context_set_default(). Cacti 1.2 has no outbound HTTP proxy setting.
 *
 * @param string $url Absolute http(s) URL to fetch.
 * @param int $timeout Seconds before the request is aborted.
 * @param array $allowlist Optional case-insensitive list of allowed hostnames (exact match).
 * @param mixed &$status By-ref HTTP status code, or 0 on transport failure.
 * @param array $options Optional: 'deny_private' (bool) refuses non-public destinations;
 *                       'lookup' (callable) replaces cacti_http_lookup() for tests.
 *
 * @return mixed Response body string on 2xx, false on any failure.
 */
function cacti_http($url, $timeout = 10, array $allowlist = array(), &$status = 0, array $options = array()) {
	$status = 0;

	$parts = parse_url((string) $url);

	if ($parts === false || !isset($parts['scheme']) || !isset($parts['host'])) {
		return false;
	}

	$scheme = strtolower($parts['scheme']);

	if ($scheme !== 'http' && $scheme !== 'https') {
		return false;
	}

	if (!empty($allowlist)) {
		$host_lower = strtolower($parts['host']);
		$allowed = array_map('strtolower', $allowlist);

		if (!in_array($host_lower, $allowed, true)) {
			return false;
		}
	}

	$ssl = ($scheme === 'https') ? array(
		'verify_peer'       => read_config_option('allow_unsafe_https') != 'on' ? true : false,
		'verify_peer_name'  => read_config_option('allow_unsafe_https') != 'on' ? true : false,
		'allow_self_signed' => read_config_option('allow_unsafe_https') == 'on' ? true : false,
	) : array();

	$context = array(
		'http' => array(
			'method'          => 'GET',
			'timeout'         => (int) $timeout,
			'follow_location' => 0,
			'max_redirects'   => 0,
			'ignore_errors'   => true,
			'header'          => "Accept: */*\r\nConnection: close\r\n",
		),
		'ssl' => $ssl,
	);

	if (!empty($options['deny_private'])) {
		if (isset($parts['user']) || isset($parts['pass']) || !cacti_http_is_canonical_host($parts['host'])) {
			return false;
		}

		$addresses = cacti_http_public_addresses($parts['host'], isset($options['lookup']) ? $options['lookup'] : null);

		if (empty($addresses)) {
			return false;
		}

		$targets = array();

		foreach ($addresses as $address) {
			$targets[] = cacti_http_pin_request($parts, $address, $context);
		}
	} else {
		$targets = array(array($url, $context));
	}

	$body = cacti_http_open($targets, $http_response_header);

	if (version_compare(PHP_VERSION, '8.4.0', '>=')) {
		$http_response_header = http_get_last_response_headers();
	}

	if (isset($http_response_header) && is_array($http_response_header) && count($http_response_header) > 0) {
		if (preg_match('#HTTP/\S+\s+(\d+)#', $http_response_header[0], $m)) {
			$status = (int) $m[1];
		}
	}

	if ($body === false || $status < 200 || $status >= 300) {
		return false;
	}

	return $body;
}

/**
 * Resolve a file inside a named plugin's directory. Builds and realpath-validates
 * base_path/plugins/<plugin>/<relative> to prevent ../ traversal leaving the plugin subtree.
 * Returns the validated absolute path on success, or false if the plugin name is unsafe or the
 * resulting path escapes plugins/<plugin>/. Used as part of Cacti's lib functionality.
 *
 * @param string $plugin Plugin directory name (e.g. 'thold').
 * @param string $relative Relative file path under the plugin directory (e.g. 'setup.php').
 *
 * @return string|false Validated absolute path, or false on rejection.
 */
function cacti_plugin_path($plugin, $relative = '') {
	global $config;

	$plugin = (string) $plugin;

	if ($plugin === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $plugin)) {
		return false;
	}

	$plugin_base = realpath($config['base_path'] . '/plugins/' . $plugin);

	if ($plugin_base === false) {
		return false;
	}

	if ($relative === '') {
		return $plugin_base;
	}

	$resolved = validate_relative_path_within((string) $relative, $plugin_base);

	return $resolved !== false ? $resolved : false;
}

/**
 * Replacement for the deprecated spl_object_hash starting in php 8.6
 *
 * @param object $object The object to hash
 *
 * @return string|bool A hash of the object
 */
function cacti_object_hash($object) {
	if (is_object($object)) {
		return (string) sprintf('%016x0000000000000000', spl_object_id($object));
	} else {
		return false;
	}
}

/**
 * Sanitizes a column name to prevent SQL injection. Used as part of Cacti's lib functionality.
 *
 * @param string $column The column name to sanitize.
 *
 * @return string The sanitized column name.
 */
function sanitize_sql_column($column) {
	if (is_array($column)) {
		return '';
	}
	if (!is_scalar($column)) {
		return '';
	}
	return preg_replace('/[^a-zA-Z0-9_.]/', '', (string)$column);
}

if (!defined('CACTI_SECRET_CIPHER')) {
	define('CACTI_SECRET_CIPHER', 'aes-256-gcm');
}

if (!defined('CACTI_SECRET_TAG_LENGTH')) {
	define('CACTI_SECRET_TAG_LENGTH', 16);
}

/**
 * Return the per-installation 256-bit secret key, generating and persisting one
 * on first use. Lives in lib/functions.php (rather than lib/auth.php) so the CLI
 * data collectors - poller.php, cmd.php and script_server.php - can seal and
 * open cached secrets without pulling in the web authentication stack.
 *
 * @return string The raw (binary) 256-bit AES key.
 *
 * @throws \RuntimeException If the stored key is missing or corrupt; rotating in
 *   an unpersisted key would strand every value encrypted under the old one.
 */
function cacti_secret_key() : string {
	$key = read_config_option('secret_encryption_key');

	if (empty($key)) {
		$key = base64_encode(random_bytes(32));

		// INSERT IGNORE: if a concurrent process already generated and stored a
		// key, keep that one rather than clobbering it with a second,
		// mutually-incompatible key that would strand the loser's ciphertext.
		db_execute_prepared('INSERT IGNORE INTO settings (`name`, `value`) VALUES (?, ?)', array('secret_encryption_key', $key));

		$key = (string) read_config_option('secret_encryption_key', true);
	}

	$decoded = base64_decode($key, true);

	if ($decoded === false || strlen($decoded) !== 32) {
		throw new \RuntimeException('The secret_encryption_key setting is missing or corrupt; encrypted secrets cannot be read or written until it is restored.');
	}

	return $decoded;
}

/**
 * Encrypt an arbitrary secret for storage using Cacti's per-installation
 * AES-256-GCM key. A fresh random IV is generated per call and prefixed onto
 * the ciphertext; the GCM authentication tag is stored alongside so a tampered
 * or corrupted value is rejected on decryption rather than silently accepted.
 *
 * @param string $plaintext The secret to encrypt.
 *
 * @return string The base64-encoded IV + tag + ciphertext, or '' for an empty input.
 *
 * @throws \RuntimeException If the per-installation key is missing/corrupt; see cacti_secret_key().
 */
function cacti_encrypt_secret(string $plaintext) : string {
	return cacti_encrypt_secret_with_key($plaintext, cacti_secret_key());
}

/**
 * Decrypt a secret produced by cacti_encrypt_secret(). Degrades to false
 * (rather than throwing) when the per-installation key itself is missing or
 * corrupt, since callers already treat false as "cannot use this secret".
 *
 * @param string $ciphertext The base64-encoded IV + tag + ciphertext.
 *
 * @return string|false The decrypted secret, '' for an empty input, or false
 *                      if the stored data or the encryption key is invalid.
 */
function cacti_decrypt_secret(string $ciphertext) : string|false {
	try {
		$key = cacti_secret_key();
	} catch (\RuntimeException $e) {
		cacti_log('ERROR: ' . $e->getMessage(), false, 'AUTH');

		return false;
	}

	return cacti_decrypt_secret_with_key($ciphertext, $key);
}

/**
 * Core encryption logic behind cacti_encrypt_secret(), split out so it can be
 * exercised against an explicit key (e.g. in unit tests) without the settings
 * table key-persistence cacti_secret_key() requires.
 *
 * @param string $plaintext The secret to encrypt.
 * @param string $key       The raw (binary) 256-bit AES key.
 *
 * @return string The base64-encoded IV + tag + ciphertext, or '' for an empty input.
 */
function cacti_encrypt_secret_with_key(string $plaintext, string $key) : string {
	if ($plaintext === '') {
		return '';
	}

	$iv  = openssl_random_pseudo_bytes(openssl_cipher_iv_length(CACTI_SECRET_CIPHER));
	$tag = '';

	$encrypted = openssl_encrypt($plaintext, CACTI_SECRET_CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', CACTI_SECRET_TAG_LENGTH);

	if ($encrypted === false) {
		throw new \RuntimeException('Failed to encrypt secret.');
	}

	return base64_encode($iv . $tag . $encrypted);
}

/**
 * Core decryption logic behind cacti_decrypt_secret(); see
 * cacti_encrypt_secret_with_key(). openssl_decrypt() returns false whenever the
 * GCM tag fails to verify, so a tampered/corrupted value is rejected rather
 * than silently accepted as valid plaintext.
 *
 * @param string $ciphertext The base64-encoded IV + tag + ciphertext.
 * @param string $key        The raw (binary) 256-bit AES key.
 *
 * @return string|false The decrypted secret, '' for an empty input, or false
 *                      if the stored data is malformed, tampered, or cannot be decrypted.
 */
function cacti_decrypt_secret_with_key(string $ciphertext, string $key) : string|false {
	if ($ciphertext === '') {
		return '';
	}

	$raw = base64_decode($ciphertext, true);

	$iv_length  = openssl_cipher_iv_length(CACTI_SECRET_CIPHER);
	$tag_length = CACTI_SECRET_TAG_LENGTH;

	if ($raw === false || strlen($raw) <= $iv_length + $tag_length) {
		return false;
	}

	$iv         = substr($raw, 0, $iv_length);
	$tag        = substr($raw, $iv_length, $tag_length);
	$ciphertext = substr($raw, $iv_length + $tag_length);

	return openssl_decrypt($ciphertext, CACTI_SECRET_CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '');
}

/**
 * Log an administrative action performed on a user account.
 *
 * @param mixed $user   Username of the affected account.
 * @param mixed $action Action that was performed.
 *
 * @return bool Whether the message was written to the Cacti log.
 */
function log_user_action($user, $action) {

	if ($user === '' || $action === '') {
		return false;
	}

	if (!empty($_SESSION['sess_user_id'])) {
		$acting_user_id = $_SESSION['sess_user_id'];
		$acting_user    = get_username($acting_user_id);

		if ($acting_user === false || $acting_user === '') {
			$acting_user = 'user ID ' . $acting_user_id;
		}
	} elseif (PHP_SAPI === 'cli') {
		$acting_user = get_execution_user();

		if ($acting_user === '') {
			$acting_user = 'unknown user';
		}

		$acting_user .= ' (CLI)';
	} else {
		$acting_user = 'unknown user';
	}

	return cacti_log("NOTE: User '$user' was $action by user '$acting_user'", false, PHP_SAPI === 'cli' ? 'AUTHC' : 'AUTH');
}

/**
 * Whether a value is a color hex as stored in the colors table: exactly six hexadecimal digits.
 *
 * @param mixed $hex The value to check.
 *
 * @return bool True for six hexadecimal digits and nothing else.
 */
function cacti_color_hex_valid($hex) {
	/* \z, unlike $, does not accept a trailing line feed */
	return is_string($hex) && preg_match('/^[0-9A-Fa-f]{6}\z/', $hex) === 1;
}

