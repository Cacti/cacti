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
 * Populate a tab without mutating plugin field definitions. Grouped controls
 * inherit the parent setting's connection but keep their own stored values.
 */
function settings_form_fields(array $fields, string $tab) : array {
	global $local_db_cnn_id;

	foreach ($fields as $name => $field) {
		if ($field['method'] == 'textbox_password') {
			$fields[$name]['secret'] = true;
		}

		$connection = $tab == 'path' && is_remote_path_setting($name) ? $local_db_cnn_id : false;

		if (isset($field['items']) && is_array($field['items'])) {
			foreach ($field['items'] as $key => $item) {
				$fields[$name]['items'][$key] = settings_form_value($key, $item, $connection);
			}
		} else {
			$fields[$name] = settings_form_value($name, $fields[$name], $connection);
		}
	}

	return $fields;
}

/**
 * Preserve the form ID used to recover submitted fields after validation fails.
 */
function settings_form_value(string $name, array $field, mixed $connection) : array {
	if (config_value_exists($name)) {
		$field['form_id'] = 1;
	}

	$field['value'] = db_fetch_cell_prepared('SELECT value
		FROM settings
		WHERE name = ?',
		[$name], '', true, $connection);

	return $field;
}
