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

beforeEach(function (): void {
	rest_api_test_reset();
});

function rest_api_test_items() : array {
	$item = fn (int $id, int $type, string $text, string $ds, int $vdef = 0, int $cdef = 0, ?string $cdef_name = null) => [
		'id'                        => $id, 'graph_type_id' => $type, 'vdef_id' => (string) $vdef, 'cdef_id' => (string) $cdef, 'cdef_name' => $cdef_name,
		'consolidation_function_id' => 1, 'text_format' => $text, 'data_source_name' => $ds, 'local_data_id' => 0,
	];

	return [
		$item(10, GRAPH_ITEM_TYPE_AREA, 'Inbound', 'traffic_in', 0, 2, 'Turn Bytes into Bits'),
		$item(11, GRAPH_ITEM_TYPE_GPRINT, 'Current:', 'traffic_in'),
		$item(12, GRAPH_ITEM_TYPE_AREA, 'Peak', 'traffic_in', 5),
		$item(13, GRAPH_ITEM_TYPE_STACK, '', 'traffic_out'),
		$item(14, GRAPH_ITEM_TYPE_LINESTACK, 'Not exported', 'x'),
		$item(15, GRAPH_ITEM_TYPE_COMMENT, 'note', ''),
		$item(16, GRAPH_ITEM_TYPE_LINE2, '|host_description| total', 'total'),
	];
}

describe('export columns', function () {
	it('numbers the exported items the way rrdtool xport does', function () {
		$columns = rest_api_export_columns_from_items(rest_api_test_items());

		expect(array_column($columns, 'name'))->toBe(['col1', 'col2', 'col3']);
		expect(array_column($columns, 'graph_item_id'))->toBe([10, 13, 16]);
		expect($columns[0])->toMatchArray(['legend' => 'Inbound', 'item_type' => 'AREA', 'data_source' => 'traffic_in', 'consolidation_function' => 'AVERAGE', 'cdef' => 'Turn Bytes into Bits']);
		expect($columns[1])->toMatchArray(['legend' => 'col2-traffic_out', 'stacked' => true, 'cdef' => null]);
		expect($columns[2]['legend'])->toBe('|host_description| total');
	});

	it('applies a legend callback for per graph substitution', function () {
		$columns = rest_api_export_columns_from_items(rest_api_test_items(), fn ($item) => str_replace('|host_description|', 'core-sw1', $item['text_format']));

		expect($columns[2]['legend'])->toBe('core-sw1 total');
	});

	it('validates the column selection', function () {
		$columns = rest_api_export_columns_from_items(rest_api_test_items());

		expect(rest_api_export_selection(null, $columns))->toBeNull();
		expect(rest_api_export_selection('*', $columns))->toBeNull();
		expect(rest_api_export_selection('col3, col1,col3', $columns))->toBe(['col3', 'col1']);
		expect(fn () => rest_api_export_selection('col4', $columns))->toThrow(Rest_Api_Error::class);
		expect(fn () => rest_api_export_selection(['col1'], $columns))->toThrow(Rest_Api_Error::class);
	});
});

describe('export document', function () {
	$xport = [
		'meta' => [
			'start'           => 1800000000, 'end' => 1800000180, 'step' => 60, 'rows' => 3, 'columns' => 2,
			'legend'          => ['col1' => 'Inbound  ', 'col2' => "Out\nbound"],
			'stacked_columns' => ['col1' => 0, 'col2' => 1],
			'title_cache'     => 'core-sw1 - Traffic', 'vertical_label' => 'bits per second',
			'local_graph_id'  => 42, 'host_id' => 7,
		],
		'data' => [
			1 => ['col1' => '1.5', 'col2' => 'NaN'],
			2 => ['col1' => '2', 'col2' => '3'],
			3 => ['col1' => 'NaN', 'col2' => '4.25'],
		],
	];

	$xmeta = [
		'NthPercentile' => [['format' => '|95:bits:0:max:2|', 'value' => '95th 1.50 M']],
		'Summation'     => [['format' => '|sum:auto:current:2:auto|', 'value' => 'Total 1 GB']],
	];

	it('carries the same summary as graph_xport.php', function () use ($xport, $xmeta) {
		$doc = rest_api_export_document($xport, $xmeta, [], null, null);

		expect($doc)->toMatchArray([
			'title'      => 'core-sw1 - Traffic', 'vertical_label' => 'bits per second',
			'start'      => 1800000000, 'end' => 1800000180, 'step' => 60,
			'total_rows' => 3, 'expected_rows' => 4, 'missing_rows' => 1,
			'graph_id'   => 42, 'host_id' => 7, 'timespan' => null,
			'start_date' => date('Y-m-d H:i:s', 1800000000),
		]);
		expect($doc['nth_percentile'])->toBe([['value' => '95th 1.50 M', 'format' => '|95:bits:0:max:2|']]);
		expect($doc['summation'])->toBe([['value' => 'Total 1 GB', 'format' => '|sum:auto:current:2:auto|']]);
	});

	it('takes legends from rrdtool, timestamps rows by step and nulls NaN', function () use ($xport) {
		$doc = rest_api_export_document($xport, [], [], null, null);

		expect(array_column($doc['columns'], 'legend'))->toBe(['Inbound', 'Out bound']);
		expect($doc['columns'][1]['stacked'])->toBeTrue();
		expect($doc['rows'][0])->toBe(['date' => date('Y-m-d H:i:s', 1800000000), 'timestamp' => 1800000000, 'col1' => 1.5, 'col2' => null]);
		expect($doc['rows'][2]['timestamp'])->toBe(1800000120);
	});

	it('returns only the selected columns', function () use ($xport) {
		$doc = rest_api_export_document($xport, [], [], ['col2'], ['id' => 7, 'slug' => 'last_day']);

		expect(array_column($doc['columns'], 'name'))->toBe(['col2']);
		expect(array_keys($doc['rows'][1]))->toBe(['date', 'timestamp', 'col2']);
		expect($doc['timespan']['slug'])->toBe('last_day');
	});

	it('derives the end date like graph_xport.php when rrdtool reports end == start', function () use ($xport) {
		$xport['meta']['end'] = $xport['meta']['start'];

		$doc = rest_api_export_document($xport, [], [], null, null);

		expect($doc['end'])->toBe(1800000120);
		expect($doc['expected_rows'])->toBe(3);
	});

	it('writes the graph_xport.php CSV layout', function () use ($xport, $xmeta) {
		$csv   = rest_api_export_csv(rest_api_export_document($xport, $xmeta, [], null, null));
		$lines = explode("\n", trim($csv));

		expect($lines[0])->toBe('Title,"core-sw1 - Traffic"');
		expect($lines[5])->toBe('"Total Rows",3');
		expect($lines[10])->toBe('"Nth Percentile","95th 1.50 M",|95:bits:0:max:2|');
		expect($lines[11])->toStartWith('Summation,');
		expect($lines[12])->toBeIn(['""', '']);
		expect($lines[13])->toBe('Date,Inbound,"Out bound"');
		expect($lines[14])->toEndWith(',1.5,NaN');
	});
});

describe('time selection', function () {
	it('finds Cacti time spans by id or name', function () {
		expect(rest_api_timespan_lookup('7'))->toMatchArray(['id' => 7, 'slug' => 'last_day', 'name' => 'Last Day']);
		expect(rest_api_timespan_lookup('PREV_WEEK'))->toMatchArray(['id' => 26]);
		expect(rest_api_timespan_lookup('0'))->toBeNull();
		expect(rest_api_timespan_lookup('forever'))->toBeNull();
		expect(rest_api_timespan_lookup(['7']))->toBeNull();
	});

	it('accepts ISO dates for explicit ranges', function () {
		expect(rest_api_parse_time('2026-12-01T08:00:00Z', 0, 0))->toBe(strtotime('2026-12-01T08:00:00Z'));
		expect(rest_api_parse_time('2026-12-01', 0, 0))->toBe(strtotime('2026-12-01'));
		expect(rest_api_parse_time('2026-12-01 08:30+02:00', 0, 0))->toBe(strtotime('2026-12-01 08:30+02:00'));
		expect(fn () => rest_api_parse_time('2026-13-45x', 0, 0))->toThrow(Rest_Api_Error::class);
	});

	it('refuses a time span combined with a range', function () {
		expect(fn () => rest_api_export_window(['timespan' => 'last_day', 'start' => '-1h'], 1))->toThrow(Rest_Api_Error::class);
		expect(fn () => rest_api_export_window(['timespan' => 'nope'], 1))->toThrow(Rest_Api_Error::class);
	});

	it('uses an explicit range as given', function () {
		[$start, $end, $span] = rest_api_export_window(['start' => '1800000000', 'end' => '1800003600'], 1);

		expect([$start, $end, $span])->toBe([1800000000, 1800003600, null]);
	});
});

describe('public path', function () {
	it('follows the short path the client called', function () {
		$_SERVER['REQUEST_URI'] = '/cacti/api/v1/devices?fields=id';
		rest_api_detect_request_base('/v1/devices');

		expect(rest_api_base_url())->toBe('/cacti/api/v1');

		$_SERVER['REQUEST_URI'] = '/v1/graphs/6/data';
		rest_api_detect_request_base('/v1/graphs/6/data');

		expect(rest_api_base_url())->toBe('/v1');
	});

	it('ignores paths with unsafe characters', function () {
		expect(rest_api_is_valid_path('/cacti/api'))->toBeTrue();
		expect(rest_api_is_valid_path('/cacti/<x>'))->toBeFalse();
		expect(rest_api_is_valid_path('/cacti/../etc'))->toBeFalse();
		expect(rest_api_is_valid_path('cacti'))->toBeFalse();
	});
});

describe('export columns from the database', function () {
	it('builds per graph columns with the data source title filled in', function () {
		$lib = sys_get_temp_dir() . '/restapi-lib-' . bin2hex(random_bytes(4));

		mkdir($lib);
		file_put_contents($lib . '/rrd.php', "<?php\n");

		$GLOBALS['config']['library_path']   = $lib;
		$GLOBALS['rest_api_test_db']['row']   = ['local_graph_id' => 6, 'host_id' => 1, 'snmp_query_id' => 0, 'snmp_index' => ''];
		$GLOBALS['rest_api_test_db']['assoc'] = [
			['id' => 1, 'graph_type_id' => GRAPH_ITEM_TYPE_AREA, 'vdef_id' => 0, 'cdef_id' => 0, 'consolidation_function_id' => 1, 'text_format' => 'In |data_source_title|', 'task_item_id' => 3, 'data_source_name' => 'traffic_in', 'local_data_id' => 9, 'cdef_name' => null],
		];

		$columns = rest_api_graph_export_columns(6);

		expect($columns[0]['legend'])->toBe('In Data Source 9');
		expect(implode("\n", array_column($GLOBALS['rest_api_test_sql'], 0)))->toContain('gti.local_graph_id = ?');

		unlink($lib . '/rrd.php');
		rmdir($lib);
	});
});

describe('default time span', function () {
	it('uses the user\'s default time span when no range or span is given', function () {
		$lib = sys_get_temp_dir() . '/restapi-lib-' . bin2hex(random_bytes(4));

		mkdir($lib);
		file_put_contents($lib . '/time.php', "<?php\nif (!function_exists('get_timespan')) {\n\tfunction get_timespan(&\$span, \$curr_time, \$timespan_given, \$first_weekdayid) {\n\t\t\$span['begin_now'] = \$curr_time - 86400;\n\t\t\$span['end_now']   = \$curr_time;\n\t}\n}\n");

		$GLOBALS['config']['library_path']                         = $lib;
		$GLOBALS['rest_api_test_settings']['user:default_timespan'] = GT_LAST_DAY;

		[$start, $end, $span] = rest_api_export_window([], 1);

		expect($end - $start)->toBe(86400);
		expect($span['slug'])->toBe('last_day');

		unlink($lib . '/time.php');
		rmdir($lib);
	});
});
