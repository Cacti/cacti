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
 */

require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 4) . '/include/global.php';
require_once dirname(__DIR__, 4) . '/lib/xml.php';
require_once dirname(__DIR__, 4) . '/lib/CactiDataQuery.php';

/** An SNMP Data Query with one index field, and one field with the given elements. */
function cacti_data_query(array $field = [], array $elements = []) : array {
	return $elements + [
		'oid_index' => '.1.3.6.1.2.1.2.2.1.1',
		'fields'    => [
			'ifIndex' => ['direction' => 'input', 'method' => 'walk', 'source' => 'index', 'oid' => '.1.3.6.1.2.1.2.2.1.1'],
			'ifDescr' => $field + ['direction' => 'input', 'method' => 'walk', 'source' => 'value', 'oid' => '.1.3.6.1.2.1.2.2.1.2'],
		],
	];
}

/** A script Data Query without one of its elements. */
function cacti_script_query(string $without) : array {
	return array_diff_key([
		'script_path' => '/x.php',
		'arg_index'   => 'index',
		'arg_query'   => 'query',
		'arg_get'     => 'get',
		'fields'      => ['a' => array_diff_key(['direction' => 'input', 'query_name' => 'a'], [$without => true])],
	], [$without => true]);
}

test('every Data Query Cacti ships passes', function () : void {
	$files = glob(dirname(__DIR__, 4) . '/resource/{snmp_queries,script_queries,script_server}/*.xml', GLOB_BRACE);

	expect($files)->not->toBeEmpty();

	foreach ($files as $file) {
		$result = CactiDataQuery::validate(xml2array((string) file_get_contents($file)));

		expect($result->messages)->toBe([], $file)->and($result->error)->toBeNull();
	}
});

test('a file without fields is not a Data Query', function (array $data_query) : void {
	$result = CactiDataQuery::validate($data_query);

	expect($result->error)->toBe('not_a_data_query')->and($result->messages)->toHaveCount(1);
})->with([
	'unreadable'   => [[]],
	'no fields'    => [['oid_index' => '.1.3']],
	'empty fields' => [['oid_index' => '.1.3', 'fields' => '']],
	'empty list'   => [['oid_index' => '.1.3', 'fields' => []]],
]);

test('a problem is reported with the element it is in', function (array $data_query, string $message) : void {
	$result = CactiDataQuery::validate($data_query);

	expect($result->error)->toBe('invalid')->and($result->messages)->toBe([$message]);
})->with([
	'no index OID'          => [cacti_data_query(elements: ['oid_index' => '']), 'The element \'oid_index\' is missing.'],
	'index pattern'         => [cacti_data_query(elements: ['oid_index_parse' => 'OID/REGEXP:[a']), 'The element \'oid_index_parse\' is not a valid regular expression.'],
	'value pattern'         => [cacti_data_query(elements: ['value_index_parse' => 'VALUE/REGEXP:(a']), 'The element \'value_index_parse\' is not a valid regular expression.'],
	'index order'           => [cacti_data_query(elements: ['index_order' => 'ifDescr:ifName']), 'The index order \'ifDescr:ifName\' names a field that is not an input field.'],
	'nested index order'    => [cacti_data_query(elements: ['index_order' => ['a' => 'b']]), 'The index order \'\' names a field that is not an input field.'],
	'output in index order' => [cacti_data_query(['direction' => 'output'], ['index_order' => 'ifDescr']), 'The index order \'ifDescr\' names a field that is not an input field.'],
	'direction'             => [cacti_data_query(['direction' => 'in']), 'Field \'ifDescr\' needs the direction input, output or input-output.'],
	'no method'             => [cacti_data_query(['method' => '']), 'Field \'ifDescr\' has no \'method\' element.'],
	'no source'             => [cacti_data_query(['source' => '']), 'Field \'ifDescr\' has no \'source\' element.'],
	'no OID'                => [cacti_data_query(['oid' => '']), 'Field \'ifDescr\' has no \'oid\' element.'],
	'bare slash'            => [cacti_data_query(['source' => 'OID/REGEXP:a/b(.*)']), 'Field \'ifDescr\' has a \'source\' element that is not a valid regular expression.'],
	'rewrite pattern'       => [cacti_data_query(['oid_rewrite_pattern' => 'OID/REGEXP:(a']), 'Field \'ifDescr\' has a \'oid_rewrite_pattern\' element that is not a valid regular expression.'],
	'no replacement'        => [cacti_data_query(['source' => 'OIDVALUE/REGEXP:(.*)']), 'Field \'ifDescr\' needs both a pattern and a replacement in its source.'],
	'empty field'           => [['oid_index' => '.1.3', 'fields' => ['ifDescr' => '']], 'Field \'ifDescr\' has no elements.'],
	'hex pattern'           => [cacti_data_query(['source' => 'OID2HEX/REGEXP:(a']), 'Field \'ifDescr\' has a \'source\' element that is not a valid regular expression.'],
	'value source pattern'  => [cacti_data_query(['source' => 'VALUE/REGEXP:(a']), 'Field \'ifDescr\' has a \'source\' element that is not a valid regular expression.'],
	'OID and value pattern' => [cacti_data_query(['source' => 'OIDVALUE/REGEXP:(a:$1']), 'Field \'ifDescr\' has a \'source\' element that is not a valid regular expression.'],
	'field index pattern'   => [cacti_data_query(['oid_index_parse' => '/(a/']), 'Field \'ifDescr\' has a \'oid_index_parse\' element that is not a valid regular expression.'],
	'unknown method'        => [cacti_data_query(['method' => 'fetch']), 'Field \'ifDescr\' needs the method get or walk.'],
	'index without method'  => [cacti_data_query(['source' => 'index', 'method' => '']), 'Field \'ifDescr\' has no \'method\' element.'],
	'script query name'     => [cacti_script_query('query_name'), 'Field \'a\' has no \'query_name\' element.'],
	'script index argument' => [cacti_script_query('arg_index'), 'The element \'arg_index\' is missing.'],
	'script query argument' => [cacti_script_query('arg_query'), 'The element \'arg_query\' is missing.'],
	'script get argument'   => [cacti_script_query('arg_get'), 'The element \'arg_get\' is missing.'],
]);

test('a script Data Query needs no SNMP elements', function () : void {
	expect(CactiDataQuery::validate(cacti_script_query(''))->messages)->toBe([]);
});

test('a field may have its own index pattern, with delimiters', function () : void {
	expect(CactiDataQuery::validate(cacti_data_query(['oid_index_parse' => '/^.*\.([0-9]+)$/']))->messages)->toBe([]);
});

test('a source pattern is accepted when discovery can use it', function (string $source) : void {
	expect(CactiDataQuery::validate(cacti_data_query(['source' => $source]))->messages)->toBe([]);
})->with([
	'escaped slash' => ['OID/REGEXP:^.*\/([0-9]+)$'],
	'hex'           => ['OID2HEX/REGEXP:^.*\.([0-9]+)$'],
	'value'         => ['VALUE/REGEXP:^(.*)$'],
	'OID and value' => ['OIDVALUE/REGEXP:^(.*)$:$1'],
	'table'         => ['VALUE/TABLE:1:up:2:down'],
]);
