<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Loads the real include/global_settings.php and runs the unchanged save loop
 * of settings.php over a tab for each submitted form, printing which settings
 * it stored and which it refused as JSON.
 */

namespace CactiSettingsTabSaveProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require __DIR__ . '/UserSettingsGlobalBootstrap.php';

\cacti_fixture_source_function($root . '/lib/auth.php', 'auth_basic_logout_url_validate', '');
\cacti_fixture_source_function($root . '/lib/functions.php', 'validate_email_list', '');
\cacti_fixture_source_function($root . '/lib/functions.php', 'clog_exclude_pattern', '');

$GLOBALS['probe_req']   = array();
$GLOBALS['probe_saved'] = array();

function isset_request_var($name) {
	return isset($GLOBALS['probe_req'][$name]);
}

function get_request_var($name) {
	return $GLOBALS['probe_req'][$name] ?? '';
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['probe_req'][$name] ?? $default;
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['probe_saved'][$params[0]] = $params[1] ?? '';

	return true;
}

function db_execute($sql) {
	return true;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return '';
}

function form_secret_value($name, $stored) {
	return get_nfilter_request_var($name);
}

function is_remote_path_setting($name) {
	return false;
}

function is_valid_pathname($path) {
	return true;
}

$block = '/^(\tforeach \(\$settings\[get_request_var\(\'tab\'\)\] as \$field_name => \$field_array\) \{\n.*?\n\t\}\n)/ms';

/**
 * Saves one settings tab with every field at its default except $values, and
 * returns the values stored and the names refused.
 */
function probe_save(string $tab, array $values) : array {
	global $settings, $root, $block;

	$request = array('tab' => $tab);

	foreach ($settings[$tab] as $name => $field) {
		if (isset($field['default']) && !in_array($field['method'], array('checkbox', 'checkbox_group', 'header', 'spacer'), true)) {
			$request[$name] = (string) $field['default'];
		}
	}

	$GLOBALS['probe_req']   = array_merge($request, $values);
	$GLOBALS['probe_saved'] = array();
	$_SESSION               = array();

	$vars = \cacti_fixture_source_block($root . '/settings.php', __NAMESPACE__, $block, array(
		'settings'        => $settings,
		'errors'          => array(),
		'inserts'         => array(),
		'local_db_cnn_id' => false,
	));

	return array(
		'saved'   => array_intersect_key($GLOBALS['probe_saved'], $values),
		'refused' => array_keys($_SESSION['sess_error_fields'] ?? array()),
		'errors'  => array_keys($vars['errors']),
		'inserts' => $vars['inserts'],
	);
}

$result = array(
	'visual_bad' => probe_save('visual', array(
		'max_display_rows'  => 'abc',
		'max_title_length'  => '0',
		'clog_exclude'      => '(unclosed',
		'title_size'        => 'big',
		'min_tree_width'    => '170',
	)),
	'visual_good' => probe_save('visual', array(
		'max_display_rows' => '500',
		'clog_exclude'     => 'AUTH',
		'title_size'       => '8.5',
	)),
	'visual_empty' => probe_save('visual', array(
		'clog_exclude'     => '',
		'max_display_rows' => '',
	)),
	'snmp' => probe_save('snmp', array(
		'snmp_port'    => '70000',
		'snmp_retries' => '0',
		'ping_timeout' => "r2A<i>x</i>\"'9z",
	)),
	'general' => probe_save('general', array(
		'selective_device_debug' => '1, 22',
		'automation_email'       => 'ops@example.com, Admin <admin@example.com>, root',
		'automation_fromemail'   => "r2A<i>x</i>\"'9z",
	)),
	'general_empty' => probe_save('general', array(
		'selective_device_debug' => '',
		'automation_email'       => '',
	)),
	'general_bad_debug' => probe_save('general', array(
		'selective_device_debug' => '1;2',
	)),
	'general_log' => probe_save('general', array(
		'log_pstats' => 'on',
	)),
	'items' => (function () {
		/* a plugin setting that groups several values under one name */
		$GLOBALS['settings']['general']['probe_group'] = array('method' => 'textbox_group', 'items' => array('probe_group_a' => array(), 'probe_group_b' => array()));

		$result = probe_save('general', array('probe_group_a' => 'x'));

		unset($GLOBALS['settings']['general']['probe_group']);

		return $result;
	})(),
	'mail' => probe_save('mail', array(
		'settings_how'                  => '2',
		'settings_smtp_password'        => 'aaa',
		'settings_smtp_password_confirm' => 'bbb',
		'settings_smtp_timeout'         => '15',
		'settings_dns_primary'          => '',
		'settings_dns_secondary'        => 'dns.example',
		'settings_dns_timeout'          => '777',
		'base_url'                      => 'javascript:alert(1)',
		'settings_from_email'           => 'cacti@example.com',
	)),
	'path' => probe_save('path', array(
		'logrotate_retain' => '366',
	)),
	'boost' => probe_save('boost', array(
		'boost_failure_max_age_days' => '31',
		'boost_failure_max_retries'  => '5',
	)),
	'array' => probe_save('path', array(
		'path_rrdtool'     => array('/usr/bin/rrdtool'),
		'logrotate_retain' => '7',
	)),
	'ldap_help' => $settings['authentication']['ldap_search_filter']['description'],
	'clog_help' => $settings['visual']['clog_exclude']['description'],
);

print json_encode($result, JSON_THROW_ON_ERROR) . "\n";
