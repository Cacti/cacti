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

/** Keep relative archive settings relative to the Cacti installation, as in the maintenance CLI. */
function rrdclean_archive_path(string $root, string $archive, string $base) : string {
	if ($archive === '') {
		return rtrim($root, '/\\') . '/archive';
	}

	if ($archive[0] !== '/' && !preg_match('~^(?:[a-z]:[/\\\\]|\\\\\\\\)~i', $archive)) {
		$archive = rtrim($base, '/\\') . '/' . $archive;
	}

	return rtrim($archive, '/\\') ?: DIRECTORY_SEPARATOR;
}

/**
 * Walk the RRA directory and leave out links and the archive. Files come and go while this runs,
 * and a separate file system has a lost+found that only root can read. An entry that is gone is
 * ignored. A subdirectory that cannot be read is left out and reported once for the whole scan.
 *
 * @return Generator<int,array{string,int,int}>
 */
function rrdclean_local_entries(string $root, string $archive) : Generator {
	$resolved = realpath($root);

	if ($resolved === false) {
		throw new RuntimeException('RRD directory is unavailable: ' . $root);
	}

	$excluded = realpath($archive);

	if ($excluded === $resolved) {
		return;
	}

	$base    = rtrim($resolved, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
	$pending = [''];
	$skipped = [];

	while ($pending) {
		$directory = array_pop($pending);
		$path      = rtrim($base . $directory, DIRECTORY_SEPARATOR);

		clearstatcache();

		$handle = is_readable($base . $directory) ? @opendir($base . $directory) : false;

		// Reading the entries needs search permission too, and a link can have replaced the directory.
		if ($handle === false || !file_exists($base . $directory . '.') || ($directory !== '' && is_link($path))) {
			if ($handle !== false) {
				closedir($handle);
			}

			if ($directory === '') {
				throw new RuntimeException('RRD directory is unavailable: ' . $root);
			}
			$skipped[] = $path;

			continue;
		}

		while (($entry = readdir($handle)) !== false) {
			$name   = $directory . $entry;
			$status = $entry === '.' || $entry === '..' ? false : @lstat($base . $name);

			if ($status === false) {
				continue;
			}
			$type = $status['mode'] & 0170000;

			if ($type === 0040000 && ($excluded === false || realpath($base . $name) !== $excluded)) {
				$pending[] = $name . DIRECTORY_SEPARATOR;
			} elseif ($type === 0100000 && str_ends_with($entry, '.rrd')) {
				yield [str_replace(DIRECTORY_SEPARATOR, '/', $name), $status['size'], $status['mtime']];
			}
		}

		closedir($handle);
	}

	if ($skipped) {
		cacti_log('WARNING: RRD cleaner cannot read ' . count($skipped) . ' subdirectory(ies) of the RRA directory. The first is ' .
			json_encode($skipped[0], JSON_INVALID_UTF8_SUBSTITUTE), false, 'RRDCLEAN');
	}
}

/** @param array<int,mixed> $values */
function rrdclean_store_batch(array $values, int $batch) : void {
	$rows = array_fill(0, intdiv(count($values), 3), '(?, ?, ?, 0)');

	if (!db_execute_prepared('INSERT INTO rrdclean_scan (name, size, last_mod, in_cacti)
		VALUES ' . implode(',', $rows) . '
		ON DUPLICATE KEY UPDATE size=VALUES(size), last_mod=VALUES(last_mod)', $values, false)) {
		throw new RuntimeException('Could not store inventory batch ' . $batch);
	}
}

/**
 * Publish the inventory in one InnoDB statement. Temporary batches belong to
 * this connection and disappear if the web request or connection is interrupted.
 * @param iterable<int,array{string,int,int}> $entries
 */
function rrdclean_publish_inventory(iterable $entries) : void {
	$lock = 'rrdclean:' . sha1((string) db_fetch_cell('SELECT DATABASE()'));

	if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
		throw new RuntimeException('Another RRD scan is in progress or the database is unavailable');
	}

	try {
		if (!db_execute('DELETE FROM data_source_purge_temp') || !db_execute('DELETE FROM data_source_purge_action')) {
			throw new RuntimeException('Could not clear the previous RRD inventory');
		}

		if (!db_execute('DROP TEMPORARY TABLE IF EXISTS rrdclean_scan') ||
			!db_execute('CREATE TEMPORARY TABLE rrdclean_scan LIKE data_source_purge_temp') ||
			!db_execute("INSERT INTO rrdclean_scan (local_data_id, data_template_id, name_cache, name, in_cacti)
				SELECT local_data_id, data_template_id, name_cache, REPLACE(data_source_path, '<path_rra>/', ''), 1
				FROM data_template_data
				WHERE local_data_id > 0 AND CHAR_LENGTH(REPLACE(data_source_path, '<path_rra>/', '')) <= 128
				ON DUPLICATE KEY UPDATE local_data_id=VALUES(local_data_id)")) {
			throw new RuntimeException('Could not initialize the RRD inventory');
		}

		$values  = [];
		$batch   = 1;
		$skipped = [];

		foreach ($entries as [$name, $size, $mtime]) {
			// Both tables store 128 characters of UTF-8. A shortened or converted name would
			// stand for another file, so leave the file out and report it.
			if (preg_match('/^.{1,128}$/usD', $name) !== 1) {
				$skipped[] = $name;

				continue;
			}
			array_push($values, $name, $size, date('Y-m-d H:i:s', $mtime));

			if (count($values) === 1200) {
				rrdclean_store_batch($values, $batch++);
				$values = [];
			}
		}

		if ($values) {
			rrdclean_store_batch($values, $batch);
		}

		if (!db_execute('INSERT INTO data_source_purge_temp (name_cache, local_data_id, name, size, last_mod, in_cacti, data_template_id)
			SELECT name_cache, local_data_id, name, size, last_mod, in_cacti, data_template_id FROM rrdclean_scan')) {
			throw new RuntimeException('Could not publish the completed RRD inventory');
		}

		if ($skipped) {
			cacti_log('WARNING: RRD cleaner cannot list ' . count($skipped) . ' file(s) whose name is longer than 128 characters or is not valid UTF-8. The first is ' .
				json_encode($skipped[0], JSON_INVALID_UTF8_SUBSTITUTE), false, 'RRDCLEAN');
		}
	} finally {
		db_execute('DROP TEMPORARY TABLE IF EXISTS rrdclean_scan');
		db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
	}
}

/** @return Generator<int,array{string,int,int}> */
function rrdclean_proxy_entries(string $root) : Generator {
	$pipe = rrd_init();

	try {
		rrdtool_execute('setcnn timeout off', false, RRDTOOL_OUTPUT_NULL, $pipe, 'POLLER');
		$list = rrdtool_execute('rrd-list', false, RRDTOOL_OUTPUT_STDOUT, $pipe, 'POLLER');
	} finally {
		rrd_close($pipe);
	}

	if (!is_string($list)) {
		throw new RuntimeException('RRDproxy inventory is unavailable');
	}

	foreach (explode("\n", str_replace("\r\n", "\n", $list)) as $line) {
		if (preg_match('/^(.+),([0-9]+),([0-9]+)$/D', $line, $parts)) {
			yield [str_replace($root, '', $parts[1]), (int) $parts[2], (int) $parts[3]];
		}
	}
}

/**
 * Check path components before creating any directory. An absent destination
 * can still have a symlinked parent or be a dangling link itself.
 * @phpstan-impure
 */
function rrdclean_path_has_link(string $path, string $root = '') : bool {
	for (;;) {
		if (is_link($path)) {
			return true;
		}
		$parent = dirname($path);

		if ($path === $root || $parent === $path) {
			return false;
		}
		$path = $parent;
	}
}

/** Filesystem metadata may change between the scan and each worker operation.
 * @phpstan-impure
 */
function rrdclean_source_is_file(string $source, string $root, string $archive) : bool {
	clearstatcache(true);

	return is_file($source) && !rrdclean_path_has_link($source, $root) && cacti_path_is_within($source, $root) &&
		(!cacti_path_is_within($archive, $root) || !cacti_path_is_within($source, $archive));
}

/**
 * Find the queued names that a Data Source uses. A Data Source can be added, or
 * pointed at an existing file, after that file was queued.
 *
 * @param array<int,string> $names Queued names
 * @param string            $root  Configured RRA directory
 *
 * @return array<int|string,bool>|null The used names as keys, or null when the query failed
 */
function rrdclean_names_in_use(array $names, string $root) : ?array {
	$root  = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', $root), '/');
	$base  = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', CACTI_PATH_BASE), '/');
	$roots = array_unique(array_filter([$root, rtrim(str_replace(DIRECTORY_SEPARATOR, '/', (string) realpath($root)), '/')]));
	$forms = [];

	// A Data Source can name one file relative to the RRA directory, with a placeholder or in full
	foreach ($names as $name) {
		$file = str_replace(['<path_rra>', '<path_cacti>'], [$root, $base], $name);

		foreach ($roots as $directory) {
			if (str_starts_with($file, $directory . '/')) {
				$file = substr($file, strlen($directory) + 1);
			}
		}
		$forms[$name] = [$file, '<path_rra>/' . $file];

		foreach ($roots as $directory) {
			$forms[$name][] = $directory . '/' . $file;

			if (str_starts_with($directory . '/', $base . '/')) {
				$forms[$name][] = '<path_cacti>' . substr($directory, strlen($base)) . '/' . $file;
			}
		}
	}
	$paths = array_merge([], ...array_values($forms));

	if (!$paths) {
		return [];
	}

	// The first row is always present, so a result without it means that the query failed
	$rows = db_fetch_assoc_prepared("SELECT '' AS path UNION ALL
		SELECT data_source_path FROM data_template_data
		WHERE local_data_id > 0 AND data_source_path IN (" . implode(',', array_fill(0, count($paths), '?')) . ')', $paths);

	if (!is_array($rows) || !$rows) {
		return null;
	}

	// The database compares without regard to case, as some file systems do
	$used   = array_fill_keys(array_map('strtolower', array_column($rows, 'path')), true);
	$in_use = [];

	foreach ($forms as $name => $paths) {
		foreach ($paths as $path) {
			if (isset($used[strtolower($path)])) {
				$in_use[$name] = true;
			}
		}
	}

	return $in_use;
}

/** Apply a queued action only while the source is still a file that the scan would list. */
function rrdclean_apply_local_action(string $source, string $root, string $archive, int $action) : bool {
	clearstatcache(true);
	$root   = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', $root), '/');
	$source = str_replace(DIRECTORY_SEPARATOR, '/', $source);

	if (!in_array($action, [1, 3], true) || strpos($source, "\0") !== false ||
		strncmp($source, $root . '/', strlen($root) + 1) !== 0 || strtolower(substr($source, -4)) !== '.rrd') {
		return false;
	}

	$relative = substr($source, strlen($root) + 1);

	foreach (explode('/', $relative) as $part) {
		if ($part === '' || $part === '.' || $part === '..') {
			return false;
		}
	}

	// The configured RRA directory can be a symlink. Resolve it once, as the scan does,
	// so only the components below it are checked for links.
	$resolved = realpath($root);

	if ($resolved === false) {
		return false;
	}
	$root   = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', $resolved), '/');
	$source = $root . '/' . $relative;

	if (!rrdclean_source_is_file($source, $root, $archive)) {
		return false;
	}

	if ($action === 1) {
		return unlink($source);
	}

	// The configured archive is created and resolved once as well.
	if (!rrdclean_create_path($archive)) {
		return false;
	}
	$resolved = realpath($archive);

	if ($resolved === false) {
		return false;
	}
	$archive = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', $resolved), '/');
	$target  = $archive . '/' . $relative;

	if (rrdclean_path_has_link($target, $archive) || is_dir($target) || !rrdclean_create_path(dirname($target))) {
		return false;
	}
	clearstatcache(true);

	if (rrdclean_path_has_link($target, $archive) || !cacti_path_is_within(dirname($target), $archive) ||
		!rrdclean_source_is_file($source, $root, $archive)) {
		return false;
	}

	return rename($source, $target);
}

function rrdclean_create_path(string $path) : bool {
	if (!is_dir($path)) {
		if (mkdir($path, 0775, true)) {
			if (CACTI_SERVER_OS != 'win32') {
				$owner_id = fileowner(CACTI_PATH_RRA);
				$group_id = filegroup(CACTI_PATH_RRA);

				// NOTE: chown/chgrp fails for non-root users, checking their
				// result is therefore irrelevant
				if ($owner_id !== false) {
					@chown($path, $owner_id);
				}

				if ($group_id !== false) {
					@chgrp($path, $group_id);
				}
			}
		} else {
			cacti_log("ERROR: RRDfile Maintenance unable to create directory '" . $path . "'", false, 'MAINT');
		}
	}

	// if path existed, we can return true
	return is_dir($path) && is_writable($path);
}
