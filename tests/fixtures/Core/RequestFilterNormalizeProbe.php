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

/* the row count a page reads after a request, or a stored session value, for $filters */
function probe_rows(array $filters, ?string $requested, ?string $stored = null) {
	$_SESSION = ($stored === null ? [] : ['sess_default_rows' => $stored]);
	$_REQUEST = ($requested === null ? [] : ['rows' => $requested]);
	$_GET     = $_REQUEST;

	$GLOBALS['_CACTI_REQUEST'] = [];

	validate_store_request_vars($filters, 'sess_log');

	return get_request_var('rows');
}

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
]));
