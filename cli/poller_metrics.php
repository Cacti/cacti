#!/usr/bin/env php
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
 */

// getopt() keeps a flag that follows --poller-id or --format as that option's value
$options = getopt('hHvV', ['poller-id:', 'format:', 'help', 'version']);

if (array_intersect_key($options, ['version' => 1, 'V' => 1, 'v' => 1])) {
	print 'Cacti Poller Metrics Utility, Version ' . preg_replace(['/\.-1$/D', '/^(\d+\.\d+\.\d+)\.(\d+)$/D'], [' - Dev', '$1 - Beta $2'], trim((string) file_get_contents(__DIR__ . '/../include/cacti_version'))) . PHP_EOL;
	exit(0);
}

if (array_intersect_key($options, ['help' => 1, 'H' => 1, 'h' => 1])) {
	print "usage: poller_metrics.php [--poller-id=ID] [--format=openmetrics|json]\n";
	print "    --poller-id=ID    Report one poller; 0, the default, reports all of them\n";
	print "    --format=FORMAT   openmetrics, the default, or json\n";
	exit(0);
}

$pollerId = 0;
$format   = 'openmetrics';

foreach ($options as $arg => $val) {
	if ($arg === 'poller-id') {
		if (!is_string($val) || !ctype_digit($val)) {
			fwrite(STDERR, "ERROR: --poller-id must be a poller ID, or 0 for all pollers.\n");
			exit(1);
		}

		$pollerId = (int) $val;
	} elseif ($arg === 'format') {
		$format = is_string($val) ? $val : '';
	}
}

// Options are checked before the database connects, so a typo fails fast.
if (!in_array($format, ['openmetrics', 'json'], true)) {
	fwrite(STDERR, sprintf("ERROR: Unknown --format '%s'. Use openmetrics or json.\n", $format));
	exit(1);
}

require(__DIR__ . '/../include/cli_check.php');
require_once(CACTI_PATH_LIBRARY . '/poller_metrics.php');

global $remote_db_cnn_id;

$statusConn = false;

// A collector's own poller and host tables are copies that go stale, so read
// the main database there. The queue tables are the collector's own.
if (POLLER_ID > 1) {
	if (!is_object($remote_db_cnn_id)) {
		fwrite(STDERR, "ERROR: The main Cacti database cannot be reached from this collector.\n");
		exit(1);
	}

	$statusConn = $remote_db_cnn_id;
}

try {
	$metrics = poller_metrics_collect($pollerId, $statusConn, null, false);
} catch (RuntimeException $e) {
	fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
	exit(1);
}

if ($format === 'json') {
	print json_encode($metrics, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
} else {
	print poller_metrics_render_openmetrics($metrics);
}
