<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The shared request validation hands every list page a page number whose
 * LIMIT offset stays an integer for any usual row count.
 */

namespace PageRequestVarClampFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function get_request_var($name) {
	return $GLOBALS['clamp_req'][$name] ?? '';
}

function get_nfilter_request_var($name) {
	return (string) ($GLOBALS['clamp_req'][$name] ?? '');
}

function set_request_var($name, $value) {
	$GLOBALS['clamp_req'][$name] = $value;
	$_REQUEST[$name]             = $value;
}

function isset_request_var($name) {
	return isset($GLOBALS['clamp_req'][$name]);
}

function isempty_request_var($name) {
	return empty($GLOBALS['clamp_req'][$name]);
}

function html_filter_accepts_array($filter, $options) {
	return false;
}

function update_order_string() {
}

function die_html_input_error(...$args) {
	throw new \RuntimeException('invalid input');
}

beforeAll(function () {
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html_utility.php', 'validate_store_request_vars', __NAMESPACE__);
});

it('keeps the page of a list inside the range of an integer offset', function (string $variable, string $value, string $expected) {
	$GLOBALS['clamp_req'] = array($variable => $value);
	$_REQUEST             = $GLOBALS['clamp_req'];

	validate_store_request_vars(array($variable => array('filter' => FILTER_VALIDATE_INT, 'default' => '1')));

	expect((string) get_request_var($variable))->toBe($expected);
})->with(array(
	'page, ordinary'          => array('page', '7', '7'),
	'page, largest accepted'  => array('page', '2147483647', '2147483647'),
	'page, above it'          => array('page', '2147483648', '1'),
	'page, PHP_INT_MAX'       => array('page', (string) PHP_INT_MAX, '1'),
	'page, negative'          => array('page', '-4', '1'),
	'paged, ordinary'         => array('paged', '7', '7'),
	'paged, above the limit'  => array('paged', '99999999999999999', '1'),
	'paged, PHP_INT_MAX'      => array('paged', (string) PHP_INT_MAX, '1'),
	'paged, negative'         => array('paged', '-4', '1'),
));
