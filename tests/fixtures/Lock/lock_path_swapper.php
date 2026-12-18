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

/*
 * Keeps swapping a lock path between a regular file and a symbolic link,
 * for the lock file safety integration test.
 *
 *   php lock_path_swapper.php LOCK_PATH LINK_TARGET SECONDS [missing]
 *
 * Keeps one regular file under a second name, prints READY and its inode,
 * then until SECONDS have passed renames a fresh hard link of that file or
 * a fresh symbolic link to LINK_TARGET over LOCK_PATH in turn. rename()
 * replaces the path atomically, so it always names one or the other. With
 * "missing" the path instead alternates between not existing and the link.
 */

[, $path, $target, $seconds] = $argv;
$missing                     = ($argv[4] ?? '') === 'missing';

$stash = $path . '.stash';
$temp  = $path . '.next';

file_put_contents($stash, '');

print 'READY ' . fileinode($stash) . "\n";

$until = microtime(true) + (float) $seconds;

while (microtime(true) < $until) {
	if ($missing) {
		is_link($path) && unlink($path);
	} else {
		link($stash, $temp);
		rename($temp, $path);
	}

	// The regular file (or the gap) stays far longer than the link, so a
	// contender slowed down by coverage or a busy host still lands on it.
	usleep(2000);
	symlink($target, $temp);
	rename($temp, $path);
	usleep(100);
}

print "DONE\n";
