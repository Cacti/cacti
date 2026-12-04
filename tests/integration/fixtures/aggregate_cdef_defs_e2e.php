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

declare(strict_types = 1);

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$scenario      = $argv[1] ?? '';
$sqlitePath    = $argv[2] ?? '';
$rraDir        = $argv[3] ?? '';
$rrdtoolBinary = $argv[4] ?? '';
$graphStart    = isset($argv[5]) ? (int) $argv[5] : 0;
$graphEnd      = isset($argv[6]) ? (int) $argv[6] : 0;

if ($scenario === '' || $sqlitePath === '' || $rraDir === '') {
	fwrite(STDERR, "Usage: aggregate_cdef_defs_e2e.php <scenario> <sqlite_path> <rra_dir> [rrdtool_binary] [start] [end]\n");
	exit(2);
}

$root = dirname(__DIR__, 3);

// Point CACTI_PATH_RRA at the disposable temp directory before global_path.php defines constants
// so get_data_source_path() and data_source_path_within_rra() exercise real path containment.
$rra_path = $rraDir;

putenv('CACTI_TEST_BOOTSTRAP=1');

require_once $root . '/include/vendor/autoload.php';
require_once $root . '/tests/Helpers/CactiStubs.php';
require_once $root . '/tests/Helpers/UnitStubs.php';
require_once $root . '/include/global.php';
require_once $root . '/tests/Helpers/FakeMySQLPDO.php';
require_once $root . '/lib/mib_cache.php';
require_once $root . '/lib/cdef.php';
require_once $root . '/lib/vdef.php';
require_once $root . '/lib/graph_variables.php';
require_once $root . '/lib/boost.php';
require_once $root . '/lib/xml.php';
require_once $root . '/lib/rrd.php';

/**
 * File-backed FakeMySQLPDO so seeded aggregate graph rows persist across isolated child processes
 * and every lib/rrd.php query runs through real SQLite prepared statements.
 */
final class PersistedAggregateFakeMySQLPDO extends FakeMySQLPDO {
	public int $aggregateMapQueries = 0;

	public function __construct(string $sqlitePath) {
		PDO::__construct('sqlite:' . $sqlitePath);
		$this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
	}

	public function prepare(string $query, array $options = []) : PDOStatement|false {
		if (stripos($query, 'FROM aggregate_graphs') !== false) {
			$this->aggregateMapQueries++;
		}

		// FakeMySQLPDO strips leading "SELECT SQL_NO_CACHE", while get_associated_rras()
		// emits "SELECT DISTINCT SQL_NO_CACHE" which SQLite rejects.
		$query = preg_replace('/\bSQL_NO_CACHE\s+/i', '', $query) ?? $query;

		return parent::prepare($query, $options);
	}
}

/**
 * Wire the persisted SQLite handle into lib/database.php's default session slot.
 *
 * @param PDO $conn The persisted SQLite handle.
 *
 * @return void
 */
function e2e_wire_database(PDO $conn) : void {
	global $database_hostname, $database_port, $database_default, $database_sessions;

	$database_hostname                                                        = 'aggregate-cdef-e2e-host';
	$database_port                                                            = '0';
	$database_default                                                         = 'aggregate-cdef-e2e-db';
	$database_sessions["$database_hostname:$database_port:$database_default"] = $conn;
}

/**
 * Run an external binary directly with an argv array and return status, stdout, and stderr.
 *
 * @param array<int, string> $argv Command vector starting with the executable path.
 *
 * @return array{status: int, stdout: string, stderr: string}
 */
function e2e_run_process(array $argv) : array {
	$pipes   = [];
	$process = proc_open(
		$argv,
		[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
		$pipes,
		null,
		null,
		['bypass_shell' => true]
	);

	if (!is_resource($process)) {
		throw new RuntimeException('Unable to launch process: ' . $argv[0]);
	}

	$stdout = (string) stream_get_contents($pipes[1]);
	$stderr = (string) stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	$status = proc_close($process);

	return [
		'status' => $status,
		'stdout' => $stdout,
		'stderr' => $stderr,
	];
}

/**
 * Create a real RRD file populated with constant values, or a placeholder file when rrdtool is absent.
 *
 * @param string               $rrdtoolBinary Path to rrdtool, or empty string in fallback mode.
 * @param string               $rrdPath       Destination path inside the temp RRA directory.
 * @param array<string, float> $series        Map of data source name to constant numeric sample.
 * @param int                  $start         Graph window start timestamp (step-aligned).
 * @param int                  $end           Graph window end timestamp (step-aligned).
 * @param bool                 $includeMax    Whether to create an RRA:MAX alongside RRA:AVERAGE.
 *
 * @return void
 */
function e2e_prepare_rrd_file(string $rrdtoolBinary, string $rrdPath, array $series, int $start, int $end, bool $includeMax = false) : void {
	if ($rrdtoolBinary === '') {
		file_put_contents($rrdPath, 'placeholder');

		return;
	}

	$createArgs = [
		$rrdtoolBinary,
		'create',
		$rrdPath,
		'--start',
		(string) ($start - 180),
		'--step',
		'60',
	];

	foreach (array_keys($series) as $dsName) {
		$createArgs[] = 'DS:' . $dsName . ':GAUGE:120:U:U';
	}

	$createArgs[] = 'RRA:AVERAGE:0.5:1:60';

	if ($includeMax) {
		$createArgs[] = 'RRA:MAX:0.5:1:60';
	}

	$create = e2e_run_process($createArgs);

	if ($create['status'] !== 0) {
		throw new RuntimeException('rrdtool create failed: ' . trim($create['stderr']));
	}

	$updateArgs = [$rrdtoolBinary, 'update', $rrdPath];
	$tuple      = implode(':', array_map(static fn (float $value) : string => (string) $value, array_values($series)));

	for ($ts = $start - 120; $ts <= $end + 60; $ts += 60) {
		$updateArgs[] = $ts . ':' . $tuple;
	}

	$update = e2e_run_process($updateArgs);

	if ($update['status'] !== 0) {
		throw new RuntimeException('rrdtool update failed: ' . trim($update['stderr']));
	}
}

/**
 * Tokenize a single-line RRDtool command string generated by lib/rrd.php into an argv vector.
 *
 * @param string $command Single-line command string as written to the RRDtool pipe.
 *
 * @return array<int, string>
 */
function e2e_tokenize_rrd_command(string $command) : array {
	$args    = [];
	$current = '';
	$length  = strlen($command);
	$inToken = false;
	$quote   = '';

	for ($i = 0; $i < $length; $i++) {
		$ch = $command[$i];

		if ($quote !== '') {
			if ($ch === $quote) {
				$quote = '';
			} elseif ($quote === '"' && $ch === '\\' && ($i + 1) < $length && ($command[$i + 1] === '"' || $command[$i + 1] === '\\')) {
				$i++;
				$current .= $command[$i];
			} else {
				$current .= $ch;
			}

			continue;
		}

		if ($ch === "'" || $ch === '"') {
			$quote   = $ch;
			$inToken = true;

			continue;
		}

		if ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r") {
			if ($inToken) {
				$args[]  = $current;
				$current = '';
				$inToken = false;
			}

			continue;
		}

		$current .= $ch;
		$inToken  = true;
	}

	if ($inToken) {
		$args[] = $current;
	}

	return $args;
}

/**
 * Insert a graph_local + graph_templates_graph pair into SQLite.
 *
 * @param PDO    $conn         SQLite connection.
 * @param int    $localGraphId Local graph ID.
 * @param string $title        Graph title cache.
 *
 * @return void
 */
function e2e_insert_graph(PDO $conn, int $localGraphId, string $title) : void {
	$stmt = $conn->prepare('INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (?, 1, 1, 0, ?)');
	$stmt->execute([$localGraphId, '']);

	$stmt = $conn->prepare('INSERT INTO graph_templates_graph (
		id, local_graph_id, graph_template_id, title_cache, vertical_label, vertical_label_angle,
		slope_mode, auto_scale, auto_scale_opts, auto_scale_log, scale_log_units, auto_scale_rigid,
		auto_padding, base_value, upper_limit, lower_limit, height, width, image_format_id,
		unit_value, unit_exponent_value, alt_y_grid, right_axis, right_axis_label,
		right_axis_label_angle, right_axis_range, right_axis_format, no_gridfit, unit_length,
		tab_width, dynamic_labels, force_rules_legend, legend_position, legend_direction,
		right_axis_formatter, left_axis_format, left_axis_formatter
	) VALUES (
		?, ?, 1, ?, ?, 0,
		?, ?, ?, ?, ?, ?,
		?, 1000, ?, ?, 120, 500, 1,
		?, ?, ?, ?, ?,
		0, ?, 0, ?, ?,
		30, ?, ?, ?, ?,
		?, 0, ?
	)');
	$stmt->execute([
		$localGraphId, $localGraphId, $title, 'Units',
		'', 'on', '2', '', '', '',
		'on', '100', '0',
		'', '', '', '', '',
		'', '', '',
		'', '', '', '',
		'', '',
	]);
}

/**
 * Insert a graph_templates_item row into SQLite.
 *
 * @param PDO                  $conn SQLite connection.
 * @param array<string, mixed> $row  Item overrides.
 *
 * @return void
 */
function e2e_insert_graph_item(PDO $conn, array $row) : void {
	$defaults = [
		'id'                        => 0,
		'local_graph_id'            => 0,
		'graph_template_id'         => 1,
		'task_item_id'              => 0,
		'color_id'                  => 1,
		'color2_id'                 => 0,
		'alpha'                     => 'FF',
		'alpha2'                    => 'FF',
		'gradheight'                => 0,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'line_width'                => 1,
		'dashes'                    => '',
		'dash_offset'               => 0,
		'cdef_id'                   => 0,
		'vdef_id'                   => 0,
		'shift'                     => '',
		'consolidation_function_id' => 1,
		'textalign'                 => '',
		'text_format'               => '',
		'value'                     => '',
		'hard_return'               => '',
		'gprint_id'                 => 1,
		'sequence'                  => 1,
		'legend'                    => '',
	];

	$data = array_merge($defaults, $row);
	$stmt = $conn->prepare('INSERT INTO graph_templates_item (
		id, local_graph_id, graph_template_id, task_item_id, color_id, color2_id,
		alpha, alpha2, gradheight, graph_type_id, line_width, dashes, dash_offset,
		cdef_id, vdef_id, shift, consolidation_function_id, textalign, text_format,
		value, hard_return, gprint_id, sequence, legend
	) VALUES (
		?, ?, ?, ?, ?, ?,
		?, ?, ?, ?, ?, ?, ?,
		?, ?, ?, ?, ?, ?,
		?, ?, ?, ?, ?
	)');
	$stmt->execute([
		$data['id'], $data['local_graph_id'], $data['graph_template_id'], $data['task_item_id'],
		$data['color_id'], $data['color2_id'], $data['alpha'], $data['alpha2'], $data['gradheight'],
		$data['graph_type_id'], $data['line_width'], $data['dashes'], $data['dash_offset'],
		$data['cdef_id'], $data['vdef_id'], $data['shift'], $data['consolidation_function_id'],
		$data['textalign'], $data['text_format'], $data['value'], $data['hard_return'],
		$data['gprint_id'], $data['sequence'], $data['legend'],
	]);
}

/**
 * Seed the persisted SQLite database and temp RRD files for all E2E scenarios.
 *
 * @param PDO    $conn          Persisted SQLite connection.
 * @param string $rraDir        Temp RRA directory.
 * @param string $rrdtoolBinary Real rrdtool path or empty string.
 * @param int    $start         Step-aligned graph start timestamp.
 * @param int    $end           Step-aligned graph end timestamp.
 *
 * @return array<string, mixed>
 */
function e2e_seed(PDO $conn, string $rraDir, string $rrdtoolBinary, int $start, int $end) : array {
	$conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$conn->exec('CREATE TABLE version (cacti TEXT)');
	$conn->exec('CREATE TABLE colors (id INTEGER PRIMARY KEY, hex TEXT, name TEXT)');
	$conn->exec('CREATE TABLE graph_templates_gprint (id INTEGER PRIMARY KEY, hash TEXT, name TEXT, gprint_text TEXT)');
	$conn->exec('CREATE TABLE cdef (id INTEGER PRIMARY KEY, hash TEXT, name TEXT)');
	$conn->exec('CREATE TABLE cdef_items (id INTEGER PRIMARY KEY, hash TEXT, cdef_id INTEGER, sequence INTEGER, type INTEGER, value TEXT)');
	$conn->exec('CREATE TABLE data_source_profiles (id INTEGER PRIMARY KEY, name TEXT, step INTEGER)');
	$conn->exec('CREATE TABLE data_source_profiles_rra (id INTEGER PRIMARY KEY, data_source_profile_id INTEGER, name TEXT, steps INTEGER, rows INTEGER, timespan INTEGER)');
	$conn->exec('CREATE TABLE data_local (id INTEGER PRIMARY KEY, data_template_id INTEGER, host_id INTEGER, snmp_query_id INTEGER, snmp_index TEXT)');
	$conn->exec('CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, local_data_id INTEGER, data_source_profile_id INTEGER, name TEXT, data_source_path TEXT, rrd_step INTEGER)');
	$conn->exec('CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, local_data_template_rrd_id INTEGER, local_data_id INTEGER, data_template_id INTEGER, rrd_maximum TEXT, rrd_minimum TEXT, data_source_name TEXT)');
	$conn->exec('CREATE TABLE graph_local (id INTEGER PRIMARY KEY, graph_template_id INTEGER, host_id INTEGER, snmp_query_id INTEGER, snmp_index TEXT)');
	$conn->exec('CREATE TABLE graph_templates_graph (
		id INTEGER PRIMARY KEY, local_graph_id INTEGER, graph_template_id INTEGER,
		title_cache TEXT, vertical_label TEXT, vertical_label_angle INTEGER,
		slope_mode TEXT, auto_scale TEXT, auto_scale_opts TEXT, auto_scale_log TEXT,
		scale_log_units TEXT, auto_scale_rigid TEXT, auto_padding TEXT, base_value INTEGER,
		upper_limit TEXT, lower_limit TEXT, height INTEGER, width INTEGER, image_format_id INTEGER,
		unit_value TEXT, unit_exponent_value TEXT, alt_y_grid TEXT, right_axis TEXT,
		right_axis_label TEXT, right_axis_label_angle INTEGER, right_axis_range TEXT,
		right_axis_format INTEGER, no_gridfit TEXT, unit_length TEXT, tab_width INTEGER,
		dynamic_labels TEXT, force_rules_legend TEXT, legend_position TEXT, legend_direction TEXT,
		right_axis_formatter TEXT, left_axis_format INTEGER, left_axis_formatter TEXT
	)');
	$conn->exec('CREATE TABLE graph_templates_item (
		id INTEGER PRIMARY KEY, local_graph_id INTEGER, graph_template_id INTEGER,
		task_item_id INTEGER, color_id INTEGER, color2_id INTEGER, alpha TEXT, alpha2 TEXT,
		gradheight INTEGER, graph_type_id INTEGER, line_width INTEGER, dashes TEXT,
		dash_offset INTEGER, cdef_id INTEGER, vdef_id INTEGER, shift TEXT,
		consolidation_function_id INTEGER, textalign TEXT, text_format TEXT, value TEXT,
		hard_return TEXT, gprint_id INTEGER, sequence INTEGER, legend TEXT
	)');
	$conn->exec('CREATE TABLE aggregate_graphs (id INTEGER PRIMARY KEY, local_graph_id INTEGER)');
	$conn->exec('CREATE TABLE aggregate_graphs_items (aggregate_graph_id INTEGER, local_graph_id INTEGER, sequence INTEGER)');

	$conn->exec("INSERT INTO version (cacti) VALUES ('1.3.0')");

	$settings = [
		'path_rrdtool'                    => $rrdtoolBinary,
		'path_rrdtool_default_font'       => '',
		'rrdtool_version'                 => '1.7.2',
		'storage_location'                => '0',
		'boost_rrd_update_enable'         => '',
		'boost_png_cache_enable'          => '',
		'graph_dateformat'                => 'Y-m-d H:i:s',
		'poller_interval'                 => '60',
		'log_destination'                 => '0',
		'log_verbosity'                   => '1',
		'enable_rrdtool_gradient_support' => '',
		'rrdtool_watermark'               => '',
		'max_title_length'                => '110',
		'graph_unknown_data'              => '',
		'business_hours_enable'           => '',
		'selective_debug'                 => '',
		'selective_plugin_debug'          => '',
		'title_size'                      => '10',
		'title_font'                      => '',
		'legend_size'                     => '8',
		'legend_font'                     => '',
		'axis_size'                       => '8',
		'axis_font'                       => '',
		'unit_size'                       => '8',
		'unit_font'                       => '',
		'watermark_size'                  => '6',
		'watermark_font'                  => '',
	];

	$settingStmt = $conn->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');

	foreach ($settings as $name => $value) {
		$settingStmt->execute([$name, $value]);
	}

	$conn->exec("INSERT INTO colors (id, hex, name) VALUES
		(1, '00AA00', 'Green'),
		(2, '0000FF', 'Blue'),
		(3, 'FF0000', 'Red'),
		(4, 'FF8800', 'Orange')");
	$conn->exec("INSERT INTO graph_templates_gprint (id, hash, name, gprint_text) VALUES (1, 'g1', 'Normal', '%8.2lf %s')");
	$conn->exec("INSERT INTO data_source_profiles (id, name, step) VALUES (1, '1 Minute', 60)");
	$conn->exec("INSERT INTO data_source_profiles_rra (id, data_source_profile_id, name, steps, rows, timespan) VALUES (1, 1, 'Hourly', 1, 600, 3600)");

	// CDEFs stored in SQLite and expanded via lib/cdef.php::get_cdef().
	// CDEF 10: CURRENT_DATA_SOURCE,a,-
	// CDEF 11: b,a,-
	// CDEF 12: cdefe,0,EQ,CURRENT_DATA_SOURCE,j,IF
	// CDEF 13: a,8,*
	// CDEF 14: a,b,+
	$conn->exec("INSERT INTO cdef (id, hash, name) VALUES
		(10, 'c10', 'Current Minus A'),
		(11, 'c11', 'B Minus A'),
		(12, 'c12', 'Untouched Non-DEF Names'),
		(13, 'c13', 'A Times 8'),
		(14, 'c14', 'A Plus B')");
	$conn->exec("INSERT INTO cdef_items (id, hash, cdef_id, sequence, type, value) VALUES
		(101, 'ci101', 10, 1, 4, 'CURRENT_DATA_SOURCE'),
		(102, 'ci102', 10, 2, 6, 'a'),
		(103, 'ci103', 10, 3, 2, '2'),
		(111, 'ci111', 11, 1, 6, 'b'),
		(112, 'ci112', 11, 2, 6, 'a'),
		(113, 'ci113', 11, 3, 2, '2'),
		(121, 'ci121', 12, 1, 6, 'cdefe,0,EQ'),
		(122, 'ci122', 12, 2, 4, 'CURRENT_DATA_SOURCE'),
		(123, 'ci123', 12, 3, 6, 'j,IF'),
		(131, 'ci131', 13, 1, 6, 'a'),
		(132, 'ci132', 13, 2, 6, '8'),
		(133, 'ci133', 13, 3, 2, '3'),
		(141, 'ci141', 14, 1, 6, 'a'),
		(142, 'ci142', 14, 2, 6, 'b'),
		(143, 'ci143', 14, 3, 2, '1')");

	// Three distinct member data sources with non-overlapping values so any cross-member DEF mixup is obvious:
	// Member 1 (ld 21): in = 10, out = 25   -> out - in = 15
	// Member 2 (ld 36): in = 100, out = 250 -> out - in = 150
	// Member 3 (ld 41): in = 1000, out = 2500 -> out - in = 1500
	// Totalling item (b - a across all 3 members): (25 + 250 + 2500) - (10 + 100 + 1000) = 1665
	$members = [
		['ld' => 21, 'file' => 'member_20.rrd', 'in_dtr' => 201, 'out_dtr' => 202, 'in' => 10.0, 'out' => 25.0, 'max' => true],
		['ld' => 36, 'file' => 'member_35.rrd', 'in_dtr' => 351, 'out_dtr' => 352, 'in' => 100.0, 'out' => 250.0, 'max' => false],
		['ld' => 41, 'file' => 'member_40.rrd', 'in_dtr' => 401, 'out_dtr' => 402, 'in' => 1000.0, 'out' => 2500.0, 'max' => false],
	];

	foreach ($members as $m) {
		$conn->prepare('INSERT INTO data_local (id, data_template_id, host_id, snmp_query_id, snmp_index) VALUES (?, 1, 1, 0, ?)')->execute([$m['ld'], '']);
		$conn->prepare('INSERT INTO data_template_data (id, local_data_id, data_source_profile_id, name, data_source_path, rrd_step) VALUES (?, ?, 1, ?, ?, 60)')
			->execute([$m['ld'], $m['ld'], 'DS ' . $m['ld'], '<path_rra>/' . $m['file']]);
		$conn->prepare('INSERT INTO data_template_rrd (id, local_data_template_rrd_id, local_data_id, data_template_id, rrd_maximum, rrd_minimum, data_source_name) VALUES (?, 0, ?, 1, ?, ?, ?)')
			->execute([$m['in_dtr'], $m['ld'], 'U', '0', 'in']);
		$conn->prepare('INSERT INTO data_template_rrd (id, local_data_template_rrd_id, local_data_id, data_template_id, rrd_maximum, rrd_minimum, data_source_name) VALUES (?, 0, ?, 1, ?, ?, ?)')
			->execute([$m['out_dtr'], $m['ld'], 'U', '0', 'out']);

		e2e_prepare_rrd_file(
			$rrdtoolBinary,
			$rraDir . '/' . $m['file'],
			['in' => $m['in'], 'out' => $m['out']],
			$start,
			$end,
			$m['max']
		);
	}

	// Member graphs 20, 35, 40: each defines DEF a = in (AVERAGE) and DEF b = out (AVERAGE).
	$itemId = 1000;

	foreach ([
		20 => ['in_dtr' => 201, 'out_dtr' => 202, 'label' => 'Member 1'],
		35 => ['in_dtr' => 351, 'out_dtr' => 352, 'label' => 'Member 2'],
		40 => ['in_dtr' => 401, 'out_dtr' => 402, 'label' => 'Member 3'],
	] as $graphId => $info) {
		e2e_insert_graph($conn, $graphId, $info['label']);
		e2e_insert_graph_item($conn, [
			'id'                        => ++$itemId,
			'local_graph_id'            => $graphId,
			'task_item_id'              => $info['in_dtr'],
			'graph_type_id'             => GRAPH_ITEM_TYPE_AREA,
			'consolidation_function_id' => 1,
			'sequence'                  => 1,
			'text_format'               => $info['label'] . ' In',
			'legend'                    => $info['label'] . ' In',
		]);
		e2e_insert_graph_item($conn, [
			'id'                        => ++$itemId,
			'local_graph_id'            => $graphId,
			'task_item_id'              => $info['in_dtr'],
			'graph_type_id'             => GRAPH_ITEM_TYPE_GPRINT,
			'consolidation_function_id' => 4,
			'sequence'                  => 2,
			'text_format'               => 'Last:',
		]);
		e2e_insert_graph_item($conn, [
			'id'                        => ++$itemId,
			'local_graph_id'            => $graphId,
			'task_item_id'              => $info['out_dtr'],
			'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
			'cdef_id'                   => 10,
			'color_id'                  => 2,
			'consolidation_function_id' => 1,
			'sequence'                  => 3,
			'text_format'               => $info['label'] . ' Diff',
			'legend'                    => $info['label'] . ' Diff',
		]);
		e2e_insert_graph_item($conn, [
			'id'                        => ++$itemId,
			'local_graph_id'            => $graphId,
			'task_item_id'              => 0,
			'graph_type_id'             => GRAPH_ITEM_TYPE_COMMENT,
			'consolidation_function_id' => 1,
			'sequence'                  => 4,
			'text_format'               => 'Member comment',
		]);
	}

	// Aggregate graph 50: combines member graphs 20, 35, 40 in sequence 1, 2, 3.
	// Aggregate DEFs assigned: a=201:1, b=202:1, c=351:1, d=352:1, e=401:1, f=402:1.
	e2e_insert_graph($conn, 50, 'Aggregate Three Members');
	$conn->exec('INSERT INTO aggregate_graphs (id, local_graph_id) VALUES (1, 50)');
	$conn->exec('INSERT INTO aggregate_graphs_items (aggregate_graph_id, local_graph_id, sequence) VALUES (1, 20, 1), (1, 35, 2), (1, 40, 3)');

	$aggSeq = 0;

	foreach ([
		['in' => 201, 'out' => 202, 'label' => 'M1', 'color' => 1],
		['in' => 351, 'out' => 352, 'label' => 'M2', 'color' => 2],
		['in' => 401, 'out' => 402, 'label' => 'M3', 'color' => 3],
	] as $member) {
		e2e_insert_graph_item($conn, [
			'id'                        => ++$itemId,
			'local_graph_id'            => 50,
			'task_item_id'              => $member['in'],
			'graph_type_id'             => GRAPH_ITEM_TYPE_AREA,
			'color_id'                  => $member['color'],
			'consolidation_function_id' => 1,
			'sequence'                  => ++$aggSeq,
			'text_format'               => $member['label'] . ' In',
			'legend'                    => $member['label'] . ' In',
		]);
		e2e_insert_graph_item($conn, [
			'id'                        => ++$itemId,
			'local_graph_id'            => 50,
			'task_item_id'              => $member['out'],
			'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
			'cdef_id'                   => 10,
			'color_id'                  => $member['color'],
			'consolidation_function_id' => 1,
			'sequence'                  => ++$aggSeq,
			'text_format'               => $member['label'] . ' Diff',
			'legend'                    => $member['label'] . ' Diff',
		]);
	}

	// Totalling item (task_item_id = 0) with CDEF 11 (b,a,-): sums b across members minus sum of a across members.
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 50,
		'task_item_id'              => 0,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE2,
		'cdef_id'                   => 11,
		'color_id'                  => 4,
		'consolidation_function_id' => 1,
		'sequence'                  => ++$aggSeq,
		'text_format'               => 'Total Diff',
		'legend'                    => 'Total Diff',
	]);

	// Aggregate graph 51: verifies non-member names like cdefe and j stay untouched alongside resolved member DEFs.
	e2e_insert_graph($conn, 51, 'Aggregate Untouched Names');
	$conn->exec('INSERT INTO aggregate_graphs (id, local_graph_id) VALUES (2, 51)');
	$conn->exec('INSERT INTO aggregate_graphs_items (aggregate_graph_id, local_graph_id, sequence) VALUES (2, 20, 1), (2, 35, 2)');
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 51,
		'task_item_id'              => 201,
		'graph_type_id'             => GRAPH_ITEM_TYPE_AREA,
		'sequence'                  => 1,
		'text_format'               => 'M1 In',
	]);
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 51,
		'task_item_id'              => 202,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'sequence'                  => 2,
		'text_format'               => 'M1 Out',
	]);
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 51,
		'task_item_id'              => 351,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'sequence'                  => 3,
		'text_format'               => 'M2 In',
	]);
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 51,
		'task_item_id'              => 352,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'cdef_id'                   => 12,
		'sequence'                  => 4,
		'text_format'               => 'M2 Untouched',
	]);

	// Aggregate graph 60: skips each member's 'out' DEF (b) so b is absent from cf_ds_cache.
	// CDEF 11 (b,a,-) must resolve b to CURRENT_DATA_SOURCE,POP,UNKN rather than another member's DEF.
	e2e_insert_graph($conn, 60, 'Aggregate Skipped DEF');
	$conn->exec('INSERT INTO aggregate_graphs (id, local_graph_id) VALUES (3, 60)');
	$conn->exec('INSERT INTO aggregate_graphs_items (aggregate_graph_id, local_graph_id, sequence) VALUES (3, 20, 1), (3, 35, 2)');
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 60,
		'task_item_id'              => 201,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'cdef_id'                   => 11,
		'color_id'                  => 1,
		'sequence'                  => 1,
		'text_format'               => 'M1 Skipped',
		'legend'                    => 'M1 Skipped',
	]);
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 60,
		'task_item_id'              => 351,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'cdef_id'                   => 11,
		'color_id'                  => 2,
		'sequence'                  => 2,
		'text_format'               => 'M2 Skipped',
		'legend'                    => 'M2 Skipped',
	]);
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 60,
		'task_item_id'              => 0,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE2,
		'cdef_id'                   => 11,
		'color_id'                  => 3,
		'sequence'                  => 3,
		'text_format'               => 'Total Skipped',
		'legend'                    => 'Total Skipped',
	]);

	// Aggregate graph 70: member 20 (in=201, out=202) and member 71 (shared in=201, different out=352).
	// On shared dtr 201: CDEF 13 (a,8,*) resolves because all owners agree on DEF a;
	// CDEF 14 (a,b,+) turns b into CURRENT_DATA_SOURCE,POP,UNKN because owners disagree on index 1.
	e2e_insert_graph($conn, 71, 'Shared DS Member');
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 71,
		'task_item_id'              => 201,
		'graph_type_id'             => GRAPH_ITEM_TYPE_AREA,
		'sequence'                  => 1,
		'text_format'               => 'Shared In',
	]);
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 71,
		'task_item_id'              => 352,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'sequence'                  => 2,
		'text_format'               => 'Other Out',
	]);

	e2e_insert_graph($conn, 70, 'Aggregate Shared Data Source');
	$conn->exec('INSERT INTO aggregate_graphs (id, local_graph_id) VALUES (4, 70)');
	$conn->exec('INSERT INTO aggregate_graphs_items (aggregate_graph_id, local_graph_id, sequence) VALUES (4, 20, 1), (4, 71, 2)');
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 70,
		'task_item_id'              => 201,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'cdef_id'                   => 13,
		'color_id'                  => 1,
		'sequence'                  => 1,
		'text_format'               => 'Shared Agree',
		'legend'                    => 'Shared Agree',
	]);
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 70,
		'task_item_id'              => 201,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'cdef_id'                   => 14,
		'color_id'                  => 2,
		'sequence'                  => 2,
		'text_format'               => 'Shared Disagree',
		'legend'                    => 'Shared Disagree',
	]);
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 70,
		'task_item_id'              => 202,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'color_id'                  => 3,
		'sequence'                  => 3,
		'text_format'               => 'Member 1 Out',
		'legend'                    => 'Member 1 Out',
	]);
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 70,
		'task_item_id'              => 352,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'color_id'                  => 4,
		'sequence'                  => 4,
		'text_format'               => 'Member 2 Out',
		'legend'                    => 'Member 2 Out',
	]);

	// Aggregate graph 80: member 81 (RRD has AVERAGE+MAX -> 3 DEFs: a=in:AVG, b=out:AVG, c=in:MAX)
	// and member 82 (RRD has AVERAGE only -> MAX line falls back to AVERAGE and dedupes -> 2 DEFs: d=in:AVG, e=out:AVG).
	e2e_insert_graph($conn, 81, 'Multi-CF Member With MAX');
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 81,
		'task_item_id'              => 201,
		'graph_type_id'             => GRAPH_ITEM_TYPE_AREA,
		'consolidation_function_id' => 1,
		'sequence'                  => 1,
		'text_format'               => 'M1 In Avg',
	]);
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 81,
		'task_item_id'              => 202,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'consolidation_function_id' => 1,
		'sequence'                  => 2,
		'text_format'               => 'M1 Out Avg',
	]);
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 81,
		'task_item_id'              => 201,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'consolidation_function_id' => 3,
		'sequence'                  => 3,
		'text_format'               => 'M1 In Max',
	]);

	e2e_insert_graph($conn, 82, 'Multi-CF Member Average Only');
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 82,
		'task_item_id'              => 351,
		'graph_type_id'             => GRAPH_ITEM_TYPE_AREA,
		'consolidation_function_id' => 1,
		'sequence'                  => 1,
		'text_format'               => 'M2 In Avg',
	]);
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 82,
		'task_item_id'              => 352,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'consolidation_function_id' => 1,
		'sequence'                  => 2,
		'text_format'               => 'M2 Out Avg',
	]);
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 82,
		'task_item_id'              => 351,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'consolidation_function_id' => 3,
		'sequence'                  => 3,
		'text_format'               => 'M2 In Max',
	]);

	e2e_insert_graph($conn, 80, 'Aggregate Multi-CF');
	$conn->exec('INSERT INTO aggregate_graphs (id, local_graph_id) VALUES (5, 80)');
	$conn->exec('INSERT INTO aggregate_graphs_items (aggregate_graph_id, local_graph_id, sequence) VALUES (5, 81, 1), (5, 82, 2)');
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 80,
		'task_item_id'              => 201,
		'graph_type_id'             => GRAPH_ITEM_TYPE_AREA,
		'consolidation_function_id' => 1,
		'sequence'                  => 1,
		'text_format'               => 'M1 In Avg',
	]);
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 80,
		'task_item_id'              => 202,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'consolidation_function_id' => 1,
		'sequence'                  => 2,
		'text_format'               => 'M1 Out Avg',
	]);
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 80,
		'task_item_id'              => 201,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'consolidation_function_id' => 3,
		'sequence'                  => 3,
		'text_format'               => 'M1 In Max',
	]);
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 80,
		'task_item_id'              => 351,
		'graph_type_id'             => GRAPH_ITEM_TYPE_AREA,
		'consolidation_function_id' => 1,
		'sequence'                  => 4,
		'text_format'               => 'M2 In Avg',
	]);
	e2e_insert_graph_item($conn, [
		'id'                        => ++$itemId,
		'local_graph_id'            => 80,
		'task_item_id'              => 352,
		'graph_type_id'             => GRAPH_ITEM_TYPE_LINE1,
		'cdef_id'                   => 10,
		'consolidation_function_id' => 1,
		'sequence'                  => 5,
		'text_format'               => 'M2 Diff',
		'legend'                    => 'M2 Diff',
	]);

	return ['seeded' => true, 'rrdtool_available' => $rrdtoolBinary !== ''];
}

/**
 * Render a local graph via lib/rrd.php::rrdtool_function_graph(), capturing the exact generated
 * DEF/CDEF arguments and optionally executing real rrdtool graphv and xport.
 *
 * @param PersistedAggregateFakeMySQLPDO $conn          Persisted SQLite handle.
 * @param int                            $localGraphId  Graph ID to render.
 * @param string                         $rrdtoolBinary Real rrdtool path or empty string.
 * @param int                            $start         Graph start timestamp.
 * @param int                            $end           Graph end timestamp.
 * @param bool                           $runXport      Whether to also run export_csv via rrdtool xport.
 *
 * @return array<string, mixed>
 */
function e2e_render_graph(
	PersistedAggregateFakeMySQLPDO $conn,
	int $localGraphId,
	string $rrdtoolBinary,
	int $start,
	int $end,
	bool $runXport = true
) : array {
	global $config;

	$fakeRrdtool = __DIR__ . '/fake_rrdtool_argv.sh';
	$stdinFile   = tempnam(sys_get_temp_dir(), 'cacti-agg-cdef-stdin-');

	if ($stdinFile === false) {
		throw new RuntimeException('Unable to create temporary stdin capture file.');
	}

	putenv('FAKE_RRD_STDIN_FILE=' . $stdinFile);

	$config[OPTIONS_CLI]['path_rrdtool']              = $fakeRrdtool;
	$config[OPTIONS_CLI]['path_rrdtool_default_font'] = false;
	$recordingPipe                                    = __rrd_init();

	if (!rrdtool_is_process($recordingPipe)) {
		unlink($stdinFile);

		throw new RuntimeException('Unable to open recording pipe for rrdtool_function_graph().');
	}

	// Restore real (or empty) rrdtool path before rendering so get_rrd_cfs() uses real rrdtool info
	// when available, while rrdtool_function_graph() sends its assembled graphv command to $recordingPipe.
	$config[OPTIONS_CLI]['path_rrdtool'] = $rrdtoolBinary;
	$conn->aggregateMapQueries           = 0;

	try {
		$xportMeta = [];
		rrdtool_function_graph(
			$localGraphId,
			0,
			[
				'graphv'      => true,
				'output_flag' => RRDTOOL_OUTPUT_STDOUT,
				'graph_start' => $start,
				'graph_end'   => $end,
			],
			$recordingPipe,
			$xportMeta
		);
	} finally {
		__rrd_close($recordingPipe);
		putenv('FAKE_RRD_STDIN_FILE');
	}

	$capturedLines   = file($stdinFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
	$capturedCommand = trim($capturedLines[0] ?? '');
	unlink($stdinFile);

	$aggregateQueries = $conn->aggregateMapQueries;
	$tokens           = e2e_tokenize_rrd_command($capturedCommand);
	$defs             = [];
	$cdefs            = [];

	foreach ($tokens as $token) {
		if (str_starts_with($token, 'DEF:')) {
			$defs[] = $token;
		} elseif (str_starts_with($token, 'CDEF:')) {
			$cdefs[] = $token;
		}
	}

	$result = [
		'local_graph_id'        => $localGraphId,
		'aggregate_map_queries' => $aggregateQueries,
		'command'               => $capturedCommand,
		'defs'                  => $defs,
		'cdefs'                 => $cdefs,
		'rrdtool_executed'      => false,
		'graphv_exit_code'      => null,
		'graphv_stderr'         => '',
		'graphv_has_image_size' => false,
		'graphv_has_png'        => false,
		'cacti_graphv_ok'       => false,
		'xport_legends'         => [],
		'xport_values'          => [],
	];

	if ($rrdtoolBinary !== '' && is_executable($rrdtoolBinary)) {
		$graphv = e2e_run_process(array_merge([$rrdtoolBinary], $tokens));

		$result['rrdtool_executed']      = true;
		$result['graphv_exit_code']      = $graphv['status'];
		$result['graphv_stderr']         = trim($graphv['stderr']);
		$result['graphv_has_image_size'] = str_contains($graphv['stdout'], 'image_width = ') && str_contains($graphv['stdout'], 'image_height = ');
		$result['graphv_has_png']        = str_contains($graphv['stdout'], "\x89PNG");

		// Also run rrdtool_function_graph() directly against the live rrdtool binary pipe.
		$xportMeta   = [];
		$cactiGraphv = rrdtool_function_graph(
			$localGraphId,
			0,
			[
				'graphv'      => true,
				'output_flag' => RRDTOOL_OUTPUT_STDOUT,
				'graph_start' => $start,
				'graph_end'   => $end,
			],
			null,
			$xportMeta
		);

		$result['cacti_graphv_ok'] = is_string($cactiGraphv) && str_contains($cactiGraphv, 'image_width = ');

		if ($runXport) {
			$xportMeta = [];
			$xport     = rrdtool_function_graph(
				$localGraphId,
				0,
				[
					'export_csv'  => true,
					'graph_start' => $start,
					'graph_end'   => $end,
				],
				null,
				$xportMeta
			);

			if (is_array($xport) && isset($xport['meta']['legend'], $xport['data']) && is_array($xport['data']) && count($xport['data']) > 0) {
				$result['xport_legends'] = $xport['meta']['legend'];

				// Select the latest complete row in the requested historical window.
				$rows    = array_values($xport['data']);
				$lastRow = $rows[count($rows) - 1];
				$values  = [];

				foreach ($lastRow as $colKey => $colValue) {
					if ($colKey === 'timestamp') {
						continue;
					}

					$values[$colKey] = is_numeric($colValue) ? (float) $colValue : (string) $colValue;
				}

				$result['xport_values'] = $values;
			}
		}
	}

	return $result;
}

$conn = new PersistedAggregateFakeMySQLPDO($sqlitePath);
e2e_wire_database($conn);

switch ($scenario) {
	case 'seed':
		$verdict = e2e_seed($conn, $rraDir, $rrdtoolBinary, $graphStart, $graphEnd);

		break;
	case 'render-aggregate':
		$verdict = e2e_render_graph($conn, 50, $rrdtoolBinary, $graphStart, $graphEnd, true);

		break;
	case 'render-untouched':
		$verdict = e2e_render_graph($conn, 51, $rrdtoolBinary, $graphStart, $graphEnd, false);

		break;
	case 'render-non-aggregate':
		$verdict = e2e_render_graph($conn, 35, $rrdtoolBinary, $graphStart, $graphEnd, true);

		break;
	case 'render-skipped':
		$verdict = e2e_render_graph($conn, 60, $rrdtoolBinary, $graphStart, $graphEnd, true);

		break;
	case 'render-shared':
		$verdict = e2e_render_graph($conn, 70, $rrdtoolBinary, $graphStart, $graphEnd, true);

		break;
	case 'render-multi-cf':
		$verdict = e2e_render_graph($conn, 80, $rrdtoolBinary, $graphStart, $graphEnd, true);

		break;
	default:
		fwrite(STDERR, 'Unknown scenario: ' . $scenario . "\n");
		exit(2);
}

print json_encode($verdict, JSON_THROW_ON_ERROR) . PHP_EOL;
