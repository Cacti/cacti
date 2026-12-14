<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * set_config_option() replaced the cache of settings with the stored value, so
 * the next write to the cache failed. It must leave an empty cache: the poller,
 * Boost and the upgrade steps rely on a write to read every setting again, also
 * one that another process or a direct SQL statement changed.
 */

namespace ConfigOptionCacheFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function db_execute_prepared($sql, $params = array(), $log = true, $conn = false) {
	return true;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function array_rekey($array, $key, $value) {
	return array_column($array, $value, $key);
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return array(array('name' => 'log_verbosity', 'value' => '2'));
}

beforeAll(function () {
	foreach (array('set_config_option', 'prime_common_config_settings') as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', $function, __NAMESPACE__);
	}
});

test('a stored setting leaves an empty cache that can be filled again', function ($is_web) {
	$saved_config  = $GLOBALS['config'] ?? null;
	$saved_session = $GLOBALS['_SESSION'] ?? null;
	$directory     = sys_get_temp_dir() . '/cacti-config-cache-' . getmypid();

	mkdir($directory . '/lib', 0700, true);
	touch($directory . '/lib/poller.php');

	$cache = array('poller_interval' => '300', 'other' => 'x');

	$GLOBALS['config']  = array('is_web' => $is_web, 'base_path' => $directory, 'config_options_array' => $is_web ? array() : $cache);
	$_SESSION           = $is_web ? array('sess_config_array' => $cache) : array();

	try {
		set_config_option('poller_interval', '60');

		$kept = $is_web ? $_SESSION['sess_config_array'] : $GLOBALS['config']['config_options_array'];

		prime_common_config_settings();

		$primed = $is_web ? $_SESSION['sess_config_array'] : $GLOBALS['config']['config_options_array'];
	} finally {
		$GLOBALS['config'] = $saved_config;

		if ($saved_session === null) {
			unset($GLOBALS['_SESSION']);
		} else {
			$_SESSION = $saved_session;
		}

		unlink($directory . '/lib/poller.php');
		rmdir($directory . '/lib');
		rmdir($directory);
	}

	expect($kept)->toBe(array())
		->and($primed)->toBe(array('log_verbosity' => '2'));
})->with(array('command line' => array(false), 'web' => array(true)));
