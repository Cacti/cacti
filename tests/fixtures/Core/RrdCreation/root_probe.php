<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

// Runs the shared RRD creation path as root on a Unix host, which a test cannot
// be. The function is compiled at its original line numbers into a namespace
// whose posix_getuid(), file_exists(), fileowner() and filegroup() stand-ins win over
// the global functions of the same names, so a failed create and an unsafe path
// are logged with the caller's context. Prints one JSON verdict.

namespace {
	if (PHP_SAPI !== 'cli') {
		exit;
	}

	$root = dirname(__DIR__, 4);
	require $root . '/tests/Helpers/FixtureCoverage.php';
	require_once $root . '/tests/Helpers/SourceSlice.php';
	require $root . '/include/global_constants.php';

	define('CACTI_PATH_INCLUDE', __DIR__);
	define('CACTI_SERVER_OS', 'linux');
	define('CACTI_PATH_RRA', '/rra');
	define('RRD_NL', ' ');
}

namespace CactiFixture\RrdCreationRoot {
	function get_data_source_path(mixed ...$args) : string {
		return '/rra/site/test.rrd';
	}

	// the refusal is logged by the location check, under the category the caller passes
	function rrd_path_is_writable_location(string $path, string $logopt = 'POLLER') : bool {
		if (!$GLOBALS['safe']) {
			cacti_log("ERROR: Refusing to write RRDfiles in '" . dirname($path) . "'", false, $logopt);
		}

		return $GLOBALS['safe'];
	}

	function rrdtool_valid_ds_name(string $name) : bool {
		return true;
	}

	function read_config_option(string $key) : string {
		return $key === 'path_rrdtool' ? 'rrdtool' : '';
	}

	function cacti_escapeshellarg(string $path) : string {
		return "'$path'";
	}

	function rrdtool_execute(mixed ...$args) : bool {
		return false;
	}

	function rrdtool_file_exists(mixed ...$args) : bool {
		return false;
	}

	function rrdtool_command_log_context(string $command) : string {
		return $command;
	}

	function cacti_log(string $message, mixed ...$args) : void {
		$GLOBALS['logs'][] = [$message, $args[1] ?? null];
	}

	function cacti_sizeof(mixed $rows) : int {
		return count($rows);
	}

	function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
		return str_contains($sql, 'data_source_profiles')
			? [['rrd_step' => 60, 'consolidation_function_id' => 1, 'x_files_factor' => '0.5', 'steps' => 1, 'rows' => 100]]
			: [['id' => 1, 'rrd_heartbeat' => 120, 'rrd_minimum' => '0', 'rrd_maximum' => '100', 'data_source_type_id' => 1]];
	}

	function db_fetch_cell_prepared(mixed ...$args) : int {
		return 1;
	}

	function get_data_source_item_name(int $id) : string {
		return 'field' . $id;
	}

	function posix_getuid() : int {
		return 0;
	}

	function file_exists(string $path) : bool {
		return false;
	}

	function fileowner(string $path) : int {
		return 0;
	}

	function filegroup(string $path) : int {
		return 0;
	}

	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', 'rrdtool_create_file', __NAMESPACE__);
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', 'rrdtool_function_create', __NAMESPACE__);
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/boost.php', 'boost_rrdtool_function_create', __NAMESPACE__);

	$verdict = [];

	foreach (['unsafe' => [false, false], 'unsafe_boost' => [false, true], 'failed' => [true, false], 'failed_boost' => [true, true]] as $name => [$safe, $boost]) {
		$GLOBALS['safe'] = $safe;
		$GLOBALS['logs'] = [];
		$result          = $boost ? boost_rrdtool_function_create(1, false, null) : rrdtool_function_create(1, false, null);
		$verdict[$name]  = ['result' => $result, 'logs' => $GLOBALS['logs']];
	}

	print json_encode($verdict, JSON_THROW_ON_ERROR);
}
