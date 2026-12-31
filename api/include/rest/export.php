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

/*
 * Graph data export. Produces the same information as Cacti's
 * graph_xport.php (summary header, Nth percentile and summation lines,
 * one column per exported graph item, one row per step) as JSON or CSV,
 * for an explicit time range or one of Cacti's predefined time spans.
 */

/**
 * Cacti's predefined time spans (the graph page time selector), keyed by id.
 *
 * @return array<int,array{id:int,slug:string,name:string}>
 */
function rest_api_timespans() : array {
	global $graph_timespans;

	static $out = null;

	if ($out !== null) {
		return $out;
	}

	$out    = [];
	$consts = get_defined_constants(true)['user'] ?? [];

	foreach ($consts as $const => $value) {
		if (strncmp($const, 'GT_', 3) !== 0 || $const === 'GT_CUSTOM' || !is_int($value)) {
			continue;
		}

		$out[$value] = [
			'id'   => $value,
			'slug' => strtolower(substr($const, 3)),
			'name' => (string) ($graph_timespans[$value] ?? strtolower(substr($const, 3))),
		];
	}

	ksort($out);

	return $out;
}

/**
 * Find a time span by id (7) or slug (last_day).
 *
 * @param mixed $value Raw parameter.
 *
 * @return array{id:int,slug:string,name:string}|null
 */
function rest_api_timespan_lookup(mixed $value) : ?array {
	if (!is_scalar($value)) {
		return null;
	}

	$value = strtolower(trim((string) $value));

	foreach (rest_api_timespans() as $span) {
		if ($value === (string) $span['id'] || $value === $span['slug']) {
			return $span;
		}
	}

	return null;
}

/**
 * Resolve the export window from timespan, start/end and anchor parameters.
 *
 * Precedence: an explicit start/end range, else a timespan, else the user's
 * default time span (as on the graph page), else the last day. Time spans
 * are anchored like the Cacti graph pages, at the last poller run, unless
 * anchor=now.
 *
 * @param array<string,mixed> $params  Query parameters.
 * @param int                 $user_id Caller.
 *
 * @return array{0:int,1:int,2:array<string,mixed>|null}
 *
 * @throws Rest_Api_Error
 */
function rest_api_export_window(array $params, int $user_id) : array {
	$has_range = (isset($params['start']) && $params['start'] !== '') || (isset($params['end']) && $params['end'] !== '');
	$has_span  = isset($params['timespan']) && $params['timespan'] !== '';
	$now       = time();

	if ($has_range && $has_span) {
		throw new Rest_Api_Error(400, 'CONFLICTING_PARAMETERS', 'Use either timespan or start/end, not both', field: 'timespan');
	}

	if ($has_range) {
		$start = rest_api_parse_time($params['start'] ?? null, $now - 86400, $now, 'start');
		$end   = rest_api_parse_time($params['end'] ?? null, $now, $now, 'end');

		if ($start >= $end) {
			throw new Rest_Api_Error(400, 'INVALID_TIME_RANGE', 'start must be before end', field: 'start');
		}

		return [$start, $end, null];
	}

	if ($has_span) {
		$span = rest_api_timespan_lookup($params['timespan']);

		if ($span === null) {
			throw new Rest_Api_Error(400, 'UNKNOWN_TIMESPAN', 'Unknown timespan. See /v1/timespans for the ids and names', field: 'timespan');
		}
	} else {
		$span = rest_api_timespan_lookup(read_user_setting('default_timespan', GT_LAST_DAY, false, $user_id)) ?? rest_api_timespan_lookup(GT_LAST_DAY) ?? throw new Rest_Api_Error(500, 'NO_TIMESPANS', 'Cacti defines no graph time spans');
	}

	$anchor = strtolower(rest_api_str($params['anchor'] ?? 'poller'));

	if (!in_array($anchor, ['poller', 'now'], true)) {
		throw new Rest_Api_Error(400, 'INVALID_ANCHOR', 'anchor must be poller or now', field: 'anchor');
	}

	[$start, $end, $anchor_time] = rest_api_timespan_window($span['id'], $anchor, $user_id);

	return [$start, $end, $span + ['anchor' => $anchor, 'anchor_time' => $anchor_time]];
}

/**
 * Start and end of a predefined time span, computed by Cacti's get_timespan().
 *
 * @param int    $span_id Time span id.
 * @param string $anchor  poller|now.
 * @param int    $user_id User whose first weekday setting applies.
 *
 * @return array{0:int,1:int,2:int}
 */
function rest_api_timespan_window(int $span_id, string $anchor, int $user_id) : array {
	include_once(CACTI_PATH_LIBRARY . '/time.php');

	$time = time();

	if ($anchor === 'poller') {
		$last = rest_api_int(read_config_option('poller_lastrun_1', true));

		if ($last > 0) {
			$time = $last;
		}
	}

	$span = [];

	get_timespan($span, $time, $span_id, rest_api_int(read_user_setting('first_weekdayid', 0, false, $user_id)));

	/** @var array{begin_now:int|string,end_now:int|string} $span */
	return [(int) $span['begin_now'], (int) $span['end_now'], $time];
}

/**
 * True when Cacti's xport writes an XPORT line for this graph item; mirrors
 * the condition in rrdtool_function_graph().
 *
 * @param RestApiRow $item Graph item row (graph_type_id, vdef_id).
 *
 * @return bool
 */
function rest_api_export_item_exported(array $item) : bool {
	global $graph_item_types;

	$type = $graph_item_types[$item['graph_type_id']] ?? '';

	return (string) $item['vdef_id'] === '0' && (bool) preg_match('/^(AREA|AREA:STACK|LINE[123]|STACK)$/', $type);
}

/**
 * Graph template items (local_graph_id = 0) or graph items, in sequence.
 *
 * @param string $column graph_template_id or local_graph_id.
 * @param int    $id     Id.
 *
 * @return array<int,RestApiRow>
 */
function rest_api_export_items(string $column, int $id) : array {
	$where = $column === 'local_graph_id'
		? 'gti.local_graph_id = ?'
		: 'gti.graph_template_id = ? AND gti.local_graph_id = 0';

	$items = rest_api_rows(db_fetch_assoc_prepared("SELECT gti.id, gti.graph_type_id, gti.vdef_id, gti.cdef_id,
		gti.consolidation_function_id, gti.text_format, gti.task_item_id,
		dtr.data_source_name, dtr.local_data_id, cdef.name AS cdef_name
		FROM graph_templates_item AS gti
		LEFT JOIN data_template_rrd AS dtr
		ON dtr.id = gti.task_item_id
		LEFT JOIN cdef
		ON cdef.id = gti.cdef_id
		WHERE $where
		ORDER BY gti.sequence",
		[$id]));

	return $items;
}

/**
 * Describe the export columns produced by a list of graph items.
 *
 * @param array<int,RestApiRow>               $items  Items in sequence order.
 * @param (callable(RestApiRow): string)|null $legend fn(array $item): string, null for raw text.
 *
 * @return array<int,RestApiExportColumn>
 */
function rest_api_export_columns_from_items(array $items, ?callable $legend = null) : array {
	global $graph_item_types, $consolidation_functions;

	$columns = [];

	foreach ($items as $item) {
		if (!rest_api_export_item_exported($item)) {
			continue;
		}

		$name = 'col' . (count($columns) + 1);
		$text = $legend !== null ? $legend($item) : (string) $item['text_format'];

		if (trim($text) === '') {
			$text = $name . '-' . ($item['data_source_name'] ?? '');
		}

		$columns[] = [
			'name'                   => $name,
			'legend'                 => trim($text),
			'item_type'              => $graph_item_types[$item['graph_type_id']] ?? '',
			'stacked'                => ($graph_item_types[$item['graph_type_id']] ?? '') === 'AREA:STACK',
			'data_source'            => (string) ($item['data_source_name'] ?? ''),
			'consolidation_function' => rest_api_str($consolidation_functions[$item['consolidation_function_id']] ?? ''),
			'cdef'                   => $item['cdef_name'] !== null && (int) $item['cdef_id'] > 0 ? (string) $item['cdef_name'] : null,
			'graph_item_id'          => (int) $item['id'],
		];
	}

	return $columns;
}

/**
 * Export columns of one graph, with legends substituted as on the graph.
 *
 * @param int $graph_id Graph id.
 *
 * @return array<int,RestApiExportColumn>
 */
function rest_api_graph_export_columns(int $graph_id) : array {
	include_once(CACTI_PATH_LIBRARY . '/rrd.php');

	$graph = rest_api_row(db_fetch_row_prepared('SELECT gl.id AS local_graph_id, gl.host_id, gl.snmp_query_id, gl.snmp_index
		FROM graph_local AS gl
		WHERE gl.id = ?',
		[$graph_id]));

	return rest_api_export_columns_from_items(rest_api_export_items('local_graph_id', $graph_id), function (array $item) use ($graph): string {
		$text = (string) $item['text_format'];

		if (strpos($text, '|data_source_title|') !== false && !empty($item['local_data_id'])) {
			$text = str_replace('|data_source_title|', get_data_source_title((int) $item['local_data_id']), $text);
		}

		return function_exists('rrd_substitute_host_query_data') ? rrd_substitute_host_query_data($text, $graph, $item) : $text;
	});
}

/**
 * Export columns every graph of a template produces. Legends are the raw
 * template text; |host_*| and |query_*| variables are filled in per graph.
 *
 * @param int $template_id Graph template id.
 *
 * @return array<int,RestApiExportColumn>
 */
function rest_api_template_export_columns(int $template_id) : array {
	return rest_api_export_columns_from_items(rest_api_export_items('graph_template_id', $template_id));
}

/**
 * Validate a columns=col1,col3 selection against the available columns.
 *
 * @param mixed                          $raw     Raw parameter.
 * @param array<int,RestApiExportColumn> $columns Available columns.
 *
 * @return array<string>|null Selected names, null for all.
 *
 * @throws Rest_Api_Error
 */
function rest_api_export_selection(mixed $raw, array $columns) : ?array {
	if ($raw === null || $raw === '' || $raw === '*') {
		return null;
	}

	if (!is_string($raw)) {
		throw new Rest_Api_Error(400, 'INVALID_COLUMNS', 'columns must be a comma separated list such as col1,col3', field: 'columns');
	}

	$valid  = array_column($columns, 'name');
	$wanted = [];

	foreach (array_filter(array_map('trim', explode(',', $raw)), 'rest_api_is_nonempty_string') as $name) {
		if (!in_array($name, $valid, true)) {
			throw new Rest_Api_Error(400, 'UNKNOWN_COLUMN', 'Unknown export column "' . $name . '". Valid columns: ' . implode(', ', $valid), ['valid_columns' => $valid], field: 'columns');
		}

		$wanted[$name] = $name;
	}

	return array_values($wanted);
}

/**
 * Turn an xport result into the JSON document. Pure: no database access.
 *
 * The summary members mirror graph_xport.php: Title, Vertical Label,
 * Start Date, End Date, Step, Total Rows, Expected Rows, Missing Rows,
 * Graph ID, Host ID, Nth Percentile and Summation lines, then one row per
 * step with Date and one value per column. NaN becomes null.
 *
 * @param RestApiXport                                       $xport    rrdtool_function_xport() result.
 * @param array<string,array<int,array<string,scalar|null>>> $xmeta    The $xport_meta it filled (NthPercentile, Summation).
 * @param array<int,RestApiExportColumn>                     $columns  Column descriptions (from the graph items).
 * @param array<string>|null                                 $wanted   Selected column names, null for all.
 * @param array<string,mixed>|null                           $timespan Time span used, null for an explicit range.
 *
 * @return RestApiExportDoc
 */
function rest_api_export_document(array $xport, array $xmeta, array $columns, ?array $wanted, ?array $timespan) : array {
	$meta  = $xport['meta'];
	$start = (int) $meta['start'];
	$step  = (int) $meta['step'];
	$rows  = (int) ($meta['rows'] ?? 0);
	$end   = (int) $meta['end'];

	if ($end === $start && $rows > 0) {
		$end = $start + $step * ($rows - 1);
	}

	$expected = $step > 0 ? (int) floor(($end - $start) / $step) + 1 : 0;

	$by_name = [];

	foreach ($columns as $column) {
		$by_name[$column['name']] = $column;
	}

	// the legend RRDtool returned is authoritative
	$out_columns = [];
	$total_cols  = (int) ($meta['columns'] ?? count((array) ($meta['legend'] ?? [])));

	for ($i = 1; $i <= $total_cols; $i++) {
		$name = 'col' . $i;

		if ($wanted !== null && !in_array($name, $wanted, true)) {
			continue;
		}

		$column = $by_name[$name] ?? ['name' => $name];
		$legend = $meta['legend'][$name] ?? ($column['legend'] ?? '');

		$column['legend']  = trim(str_replace(["\r", "\n"], ' ', (string) $legend));
		$column['stacked'] = !empty($meta['stacked_columns'][$name]) || !empty($column['stacked']);

		$out_columns[] = $column;
	}

	$names    = array_column($out_columns, 'name');
	$data     = [];
	$j        = 0;

	foreach ((array) ($xport['data'] ?? []) as $values) {
		$ts  = isset($values['timestamp']) ? (int) $values['timestamp'] : $start + $j * $step;
		$row = ['date' => date('Y-m-d H:i:s', $ts), 'timestamp' => $ts];

		foreach ($names as $name) {
			$value = $values[$name] ?? null;

			$row[$name] = (is_numeric($value) && is_finite((float) $value)) ? (float) $value : null;
		}

		$data[] = $row;
		$j++;
	}

	$lines = function (string $key) use ($xmeta): array {
		$out = [];

		foreach ((array) ($xmeta[$key] ?? []) as $item) {
			$out[] = ['value' => (string) ($item['value'] ?? ''), 'format' => (string) ($item['format'] ?? '')];
		}

		return $out;
	};

	return [
		'title'          => (string) ($meta['title_cache'] ?? ''),
		'vertical_label' => (string) ($meta['vertical_label'] ?? ''),
		'start_date'     => date('Y-m-d H:i:s', $start),
		'end_date'       => date('Y-m-d H:i:s', $end),
		'start'          => $start,
		'end'            => $end,
		'step'           => $step,
		'total_rows'     => $rows,
		'expected_rows'  => $expected,
		'missing_rows'   => max(0, $expected - $rows),
		'graph_id'       => (int) ($meta['local_graph_id'] ?? 0),
		'host_id'        => (int) ($meta['host_id'] ?? 0),
		'timezone'       => date_default_timezone_get(),
		'timespan'       => $timespan,
		'nth_percentile' => $lines('NthPercentile'),
		'summation'      => $lines('Summation'),
		'columns'        => $out_columns,
		'rows'           => $data,
	];
}

/**
 * CSV laid out exactly like graph_xport.php.
 *
 * @param RestApiExportDoc $doc Document from rest_api_export_document().
 *
 * @return string
 */
function rest_api_export_csv(array $doc) : string {
	$fh = fopen('php://temp', 'r+') ?: throw new Rest_Api_Error(500, 'EXPORT_FAILED', 'Could not open a temporary stream for the CSV');

	$write = function (array $fields) use ($fh): void {
		if (function_exists('cacti_csv_write_row')) {
			cacti_csv_write_row($fh, $fields);
		} else {
			fputcsv($fh, $fields, ',', '"', '');
		}
	};

	$write(['Title', $doc['title']]);
	$write(['Vertical Label', $doc['vertical_label']]);
	$write(['Start Date', $doc['start_date']]);
	$write(['End Date', $doc['end_date']]);
	$write(['Step', $doc['step']]);
	$write(['Total Rows', $doc['total_rows']]);
	$write(['Expected Rows', $doc['expected_rows']]);
	$write(['Missing Rows', $doc['missing_rows']]);
	$write(['Graph ID', $doc['graph_id']]);
	$write(['Host ID', $doc['host_id']]);

	foreach ($doc['nth_percentile'] as $item) {
		$write(['Nth Percentile', $item['value'], $item['format']]);
	}

	foreach ($doc['summation'] as $item) {
		$write(['Summation', $item['value'], $item['format']]);
	}

	$write(['']);
	$write(array_merge(['Date'], array_column($doc['columns'], 'legend')));

	foreach ($doc['rows'] as $row) {
		$line = [$row['date']];

		foreach ($doc['columns'] as $column) {
			$line[] = $row[$column['name']] === null ? 'NaN' : $row[$column['name']];
		}

		$write($line);
	}

	rewind($fh);

	$csv = (string) stream_get_contents($fh);

	fclose($fh);

	return $csv;
}
