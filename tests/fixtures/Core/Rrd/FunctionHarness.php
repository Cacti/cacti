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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

// Runs single functions from lib/rrd.php with stand-ins for the database, settings, ownership and
// RRDtool boundaries. A probe sets $GLOBALS['probe'] and calls the sliced function.

namespace {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);

		exit;
	}

	// Started before the slices load, so the changed-line gates credit the lines these fixtures run to lib/rrd.php.
	require_once dirname(__DIR__, 3) . '/Helpers/FixtureCoverage.php';
	require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
	require_once dirname(__DIR__, 4) . '/include/global_constants.php';

	// The sliced functions build commands with these classes; the slices skip lib/rrd.php's own requires.
	foreach (['RrdCommand', 'RrdCommandSerializer', 'DataSource/TuneCommandBuilder', 'DataSource/UpdateCommandBuilder'] as $class) {
		require_once dirname(__DIR__, 4) . '/lib/Rrd/' . $class . '.php';
	}

	$probe_root = sys_get_temp_dir() . '/cacti-rrd-harness-' . getmypid();

	mkdir($probe_root . '/rra', 0775, true);
	file_put_contents($probe_root . '/global_arrays.php', '<?php $data_source_types = [1 => "GAUGE", 2 => "COUNTER"]; $consolidation_functions = [1 => "AVERAGE", 3 => "MAX"];');

	define('RRD_NL', " \\\n");
	define('CACTI_SERVER_OS', 'unix');
	define('CACTI_WEB', false);
	define('CACTI_PATH_INCLUDE', $probe_root);
	define('CACTI_PATH_RRA', $probe_root . '/rra');

	$GLOBALS['data_source_types'] = [1 => 'GAUGE', 2 => 'COUNTER'];

	$GLOBALS['probe'] = [
		'options'  => ['path_rrdtool' => 'rrdtool'],
		'path'     => CACTI_PATH_RRA . '/host/ds_1.rrd',
		'names'    => [1 => 'traffic_in'],
		'items'    => [['id' => 1, 'data_source_name' => 'traffic_in', 'rrd_heartbeat' => 600, 'rrd_minimum' => '0', 'rrd_maximum' => '1000', 'data_source_type_id' => 1]],
		'execute'  => true,
		'commands' => [],
		'log'      => [],
		'owner'    => []
	];
}

namespace CactiFixture\Rrd {
	function cacti_log(string $message, mixed ...$args) : void {
		$GLOBALS['probe']['log'][] = $message;
	}

	function read_config_option(string $name) : mixed {
		return $GLOBALS['probe']['options'][$name] ?? '';
	}

	function get_data_source_path(int $local_data_id, bool $expand) : string {
		return $GLOBALS['probe']['path'];
	}

	function get_data_source_item_name(int $id) : string {
		return $GLOBALS['probe']['names'][$id];
	}

	function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
		if (str_contains($sql, 'data_source_profiles_rra')) {
			return [['rrd_step' => 300, 'x_files_factor' => 0.5, 'steps' => 1, 'rows' => 600, 'consolidation_function_id' => 1, 'rra_order' => 600]];
		}

		return $GLOBALS['probe']['items'];
	}

	function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
		return 0;
	}

	function db_fetch_row_prepared(string $sql, array $params = []) : array {
		return ['host_id' => 1, 'snmp_query_id' => 0, 'snmp_index' => ''];
	}

	function rrdtool_function_interface_speed(array $data_local) : string {
		return '100000000';
	}

	function rrdtool_command_log_context(string $command) : string {
		return 'command';
	}

	function rrdtool_add_missing_ds(mixed ...$args) : bool {
		return false;
	}

	function get_rrdtool_version() : string {
		return '1.7.2';
	}

	function cacti_version_compare(string $one, string $two, string $operator) : bool {
		return version_compare($one, $two, $operator);
	}

	function cacti_escapeshellarg(string $argument) : string {
		return escapeshellarg($argument);
	}

	function rrdtool_execute(string|\Cacti\Rrd\RrdCommand $command, mixed ...$args) : mixed {
		// record what the product would send, serialized by its own serializer
		if ($command instanceof \Cacti\Rrd\RrdCommand) {
			$command = (new \Cacti\Rrd\RrdCommandSerializer())->forLineProtocol($command, cacti_escapeshellarg(...));
		}

		$GLOBALS['probe']['commands'][] = $command;

		$execute = $GLOBALS['probe']['execute'];

		return is_callable($execute) ? $execute($command) : $execute;
	}

	function posix_getuid() : int {
		return 0;
	}

	function fileowner(string $path) : int|false {
		return $path === CACTI_PATH_RRA ? 1234 : 0;
	}

	function filegroup(string $path) : int|false {
		return $path === CACTI_PATH_RRA ? 1234 : 0;
	}

	function chown(string $path, mixed $user) : bool {
		return record_owner('chown', $path);
	}

	function chgrp(string $path, mixed $group) : bool {
		return record_owner('chgrp', $path);
	}

	function lchown(string $path, mixed $user) : bool {
		return record_owner('lchown', $path);
	}

	function lchgrp(string $path, mixed $group) : bool {
		return record_owner('lchgrp', $path);
	}

	function record_owner(string $call, string $path) : bool {
		$GLOBALS['probe']['owner'][] = $call . ' ' . substr($path, strlen(CACTI_PATH_RRA));

		return true;
	}

	/**
	 * Load functions from lib/rrd.php into this namespace.
	 *
	 * @param string ...$functions Function names
	 */
	function load_rrd_functions(string ...$functions) : void {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', 'cacti_sizeof', __NAMESPACE__);

		foreach ($functions as $function) {
			\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', $function, __NAMESPACE__);
		}
	}

	/**
	 * Print the verdict and remove the temporary RRA directory.
	 *
	 * @param array<string, mixed> $verdict Values for the test to check
	 */
	function finish(array $verdict) : void {
		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator(dirname(CACTI_PATH_RRA), \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ($files as $file) {
			$file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}

		rmdir(dirname(CACTI_PATH_RRA));

		print json_encode($verdict, JSON_THROW_ON_ERROR) . "\n";
	}
}
