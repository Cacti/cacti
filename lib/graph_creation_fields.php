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

/*
 * Only fields that the new graph form draws, and that the source template
 * leaves editable, may be applied to a newly created graph or data source.
 */

/**
 * graph_creation_field_value_allowed - checks one submitted value against the
 * form definition of its field
 *
 * @param string $name  The column name
 * @param mixed  $value The submitted value
 * @param array  $field The form definition of the field
 *
 * @return bool True when the value is valid for the field
 */
function graph_creation_field_value_allowed(string $name, mixed $value, array $field) : bool {
	if ((!is_string($value) && !is_int($value) && !is_float($value)) || !isset($field['method'])) {
		return false;
	}

	$value = (string) $value;

	// The form and the column limit characters, not bytes.
	if (str_contains($value, "\0") || (isset($field['max_length']) && mb_strlen($value, 'UTF-8') > (int) $field['max_length'])) {
		return false;
	}

	// Step and heartbeat are drawn as hidden inputs when the template leaves them editable.
	if ($name === 'rrd_step' || $name === 'rrd_heartbeat') {
		return ctype_digit($value) && (int) $value > 0 && (float) $value <= 2147483647;
	}

	switch ($field['method']) {
		case 'checkbox':
			return $value === '' || $value === 'on';
		case 'drop_array':
			return isset($field['array'][$value]) || ($value === '0' && !empty($field['none_value']));
		case 'radio':
			return in_array($value, array_map('strval', array_column($field['items'], 'radio_value')), true);
		case 'drop_color':
		case 'drop_sql':
			if (!ctype_digit($value) || (float) $value > 2147483647) {
				return false;
			}

			if ($value === '0' && ($field['method'] === 'drop_color' || isset($field['none_value']))) {
				return true;
			}

			if ($field['method'] === 'drop_color') {
				return (bool) db_fetch_cell_prepared('SELECT id FROM colors WHERE id = ?', [$value]);
			}

			// The form definition supplies the query. Only the selected id comes from the request.
			return isset($field['sql']) && (bool) db_fetch_cell_prepared('SELECT COUNT(*) FROM (' . $field['sql'] . ') AS choices WHERE choices.id = ?', [$value]);
		case 'textbox':
			if ($name === 'data_source_name') {
				return preg_match('/^[A-Za-z0-9_-]{1,19}$/D', $value) === 1;
			}

			if ($name === 'height' || $name === 'width') {
				// The same rule as the graph template editor.
				return preg_match('/^[1-9][0-9]{0,4}$/D', $value) === 1;
			}

			if (in_array($name, ['base_value', 'unit_length', 'tab_width'], true)) {
				return $value === '' || (ctype_digit($value) && (float) $value <= 2147483647);
			}

			if ($name === 'unit_value') {
				// RRDtool takes 'none' or a grid step and label factor, as in '10:2'.
				$parts = explode(':', $value);

				return $value === '' || $value === 'none'
						|| (preg_match('/^[0-9]*\.?[0-9]+(?:[eE][+-]?[0-9]+)?:[0-9]+$/D', $value) === 1
						&& is_finite((float) $parts[0]) && (float) $parts[0] > 0 && (int) $parts[1] > 0);
			}

			if ($name === 'rrd_maximum' && in_array($value, ['|query_ifSpeed|', '|query_ifHighSpeed|'], true)) {
				// RRDtool file creation replaces these two variables with the interface speed, but only in a maximum.
				return true;
			}

			if (in_array($name, ['rrd_minimum', 'rrd_maximum', 'upper_limit', 'lower_limit', 'line_width', 'unit_exponent_value', 'dash_offset'], true)) {
				return $value === '' || (in_array($name, ['rrd_minimum', 'rrd_maximum', 'upper_limit', 'lower_limit'], true) && $value === 'U') || (is_numeric($value) && is_finite((float) $value));
			}

			return true;
	}

	return false;
}

/**
 * graph_creation_field_default - tells if a submitted value is the template's
 * own default for the field. The form offers that default, and automation and
 * cli/add_graphs.php pass it on unchanged, so it is accepted even where it
 * holds replacement variables or a value the stricter checks would refuse
 *
 * @param mixed $value   The submitted value
 * @param mixed $default The value stored in the template
 *
 * @return bool True when the value equals the stored default
 */
function graph_creation_field_default(mixed $value, mixed $default) : bool {
	return is_scalar($value) && is_scalar($default) && (string) $value === (string) $default;
}

/**
 * graph_creation_fields_allowed - checks that every field is defined by the
 * form, editable in the template and valid
 *
 * @param mixed $fields   The submitted fields, keyed by column name
 * @param mixed $schema   The form definitions, keyed by column name
 * @param mixed $template The template row holding the t_ flags
 *
 * @return bool True when every field may be applied
 */
function graph_creation_fields_allowed(mixed $fields, mixed $schema, mixed $template) : bool {
	if (!is_array($fields) || !is_array($schema) || !is_array($template)) {
		return false;
	}

	foreach ($fields as $name => $value) {
		$name = (string) $name;

		if (!isset($schema[$name]) || !isset($template['t_' . $name]) || $template['t_' . $name] !== 'on') {
			return false;
		}

		if (!graph_creation_field_default($value, $template[$name] ?? null)
			&& !graph_creation_field_value_allowed($name, $value, $schema[$name])) {
			return false;
		}
	}

	return true;
}

/**
 * graph_creation_overrides_allowed - checks the suggested values for one graph
 * template before a graph is created from it
 *
 * @param int   $graph_id  The graph template id
 * @param mixed $overrides The suggested values for that template
 *
 * @return bool True when every suggested value may be applied
 */
function graph_creation_overrides_allowed(int $graph_id, mixed $overrides) : bool {
	global $struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item;

	if (!is_array($overrides)) {
		return false;
	}

	foreach ($overrides as $kind => $items) {
		if (!is_array($items) || !in_array($kind, ['graph_template', 'graph_template_item', 'data_template', 'data_template_item', 'custom_data'], true)) {
			return false;
		}

		if ($kind === 'graph_template') {
			$template = db_fetch_row_prepared('SELECT *
				FROM graph_templates_graph
				WHERE graph_template_id = ?
				AND local_graph_id = 0',
				[$graph_id]);

			if (!graph_creation_fields_allowed($items, $struct_graph, $template)) {
				return false;
			}

			continue;
		}

		foreach ($items as $id => $fields) {
			if (!is_int($id) || $id <= 0 || !is_array($fields)) {
				return false;
			}

			if ($kind === 'graph_template_item') {
				$rows = db_fetch_assoc_prepared('SELECT i.column_name
					FROM graph_template_input AS i
					INNER JOIN graph_template_input_defs AS d
					ON d.graph_template_input_id = i.id
					INNER JOIN graph_templates_item AS g
					ON g.id = d.graph_template_item_id
					WHERE i.graph_template_id = ?
					AND g.graph_template_id = i.graph_template_id
					AND g.local_graph_id = 0
					AND g.id = ?',
					[$graph_id, $id]);

				$editable = array_fill_keys(array_column($rows ?: [], 'column_name'), true);

				$item = db_fetch_row_prepared('SELECT *
					FROM graph_templates_item
					WHERE id = ?
					AND local_graph_id = 0',
					[$id]);

				foreach ($fields as $name => $value) {
					$name = (string) $name;

					if (!isset($editable[$name], $struct_graph_item[$name]) || in_array($name, ['task_item_id', 'sequence'], true)) {
						return false;
					}

					if (!graph_creation_field_default($value, $item[$name] ?? null)
						&& !graph_creation_field_value_allowed($name, $value, $struct_graph_item[$name])) {
						return false;
					}
				}

				continue;
			}

			// An item override is keyed by the template RRD row; the other
			// two groups are keyed by the data template itself.
			$item_key = $kind === 'data_template_item' ? 'rrd.id' : 'rrd.data_template_id';

			$template = db_fetch_row_prepared("SELECT dt.*
				FROM data_template_data AS dt
				INNER JOIN data_template_rrd AS rrd
				ON rrd.data_template_id = dt.data_template_id
				AND rrd.local_data_id = 0
				INNER JOIN data_template_rrd AS linked
				ON linked.data_template_id = dt.data_template_id
				AND linked.local_data_id = 0
				INNER JOIN graph_templates_item AS g
				ON g.task_item_id = linked.id
				WHERE dt.local_data_id = 0
				AND g.local_graph_id = 0
				AND g.graph_template_id = ?
				AND $item_key = ?
				LIMIT 1",
				[$graph_id, $id]);

			if (!is_array($template) || !cacti_sizeof($template)) {
				return false;
			}

			if ($kind === 'data_template') {
				$schema = array_intersect_key($struct_data_source, array_flip(['name', 'active', 'data_source_profile_id', 'rrd_step']));

				if (!graph_creation_fields_allowed($fields, $schema, $template)) {
					return false;
				}
			} elseif ($kind === 'data_template_item') {
				$rrd = db_fetch_row_prepared('SELECT *
					FROM data_template_rrd
					WHERE id = ?
					AND local_data_id = 0',
					[$id]);

				$schema = array_intersect_key($struct_data_source_item, array_flip(['data_source_name', 'rrd_minimum', 'rrd_maximum', 'data_source_type_id', 'rrd_heartbeat', 'data_input_field_id']));

				if (isset($fields['data_input_field_id'], $schema['data_input_field_id'])) {
					// Limit output fields to those offered for this input method by the form.
					$schema['data_input_field_id']['sql'] = 'SELECT id FROM data_input_fields WHERE input_output = "out" AND update_rra = "on" AND data_input_id = ' . (int) $template['data_input_id'];
				}

				if (!graph_creation_fields_allowed($fields, $schema, $rrd)) {
					return false;
				}
			} else {
				foreach ($fields as $field_id => $value) {
					if (!is_int($field_id) || $field_id <= 0) {
						return false;
					}

					// Input fields are 'in' or 'inout', as getInputFields() offers them.
					$field = db_fetch_row_prepared('SELECT f.regexp_match, f.allow_nulls, d.value
						FROM data_input_fields AS f
						INNER JOIN data_input_data AS d
						ON d.data_input_field_id = f.id
						WHERE f.id = ?
						AND f.data_input_id = ?
						AND f.input_output IN ("in", "inout")
						AND d.data_template_data_id = ?
						AND d.t_value = "on"',
						[$field_id, $template['data_input_id'], $template['id']]);

					if (!is_array($field) || !cacti_sizeof($field) || !is_scalar($value)) {
						return false;
					}

					// The template's own default is always acceptable; automation submits
					// it unchanged, and it may hold replacement variables resolved later.
					if (graph_creation_field_default($value, $field['value'])) {
						continue;
					}

					if (((string) $value === '' && $field['allow_nulls'] !== 'on')
						|| ((string) $value !== '' && $field['regexp_match'] !== '' && !preg_match('/' . $field['regexp_match'] . '/', (string) $value))) {
						return false;
					}
				}
			}
		}
	}

	return true;
}
