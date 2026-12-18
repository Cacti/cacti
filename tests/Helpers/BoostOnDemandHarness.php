<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Shared fixture for Boost tests that run Boost functions loaded from their source.
 *
 * boost_fixture_load_functions() loads functions into a test namespace, keeping their source line
 * numbers and registering the mapping that tests/Helpers/RequestCoverage.php uses, so coverage
 * counts against the source file. The BoostOnDemandHarness namespace holds the unchanged
 * boost_process_poller_output() with stand-ins for the functions it calls; each test configures
 * them through $GLOBALS['boost_on_demand'], set up by BoostOnDemandHarness\reset().
 */

namespace {
	foreach (array('BOOST_TIMER_START' => 1, 'BOOST_TIMER_END' => 2, 'POLLER_VERBOSITY_MEDIUM' => 3, 'POLLER_VERBOSITY_HIGH' => 4) as $boost_fixture_name => $boost_fixture_value) {
		if (!defined($boost_fixture_name)) {
			define($boost_fixture_name, $boost_fixture_value);
		}
	}

	unset($boost_fixture_name, $boost_fixture_value);

	/**
	 * Loads production functions into a namespace that defines their stand-ins.
	 *
	 * The Boost error handler is taken from that namespace, and the library includes are dropped
	 * because the namespace provides what they would load.
	 *
	 * @param string $file Checked-in source file.
	 * @param array $functions Function names to load.
	 * @param string $namespace Namespace that provides boost_error_handler() and the stand-ins.
	 */
	function boost_fixture_load_functions(string $file, array $functions, string $namespace) : void {
		$source = file_get_contents($file);

		foreach ($functions as $function) {
			if (function_exists($namespace . '\\' . $function)) {
				continue;
			}

			if ($source === false || preg_match('/^function ' . preg_quote($function, '/') . '\(.*?^}\R/ms', $source, $matches, PREG_OFFSET_CAPTURE) !== 1) {
				throw new RuntimeException("Unable to extract $function().");
			}

			$temporary = tempnam(sys_get_temp_dir(), 'boost-fixture-');
			file_put_contents($temporary, '<?php namespace ' . $namespace . ';' . str_repeat("\n", substr_count(substr($source, 0, $matches[0][1]), "\n")) . str_replace(
				array(
					"set_error_handler('boost_error_handler')",
					"include_once(\$config['library_path'] . '/rrd.php');",
					"include_once(\$config['library_path'] . '/poller.php');",
				),
				array("set_error_handler('" . $namespace . "\\\\boost_error_handler')", '', ''),
				$matches[0][0]
			));
			$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($file);

			try {
				require $temporary;
			} finally {
				unlink($temporary);
			}
		}
	}

	/**
	 * Runs a call that installs the Boost error handler, removing that handler if the call throws.
	 *
	 * @param callable $call The call.
	 *
	 * @return mixed The result of the call.
	 */
	function boost_fixture_call(callable $call) {
		$level = error_reporting();

		try {
			return $call();
		} catch (Throwable $e) {
			restore_error_handler();
			error_reporting($level);

			throw $e;
		}
	}
}

namespace BoostOnDemandHarness {
	use PDO;

	function boost_error_handler($errno, $errmsg, $filename = '', $linenum = 0, $vars = array()) {
		throw new \ErrorException($errmsg, 0, $errno, $filename, $linenum);
	}

	function read_config_option($name, $force = false) {
		return $GLOBALS['boost_on_demand']['settings'][$name] ?? '';
	}

	/* rows come from the PDO connection when a test gives one, otherwise from the fixture rows */
	function db_fetch_assoc_prepared($sql, $params = array()) {
		if ($GLOBALS['boost_on_demand']['pdo'] === null) {
			return $GLOBALS['boost_on_demand']['rows'];
		}

		$statement = $GLOBALS['boost_on_demand']['pdo']->prepare($sql);

		return $statement->execute($params) ? $statement->fetchAll(PDO::FETCH_ASSOC) : false;
	}

	function db_fetch_cell($sql) {
		return $GLOBALS['boost_on_demand']['cutoff'];
	}

	function db_execute_prepared($sql, $params = array(), $log = true) {
		$GLOBALS['boost_on_demand']['executed'][] = $sql;

		if (str_starts_with($sql, 'DELETE') && $GLOBALS['boost_on_demand']['fail_deletes']-- > 0) {
			return false;
		}

		if ($GLOBALS['boost_on_demand']['pdo'] === null) {
			return true;
		}

		return $GLOBALS['boost_on_demand']['pdo']->prepare($sql)->execute($params);
	}

	function boost_get_rrd_filename_and_template($local_data_id) {
		return array('rrd_path' => '/rra/7.rrd', 'rrd_template' => $GLOBALS['boost_on_demand']['template']);
	}

	function boost_get_input_field_names($local_data_id, $templated) {
		return $GLOBALS['boost_on_demand']['fields'];
	}

	function boost_get_unused_data_source_names($local_data_id) {
		return $GLOBALS['boost_on_demand']['unused'];
	}

	/* records the values and the whole command, then lets a test act as a concurrent writer */
	function boost_rrdtool_function_update($local_data_id, $rrd_path, $rrd_tmpl, $outbuf, $pipe) {
		$GLOBALS['boost_on_demand']['updates'][]  = $outbuf;
		$GLOBALS['boost_on_demand']['commands'][] = $rrd_tmpl . $outbuf;

		if ($GLOBALS['boost_on_demand']['on_update'] !== null) {
			($GLOBALS['boost_on_demand']['on_update'])();
		}

		return $GLOBALS['boost_on_demand']['update_result'];
	}

	function boost_get_arch_table_names($table) {
		return array();
	}

	function get_rrdtool_version() {
		return '1.7.2';
	}

	function cacti_version_compare($left, $right, $operator) {
		return version_compare($left, $right, $operator);
	}

	function cacti_log($message, $output = false, $environ = '', $level = 0) {
	}

	function cacti_system_zone_set() {
	}

	function boost_reset_rrd_metadata_page_cache() {
	}

	function boost_timer($name, $type) {
	}

	function cacti_count($value) {
		return count($value);
	}

	function cacti_sizeof($value) {
		return is_array($value) ? count($value) : 0;
	}

	function is_hexadecimal($value) {
		return preg_match('/^0x[0-9a-f]+$/i', $value) === 1;
	}

	/**
	 * Resets the stand-ins: no rows, every update acknowledged, no poller running.
	 *
	 * @param array $state Values that replace the defaults.
	 */
	function reset(array $state = array()) : void {
		$GLOBALS['config']          = array('library_path' => '');
		$GLOBALS['boost_on_demand'] = array_merge(array(
			'settings'      => array('boost_rrd_update_max_records_per_select' => 5000, 'boost_rrd_update_string_length' => 2000),
			'pdo'           => null,
			'rows'          => array(),
			'cutoff'        => 100000,
			'template'      => 'value',
			'fields'        => array(),
			'unused'        => array(),
			'executed'      => array(),
			'updates'       => array(),
			'commands'      => array(),
			'on_update'     => null,
			'update_result' => 'OK',
			'fail_deletes'  => 0,
		), $state);
	}

	/**
	 * Runs on-demand Boost for one data source.
	 *
	 * @param int $local_data_id The data source.
	 *
	 * @return int The handled rows, or -1.
	 */
	function run($local_data_id = 7) {
		return \boost_fixture_call(static fn () => boost_process_poller_output($local_data_id, 'pipe'));
	}

	\boost_fixture_load_functions(dirname(__DIR__, 2) . '/lib/boost.php', array('boost_process_poller_output'), __NAMESPACE__);
}
