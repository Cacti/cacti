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

$root = dirname(__DIR__, 3);

$config = array(
	'is_web'               => false,
	'base_path'            => $root,
	'url_path'             => '/',
	'cacti_server_os'      => 'unix',
	'poller_id'            => 1,
	'connection'           => 'online',
	'config_options_array' => array(
		'storage_location'             => 0,
		'selected_theme'               => 'modern',
		'default_date_format'          => '1',
		'default_datechar'             => '1',
		'tree_site_includes_templates' => '',
		'min_tree_width'               => '100',
		'max_tree_width'               => '300',
		'auth_method'                  => '1',
		'auth_cache_enabled'           => '',
		'rrdtool_version'              => '1.7.0',
	),
);
$GLOBALS['config'] = &$config;
$no_http_header_files = array();

function __($text) {
	return $text;
}

function __x($context, $text) {
	return $text;
}

function __n($singular, $plural, $number) {
	return $number == 1 ? $singular : $plural;
}

function __esc($text) {
	return $text;
}

function db_table_exists($table) {
	return false;
}

function db_fetch_assoc($sql) {
	return array();
}

function db_fetch_cell($sql) {
	return '';
}

function db_qstr($value) {
	return "'" . str_replace("'", "''", (string) $value) . "'";
}

function read_config_option($name, $force = false) {
	if (isset($GLOBALS['config']['config_options_array'][$name])) {
		return $GLOBALS['config']['config_options_array'][$name];
	}

	return '';
}

function get_installed_locales() {
	return array('en-US' => 'English (United States)');
}

function get_new_user_default_language() {
	return 'en-US';
}

function api_plugin_hook($name) {
	return null;
}

function api_plugin_hook_function($name, $param = '') {
	return $param;
}

function is_realm_allowed($realm) {
	return true;
}

function get_cacti_version() {
	return '1.2.30';
}

function get_rrdtool_version() {
	return '1.7.0';
}

function get_auth_realms() {
	return array();
}

function cacti_version_compare($a, $b, $op = null) {
	return $op === null ? version_compare($a, $b) : version_compare($a, $b, $op);
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function array_rekey($array, $key, $value) {
	return array();
}

function get_daysfromtime($time) {
	return '';
}

require $root . '/include/global_constants.php';
require $root . '/include/global_arrays.php';
require $root . '/include/global_settings.php';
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

/* 1. Exercise real $settings_user loaded from include/global_settings.php */
$expected_textboxes = array(
	'day_shift_start' => array('value_type' => 'time'),
	'day_shift_end'   => array('value_type' => 'time'),
	'default_height'  => array('value_type' => 'positive_int', 'min' => 1, 'max' => 10000),
	'default_width'   => array('value_type' => 'positive_int', 'min' => 1, 'max' => 10000),
	'min_tree_width'  => array('value_type' => 'positive_int', 'min' => 1, 'max' => 10000),
	'max_tree_width'  => array('value_type' => 'positive_int', 'min' => 1, 'max' => 10000),
	'title_size'      => array('value_type' => 'positive_int', 'min' => 1, 'max' => 100),
	'legend_size'     => array('value_type' => 'positive_int', 'min' => 1, 'max' => 100),
	'axis_size'       => array('value_type' => 'positive_int', 'min' => 1, 'max' => 100),
	'unit_size'       => array('value_type' => 'positive_int', 'min' => 1, 'max' => 100),
);

$discovered_textboxes = array();
$non_textbox_counts   = array();

foreach ($settings_user as $section => $fields) {
	foreach ($fields as $field_name => $field) {
		$method = isset($field['method']) ? $field['method'] : '';

		if ($method === 'textbox') {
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
				probe_assert(cacti_validate_user_setting_value($field_name, '00:00', $field) === '00:00', $field_name . ' accepts 00:00');
				probe_assert(cacti_validate_user_setting_value($field_name, '07:00', $field) === '07:00', $field_name . ' accepts 07:00');
				probe_assert(cacti_validate_user_setting_value($field_name, '23:59', $field) === '23:59', $field_name . ' accepts 23:59');
				probe_assert(cacti_validate_user_setting_value($field_name, '24:00', $field) === false, $field_name . ' rejects 24:00');
				probe_assert(cacti_validate_user_setting_value($field_name, '25:99', $field) === false, $field_name . ' rejects 25:99');
				probe_assert(cacti_validate_user_setting_value($field_name, '7:00', $field) === false, $field_name . ' rejects 7:00');
				probe_assert(cacti_validate_user_setting_value($field_name, "07:00\n", $field) === false, $field_name . ' rejects newline');
				probe_assert(cacti_validate_user_setting_value($field_name, '', $field) === false, $field_name . ' rejects empty string');
				probe_assert(cacti_validate_user_setting_value($field_name, array('07:00'), $field) === false, $field_name . ' rejects array');
			} elseif (isset($field['value_type']) && $field['value_type'] === 'positive_int') {
				$min = $field['min'];
				$max = $field['max'];
				$mid = (int) (($min + $max) / 2);

				probe_assert(cacti_validate_user_setting_value($field_name, (string) $min, $field) === (string) $min, $field_name . ' accepts min');
				probe_assert(cacti_validate_user_setting_value($field_name, (string) $mid, $field) === (string) $mid, $field_name . ' accepts mid');
				probe_assert(cacti_validate_user_setting_value($field_name, (string) $max, $field) === (string) $max, $field_name . ' accepts max');
				probe_assert(cacti_validate_user_setting_value($field_name, '0', $field) === false, $field_name . ' rejects 0');
				probe_assert(cacti_validate_user_setting_value($field_name, '-1', $field) === false, $field_name . ' rejects -1');
				probe_assert(cacti_validate_user_setting_value($field_name, (string) ($max + 1), $field) === false, $field_name . ' rejects max+1');
				probe_assert(cacti_validate_user_setting_value($field_name, '12.5', $field) === false, $field_name . ' rejects decimal');
				probe_assert(cacti_validate_user_setting_value($field_name, '50; extra', $field) === false, $field_name . ' rejects injection');
				probe_assert(cacti_validate_user_setting_value($field_name, "10\n", $field) === false, $field_name . ' rejects newline');
				probe_assert(cacti_validate_user_setting_value($field_name, null, $field) === false, $field_name . ' rejects null');
			}
		} else {
			if (!isset($non_textbox_counts[$method])) {
				$non_textbox_counts[$method] = 0;
			}
			$non_textbox_counts[$method]++;
		}
	}
}

probe_assert(array_keys($discovered_textboxes) === array_keys($expected_textboxes), 'exact 10 textbox fields in $settings_user');

foreach ($expected_textboxes as $name => $spec) {
	probe_assert(isset($discovered_textboxes[$name]), 'discovered ' . $name);

	if (isset($discovered_textboxes[$name])) {
		probe_assert($discovered_textboxes[$name]['value_type'] === $spec['value_type'], $name . ' value_type matches');

		if (isset($spec['min'])) {
			probe_assert($discovered_textboxes[$name]['min'] === $spec['min'], $name . ' min matches');
			probe_assert($discovered_textboxes[$name]['max'] === $spec['max'], $name . ' max matches');
		}
	}
}

probe_assert(!function_exists('cacti_numeric_user_setting_names'), 'legacy cacti_numeric_user_setting_names removed');

/* Verify real non-textbox definitions in $settings_user still validate cleanly */
probe_assert(cacti_validate_user_setting_value('selected_theme', 'modern', $settings_user['general']['selected_theme']) === 'modern', 'real selected_theme valid');
probe_assert(cacti_validate_user_setting_value('selected_theme', '../outside', $settings_user['general']['selected_theme']) === false, 'real selected_theme invalid');
probe_assert(cacti_validate_user_setting_value('user_language', 'en-US', $settings_user['general']['user_language']) === 'en-US', 'real user_language valid');
probe_assert(cacti_validate_user_setting_value('user_language', 'xx-ZZ', $settings_user['general']['user_language']) === false, 'real user_language invalid');
probe_assert(cacti_validate_user_setting_value('show_graph_title', 'on', $settings_user['general']['show_graph_title']) === 'on', 'real checkbox on');
probe_assert(cacti_validate_user_setting_value('show_graph_title', 'false', $settings_user['general']['show_graph_title']) === '', 'real checkbox false');
probe_assert(cacti_validate_user_setting_value('show_graph_title', 'bogus', $settings_user['general']['show_graph_title']) === false, 'real checkbox invalid');
probe_assert(cacti_validate_user_setting_value('default_tree_id', '0', $settings_user['tree']['default_tree_id']) === '0', 'real drop_sql 0');
probe_assert(cacti_validate_user_setting_value('default_tree_id', '-1', $settings_user['tree']['default_tree_id']) === false, 'real drop_sql negative');
probe_assert(cacti_validate_user_setting_value('title_font', 'DejaVuSans', $settings_user['fonts']['title_font']) === 'DejaVuSans', 'real font valid');
probe_assert(cacti_validate_user_setting_value('title_font', 'DejaVu;id', $settings_user['fonts']['title_font']) === false, 'real font shell meta rejected');

/* 2. Exercise every declared value_type schema, boundaries, fallbacks, and rejections */

/* string */
$str_schema = array('method' => 'textbox', 'value_type' => 'string', 'max_length' => '10');
probe_assert(cacti_validate_user_setting_value('label', '', $str_schema) === '', 'string accepts empty');
probe_assert(cacti_validate_user_setting_value('label', '1234567890', $str_schema) === '1234567890', 'string accepts exact max_length');
probe_assert(cacti_validate_user_setting_value('label', '12345678901', $str_schema) === false, 'string rejects max_length+1');
probe_assert(cacti_validate_user_setting_value('label', "bad\x00nul", $str_schema) === false, 'string rejects NUL');
probe_assert(cacti_validate_user_setting_value('label', "bad\r\n", $str_schema) === false, 'string rejects CRLF');
probe_assert(cacti_validate_user_setting_value('label', "bad\x7f", $str_schema) === false, 'string rejects DEL');

$str_default_max = array('method' => 'textbox', 'value_type' => 'string');
probe_assert(cacti_validate_user_setting_value('note', str_repeat('a', 255), $str_default_max) === str_repeat('a', 255), 'string default max 255');
probe_assert(cacti_validate_user_setting_value('note', str_repeat('a', 256), $str_default_max) === false, 'string default max 256 rejected');

$str_bad_max = array('method' => 'textbox', 'value_type' => 'string', 'max_length' => '0');
probe_assert(cacti_validate_user_setting_value('note', str_repeat('b', 255), $str_bad_max) === str_repeat('b', 255), 'string invalid max_length falls back to 255');
probe_assert(cacti_validate_user_setting_value('note', str_repeat('b', 256), $str_bad_max) === false, 'string invalid max_length fallback rejects 256');

/* int */
$int_bounded = array('method' => 'textbox', 'value_type' => 'int', 'min' => -50, 'max' => 50);
probe_assert(cacti_validate_user_setting_value('offset', '-50', $int_bounded) === '-50', 'int min boundary');
probe_assert(cacti_validate_user_setting_value('offset', '0', $int_bounded) === '0', 'int zero');
probe_assert(cacti_validate_user_setting_value('offset', '50', $int_bounded) === '50', 'int max boundary');
probe_assert(cacti_validate_user_setting_value('offset', '-51', $int_bounded) === false, 'int below min');
probe_assert(cacti_validate_user_setting_value('offset', '51', $int_bounded) === false, 'int above max');
probe_assert(cacti_validate_user_setting_value('offset', '12.5', $int_bounded) === false, 'int rejects float');
probe_assert(cacti_validate_user_setting_value('offset', '99999999999999999999999999999', $int_bounded) === false, 'int rejects overflow');

$int_unbounded = array('method' => 'textbox', 'value_type' => 'int');
probe_assert(cacti_validate_user_setting_value('delta', '-250000', $int_unbounded) === '-250000', 'int unbounded negative');
probe_assert(cacti_validate_user_setting_value('delta', '250000', $int_unbounded) === '250000', 'int unbounded positive');

/* positive_int */
$pos_default = array('method' => 'textbox', 'value_type' => 'positive_int');
probe_assert(cacti_validate_user_setting_value('pos', '1', $pos_default) === '1', 'positive_int min 1');
probe_assert(cacti_validate_user_setting_value('pos', '100000', $pos_default) === '100000', 'positive_int default max 100000');
probe_assert(cacti_validate_user_setting_value('pos', '0', $pos_default) === false, 'positive_int rejects 0');
probe_assert(cacti_validate_user_setting_value('pos', '-1', $pos_default) === false, 'positive_int rejects -1');
probe_assert(cacti_validate_user_setting_value('pos', '100001', $pos_default) === false, 'positive_int rejects 100001');

$pos_floor = array('method' => 'textbox', 'value_type' => 'positive_int', 'min' => 0, 'max' => 20);
probe_assert(cacti_validate_user_setting_value('pos', '0', $pos_floor) === false, 'positive_int floor >= 1 overrides min=0');
probe_assert(cacti_validate_user_setting_value('pos', '1', $pos_floor) === '1', 'positive_int floor accepts 1');
probe_assert(cacti_validate_user_setting_value('pos', '20', $pos_floor) === '20', 'positive_int custom max');
probe_assert(cacti_validate_user_setting_value('pos', '21', $pos_floor) === false, 'positive_int above custom max');

/* non_negative_int */
$nn_default = array('method' => 'textbox', 'value_type' => 'non_negative_int');
probe_assert(cacti_validate_user_setting_value('nn', '0', $nn_default) === '0', 'non_negative_int min 0');
probe_assert(cacti_validate_user_setting_value('nn', '100000', $nn_default) === '100000', 'non_negative_int default max 100000');
probe_assert(cacti_validate_user_setting_value('nn', '-1', $nn_default) === false, 'non_negative_int rejects -1');
probe_assert(cacti_validate_user_setting_value('nn', '100001', $nn_default) === false, 'non_negative_int rejects 100001');

$nn_floor = array('method' => 'textbox', 'value_type' => 'non_negative_int', 'min' => -10, 'max' => 25);
probe_assert(cacti_validate_user_setting_value('nn', '-1', $nn_floor) === false, 'non_negative_int floor >= 0 overrides min=-10');
probe_assert(cacti_validate_user_setting_value('nn', '0', $nn_floor) === '0', 'non_negative_int floor accepts 0');
probe_assert(cacti_validate_user_setting_value('nn', '25', $nn_floor) === '25', 'non_negative_int custom max');
probe_assert(cacti_validate_user_setting_value('nn', '26', $nn_floor) === false, 'non_negative_int above custom max');

/* double and float */
$dbl_schema = array('method' => 'textbox', 'value_type' => 'double', 'min' => -10.5, 'max' => 99.5);
probe_assert(cacti_validate_user_setting_value('ratio', '-10.5', $dbl_schema) === '-10.5', 'double min boundary');
probe_assert(cacti_validate_user_setting_value('ratio', '-0.0', $dbl_schema) === '0', 'double normalizes -0.0');
probe_assert(cacti_validate_user_setting_value('ratio', '42.25', $dbl_schema) === '42.25', 'double valid value');
probe_assert(cacti_validate_user_setting_value('ratio', '99.5', $dbl_schema) === '99.5', 'double max boundary');
probe_assert(cacti_validate_user_setting_value('ratio', '-10.6', $dbl_schema) === false, 'double below min');
probe_assert(cacti_validate_user_setting_value('ratio', '99.6', $dbl_schema) === false, 'double above max');
probe_assert(cacti_validate_user_setting_value('ratio', 'NAN', $dbl_schema) === false, 'double rejects NAN');
probe_assert(cacti_validate_user_setting_value('ratio', 'INF', $dbl_schema) === false, 'double rejects INF');
probe_assert(cacti_validate_user_setting_value('ratio', '-INF', $dbl_schema) === false, 'double rejects -INF');
probe_assert(cacti_validate_user_setting_value('ratio', '1e309', $dbl_schema) === false, 'double rejects overflow inf');
probe_assert(cacti_validate_user_setting_value('ratio', 'bad', $dbl_schema) === false, 'double rejects non-numeric');

$flt_schema = array('method' => 'textbox', 'value_type' => 'float', 'min' => 0.0, 'max' => 1.0);
probe_assert(cacti_validate_user_setting_value('weight', '0.5', $flt_schema) === '0.5', 'float valid value');
probe_assert(cacti_validate_user_setting_value('weight', '1.0', $flt_schema) === '1', 'float max boundary');
probe_assert(cacti_validate_user_setting_value('weight', '-0.01', $flt_schema) === false, 'float below min');
probe_assert(cacti_validate_user_setting_value('weight', '1.01', $flt_schema) === false, 'float above max');

/* time */
$time_schema = array('method' => 'textbox', 'value_type' => 'time', 'max_length' => '5');
probe_assert(cacti_validate_user_setting_value('shift', '00:00', $time_schema) === '00:00', 'time 00:00');
probe_assert(cacti_validate_user_setting_value('shift', '08:30', $time_schema) === '08:30', 'time 08:30');
probe_assert(cacti_validate_user_setting_value('shift', '23:59', $time_schema) === '23:59', 'time 23:59');
probe_assert(cacti_validate_user_setting_value('shift', '24:00', $time_schema) === false, 'time rejects 24:00');
probe_assert(cacti_validate_user_setting_value('shift', '12:60', $time_schema) === false, 'time rejects 12:60');
probe_assert(cacti_validate_user_setting_value('shift', '8:30', $time_schema) === false, 'time rejects 8:30');
probe_assert(cacti_validate_textbox_setting_value("08:30\n", $time_schema) === false, 'time rejects trailing newline');

/* Plugin fallback inference when value_type is omitted */
$plugin_int = array('method' => 'textbox', 'default' => '100', 'max_length' => '5');
probe_assert(cacti_validate_user_setting_value('plugin_timeout', '0', $plugin_int) === '0', 'plugin int fallback accepts 0');
probe_assert(cacti_validate_user_setting_value('plugin_timeout', '200', $plugin_int) === '200', 'plugin int fallback accepts 200');
probe_assert(cacti_validate_user_setting_value('plugin_timeout', '-5', $plugin_int) === false, 'plugin int fallback rejects negative');
probe_assert(cacti_validate_user_setting_value('plugin_timeout', '100001', $plugin_int) === false, 'plugin int fallback rejects > 100000');
probe_assert(cacti_validate_user_setting_value('plugin_timeout', '200; extra', $plugin_int) === false, 'plugin int fallback rejects injection');

$plugin_dbl = array('method' => 'textbox', 'default' => '0.75');
probe_assert(cacti_validate_user_setting_value('plugin_ratio', '1.25', $plugin_dbl) === '1.25', 'plugin double fallback accepts 1.25');
probe_assert(cacti_validate_user_setting_value('plugin_ratio', '-2.5', $plugin_dbl) === '-2.5', 'plugin double fallback accepts negative');
probe_assert(cacti_validate_user_setting_value('plugin_ratio', 'invalid', $plugin_dbl) === false, 'plugin double fallback rejects string');
probe_assert(cacti_validate_user_setting_value('plugin_ratio', '1e309', $plugin_dbl) === false, 'plugin double fallback rejects inf');

$plugin_flt = array('method' => 'textbox', 'default' => 2.5);
probe_assert(cacti_validate_user_setting_value('plugin_float', '3.5', $plugin_flt) === '3.5', 'plugin float default fallback');

$plugin_str = array('method' => 'textbox', 'default' => 'custom', 'max_length' => '8');
probe_assert(cacti_validate_user_setting_value('plugin_label', '12345678', $plugin_str) === '12345678', 'plugin string fallback valid');
probe_assert(cacti_validate_user_setting_value('plugin_label', '123456789', $plugin_str) === false, 'plugin string fallback too long');

$plugin_bare = array('method' => 'textbox');
probe_assert(cacti_validate_user_setting_value('plugin_note', 'plain text', $plugin_bare) === 'plain text', 'plugin no-default fallback');

/* Fail-closed rejection paths */
probe_assert(cacti_validate_user_setting_value('x', '10', array('method' => 'textbox', 'value_type' => 'bogus')) === false, 'unknown value_type rejected');
probe_assert(cacti_validate_user_setting_value('x', '10', array('method' => 'textbox', 'value_type' => 123)) === false, 'non-string value_type rejected');
probe_assert(cacti_validate_user_setting_value('x', '10', array('method' => 'textbox', 'value_type' => 'int', 'min' => 'bad')) === false, 'invalid int min rejected');
probe_assert(cacti_validate_user_setting_value('x', '10', array('method' => 'textbox', 'value_type' => 'int', 'max' => 'bad')) === false, 'invalid int max rejected');
probe_assert(cacti_validate_user_setting_value('x', '10', array('method' => 'textbox', 'value_type' => 'double', 'min' => 'bad')) === false, 'invalid double min rejected');
probe_assert(cacti_validate_user_setting_value('x', '10', array('method' => 'textbox', 'value_type' => 'double', 'max' => 'bad')) === false, 'invalid double max rejected');
probe_assert(cacti_validate_user_setting_value('', '10', array('method' => 'textbox', 'value_type' => 'int')) === false, 'empty setting name rejected');
probe_assert(cacti_validate_user_setting_value('x', '10', array()) === false, 'missing method rejected');
probe_assert(cacti_validate_user_setting_value('x', '10', array('method' => 'unsupported')) === false, 'unknown method rejected');
probe_assert(cacti_validate_user_setting_value('x', array('10'), array('method' => 'textbox', 'value_type' => 'int')) === false, 'array value rejected');
probe_assert(cacti_validate_user_setting_value('x', null, array('method' => 'textbox', 'value_type' => 'int')) === false, 'null value rejected');
probe_assert(cacti_validate_user_setting_value('x', new stdClass(), array('method' => 'textbox', 'value_type' => 'string')) === false, 'object value rejected');

/* Direct textbox helper control-character defense */
probe_assert(cacti_validate_textbox_setting_value("ok\x00bad", array('value_type' => 'string')) === false, 'direct textbox rejects NUL');
probe_assert(cacti_validate_textbox_setting_value("ok\nbad", array('value_type' => 'string')) === false, 'direct textbox rejects LF');
probe_assert(cacti_validate_textbox_setting_value("ok\rbad", array('value_type' => 'string')) === false, 'direct textbox rejects CR');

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
