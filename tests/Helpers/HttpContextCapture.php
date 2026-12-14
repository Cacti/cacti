<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace HttpContextCapture;

require_once __DIR__ . '/SourceSlice.php';
require_once dirname(__DIR__, 2) . '/lib/functions.php';

function read_config_option($name) {
	return $GLOBALS['http_context_options'][$name] ?? '';
}

function cacti_http_open(array $targets, &$headers) {
	$GLOBALS['http_context_targets'] = $targets;

	return false;
}

\cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/functions.php', 'cacti_http', __NAMESPACE__);

/**
 * Run cacti_http() without a network and return what it would open.
 *
 * @param string $url                The address
 * @param string $allow_unsafe_https The value of the setting, '' when it is switched off
 * @param array  $allowlist          The hosts the caller allows
 * @param array  $options            The options of cacti_http()
 *
 * @return array Pairs of the address and its stream context options
 */
function http_context($url, $allow_unsafe_https, array $allowlist = array(), array $options = array()) {
	$GLOBALS['http_context_options'] = array('allow_unsafe_https' => $allow_unsafe_https);
	$GLOBALS['http_context_targets'] = array();

	$status = 0;

	cacti_http($url, 2, $allowlist, $status, $options);

	return $GLOBALS['http_context_targets'];
}
