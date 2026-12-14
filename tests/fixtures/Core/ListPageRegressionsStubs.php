<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Stand-ins for the helpers the page snippets ListPageRegressionsProbe.php runs
 * call. They live in the snippets' namespace, so the real global helpers the
 * probe loads stay usable everywhere else.
 */

namespace ListPageProbe;

function get_request_var($name, $default = '') {
	return $GLOBALS['list_probe_request'][$name] ?? $default;
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['list_probe_request'][$name] ?? $default;
}

function isset_request_var($name) {
	return array_key_exists($name, $GLOBALS['list_probe_request']);
}

function __($text, ...$args) {
	return cacti_sizeof($args) ? vsprintf($text, $args) : $text;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function read_config_option($name) {
	return '';
}

function read_user_setting($name, $default = '') {
	return $default;
}

function api_plugin_hook_function($name, $value = '') {
	return $value;
}

function html_nav_bar($base_url, ...$args) {
	return $base_url;
}

function db_fetch_assoc($sql) {
	return $GLOBALS['list_probe_pdo']->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
}

function db_execute_prepared($sql, $params = array()) {
	$statement = $GLOBALS['list_probe_pdo']->prepare($sql);

	return $statement->execute($params);
}
