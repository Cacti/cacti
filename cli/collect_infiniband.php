#!/usr/bin/env php
<?php
declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

// This helper also runs on a monitored Linux node without Cacti or a database.
if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit(1);
}

$usage   = "Usage: php collect_infiniband.php > snapshot.prom\n";
$options = array_slice($_SERVER['argv'], 1);

if (count($options) === 1 && in_array($options[0], ['--version', '-V', '-v'], true)) {
	// A node that has only this helper has no Cacti version file.
	$version_file = __DIR__ . '/../include/cacti_version';
	$version      = is_readable($version_file) ? preg_replace(['/\.-1$/D', '/^(\d+\.\d+\.\d+)\.(\d+)$/D'], [' - Dev', '$1 - Beta $2'], trim((string) file_get_contents($version_file))) : 'unknown';
	print "Cacti InfiniBand Collector, Version {$version}\n";
	exit(0);
}

if (count($options) === 1 && in_array($options[0], ['--help', '-H', '-h'], true)) {
	print "Read the InfiniBand counters of this Linux node and print them as an OpenMetrics snapshot.\n";
	print $usage;
	print "The helper needs read access to /sys/class/infiniband, and no Cacti database.\n";
	exit(0);
}

if ($options) {
	fwrite(STDERR, $usage);
	exit(1);
}
require_once __DIR__ . '/../lib/infiniband_sysfs.php';

try {
	$text    = infiniband_sysfs_collect();
	$written = 0;

	while ($written < strlen($text)) {
		$count = fwrite(STDOUT, substr($text, $written));

		if ($count === false || $count === 0) {
			throw new RuntimeException('Snapshot output failed');
		}
		$written += $count;
	}
} catch (Throwable $error) {
	fwrite(STDERR, "InfiniBand collection failed; do not publish this snapshot.\n");
	exit(1);
}
