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

require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';

require_once dirname(__DIR__, 4) . '/lib/functions.php';

test('build_where_from_array handles single filter', function () {
	$params = [];
	$filters = ['id' => 123];
	$where = build_where_from_array($filters, $params);
	
	expect($where)->toBe('`id` = ?')
		->and($params)->toBe([123]);
});

test('build_where_from_array handles multiple filters', function () {
	$params = [];
	$filters = ['host_id' => 1, 'field_name' => "test' OR 1=1"];
	$where = build_where_from_array($filters, $params);
	
	expect($where)->toBe('`host_id` = ? AND `field_name` = ?')
		->and($params)->toBe([1, "test' OR 1=1"]);
});

test('build_where_from_array handles empty filters', function () {
	$params = [];
	$filters = [];
	$where = build_where_from_array($filters, $params);

	expect($where)->toBe('')
		->and($params)->toBe([]);
});

test('build_where_from_array matches no row when a field name is invalid', function (array $filters) {
	// leaving the filter out would match rows the caller meant to exclude
	$params = ['kept'];

	expect(build_where_from_array($filters, $params))->toBe('0 = 1')
		->and($params)->toBe(['kept']);
})->with([
	'a semicolon'               => [['invalid;field' => 2]],
	'a backtick'                => [['id` OR 1=1 --' => 1]],
	'a space'                   => [['field name' => 1]],
	'an empty name'             => [['' => 1]],
	'a list instead of a map'   => [['id']],
	'after a valid field name'  => [['valid' => 1, 'invalid;field' => 2]],
	'before a valid field name' => [['invalid;field' => 2, 'valid' => 1]],
]);

test('build_where_from_array accepts underscored field names', function () {
	$params = [];
	$where = build_where_from_array(['data_template_rrd_id' => 42], $params);

	expect($where)->toBe('`data_template_rrd_id` = ?')
		->and($params)->toBe([42]);
});
