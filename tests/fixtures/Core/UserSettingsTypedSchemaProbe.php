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
 * Isolated integration probe exercising real include/global_settings.php
 * ($settings_user) together with lib/user_setting_validation.php across every
 * declared value_type schema, boundary condition, plugin fallback, and
 * fail-closed rejection path.
 *
 * Prints a JSON verdict to stdout and exits 0 when all assertions pass.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require __DIR__ . '/UserSettingsGlobalBootstrap.php';
require_once $root . '/lib/user_setting_validation.php';

$checks   = 0;
$failures = array();

/**
 * Record an assertion result without aborting early so all failures surface.
 *
 * @param bool   $condition
 * @param string $label
 *
 * @return void
 */
function probe_assert($condition, $label) {
	global $checks, $failures;

	$checks++;

	if (!$condition) {
		$failures[] = $label;
	}
}

/**
 * Verify that each candidate validates to its expected string (or itself).
 *
 * @param string $name
 * @param array  $schema
 * @param array  $accepted List of scalar values (input === expected) or array(input, expected) pairs.
 * @param array  $rejected List of inputs that must return false.
 *
 * @return void
 */
function probe_verify_schema($name, $schema, $accepted, $rejected) {
	foreach ($accepted as $entry) {
		$input    = is_array($entry) ? $entry[0] : $entry;
		$expected = is_array($entry) ? $entry[1] : (string) $entry;
		$actual   = cacti_validate_user_setting_value($name, $input, $schema);
		probe_assert($actual === $expected, $name . ' accepts ' . var_export($input, true));
	}

	foreach ($rejected as $input) {
		$actual = cacti_validate_user_setting_value($name, $input, $schema);
		probe_assert($actual === false, $name . ' rejects ' . var_export($input, true));
	}
}

/* 1. Exercise real $settings_user loaded from include/global_settings.php */
$expected_textboxes = array(
	'day_shift_start' => array('time', null, null),
	'day_shift_end'   => array('time', null, null),
	'default_height'  => array('positive_int', 1, 10000),
	'default_width'   => array('positive_int', 1, 10000),
	'min_tree_width'  => array('positive_int', 1, 10000),
	'max_tree_width'  => array('positive_int', 1, 10000),
	'title_size'      => array('positive_int', 1, 100),
	'legend_size'     => array('positive_int', 1, 100),
	'axis_size'       => array('positive_int', 1, 100),
	'unit_size'       => array('positive_int', 1, 100),
);

$discovered_textboxes = array();
$non_textbox_counts   = array();

foreach ($settings_user as $section => $fields) {
	foreach ($fields as $field_name => $field) {
		$method = isset($field['method']) ? $field['method'] : '';

		if ($method !== 'textbox') {
			$non_textbox_counts[$method] = (isset($non_textbox_counts[$method]) ? $non_textbox_counts[$method] : 0) + 1;

			continue;
		}

		$discovered_textboxes[$field_name] = array(
			'section'    => $section,
			'value_type' => isset($field['value_type']) ? $field['value_type'] : null,
			'has_type'   => array_key_exists('type', $field),
			'min'        => isset($field['min']) ? $field['min'] : null,
			'max'        => isset($field['max']) ? $field['max'] : null,
		);

		probe_assert(isset($field['value_type']), 'missing value_type on ' . $field_name);
		probe_assert(!array_key_exists('type', $field), 'unexpected HTML type key on ' . $field_name);

		if (isset($field['value_type']) && $field['value_type'] === 'time') {
			probe_verify_schema(
				$field_name,
				$field,
				array('00:00', '07:00', '23:59'),
				array('24:00', '25:99', '7:00', "07:00\n", '', array('07:00'))
			);
		} elseif (isset($field['value_type']) && $field['value_type'] === 'positive_int') {
			$min = $field['min'];
			$max = $field['max'];
			$mid = (int) (($min + $max) / 2);

			probe_verify_schema(
				$field_name,
				$field,
				array((string) $min, (string) $mid, (string) $max),
				array('0', '-1', (string) ($max + 1), '12.5', '50; extra', "10\n", null)
			);
		}
	}
}

probe_assert(array_keys($discovered_textboxes) === array_keys($expected_textboxes), 'exact 10 textbox fields in $settings_user');

foreach ($expected_textboxes as $name => $spec) {
	probe_assert(isset($discovered_textboxes[$name]), 'discovered ' . $name);

	if (isset($discovered_textboxes[$name])) {
		$actual = $discovered_textboxes[$name];
		probe_assert($actual['value_type'] === $spec[0], $name . ' value_type matches');
		probe_assert($actual['min'] === $spec[1], $name . ' min matches');
		probe_assert($actual['max'] === $spec[2], $name . ' max matches');
	}
}

probe_assert(!function_exists('cacti_numeric_user_setting_names'), 'legacy cacti_numeric_user_setting_names removed');

/* Verify real non-textbox definitions in $settings_user still validate cleanly */
probe_verify_schema('selected_theme', $settings_user['general']['selected_theme'], array('modern'), array('../outside'));
probe_verify_schema('user_language', $settings_user['general']['user_language'], array('en-US'), array('xx-ZZ'));
probe_verify_schema('show_graph_title', $settings_user['general']['show_graph_title'], array('on', array('false', '')), array('bogus'));
probe_verify_schema('default_tree_id', $settings_user['tree']['default_tree_id'], array('0'), array('-1'));
probe_verify_schema('title_font', $settings_user['fonts']['title_font'], array('DejaVuSans'), array('DejaVu;id'));

/* 2. Exercise every declared value_type schema, boundaries, fallbacks, and rejections */
probe_verify_schema('label', array('method' => 'textbox', 'value_type' => 'string', 'max_length' => '10'), array('', '1234567890'), array('12345678901', "bad\x00nul", "bad\r\n", "bad\x7f"));
probe_verify_schema('note_default', array('method' => 'textbox', 'value_type' => 'string'), array(str_repeat('a', 255)), array(str_repeat('a', 256)));
probe_verify_schema('note_bad_max', array('method' => 'textbox', 'value_type' => 'string', 'max_length' => '0'), array(str_repeat('b', 255)), array(str_repeat('b', 256)));

probe_verify_schema('offset', array('method' => 'textbox', 'value_type' => 'int', 'min' => -50, 'max' => 50), array('-50', '0', '50'), array('-51', '51', '12.5', '99999999999999999999999999999'));
probe_verify_schema('delta', array('method' => 'textbox', 'value_type' => 'int'), array('-250000', '250000'), array('99999999999999999999999999999'));

probe_verify_schema('pos_default', array('method' => 'textbox', 'value_type' => 'positive_int'), array('1', '100000'), array('0', '-1', '100001'));
probe_verify_schema('pos_floor', array('method' => 'textbox', 'value_type' => 'positive_int', 'min' => 0, 'max' => 20), array('1', '20'), array('0', '21'));

probe_verify_schema('nn_default', array('method' => 'textbox', 'value_type' => 'non_negative_int'), array('0', '100000'), array('-1', '100001'));
probe_verify_schema('nn_floor', array('method' => 'textbox', 'value_type' => 'non_negative_int', 'min' => -10, 'max' => 25), array('0', '25'), array('-1', '26'));

probe_verify_schema('ratio', array('method' => 'textbox', 'value_type' => 'double', 'min' => -10.5, 'max' => 99.5), array('-10.5', array('-0.0', '0'), '42.25', '99.5'), array('-10.6', '99.6', 'NAN', 'INF', '-INF', '1e309', 'bad'));
probe_verify_schema('weight', array('method' => 'textbox', 'value_type' => 'float', 'min' => 0.0, 'max' => 1.0), array('0.5', array('1.0', '1')), array('-0.01', '1.01', '1e309'));
probe_verify_schema('shift', array('method' => 'textbox', 'value_type' => 'time', 'max_length' => '5'), array('00:00', '08:30', '23:59'), array('24:00', '12:60', '8:30'));

/* Plugin fallback inference when value_type is omitted */
probe_verify_schema('plugin_timeout', array('method' => 'textbox', 'default' => '100', 'max_length' => '5'), array('0', '200'), array('-5', '100001', '200; extra'));
probe_verify_schema('plugin_ratio', array('method' => 'textbox', 'default' => '0.75'), array('1.25', '-2.5'), array('invalid', '1e309'));
probe_verify_schema('plugin_float', array('method' => 'textbox', 'default' => 2.5), array('3.5'), array('bad'));
probe_verify_schema('plugin_label', array('method' => 'textbox', 'default' => 'custom', 'max_length' => '8'), array('12345678'), array('123456789'));
probe_verify_schema('plugin_note', array('method' => 'textbox'), array('plain text'), array());

/* Fail-closed rejection paths */
probe_verify_schema('x', array('method' => 'textbox', 'value_type' => 'int'), array(), array(array('10'), null, new stdClass()));
probe_assert(cacti_validate_user_setting_value('', '10', array('method' => 'textbox', 'value_type' => 'int')) === false, 'reject empty name');

$bad_schemas = array(
	'unknown value_type'    => array('method' => 'textbox', 'value_type' => 'bogus'),
	'non-string value_type' => array('method' => 'textbox', 'value_type' => 123),
	'invalid int min'       => array('method' => 'textbox', 'value_type' => 'int', 'min' => 'bad'),
	'invalid int max'       => array('method' => 'textbox', 'value_type' => 'int', 'max' => 'bad'),
	'invalid double min'    => array('method' => 'textbox', 'value_type' => 'double', 'min' => 'bad'),
	'invalid double max'    => array('method' => 'textbox', 'value_type' => 'double', 'max' => 'bad'),
	'missing method'        => array(),
	'unknown method'        => array('method' => 'unsupported'),
);

foreach ($bad_schemas as $label => $schema) {
	probe_assert(cacti_validate_user_setting_value('x', '10', $schema) === false, 'reject ' . $label);
}

/* Direct textbox helper control-character defense */
foreach (array("08:30\n", "ok\x00bad", "ok\nbad", "ok\rbad") as $ctrl_val) {
	probe_assert(cacti_validate_textbox_setting_value($ctrl_val, array('value_type' => 'string')) === false, 'direct textbox rejects control char');
}

$verdict = array(
	'ok'                   => count($failures) === 0,
	'checks'               => $checks,
	'failures'             => $failures,
	'textbox_count'        => count($discovered_textboxes),
	'discovered_textboxes' => $discovered_textboxes,
	'non_textbox_counts'   => $non_textbox_counts,
);

print json_encode($verdict, JSON_UNESCAPED_SLASHES) . "\n";

exit(count($failures) === 0 ? 0 : 1);
