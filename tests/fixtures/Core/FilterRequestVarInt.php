<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\FilterRequestVarInt;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Loads the unchanged get_filter_request_var() with its request cache
 * stubbed, and checks that the default integer filter with no options
 * returns an int for every request state while other calls keep their
 * uncast results.
 */

const FILTER_VALIDATE_IS_REGEX         = 99999;
const FILTER_VALIDATE_IS_NUMERIC_ARRAY = 100000;
const FILTER_VALIDATE_IS_NUMERIC_LIST  = 100001;

$GLOBALS['frvi_cache'] = [];

function isset_request_var($name) {
	return isset($_REQUEST[$name]);
}
function isempty_request_var($name) {
	return $_REQUEST[$name] === '';
}
function get_nfilter_request_var($name) {
	return $_REQUEST[$name] ?? '';
}
function get_request_var($name) {
	return $GLOBALS['frvi_cache'][$name] ?? '';
}
function set_request_var($name, $value) {
	$GLOBALS['frvi_cache'][$name] = $value;
}
function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}
function update_order_string() {
}
function die_html_input_error($name, $value) {
	throw new RuntimeException('Unexpected input error for ' . $name);
}

function is_base64_encoded(string $data) : bool {
	return (bool) preg_match('/^[a-zA-Z0-9\/+]*={0,2}$/', $data) && base64_encode((string) base64_decode($data, true)) === $data;
}
function validate_is_regex($value) {
	return @preg_match('/' . str_replace('/', '\/', $value) . '/', '') !== false ? true : 'bad regex';
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html_utility.php', 'get_filter_request_var', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html_utility.php', 'is_ui_encoded_filter', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html_utility.php', 'validate_store_request_vars', __NAMESPACE__);

function frvi_call(?string $raw, int $filter = FILTER_VALIDATE_INT, array $options = []) : mixed {
	$_REQUEST              = $raw === null ? [] : ['id' => $raw];
	$GLOBALS['frvi_cache'] = [];

	return get_filter_request_var('id', $filter, $options);
}

$cases = [
	'valid id'      => [frvi_call('42'), 42],
	'zero'          => [frvi_call('0'), 0],
	'empty'         => [frvi_call(''), 0],
	'undefined'     => [frvi_call('undefined'), 0],
	'unset'         => [frvi_call(null), 0],
	'range unset'   => [frvi_call(null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]), null],
	'range empty'   => [frvi_call('', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]), ''],
	'default'       => [frvi_call('undefined', FILTER_VALIDATE_INT, ['default' => -1]), -1],
	'other filter'  => [frvi_call('abc', FILTER_DEFAULT), 'abc'],
];

// A regex filter: the UI sends base64 of the typed text, a direct URL sends the plain value.
$regex                       = static fn (string $raw) : mixed => frvi_call($raw, FILTER_VALIDATE_IS_REGEX);
$cases['ui encoded word']    = [$regex(base64_encode('load')), 'load'];
$cases['ui encoded regex']   = [$regex(base64_encode('eth[0-9]+')), 'eth[0-9]+'];
$cases['ui encoded utf-8']   = [$regex(base64_encode('café')), 'café'];
$cases['plain base64 word']  = [$regex('stat'), 'stat'];
$cases['plain word test']    = [$regex('test'), 'test'];
$cases['plain word qwer']    = [$regex('qwer'), 'qwer'];
$cases['plain word']         = [$regex('router'), 'router'];
$cases['plain word acid']    = [$regex('acid'), 'acid'];
$cases['plain word acme']    = [$regex('acme'), 'acme'];

// The page filter loader decodes the same way.
$store = static function (string $raw) : mixed {
	$_REQUEST              = ['rfilter' => $raw];
	$GLOBALS['frvi_cache'] = [];
	validate_store_request_vars(['rfilter' => ['filter' => FILTER_VALIDATE_IS_REGEX, 'default' => '']]);

	return $GLOBALS['frvi_cache']['rfilter'];
};
$cases['store ui encoded'] = [$store(base64_encode('load')), 'load'];
$cases['store plain word'] = [$store('stat'), 'stat'];

foreach ($cases as $label => [$actual, $expected]) {
	if ($actual !== $expected) {
		throw new RuntimeException($label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
	}
}

print json_encode(['passed' => count($cases)], JSON_THROW_ON_ERROR) . "\n";
