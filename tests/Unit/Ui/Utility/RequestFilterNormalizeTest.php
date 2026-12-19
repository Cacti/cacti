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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

beforeAll(function () {
	$GLOBALS['request_filter_normalize'] = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/RequestFilterNormalizeProbe.php');
});

test('an empty or out of range page and an empty integer filter fall back to their defaults', function () {
	$res = $GLOBALS['request_filter_normalize'];

	expect($res['empty_request']['page'])->toBe('1')
		->and($res['empty_request']['tail_lines'])->toBe('-1')
		->and($res['page_zero']['page'])->toBe(1)
		->and($res['page_negative']['page'])->toBe(1)
		->and($res['page_negative']['stored'])->toBe(1)
		->and($res['page_two']['page'])->toBe(2)
		->and($res['page_two']['tail_lines'])->toBe(50);
});

test('values restored from the session are normalised the same way', function () {
	$res = $GLOBALS['request_filter_normalize'];

	expect($res['stored_empty']['page'])->toBe('1')
		->and($res['stored_empty']['tail_lines'])->toBe('-1')
		->and($res['stored_negative']['page'])->toBe(1)
		->and($res['stored_negative']['tail_lines'])->toBe('100');
});

test('an integer filter whose default is empty keeps the empty value', function () {
	expect($GLOBALS['request_filter_normalize']['empty_request']['host_id'])->toBe('');
});

test('a row count below one falls back to the default unless it is the default or a sentinel the page declares', function () {
	expect($GLOBALS['request_filter_normalize']['rows'])->toBe([
		'zero'     => '-1',
		'minus_2'  => '-1',
		'default'  => -1,
		'positive' => 25,
		'stored'   => '-1',
		'sentinel' => -2,
	]);
});

test('a regular expression filter may contain a quote or a slash, an invalid one is still refused', function () {
	expect($GLOBALS['request_filter_normalize']['regex'])->toBe([
		'quote'   => true,
		'slash'   => true,
		'invalid' => false,
	]);
});

test('an array value for a scalar filter is refused instead of reaching the filter', function () {
	expect($GLOBALS['request_filter_normalize']['arrays'])->toBe([
		'store_regex'    => 'refused rfilter ["x"]',
		'store_list'     => 'refused graph_template_id ["1"]',
		'store_callback' => 'refused sort_direction ["DESC"]',
		'store_numeric'  => ['1', '2'],
		'store_scalar'   => 'DESC',
		'get_int'        => 'refused id ["1"]',
		'get_list'       => 'refused graph_template_id ["1"]',
		'get_required'   => [1, 2],
		'get_scalar'     => 7,
	]);
});

test('the Location filter of the device list and the graph List View keeps a location as stored', function () {
	expect($GLOBALS['request_filter_normalize']['location'])->toBe([
		'device'     => "Bob's rack (A) <1> & 2",
		'graph_list' => "Bob's rack (A) <1> & 2",
	]);
});