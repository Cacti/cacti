<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

// Runs the real process_poller_output_rt() from poller_realtime.php with one
// realtime item whose RRD does not exist yet, so the loop builds the create
// command. The stand-ins below replace only its database, configuration,
// filesystem and RRDtool boundaries. Also runs the entry point's local storage
// override. Prints one JSON verdict per scenario.

namespace {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);

		exit;
	}

	require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
	require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

	// The function require_once()s lib/rrd.php; point it at an empty include.
	define('CACTI_PATH_LIBRARY', dirname(__DIR__, 2) . '/performance/fixtures');
	define('RRDTOOL_OUTPUT_STDOUT', 1);
}

namespace CactiFixture\RealtimeCreate {
	/**
	 * Return the single realtime output row for the test data source.
	 *
	 * @param string            $sql    The query
	 * @param array<int, mixed> $params The bound parameters
	 *
	 * @return array<int, array<string, int|string>> The realtime output rows
	 */
	function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
		return [['output' => '42', 'time' => '2026-01-01 00:00:00', 'local_data_id' => 7, 'rrd_path' => '/rra/source_7.rrd', 'rrd_name' => 'in', 'rrd_num' => 1]];
	}

	/**
	 * Return the configured RRDtool binary and realtime cache directory.
	 *
	 * @param string $name The setting name
	 *
	 * @return string The setting value
	 */
	function read_config_option(string $name) : string {
		return $name === 'path_rrdtool' ? '/usr/bin/rrdtool' : '/cache';
	}

	/**
	 * Return the expanded path of the data source's RRD.
	 *
	 * @param int  $local_data_id The data source
	 * @param bool $expand_paths  Whether to expand the path
	 *
	 * @return string The RRD path
	 */
	function get_data_source_path(int $local_data_id, bool $expand_paths) : string {
		return '/rra/source_' . $local_data_id . '.rrd';
	}

	/**
	 * Report that the realtime RRD does not exist, so the loop creates it.
	 *
	 * @param string $path The realtime RRD path
	 *
	 * @return bool Always false
	 */
	function file_exists(string $path) : bool {
		return false;
	}

	/**
	 * Return the create command, or the failure value, the scenario chooses.
	 *
	 * @param int  $local_data_id The data source
	 * @param bool $show_source   Whether to return the command instead of running it
	 *
	 * @return mixed The scenario's create result
	 */
	function rrdtool_function_create(int $local_data_id, bool $show_source) : mixed {
		return $GLOBALS['probe']['create'];
	}

	/**
	 * Record an RRDtool command instead of running it.
	 *
	 * @param string $command The RRDtool command
	 * @param mixed  ...$args The remaining rrdtool_execute() arguments
	 */
	function rrdtool_execute(string $command, mixed ...$args) : void {
		$GLOBALS['probe']['executed'][] = $command;
	}

	/**
	 * Record the realtime RRD updates instead of writing them.
	 *
	 * @param array<string, mixed> $update_array The updates keyed by RRD path
	 * @param mixed                $rrdtool_pipe The RRDtool pipe, unused
	 *
	 * @return int The number of RRDs updated
	 */
	function rrdtool_function_update(array $update_array, mixed $rrdtool_pipe) : int {
		$GLOBALS['probe']['updated'] = array_keys($update_array);

		return count($update_array);
	}

	/**
	 * Accept the realtime output cleanup.
	 *
	 * @param string            $sql    The statement
	 * @param array<int, mixed> $params The bound parameters
	 *
	 * @return bool Always true
	 */
	function db_execute_prepared(string $sql, array $params = []) : bool {
		return true;
	}

	/**
	 * Skip the permission change on the realtime RRD, which the probe never creates.
	 *
	 * @param string $path The realtime RRD path
	 * @param int    $mode The file mode
	 *
	 * @return bool Always true
	 */
	function chmod(string $path, int $mode) : bool {
		return true;
	}

	$root = dirname(__DIR__, 3);

	cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_sizeof', __NAMESPACE__);
	cacti_fixture_source_function($root . '/poller_realtime.php', 'process_poller_output_rt', __NAMESPACE__);

	$verdict = [];

	// The step rewrite pattern is compiled on first use and cached with its JIT
	// state, so the scenario that disables JIT runs before any other compiles it.
	foreach ([
		'pattern' => '/usr/bin/rrdtool create /rra/source_7.rrd --step 300 DS:in:GAUGE:600:0:U',
		'false'   => false,
		'failed'  => -1,
		'built'   => "/usr/bin/rrdtool create \\\n/rra/source_7.rrd --step 300 DS:in:GAUGE:600:0:U"
	] as $name => $create) {
		$GLOBALS['probe'] = ['create' => $create, 'executed' => [], 'updated' => []];

		// Exhaust PCRE's backtrack limit so the step rewrite fails.
		if ($name === 'pattern') {
			ini_set('pcre.jit', '0');
			ini_set('pcre.backtrack_limit', '1');
		}

		$processed = process_poller_output_rt(null, '1', 1);

		ini_restore('pcre.jit');
		ini_restore('pcre.backtrack_limit');

		$verdict[$name] = [
			'processed' => $processed,
			'executed'  => $GLOBALS['probe']['executed'],
			'updated'   => $GLOBALS['probe']['updated']
		];
	}

	// Run the entry point's storage override, which must set the key lib/rrd.php
	// reads so real-time RRDs and graphs stay off the RRDtool Proxy Server.
	$override = \cacti_fixture_source_block($root . '/poller_realtime.php', __NAMESPACE__, '/^(\$config\[\'local_storage\'\] = true;)$/m', ['config' => []]);

	if (($override['config']['local_storage'] ?? null) !== true) {
		throw new \RuntimeException('poller_realtime.php no longer forces local storage');
	}
	$verdict['local_storage'] = true;

	print json_encode($verdict, JSON_THROW_ON_ERROR);
}
