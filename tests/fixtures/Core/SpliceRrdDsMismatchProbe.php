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

/*
 * Runs the unchanged spliceRRDs() and getOldRRDValue() of cli/splice_rrd.php
 * on a new RRDfile that has a Data Source the old one lacks, and prints the
 * spliced values. A warning stops the splice.
 *
 *   php SpliceRrdDsMismatchProbe.php '{"use_db":true}'
 */

namespace CactiSpliceRrdDsMismatchProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root     = dirname(__DIR__, 3);
$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function debug($string) {
	$GLOBALS['probe_debug'][] = $string;
}

foreach (array('spliceRRDs', 'getOldRRDValue') as $function) {
	\cacti_fixture_source_function($root . '/cli/splice_rrd.php', $function, __NAMESPACE__);
}

set_error_handler(function ($severity, $message, $file, $line) {
	throw new \ErrorException($message, 0, $severity, $file, $line);
});

$GLOBALS['use_db'] = $scenario['use_db'];
$GLOBALS['db']     = null;

/* the old RRDfile only has load_1min, and holds 7 at 100 */
$old_dsnames = array('load_1min' => 0);
$old_flat    = array(0 => array('AVERAGE' => array(100 => '7')), 'mintime' => 100);

if ($scenario['use_db']) {
	$GLOBALS['db'] = new \SQLite3(':memory:');
	$GLOBALS['db']->exec('CREATE TABLE dsData (dsid int, cf char(10) NOT NULL, timestamp int, value real NOT NULL)');
	$GLOBALS['db']->exec('INSERT INTO dsData VALUES (0, "AVERAGE", 100, 7)');
}

$new_rrd = array(
	'ds'  => array(0 => array('name' => 'load_5min'), 1 => array('name' => 'load_1min')),
	'rra' => array(0 => array('cf' => 'AVERAGE', 'pdp_per_row' => 1, 'database' => array(
		0 => array(100 => 'NaN', 200 => '3'),
		1 => array(100 => 'NaN', 200 => '4'),
	))),
);

$result = array('error' => null, 'database' => null);

try {
	spliceRRDs($new_rrd, $old_flat, $old_dsnames);

	$result['database'] = $new_rrd['rra'][0]['database'];
} catch (\Throwable $e) {
	$result['error'] = get_class($e) . ': ' . $e->getMessage();
}

print json_encode($result, JSON_THROW_ON_ERROR);
