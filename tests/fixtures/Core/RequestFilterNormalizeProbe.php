<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs validate_store_request_vars() over a page and an integer filter for
 * each request and stored session in turn, and prints the page and filter
 * values the page would then read as JSON.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

$config = ['is_web' => false, 'config_options_array' => ['log_validation' => '', 'i18n_language_support' => '0']];

require_once $root . '/include/global_constants.php';
require_once $root . '/lib/functions.php';
require_once $root . '/lib/html_utility.php';
require_once $root . '/lib/html.php';
require_once $root . '/include/global_languages.php';

$_SERVER['SCRIPT_NAME'] = 'utilities.php';

$filters = [
	'page'       => ['filter' => FILTER_VALIDATE_INT, 'default' => '1'],
	'tail_lines' => ['filter' => FILTER_VALIDATE_INT, 'pageset' => true, 'default' => '-1'],
	'host_id'    => ['filter' => FILTER_VALIDATE_INT, 'default' => ''],
	'rows'       => ['filter' => FILTER_VALIDATE_INT, 'pageset' => true, 'default' => '-1'],
];

$cases = [
	'empty_request'   => [['page' => '', 'tail_lines' => ''], []],
	'page_zero'       => [['page' => '0'], []],
	'page_negative'   => [['page' => '-1'], []],
	'page_two'        => [['page' => '2', 'tail_lines' => '50'], []],
	'stored_empty'    => [[], ['sess_log_page' => '', 'sess_log_tail_lines' => '']],
	'stored_negative' => [[], ['sess_log_page' => '-3', 'sess_log_tail_lines' => '100']],
];

$result = [];

/* a refused value ends the request in production, here it ends the case */
function die_html_input_error($variable = '', $value = '', $message = '') {
	throw new RuntimeException('refused ' . $variable . ' ' . (is_array($value) ? json_encode($value) : $value));
}

/* what validate_store_request_vars() makes of one request, or the refusal */
function probe_store(array $filters, array $request) {
	$_SESSION = [];
	$_REQUEST = $request;
	$_GET     = $request;

	$GLOBALS['_CACTI_REQUEST'] = [];

	try {
		validate_store_request_vars($filters, 'sess_arr');
	} catch (RuntimeException $e) {
		return $e->getMessage();
	}

	return get_request_var(array_key_first($filters));
}

/* what get_filter_request_var() makes of one request, or the refusal */
function probe_filter(string $name, $value, int $filter = FILTER_VALIDATE_INT, array $options = []) {
	$_REQUEST = [$name => $value];
	$_GET     = $_REQUEST;

	$GLOBALS['_CACTI_REQUEST'] = [];

	try {
		return get_filter_request_var($name, $filter, $options);
	} catch (RuntimeException $e) {
		return $e->getMessage();
	}
}

/* the row count a page reads after a request, or a stored session value, for $filters */
function probe_rows(array $filters, ?string $requested, ?string $stored = null) {
	$_SESSION = ($stored === null ? [] : ['sess_default_rows' => $stored]);
	$_REQUEST = ($requested === null ? [] : ['rows' => $requested]);
	$_GET     = $_REQUEST;

	$GLOBALS['_CACTI_REQUEST'] = [];

	validate_store_request_vars($filters, 'sess_log');

	return get_request_var('rows');
}

/* the Location filter value that the Device list or the graph List View reads after a request */
function probe_location(callable $validate, string $location) {
	$_SESSION = [];
	$_REQUEST = ['location' => $location];
	$_GET     = $_REQUEST;

	$GLOBALS['_CACTI_REQUEST'] = [];

	$validate();

	return get_request_var('location');
}

if (!function_exists('api_plugin_hook_function')) {
	function api_plugin_hook_function($name, $data = null) {
		return $data;
	}
}

cacti_fixture_source_function($root . '/host.php', 'host_validate_vars', 'RequestFilterNormalizeProbe');

$graph_list_filters = static function () use ($root) {
	cacti_fixture_source_block($root . '/graph_view.php', 'RequestFilterNormalizeProbe', "/^(\t\/\* =+ input validation and session storage =+ \*\/\n\t\\\$filters = array\(.*?validate_store_request_vars\(\\\$filters, 'sess_gl'\);)$/ms");
};

$location = "Bob's rack (A) <1> & 2";

foreach ($cases as $case => [$request, $session]) {
	$_SESSION = $session;
	$_REQUEST = $request;
	$_GET     = $request;

	$GLOBALS['_CACTI_REQUEST'] = [];

	validate_store_request_vars($filters, 'sess_log');

	$result[$case] = [
		'page'       => get_request_var('page'),
		'tail_lines' => get_request_var('tail_lines'),
		'host_id'    => get_request_var('host_id'),
		'stored'     => $_SESSION['sess_log_page'] ?? null,
	];
}

print json_encode(array_merge($result, [
	'location' => [
		'device'     => probe_location('RequestFilterNormalizeProbe\\host_validate_vars', $location),
		'graph_list' => probe_location($graph_list_filters, $location),
	],
	'rows'  => [
		'zero'     => probe_rows($filters, '0'),
		'minus_2'  => probe_rows($filters, '-2'),
		'default'  => probe_rows($filters, '-1'),
		'positive' => probe_rows($filters, '25'),
		'stored'   => probe_rows($filters, null, '-5'),
		'sentinel' => probe_rows(array_merge($filters, ['rows' => $filters['rows'] + ['sentinels' => [-2]]]), '-2'),
	],
	'regex' => [
		'quote'   => validate_is_regex("Bob's"),
		'slash'   => validate_is_regex('eth0/1'),
		'invalid' => validate_is_regex('(unclosed') === true,
	],
	'arrays' => [
		'store_regex'    => probe_store(['rfilter' => ['filter' => FILTER_VALIDATE_IS_REGEX, 'default' => '']], ['rfilter' => ['x']]),
		'store_list'     => probe_store(['graph_template_id' => ['filter' => FILTER_VALIDATE_IS_NUMERIC_LIST, 'default' => '']], ['graph_template_id' => ['1']]),
		'store_callback' => probe_store(['sort_direction' => ['filter' => FILTER_CALLBACK, 'default' => 'ASC', 'options' => ['options' => 'sanitize_search_string']]], ['sort_direction' => ['DESC']]),
		'store_numeric'  => probe_store(['graph_ids' => ['filter' => FILTER_VALIDATE_IS_NUMERIC_ARRAY, 'default' => []]], ['graph_ids' => ['1', '2']]),
		'store_scalar'   => probe_store(['sort_direction' => ['filter' => FILTER_CALLBACK, 'default' => 'ASC', 'options' => ['options' => 'sanitize_search_string']]], ['sort_direction' => 'DESC']),
		'get_int'        => probe_filter('id', ['1']),
		'get_list'       => probe_filter('graph_template_id', ['1'], FILTER_VALIDATE_IS_NUMERIC_LIST),
		'get_required'   => probe_filter('ids', ['1', '2'], FILTER_VALIDATE_INT, ['flags' => FILTER_REQUIRE_ARRAY]),
		'get_scalar'     => probe_filter('id', '7'),
	],
]));
