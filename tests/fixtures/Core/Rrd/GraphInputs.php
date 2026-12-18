<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Run graph, business hours, interface speed, proxy, error and tune code of the unchanged lib/rrd.php
 * with the database rows below. Usage: GraphInputs.php <scenario> [arguments] */
// read before the Cacti libraries load, as they may change the argument list
$args = $argv;

require __DIR__ . '/Runtime.php';

require_once $root . '/include/global_arrays.php';

$config['rra_path'] = $directory;
$config['config_options_array'] += array('default_date_format' => GD_Y_MO_D, 'default_datechar' => GDC_SLASH, 'graph_dateformat' => 'Y-m-d H:i:s', 'graph_watermark' => '');
$settings      = array();
$settings_user = array();

function graphItem(int $id, int $type, array $values = array()) : array {
	return $values + array('graph_templates_item_id' => $id, 'cdef_id' => 0, 'vdef_id' => 0, 'text_format' => '', 'value' => '',
		'hard_return' => '', 'consolidation_function_id' => 1, 'graph_type_id' => $type, 'gprint_text' => '', 'hex' => '0000FF',
		'alpha' => 'FF', 'line_width' => 1, 'dashes' => '', 'shift' => '', 'dash_offset' => '', 'textalign' => '',
		'snmp_query_id' => 0, 'snmp_index' => '', 'data_template_rrd_id' => 0, 'local_data_id' => 0, 'rrd_minimum' => 0,
		'rrd_maximum' => 'U', 'data_source_name' => '', 'local_data_template_rrd_id' => 0);
}

function db_fetch_row_prepared($sql, $params = array()) {
	if (str_contains($sql, 'data_source_path') || str_contains($sql, 'dtr.data_source_name')) {
		return array('name' => 'x', 'data_source_path' => '<path_rra>/x.rrd', 'data_source_name' => 'traffic_in');
	} elseif (str_contains($sql, 'FROM graph_templates_graph')) {
		return array('local_graph_id' => 1, 'host_id' => 0, 'snmp_query_id' => 0, 'snmp_index' => '', 'title_cache' => 'Traffic',
			'vertical_label' => '', 'slope_mode' => '', 'auto_scale' => 'on', 'auto_scale_opts' => 2, 'auto_scale_log' => '',
			'scale_log_units' => '', 'auto_scale_rigid' => '', 'auto_padding' => '', 'base_value' => 1000, 'upper_limit' => 100,
			'lower_limit' => 0, 'height' => 150, 'width' => 500, 'image_format_id' => $GLOBALS['stored_format'], 'unit_value' => '',
			'unit_exponent_value' => '', 'alt_y_grid' => '', 'right_axis' => '', 'right_axis_label' => '', 'right_axis_format' => 0,
			'no_gridfit' => '', 'unit_length' => '', 'tab_width' => 40, 'dynamic_labels' => '', 'force_rules_legend' => '',
			'legend_position' => '', 'legend_direction' => '', 'right_axis_formatter' => '', 'left_axis_formatter' => '');
	}

	return array();
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	if (str_contains($sql, 'gti.id AS graph_templates_item_id')) {
		$data = array('data_template_rrd_id' => 1, 'local_data_id' => 1, 'data_source_name' => 'traffic_in');

		return array(
			graphItem(1, GRAPH_ITEM_TYPE_LINE1, $data + array('text_format' => 'In')),
			graphItem(2, GRAPH_ITEM_TYPE_GPRINT, $data + array('text_format' => '100%% of', 'gprint_text' => '%8.2lf %s')),
			graphItem(3, GRAPH_ITEM_TYPE_VRULE, array('value' => $GLOBALS['vrule'], 'text_format' => 'Mark')),
		);
	} elseif (str_contains($sql, 'dspr.steps')) {
		return array(array('id' => 1, 'step' => 300, 'steps' => 1, 'rows' => 600, 'name' => 'Daily', 'rrd_step' => 300, 'timespan' => 86400));
	} elseif (str_contains($sql, 'dtr.local_data_id')) {
		return array(array('local_data_id' => 1));
	}

	return array();
}

function db_fetch_cell_prepared($sql, $params = array()) {
	$GLOBALS['queries'][] = $params;

	if (str_contains($sql, 'rrd_step')) {
		return 300;
	}

	// the interface of host 3 reports ifHighSpeed in Mbit/s and ifSpeed in bit/s; there is no other interface
	if (($params[0] ?? 0) != 3) {
		return '';
	}

	return str_contains($sql, 'ifHighSpeed') ? '1000' : (str_contains($sql, 'ifSpeed') ? '1000000000' : '');
}

function db_fetch_assoc($sql) {
	return array();
}

function db_fetch_cell($sql) {
	return '';
}

function db_execute_prepared($sql, $params = array()) {
	return true;
}

function db_table_exists($table, $log = true) {
	return false;
}

/* Leaves no descriptor free, so neither a pipe nor a process can be opened. */
function exhaustDescriptors() : array {
	$fds = array_map('intval', array_diff(scandir('/proc/self/fd'), array('.', '..')));
	posix_setrlimit(POSIX_RLIMIT_NOFILE, max($fds) + 16, posix_getrlimit()['hard openfiles']);
	$fillers = array();

	while (($filler = @fopen('/dev/null', 'r')) !== false) {
		$fillers[] = $filler;
	}

	return $fillers;
}

$warnings = array();

set_error_handler(static function ($level, $message, $file, $line) use (&$warnings) {
	$warnings[] = $message . ' at ' . basename($file) . ':' . $line;

	return true;
});

$verdict = array();
$threw   = null;

try {
	switch ($args[1] ?? '') {
	case 'graph':
		// a line, a GPRINT of it and a VRULE, drawn from a real RRDfile; the stored image format is PNG
		cacti_rrd_runtime_create('x.rrd', '--start 1699900000 --step 300 DS:traffic_in:GAUGE:600:0:U RRA:AVERAGE:0.5:1:600');

		$GLOBALS['vrule']         = $args[2] ?? '';
		$GLOBALS['stored_format'] = 1;
		$request                  = array('print_source' => true, 'graph_start' => 1699913600, 'graph_end' => 1700000000);

		if (($args[3] ?? '') === 'nolegend') {
			$request['graph_nolegend'] = true;
		}

		if (($args[4] ?? '') !== '') {
			$request['image_format'] = $args[4];
		}

		ob_start();

		try {
			rrdtool_function_graph(1, 0, $request);
		} finally {
			$source = html_entity_decode(strip_tags(ob_get_clean()), ENT_QUOTES | ENT_HTML5);
		}

		$verdict['items'] = array_values(preg_grep('/^(--imgformat|GPRINT|VRULE)/', array_map(static function ($line) {
			return trim(preg_replace('/RRDtool Command lengths.*$/', '', $line), " \\");
		}, explode("\n", $source))));

		break;
	case 'business-hours':
		$config['config_options_array'] += array('business_hours_enable' => 'on', 'business_hours_start' => $args[2] ?? '',
			'business_hours_end' => $args[3] ?? '', 'business_hours_max_days' => 7, 'business_hours_color' => '', 'business_hours_hideWeekends' => '');

		$data    = array('start' => 1700000000, 'end' => 1700086400, 'graph_defs' => 'DEF', 'txt_graph_items' => '', 'graph_opts' => '');
		$result  = add_business_hours($data);
		$verdict = array('unchanged' => $result === $data, 'drawn' => str_contains($result['graph_defs'], 'AREA:dslimit'));

		break;
	case 'interface-speed':
		// a Data Source without a row, or the row of an interface
		$row     = ($args[2] ?? '') === 'row' ? array('host_id' => 3, 'snmp_query_id' => 4, 'snmp_index' => '7') : array();
		$verdict = array('speed' => rrdtool_function_interface_speed($row), 'queries' => $GLOBALS['queries'] ?? array());

		break;
	case 'proxy-port':
		$config['config_options_array'] += array('rrdp_server' => '127.0.0.1', 'rrdp_port' => '');
		$verdict = array('socket' => __rrd_proxy_connect(1, 'WEBLOG'));

		break;
	case 'parse-error':
		// the RRA folder is <base path>/rra; a path elsewhere is a custom location
		mkdir($directory . '/rra/sub', 0700, true);
		$config['base_path'] = $directory;
		$file    = ($args[2] ?? '') === 'custom' ? sys_get_temp_dir() . '/x.rrd' : $directory . '/rra/sub/x.rrd';
		$verdict = array('message' => rrdtool_parse_error("ERROR: opening '" . $file . "': No such file or directory"));

		rmdir($directory . '/rra/sub');
		rmdir($directory . '/rra');

		break;
	case 'tune':
		// rrdtool_function_tune() runs the real RRDtool on a real RRDfile
		$config['rra_path'] = $directory;
		$rrd     = cacti_rrd_runtime_create('x.rrd', '--start 1700000000 --step 10 DS:traffic_in:GAUGE:600:0:U RRA:AVERAGE:0.5:1:10');
		$fillers = ($args[2] ?? '') === 'popen-fails' ? exhaustDescriptors() : array();

		rrdtool_function_tune(array('data_source_id' => 1, 'heartbeat' => '1200', 'minimum' => '', 'maximum' => '', 'data-source-type' => 0, 'data-source-rename' => ''));

		array_map('fclose', $fillers);
		exec(escapeshellarg($binary) . ' info ' . escapeshellarg($rrd), $info);

		$verdict = array('heartbeat' => array_values(preg_grep('/^ds\[traffic_in\]\.minimal_heartbeat = /', $info)));

		break;
	}
} catch (Throwable $e) {
	$threw = get_class($e) . ': ' . $e->getMessage();
}

restore_error_handler();

echo json_encode($verdict + array('threw' => $threw, 'warnings' => $warnings), JSON_THROW_ON_ERROR), "\n";
