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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Built-in resources for the topx plugin: top-N rankings of data sources
 * by averaged value.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_topx() : array {
	$r = [];

	$r['sources'] = [
		'title'       => 'TopX Sources',
		'description' => 'Data templates ranked by TopX and how their values are computed.',
		'realm'       => ['topx.php'],
		'from'        => 'plugin_topx_source AS s',
		'id'          => 's.id',
		'fields'      => [
			'id'              => ['sql' => 's.id',              'type' => 'int',    'description' => 'Source id.'],
			'dt_name'         => ['sql' => 's.dt_name',         'type' => 'string', 'description' => 'Data template name.', 'search' => true],
			'chart_label'     => ['sql' => 's.chart_label',     'type' => 'string', 'description' => 'Label.'],
			'sorting'         => ['sql' => 's.sorting',         'type' => 'string', 'description' => 'asc (lowest first) or desc (highest first).'],
			'operation'       => ['sql' => 's.operation',       'type' => 'string', 'description' => 'Operation on the data source values.'],
			'unit'            => ['sql' => 's.unit',            'type' => 'string', 'description' => 'Unit of the raw value.'],
			'final_operation' => ['sql' => 's.final_operation', 'type' => 'string', 'description' => 'Final conversion.'],
			'final_unit'      => ['sql' => 's.final_unit',      'type' => 'string', 'description' => 'Unit of the result.'],
			'range_normal'    => ['sql' => 's.range_normal',    'type' => 'float',  'description' => 'Upper bound of the normal range.'],
			'range_warning'   => ['sql' => 's.range_warning',   'type' => 'float',  'description' => 'Upper bound of the warning range.'],
			'range_alert'     => ['sql' => 's.range_alert',     'type' => 'float',  'description' => 'Upper bound of the alert range.'],
		],
		'default_sort' => 'dt_name',
	];

	$r['rankings'] = [
		'title'       => 'TopX Rankings',
		'description' => 'Averaged values per data source and period. Filter on age and data_template_id and sort by result_value to get the top N.',
		'realm'       => ['topx.php'],
		'item'        => false,
		'from'        => 'plugin_topx_average AS a
			LEFT JOIN data_local AS dl
			ON dl.id = a.local_data_id
			LEFT JOIN host AS h
			ON h.id = dl.host_id
			LEFT JOIN data_template_data AS dtd
			ON dtd.local_data_id = a.local_data_id',
		'id'          => 'a.local_data_id',
		'key'         => ['a.age'],
		'acl'         => ['device' => 'dl.host_id'],
		'cost'        => 2,
		'fields'      => [
			'age'              => ['sql' => 'a.age',              'type' => 'string', 'description' => 'Averaging period.', 'enum' => ['quarter', 'hour', 'day', 'week', 'month'], 'ops' => ['eq', 'in']],
			'local_data_id'    => ['sql' => 'a.local_data_id',    'type' => 'int',    'description' => 'Data source id.', 'link' => 'dataSources'],
			'data_source'      => ['sql' => 'dtd.name_cache',     'type' => 'string', 'description' => 'Data source name.', 'search' => true],
			'data_template_id' => ['sql' => 'a.data_template_id', 'type' => 'int',    'description' => 'Data template id.', 'link' => 'dataTemplates'],
			'host_id'          => ['sql' => 'dl.host_id',         'type' => 'int',    'description' => 'Device id.', 'link' => 'devices'],
			'device'           => ['sql' => 'h.description',      'type' => 'string', 'description' => 'Device description.', 'search' => true],
			'value1'           => ['sql' => 'a.value1',           'type' => 'float',  'description' => 'First value.'],
			'value1_dsname'    => ['sql' => 'a.value1_dsname',    'type' => 'string', 'description' => 'First data source item.'],
			'value2'           => ['sql' => 'a.value2',           'type' => 'float',  'description' => 'Second value.'],
			'value2_dsname'    => ['sql' => 'a.value2_dsname',    'type' => 'string', 'description' => 'Second data source item.'],
			'result_value'     => ['sql' => 'a.result_value',     'type' => 'float',  'description' => 'Ranked result.'],
			'cycles'           => ['sql' => 'a.number_of_cycles', 'type' => 'int',    'description' => 'Samples averaged.'],
		],
		'default_sort' => '-result_value',
	];

	return [
		'tag'       => 'TopX',
		'resources' => $r,
	];
}
