<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace CactiPollerIntervalReadersFixture;

use RuntimeException;
use Throwable;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Coverage probe for the readers of the Poller Interval setting.
 *
 * The stored value can be empty, text, zero or negative after a hand edit of
 * the settings table, and none of those is an interval. Each reader is the
 * checked-in statement, compiled at its original line number with the stored
 * value behind read_config_option(), and the probe prints what each reader
 * made of each kind of stored value, as JSON:
 *
 *   {"<reader>": {"<stored value>": <result>, ...}, ...}
 *
 * A reader that raises an error prints its class name in place of a result.
 *
 *   php PollerIntervalReaders.php
 */

$root = dirname(__DIR__, 3);

function read_config_option($name, $force = false) {
	return $GLOBALS['stored_interval'];
}

// the helper may not exist yet in an older tree; then the readers do not use it
try {
	cacti_fixture_source_function($root . '/lib/functions.php', 'read_poller_interval', __NAMESPACE__);
} catch (RuntimeException $e) {
}

/*
 * Each reader: the file, a pattern whose group 1 is the expression that reads
 * the interval, and the variables the expression needs.
 */
$readers = array(
	'settings'          => array('settings.php', '/\$gone_time = ([^;]*poller_interval[^;]*);/', array()),
	'devices'           => array('host.php', '/\$poller_interval = ([^;]*poller_interval[^;]*);/', array()),
	'graph end'         => array('graphs.php', '/\$graph_end\s+= ([^;]*poller_interval[^;]*);/', array()),
	'cmd'               => array('cmd.php', '/\$poller_interval = ([^;]*poller_interval[^;]*);/', array()),
	'poller'            => array('poller.php', '/\$poller_interval = ([^;]*poller_interval[^;]*);/', array()),
	'script server'     => array('script_server.php', '/\$polling_interval = ([^;]*poller_interval[^;]*);/', array()),
	'installer'         => array('install/functions.php', '/\$pinterval = ([^;]*poller_interval[^;]*);/', array()),
	'forms'             => array('include/global_form.php', "/'default' => ([^\\n]*poller_interval[^\\n]*),\\n/", array()),
	'heartbeat command' => array('cli/update_heartbeat.php', '/\$poller_interval = ([^;]*poller_interval[^;]*);/', array()),
	'remote settings'   => array('lib/functions.php', '/\$gone_time = ([^;]*poller_interval[^;]*);/', array()),
	'time in state'     => array('lib/functions.php', '/\$interval = ([^;]*poller_interval[^;]*);\n\tif \(\$host\[\'availability_method\']/', array()),
	'plugin pollers'    => array('lib/plugins.php', '/\$gone_time = ([^;]*poller_interval[^;]*);/', array()),
	'remote poller'     => array('lib/poller.php', '/\$gone_time = ([^;]*poller_interval[^;]*);/', array()),
	'boost'             => array('lib/boost.php', '/\$poller_interval = ([^;]*poller_interval[^;]*);/', array()),
	'report mailtime'   => array('lib/html_reports.php', '/\$timestamp \+ (read_(?:config_option\(\'poller_interval\'\)|poller_interval\(\)))\)/', array()),
	'report events'     => array('lib/html_reports.php', '/\$poller_interval = ([^;]*poller_interval[^;]*);/', array()),
	'poller cache'      => array('lib/api_poller.php', '/\$poller_interval = ([^;]*poller_interval[^;]*);/', array()),
	'rrdcheck'          => array('lib/rrdcheck.php', '/\$poller_interval = ([^;]*poller_interval[^;]*);/', array()),
	'agent utilization' => array('lib/snmpagent.php', '/(round\(\$data\[0\]\/[^\n]*poller_interval[^\n]*100, 10\))/', array('data' => array(30))),
	'agent interval'    => array('lib/snmpagent.php', '/set\( (read_(?:config_option\(\'poller_interval\', true\)|poller_interval\(true\))) \)/', array()),
);

$stored_values = array('300', '60', '10', '', 'abc', '0', '-5');

/**
 * Evaluate the expression of one reader with its original line number.
 */
function evaluate_reader(string $file, string $pattern, array $locals) : array {
	global $root;

	$path = $root . '/' . $file;
	$text = file_get_contents($path);

	if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) < 1) {
		throw new RuntimeException('Cannot locate the reader in ' . $file);
	}

	$results = array();

	foreach ($matches[1] as $match) {
		[$expression, $offset] = $match;
		$temporary             = tempnam(sys_get_temp_dir(), 'cacti-interval-reader-');

		file_put_contents($temporary, '<?php namespace ' . __NAMESPACE__ . ';' . str_repeat("\n", substr_count(substr($text, 0, $offset), "\n")) . '$result = ' . $expression . ';');
		$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($path);

		try {
			$results[] = (static function (string $__file, array $__locals) {
				extract($__locals, EXTR_SKIP);
				require $__file;

				return $result;
			})($temporary, $locals);
		} catch (Throwable $e) {
			$results[] = get_class($e);
		} finally {
			unlink($temporary);
		}
	}

	return $results;
}

$verdict = array();

foreach ($readers as $name => [$file, $pattern, $locals]) {
	foreach ($stored_values as $stored) {
		$GLOBALS['stored_interval'] = $stored;

		$verdict[$name][$stored] = evaluate_reader($file, $pattern, $locals);
	}
}

/*
 * The statistics divide by the step of the data source, and use the Poller
 * Interval when the data source has none.
 */
foreach ($stored_values as $stored) {
	$GLOBALS['stored_interval'] = $stored;

	foreach (array('60', '0', '', false) as $step) {
		try {
			$locals = cacti_fixture_source_block($root . '/lib/dsstats.php', __NAMESPACE__, '/(if \(\(int\) \$polling_interval < 1\) \{.*?\n\t+\}\n)/s', array('polling_interval' => $step));

			$verdict['data source step'][$stored][var_export($step, true)] = $locals['polling_interval'];
		} catch (RuntimeException $e) {
			$verdict['data source step'][$stored][var_export($step, true)] = 'no fallback';
		}
	}
}

print json_encode($verdict, JSON_THROW_ON_ERROR);
