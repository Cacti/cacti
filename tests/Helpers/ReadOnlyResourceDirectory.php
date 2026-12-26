<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/**
 * Run $callback while CACTI_PATH_RESOURCE is read-only, then restore its mode.
 *
 * Several tests make this shared directory read-only to reach the support
 * page's not-writable warning. Under pest --parallel one test could restore
 * the mode while another was still checking it, so they take turns through
 * an exclusive lock on a file every worker shares.
 */
function cacti_with_read_only_resource_directory(callable $callback) : mixed {
	$lock = fopen(sys_get_temp_dir() . '/cacti-test-resource-mode.lock', 'c');

	if ($lock === false || !flock($lock, LOCK_EX)) {
		throw new RuntimeException('Unable to lock the resource directory mode');
	}

	$dir  = CACTI_PATH_RESOURCE;
	$mode = fileperms($dir) & 0777;

	try {
		if (!chmod($dir, 0555)) {
			throw new RuntimeException('Unable to make the resource directory read-only');
		}

		clearstatcache(true, $dir);

		return $callback();
	} finally {
		chmod($dir, $mode);
		clearstatcache(true, $dir);
		flock($lock, LOCK_UN);
		fclose($lock);
	}
}
