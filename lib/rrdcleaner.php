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

/**
 * Returns the archive directory of the RRD cleaner. Used as part of Cacti's rrdcleaner
 * functionality.
 *
 * A relative setting starts at the Cacti installation, as in the maintenance script.
 *
 * @param string $root The RRA directory.
 * @param string $archive The archive setting. An empty setting stands for the default.
 * @param string $base The Cacti installation directory.
 *
 * @return string The archive directory without a trailing slash.
 */
function rrdclean_archive_path($root, $archive, $base) {
	if ($archive === '') {
		return rtrim($root, '/\\') . '/archive';
	}

	if ($archive[0] !== '/' && !preg_match('~^(?:[a-z]:[/\\\\]|\\\\\\\\)~i', $archive)) {
		$archive = rtrim($base, '/\\') . '/' . $archive;
	}

	$archive = rtrim($archive, '/\\');

	return $archive !== '' ? $archive : DIRECTORY_SEPARATOR;
}

/**
 * Lists the regular RRDfiles below the RRA directory. Symbolic links and the archive
 * directory are left out. Used as part of Cacti's rrdcleaner functionality.
 *
 * Files come and go while this runs, and a separate file system has a lost+found that only root
 * can read. An entry that is gone is ignored. A subdirectory that cannot be read is left out and
 * reported once for the whole scan.
 *
 * @param string $root The RRA directory.
 * @param string $archive The archive directory.
 *
 * @return Generator The relative name, the size and the modification time of each file.
 *
 * @throws RuntimeException When the RRA directory cannot be read.
 */
function rrdclean_local_entries($root, $archive) {
	$resolved = realpath($root);

	if ($resolved === false) {
		throw new RuntimeException('RRD directory is unavailable: ' . $root);
	}

	$excluded = realpath($archive);

	if ($excluded === $resolved) {
		return;
	}

	$base    = rtrim($resolved, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
	$pending = array('');
	$skipped = array();

	while (cacti_sizeof($pending)) {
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
			} elseif ($type === 0100000 && substr($entry, -4) === '.rrd') {
				yield array(str_replace(DIRECTORY_SEPARATOR, '/', $name), $status['size'], $status['mtime']);
			}
		}

		closedir($handle);
	}

	if (cacti_sizeof($skipped)) {
		cacti_log('WARNING: RRD cleaner cannot read ' . cacti_sizeof($skipped) . ' subdirectory(ies) of the RRA directory. The first is ' . cacti_log_safe_value($skipped[0]), false, 'RRDCLEAN');
	}
}

/**
 * Lists the RRDfiles that the RRDtool proxy reports. Commas in a file name stay with the
 * name, and incomplete records are ignored. Used as part of Cacti's rrdcleaner functionality.
 *
 * @param string $root The RRA directory with a trailing slash.
 *
 * @return Generator The relative name, the size and the modification time of each file.
 *
 * @throws RuntimeException When the proxy does not answer.
 */
function rrdclean_proxy_entries($root) {
	$rrdtool_pipe = rrd_init();

	try {
		rrdtool_execute('setcnn timeout off', false, RRDTOOL_OUTPUT_NULL, $rrdtool_pipe, 'POLLER');
		$scan = rrdtool_execute('rrd-list', false, RRDTOOL_OUTPUT_STDOUT, $rrdtool_pipe, 'POLLER');
	} finally {
		rrd_close($rrdtool_pipe);
	}

	if (!is_string($scan)) {
		throw new RuntimeException('RRDproxy inventory is unavailable');
	}

	foreach (preg_split('/\r?\n/', $scan) as $file) {
		// Split from the right so commas remain part of the filename. Ignore
		// incomplete records, including the protocol's trailing blank line.
		if (preg_match('/^(.+),([0-9]+),([0-9]+)$/D', $file, $parts)) {
			yield array(str_replace($root, '', $parts[1]), (int) $parts[2], (int) $parts[3]);
		}
	}
}

/**
 * Stores one batch of files in the staging table. Used as part of Cacti's rrdcleaner
 * functionality.
 *
 * @param array $values The name, size and modification time of each file, in one flat list.
 * @param int $batch The number of the batch, for the error message.
 *
 * @return void No value is returned.
 *
 * @throws RuntimeException When the batch cannot be stored.
 */
function rrdclean_store_batch($values, $batch) {
	$rows = array_fill(0, intdiv(count($values), 3), '(?, ?, ?, 0)');

	if (!db_execute_prepared('INSERT INTO rrdclean_scan (name, size, last_mod, in_cacti)
		VALUES ' . implode(',', $rows) . '
		ON DUPLICATE KEY UPDATE size=VALUES(size), last_mod=VALUES(last_mod)', $values, false)) {
		throw new RuntimeException('Could not store inventory batch ' . $batch);
	}
}

/**
 * Replaces the list of the RRD cleaner with the result of a scan. Used as part of Cacti's
 * rrdcleaner functionality.
 *
 * The scan is collected in a temporary table, which belongs to this connection, and is
 * published in one statement. A scan that stops early leaves an empty list.
 *
 * @param iterable $entries The relative name, the size and the modification time of each file.
 *
 * @return void No value is returned.
 *
 * @throws RuntimeException When the scan cannot be completed.
 */
function rrdclean_publish_inventory($entries) {
	$lock = 'rrdclean:' . sha1((string) db_fetch_cell('SELECT DATABASE()'));

	if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?, 0)', array($lock)) !== 1) {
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

		$values  = array();
		$batch   = 1;
		$skipped = array();

		foreach ($entries as $entry) {
			list($name, $size, $mtime) = $entry;

			// Both tables store 128 characters of UTF-8. A shortened or converted name would
			// stand for another file, so leave the file out and report it.
			if (preg_match('/^.{1,128}$/usD', $name) !== 1) {
				$skipped[] = $name;

				continue;
			}

			array_push($values, $name, $size, date('Y-m-d H:i:s', $mtime));

			if (count($values) === 1200) {
				rrdclean_store_batch($values, $batch++);
				$values = array();
			}
		}

		if (cacti_sizeof($values)) {
			rrdclean_store_batch($values, $batch);
		}

		if (!db_execute('INSERT INTO data_source_purge_temp (name_cache, local_data_id, name, size, last_mod, in_cacti, data_template_id)
			SELECT name_cache, local_data_id, name, size, last_mod, in_cacti, data_template_id FROM rrdclean_scan')) {
			throw new RuntimeException('Could not publish the completed RRD inventory');
		}

		if (cacti_sizeof($skipped)) {
			cacti_log('WARNING: RRD cleaner cannot list ' . cacti_sizeof($skipped) . ' file(s) whose name is longer than 128 characters or is not valid UTF-8. The first is ' . cacti_log_safe_value($skipped[0]), false, 'RRDCLEAN');
		}
	} finally {
		db_execute('DROP TEMPORARY TABLE IF EXISTS rrdclean_scan');
		db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', array($lock));
	}
}

/**
 * Finds the queued names that a Data Source uses. Used as part of Cacti's poller maintenance
 * functionality.
 *
 * A Data Source can be added, or pointed at an existing file, after that file was queued.
 *
 * @param array $names The queued names.
 * @param string $root The RRA directory.
 *
 * @return array|null The used names as keys, or null when the query failed.
 */
function rrdclean_names_in_use($names, $root) {
	global $config;

	$root  = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', $root), '/');
	$base  = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', $config['base_path']), '/');
	$roots = array_unique(array_filter(array($root, rtrim(str_replace(DIRECTORY_SEPARATOR, '/', (string) realpath($root)), '/'))));
	$forms = array();
	$paths = array();

	/* a Data Source can name one file relative to the RRA directory, with a placeholder or in full */
	foreach ($names as $name) {
		$file = str_replace(array('<path_rra>', '<path_cacti>'), array($root, $base), $name);

		foreach ($roots as $directory) {
			if (strpos($file, $directory . '/') === 0) {
				$file = substr($file, strlen($directory) + 1);
			}
		}

		$forms[$name] = array($file, '<path_rra>/' . $file);

		foreach ($roots as $directory) {
			$forms[$name][] = $directory . '/' . $file;

			if (strpos($directory . '/', $base . '/') === 0) {
				$forms[$name][] = '<path_cacti>' . substr($directory, strlen($base)) . '/' . $file;
			}
		}

		$paths = array_merge($paths, $forms[$name]);
	}

	if (!cacti_sizeof($paths)) {
		return array();
	}

	/* the first row is always present, so a result without it means that the query failed */
	$rows = db_fetch_assoc_prepared("SELECT '' AS path UNION ALL
		SELECT data_source_path FROM data_template_data
		WHERE local_data_id > 0 AND data_source_path IN (" . implode(',', array_fill(0, count($paths), '?')) . ')', $paths);

	if (!cacti_sizeof($rows)) {
		return null;
	}

	/* the database compares without regard to case, as some file systems do */
	$used   = array_fill_keys(array_map('strtolower', array_column($rows, 'path')), true);
	$in_use = array();

	foreach ($forms as $name => $paths) {
		foreach ($paths as $path) {
			if (isset($used[strtolower($path)])) {
				$in_use[$name] = true;
			}
		}
	}

	return $in_use;
}

/**
 * Checks a path and its parents for symbolic links. A path that does not exist yet can still
 * have a linked parent. Used as part of Cacti's poller maintenance functionality.
 *
 * @param string $path The path to check.
 * @param string $root The directory where the check stops.
 *
 * @return bool True when the path, the root or a directory between them is a link.
 */
function rrdclean_path_has_link($path, $root) {
	while (true) {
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

/**
 * Checks that a file is still one that the scan would list. Used as part of Cacti's poller
 * maintenance functionality.
 *
 * @param string $source The file.
 * @param string $root The resolved RRA directory.
 * @param string $archive The archive directory.
 *
 * @return bool True for a regular file below the RRA directory and outside the archive.
 */
function rrdclean_source_is_file($source, $root, $archive) {
	clearstatcache(true);

	return is_file($source) && !rrdclean_path_has_link($source, $root) && cacti_path_is_within($source, $root) &&
		(!cacti_path_is_within($archive, $root) || !cacti_path_is_within($source, $archive));
}

/**
 * Deletes or archives one queued file while it is still a file that the scan would list. Used
 * as part of Cacti's poller maintenance functionality.
 *
 * @param string $source The expanded file name.
 * @param string $root The RRA directory.
 * @param string $archive The archive directory.
 * @param int $action The queued action, 1 to delete and 3 to archive.
 *
 * @return bool True when the file was deleted or archived.
 */
function rrdclean_apply_local_action($source, $root, $archive, $action) {
	$root   = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', $root), '/');
	$source = str_replace(DIRECTORY_SEPARATOR, '/', $source);

	if (!in_array($action, array(1, 3), true) || strtolower(substr($source, -4)) !== '.rrd' ||
		strpos($source, "\0") !== false || !rrdclean_path_within_rra($source, $root)) {
		return false;
	}

	/* the configured RRA directory can be a link. Resolve it once, as the scan does, so that
	   only the parts below it are checked for links. */
	$relative = substr($source, strlen($root) + 1);
	$root     = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', realpath($root)), '/');
	$source   = $root . '/' . $relative;

	if (!rrdclean_source_is_file($source, $root, $archive)) {
		return false;
	}

	if ($action === 1) {
		return unlink($source);
	}

	/* the configured archive directory is created and resolved once as well */
	if (!rrdclean_create_path($archive)) {
		return false;
	}

	$archive = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', (string) realpath($archive)), '/');
	$target  = $archive . '/' . $relative;

	if (rrdclean_path_has_link($target, $archive) || is_dir($target) || !rrdclean_create_path(dirname($target))) {
		return false;
	}

	/* check again after the directories were created */
	if (!rrdclean_source_is_file($source, $root, $archive) || rrdclean_path_has_link($target, $archive) ||
		!cacti_path_is_within(dirname($target), $archive)) {
		return false;
	}

	return rename($source, $target);
}

/**
 * rrdclean_path_within_rra - checks that a file queued for removal or archiving
 *   sits below the RRA directory
 *
 * Only containment is checked. A file name with a space or a quote is still
 * accepted, because the cleaner must be able to remove such files.
 *
 * @param string $real_file The expanded file name
 * @param string $rra_path  The RRA directory
 *
 * @return bool True when the file's directory resolves inside the RRA directory
 */
function rrdclean_path_within_rra($real_file, $rra_path) {
	$base   = rtrim(str_replace('\\', '/', $rra_path), '/');
	$target = str_replace('\\', '/', $real_file);

	if ($base === '' || strncmp($target, $base . '/', strlen($base) + 1) !== 0) {
		return false;
	}

	foreach (explode('/', substr($target, strlen($base) + 1)) as $segment) {
		if ($segment === '' || $segment === '.' || $segment === '..') {
			return false;
		}
	}

	return cacti_path_is_within(dirname($real_file), $rra_path);
}

/**
 * Handles the rrdclean create path. Used as part of Cacti's poller maintenance functionality.
 *
 * @param string $path The path.
 *
 * @return bool True on success, false otherwise.
 */
function rrdclean_create_path($path) {
	global $config;

	if (!is_dir($path)) {
		if (mkdir($path, 0775, true)) {
			if ($config['cacti_server_os'] != 'win32') {
				$owner_id      = fileowner($config['rra_path']);
				$group_id      = filegroup($config['rra_path']);

				// NOTE: chown/chgrp fails for non-root users, checking their
				// result is therefore irrelevant
				@chown($path, $owner_id);
				@chgrp($path, $group_id);
			}
		} else {
			cacti_log("ERROR: RRDfile Maintenance unable to create directory '" . $path . "'", false, 'MAINT');
		}
	}

	// if path existed, we can return true
	return is_dir($path) && is_writable($path);
}
