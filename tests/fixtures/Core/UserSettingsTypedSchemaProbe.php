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
 * Run a batch of expected validation outcomes for a single schema definition.
 *
 * @param string $name
 * @param array  $schema
 * @param array  $cases
 *
 * @return void
 */
function probe_check_cases($name, $schema, $cases) {
	foreach ($cases as $label => $entry) {
		$actual = cacti_validate_user_setting_value($name, $entry[0], $schema);
		probe_assert($actual === $entry[1], $name . ': ' . $label);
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
			probe_check_cases($field_name, $field, array(
				'00:00'    => array('00:00', '00:00'),
				'07:00'    => array('07:00', '07:00'),
				'23:59'    => array('23:59', '23:59'),
				'24:00'    => array('24:00', false),
				'25:99'    => array('25:99', false),
				'7:00'     => array('7:00', false),
				'newline'  => array("07:00\n", false),
				'empty'    => array('', false),
				'non-scal' => array(array('07:00'), false),
			));
		} elseif (isset($field['value_type']) && $field['value_type'] === 'positive_int') {
			$min = $field['min'];
			$max = $field['max'];
			$mid = (int) (($min + $max) / 2);

			probe_check_cases($field_name, $field, array(
				'min'       => array((string) $min, (string) $min),
				'mid'       => array((string) $mid, (string) $mid),
				'max'       => array((string) $max, (string) $max),
				'zero'      => array('0', false),
				'neg'       => array('-1', false),
				'above max' => array((string) ($max + 1), false),
				'decimal'   => array('12.5', false),
				'injection' => array('50; extra', false),
				'newline'   => array("10\n", false),
				'null'      => array(null, false),
			));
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
probe_check_cases('selected_theme', $settings_user['general']['selected_theme'], array(
	'valid'   => array('modern', 'modern'),
	'invalid' => array('../outside', false),
));
probe_check_cases('user_language', $settings_user['general']['user_language'], array(
	'valid'   => array('en-US', 'en-US'),
	'invalid' => array('xx-ZZ', false),
));
probe_check_cases('show_graph_title', $settings_user['general']['show_graph_title'], array(
	'on'      => array('on', 'on'),
	'false'   => array('false', ''),
	'invalid' => array('bogus', false),
));
probe_check_cases('default_tree_id', $settings_user['tree']['default_tree_id'], array(
	'zero'     => array('0', '0'),
	'negative' => array('-1', false),
));
probe_check_cases('title_font', $settings_user['fonts']['title_font'], array(
	'valid' => array('DejaVuSans', 'DejaVuSans'),
	'meta'  => array('DejaVu;id', false),
));

/* 2. Exercise every declared value_type schema, boundaries, fallbacks, and rejections */
$schema_matrix = array(
	array(
		'label',
		array('method' => 'textbox', 'value_type' => 'string', 'max_length' => '10'),
		array(
			'empty'     => array('', ''),
			'exact max' => array('1234567890', '1234567890'),
			'over max'  => array('12345678901', false),
			'nul'       => array("bad\x00nul", false),
			'crlf'      => array("bad\r\n", false),
			'del'       => array("bad\x7f", false),
		),
	),
	array(
		'note_default_max',
		array('method' => 'textbox', 'value_type' => 'string'),
		array(
			'255' => array(str_repeat('a', 255), str_repeat('a', 255)),
			'256' => array(str_repeat('a', 256), false),
		),
	),
	array(
		'note_bad_max',
		array('method' => 'textbox', 'value_type' => 'string', 'max_length' => '0'),
		array(
			'255' => array(str_repeat('b', 255), str_repeat('b', 255)),
			'256' => array(str_repeat('b', 256), false),
		),
	),
	array(
		'offset',
		array('method' => 'textbox', 'value_type' => 'int', 'min' => -50, 'max' => 50),
		array(
			'min'      => array('-50', '-50'),
			'zero'     => array('0', '0'),
			'max'      => array('50', '50'),
			'below'    => array('-51', false),
			'above'    => array('51', false),
			'float'    => array('12.5', false),
			'overflow' => array('99999999999999999999999999999', false),
		),
	),
	array(
		'delta',
		array('method' => 'textbox', 'value_type' => 'int'),
		array(
			'neg large' => array('-250000', '-250000'),
			'pos large' => array('250000', '250000'),
		),
	),
	array(
		'pos_default',
		array('method' => 'textbox', 'value_type' => 'positive_int'),
		array(
			'min 1'      => array('1', '1'),
			'max 100000' => array('100000', '100000'),
			'zero'       => array('0', false),
			'neg'        => array('-1', false),
			'over max'   => array('100001', false),
		),
	),
	array(
		'pos_floor',
		array('method' => 'textbox', 'value_type' => 'positive_int', 'min' => 0, 'max' => 20),
		array(
			'floor blocks 0' => array('0', false),
			'accepts 1'      => array('1', '1'),
			'custom max'     => array('20', '20'),
			'above custom'   => array('21', false),
		),
	),
	array(
		'nn_default',
		array('method' => 'textbox', 'value_type' => 'non_negative_int'),
		array(
			'zero'     => array('0', '0'),
			'100000'   => array('100000', '100000'),
			'neg'      => array('-1', false),
			'over max' => array('100001', false),
		),
	),
	array(
		'nn_floor',
		array('method' => 'textbox', 'value_type' => 'non_negative_int', 'min' => -10, 'max' => 25),
		array(
			'floor blocks -1' => array('-1', false),
			'accepts 0'       => array('0', '0'),
			'custom max'      => array('25', '25'),
			'above custom'    => array('26', false),
		),
	),
	array(
		'ratio',
		array('method' => 'textbox', 'value_type' => 'double', 'min' => -10.5, 'max' => 99.5),
		array(
			'min'      => array('-10.5', '-10.5'),
			'neg zero' => array('-0.0', '0'),
			'valid'    => array('42.25', '42.25'),
			'max'      => array('99.5', '99.5'),
			'below'    => array('-10.6', false),
			'above'    => array('99.6', false),
			'nan'      => array('NAN', false),
			'inf'      => array('INF', false),
			'neg inf'  => array('-INF', false),
			'overflow' => array('1e309', false),
			'bad'      => array('bad', false),
		),
	),
	array(
		'weight',
		array('method' => 'textbox', 'value_type' => 'float', 'min' => 0.0, 'max' => 1.0),
		array(
			'mid'   => array('0.5', '0.5'),
			'max'   => array('1.0', '1'),
			'below' => array('-0.01', false),
			'above' => array('1.01', false),
		),
	),
	array(
		'shift',
		array('method' => 'textbox', 'value_type' => 'time', 'max_length' => '5'),
		array(
			'00:00'  => array('00:00', '00:00'),
			'08:30'  => array('08:30', '08:30'),
			'23:59'  => array('23:59', '23:59'),
			'24:00'  => array('24:00', false),
			'12:60'  => array('12:60', false),
			'8:30'   => array('8:30', false),
		),
	),
	array(
		'plugin_timeout',
		array('method' => 'textbox', 'default' => '100', 'max_length' => '5'),
		array(
			'zero'      => array('0', '0'),
			'valid'     => array('200', '200'),
			'neg'       => array('-5', false),
			'over max'  => array('100001', false),
			'injection' => array('200; extra', false),
		),
	),
	array(
		'plugin_ratio',
		array('method' => 'textbox', 'default' => '0.75'),
		array(
			'pos'      => array('1.25', '1.25'),
			'neg'      => array('-2.5', '-2.5'),
			'bad'      => array('invalid', false),
			'overflow' => array('1e309', false),
		),
	),
	array(
		'plugin_float',
		array('method' => 'textbox', 'default' => 2.5),
		array('valid' => array('3.5', '3.5')),
	),
	array(
		'plugin_label',
		array('method' => 'textbox', 'default' => 'custom', 'max_length' => '8'),
		array(
			'valid'    => array('12345678', '12345678'),
			'too long' => array('123456789', false),
		),
	),
	array(
		'plugin_note',
		array('method' => 'textbox'),
		array('plain' => array('plain text', 'plain text')),
	),
);

foreach ($schema_matrix as $entry) {
	probe_check_cases($entry[0], $entry[1], $entry[2]);
}

/* Fail-closed rejection paths */
$reject_cases = array(
	array('unknown value_type', 'x', '10', array('method' => 'textbox', 'value_type' => 'bogus')),
	array('non-string value_type', 'x', '10', array('method' => 'textbox', 'value_type' => 123)),
	array('invalid int min', 'x', '10', array('method' => 'textbox', 'value_type' => 'int', 'min' => 'bad')),
	array('invalid int max', 'x', '10', array('method' => 'textbox', 'value_type' => 'int', 'max' => 'bad')),
	array('invalid double min', 'x', '10', array('method' => 'textbox', 'value_type' => 'double', 'min' => 'bad')),
	array('invalid double max', 'x', '10', array('method' => 'textbox', 'value_type' => 'double', 'max' => 'bad')),
	array('empty name', '', '10', array('method' => 'textbox', 'value_type' => 'int')),
	array('missing method', 'x', '10', array()),
	array('unknown method', 'x', '10', array('method' => 'unsupported')),
	array('array value', 'x', array('10'), array('method' => 'textbox', 'value_type' => 'int')),
	array('null value', 'x', null, array('method' => 'textbox', 'value_type' => 'int')),
	array('object value', 'x', new stdClass(), array('method' => 'textbox', 'value_type' => 'string')),
);

foreach ($reject_cases as $case) {
	probe_assert(cacti_validate_user_setting_value($case[1], $case[2], $case[3]) === false, 'reject: ' . $case[0]);
}

/* Direct textbox helper control-character defense */
foreach (array("08:30\n", "ok\x00bad", "ok\nbad", "ok\rbad") as $ctrl_val) {
	probe_assert(
		cacti_validate_textbox_setting_value($ctrl_val, array('value_type' => 'string')) === false,
		'direct textbox rejects control char'
	);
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
