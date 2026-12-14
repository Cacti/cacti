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
 * Stores one batch of rows in the staging table. Used as part of Cacti's rrdcleaner
 * functionality.
 *
 * @param array $rows The values of each row, in the order of the columns.
 * @param string $columns The column names. The first one is the unique name.
 * @param int $batch The number of the batch.
 *
 * @return void No value is returned.
 *
 * @throws RuntimeException When the batch cannot be stored.
 */
function rrdclean_store_batch($rows, $columns, $batch) {
	$fields = explode(', ', $columns);
	$row    = '(' . implode(', ', array_fill(0, count($fields), '?')) . ')';
	$update = implode(', ', array_map(static function ($field) {
		return "$field = VALUES($field)";
	}, array_slice($fields, 1)));

	if (!db_execute_prepared("INSERT INTO rrdclean_scan ($columns)
		VALUES " . implode(', ', array_fill(0, count($rows), $row)) . "
		ON DUPLICATE KEY UPDATE $update", call_user_func_array('array_merge', $rows), false)) {
		throw new RuntimeException('Could not store inventory batch ' . $batch);
	}
}

/**
 * Replaces the list of the RRD cleaner with the result of a scan. Used as part of Cacti's
 * rrdcleaner functionality.
 *
 * The scan is collected in a temporary table, which belongs to this connection, so a scan that
 * stops early leaves the list and the queue as they were. The Data Sources are read last, so a
 * file that appears with its Data Source during the scan is known.
 *
 * @param iterable $entries The name, the size and the modification time of each file.
 * @param string $root The RRA directory.
 *
 * @return void No value is returned.
 *
 * @throws RuntimeException When the scan cannot be completed.
 */
function rrdclean_publish_inventory($entries, $root) {
	// MySQL limits a lock name to 64 characters
	$lock = 'rrdclean:' . substr(hash('sha256', (string) db_fetch_cell('SELECT DATABASE()')), 0, 40);

	if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?, 0)', array($lock)) !== 1) {
		throw new RuntimeException('Another RRD scan is in progress or the database is unavailable');
	}

	// A persistent connection outlives a fatal error, and "finally" does not run after one
	$held = true;
	register_shutdown_function(static function () use (&$held, $lock) {
		if ($held) {
			db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', array($lock));
		}
	});

	try {
		if (!db_execute('DROP TEMPORARY TABLE IF EXISTS rrdclean_scan') ||
			!db_execute('CREATE TEMPORARY TABLE rrdclean_scan LIKE data_source_purge_temp')) {
			throw new RuntimeException('Could not initialize the RRD inventory');
		}

		$rows    = array();
		$batch   = 1;
		$skipped = array();

		foreach ($entries as $entry) {
			list($name, $size, $mtime) = $entry;

			// Both tables store 128 characters of UTF-8. A shortened or converted name would
			// stand for another file, so leave the file out and report it.
			if (!rrdclean_name_fits($name)) {
				$skipped[] = $name;

				continue;
			}
			$rows[] = array($name, $size, date('Y-m-d H:i:s', $mtime));

			if (count($rows) === 400) {
				rrdclean_store_batch($rows, 'name, size, last_mod', $batch++);
				$rows = array();
			}
		}

		if ($rows) {
			rrdclean_store_batch($rows, 'name, size, last_mod', $batch);
		}
		rrdclean_store_data_sources($root);
		rrdclean_replace_list();

		if ($skipped) {
			cacti_log('WARNING: RRD cleaner cannot list ' . count($skipped) . ' file(s) whose name is longer than 128 characters or is not valid UTF-8. The first is ' .
				cacti_log_safe_value($skipped[0]), false, 'RRDCLEAN');
		}
	} finally {
		db_execute('DROP TEMPORARY TABLE IF EXISTS rrdclean_scan');
		db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', array($lock));
		$held = false;
	}
}

/**
 * Checks that both tables can store a name unchanged. Used as part of Cacti's rrdcleaner functionality.
 *
 * @param string $name The name.
 *
 * @return bool True for at most 128 characters of valid UTF-8.
 */
function rrdclean_name_fits($name) {
	return preg_match('/^.{1,128}$/usD', $name) === 1;
}

/**
 * Marks the files that a Data Source uses, whatever spelling its path has. Used as part of
 * Cacti's rrdcleaner functionality.
 *
 * @param string $root The RRA directory.
 *
 * @return void No value is returned.
 *
 * @throws RuntimeException When the Data Sources cannot be read.
 */
function rrdclean_store_data_sources($root) {
	global $config;

	$last = 0;

	do {
		// The first row is always present, so a result without it means that the query failed
		$sources = db_fetch_assoc_prepared("SELECT 0 AS id, 0 AS local_data_id, 0 AS data_template_id, '' AS name_cache, '' AS data_source_path
			UNION ALL
			(SELECT id, local_data_id, data_template_id, name_cache, data_source_path
			FROM data_template_data
			WHERE id > ? AND local_data_id > 0
			ORDER BY id
			LIMIT 5000)", array($last));

		if (!is_array($sources) || !$sources) {
			throw new RuntimeException('Could not read the Data Sources');
		}
		$rows = array();

		foreach ($sources as $source) {
			$last = max($last, (int) $source['id']);

			foreach (data_source_path_rra_names((string) $source['data_source_path'], $root, $config['base_path']) as $name) {
				if (rrdclean_name_fits($name)) {
					$rows[] = array($name, $source['local_data_id'], $source['data_template_id'], $source['name_cache'], 1);
				}
			}
		}

		foreach (array_chunk($rows, 400) as $batch => $chunk) {
			rrdclean_store_batch($chunk, 'name, local_data_id, data_template_id, name_cache, in_cacti', $batch + 1);
		}
	} while (count($sources) > 5000);
}

/**
 * Replaces the list and empties the queue together, or keeps both. The queue is emptied because
 * the new list offers its files again. Used as part of Cacti's rrdcleaner functionality.
 *
 * @return void No value is returned.
 *
 * @throws RuntimeException When the list cannot be replaced.
 */
function rrdclean_replace_list() {
	$started = db_begin_transaction();

	if ($started && db_execute('DELETE FROM data_source_purge_action') && db_execute('DELETE FROM data_source_purge_temp') &&
		db_execute('INSERT INTO data_source_purge_temp (name_cache, local_data_id, name, size, last_mod, in_cacti, data_template_id)
			SELECT name_cache, local_data_id, name, size, last_mod, in_cacti, data_template_id FROM rrdclean_scan') &&
		db_commit_transaction()) {
		return;
	}

	if ($started) {
		db_rollback_transaction();
	}

	throw new RuntimeException('Could not publish the completed RRD inventory');
}

/**
 * Finds the queued names that a Data Source uses. Used as part of Cacti's poller maintenance
 * functionality.
 *
 * A Data Source can be added, or pointed at an existing file, after that file was queued.
 * data_source_path has no index, so one query reads the whole table. It selects every path that
 * ends like a queued file name, also when slashes or blanks follow. The paths are compared here.
 *
 * @param array $names The queued names.
 * @param string $root The RRA directory.
 *
 * @return array|null The used names as keys, or null when the query failed.
 */
function rrdclean_names_in_use($names, $root) {
	global $config;

	if (!$names) {
		return array();
	}
	$files = array();

	foreach ($names as $name) {
		$files[] = substr($name, (int) strrpos('/' . str_replace('\\', '/', $name), '/'));
	}

	// A part of each file name that has the same length for all of them, for one comparison in the query
	$length = min(array_map('mb_strlen', $files));
	$ends   = array_map(static function ($file) use ($length) {
		return mb_substr($file, -$length);
	}, $files);

	// The first row is always present, so a result without it means that the query failed
	$rows = db_fetch_assoc_prepared("SELECT '' AS path UNION ALL
		SELECT data_source_path FROM data_template_data
		WHERE local_data_id > 0 AND SUBSTR(RTRIM(REPLACE(data_source_path, '/', ' ')), ?) IN (" . implode(', ', array_fill(0, count($ends), '?')) . ')', array_merge(array(-$length), $ends));

	if (!is_array($rows) || !$rows) {
		return null;
	}
	$used = array();

	foreach ($rows as $row) {
		foreach (data_source_path_rra_names((string) $row['path'], $root, $config['base_path']) as $path) {
			$used[mb_strtolower($path)] = true;
		}
	}
	$in_use = array();

	// Some file systems ignore case, so a name that differs only in case counts as used
	foreach ($names as $name) {
		foreach (data_source_path_rra_names($name, $root, $config['base_path']) as $path) {
			if (isset($used[mb_strtolower($path)])) {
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
	$resolved = rrdclean_create_path($archive) ? realpath($archive) : false;

	if ($resolved === false) {
		return false;
	}

	$archive = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', $resolved), '/');
	$target  = $archive . '/' . $relative;

	if (rrdclean_path_has_link($target, $archive) || is_dir($target) || !rrdclean_create_path(dirname($target))) {
		return false;
	}

	/* check again after the directories were created */
	if (!rrdclean_source_is_file($source, $root, $archive) || rrdclean_path_has_link($target, $archive) ||
		!cacti_path_is_within(dirname($target), $archive)) {
		return false;
	}

	return rrdclean_archive_file($source, $target, $archive);
}

/**
 * Moves a file into the archive. Used as part of Cacti's poller maintenance functionality.
 *
 * A file that is already there is kept, and the new one gets a number. A copy between file
 * systems gets its final name only when it is complete.
 *
 * @param string $source The file.
 * @param string $target The preferred name in the archive.
 * @param string $archive The archive directory.
 *
 * @return bool True on success, false otherwise.
 */
function rrdclean_archive_file($source, $target, $archive) {
	$before = stat($source);
	$parent = stat(dirname($target));

	if ($before === false || $parent === false) {
		return false;
	}
	$ready = $source;

	if ($before['dev'] !== $parent['dev']) {
		$ready = $archive . '/.rrdclean-' . bin2hex(random_bytes(8)) . '.tmp';

		if (!rrdclean_copy_file($source, $ready, $before)) {
			if (is_file($ready)) {
				unlink($ready);
			}

			return false;
		}
	}

	// Creating the final name first makes sure that no other file has it. PHP would follow a link.
	$final  = $target;
	$number = 0;
	$made   = false;

	while (is_link($final) || (($made = @fopen($final, 'x')) === false && file_exists($final))) {
		$number++;
		$final = substr($target, 0, -4) . '.' . $number . substr($target, -4);
	}

	if ($made !== false) {
		fclose($made);
	}

	$moved = $made !== false && rename($ready, $final);
	clearstatcache();

	// Remove the original only when the archive has all of its data. Keep one file when it cannot be removed.
	if ($moved && $ready !== $source && (filesize($final) !== $before['size'] || !unlink($source))) {
		$moved = false;
	}

	if (!$moved) {
		// No other run writes to a name that this run created, so an empty file is only the reserved name.
		// A copy with data stays when another run took the source.
		if ($made !== false && is_file($final) && (filesize($final) === 0 || is_file($source))) {
			unlink($final);
		}

		if ($ready !== $source && is_file($ready)) {
			unlink($ready);
		}

		return false;
	}

	if ($final !== $target) {
		cacti_log('NOTE: RRDfile Maintenance kept the archived file ' . cacti_log_safe_value(basename($target)) . ' and stored the new one as ' . cacti_log_safe_value(basename($final)), true, 'MAINT');
	}

	return true;
}

/**
 * Removes the copies that a stopped run left in the archive. Used as part of Cacti's poller
 * maintenance functionality.
 *
 * @param string $archive The archive directory.
 * @param int $before Copies whose last change is older than this time are removed.
 *
 * @return void No value is returned.
 */
function rrdclean_remove_old_copies($archive, $before) {
	if (!is_dir($archive)) {
		return;
	}
	$handle = @opendir($archive);

	if ($handle === false) {
		cacti_log('WARNING: RRDfile Maintenance cannot list the archive directory ' . cacti_log_safe_value($archive), true, 'MAINT');

		return;
	}

	while (($entry = readdir($handle)) !== false) {
		$file = $archive . '/' . $entry;

		// The change time also covers a copy that already has the modification time of its source
		if (preg_match('/^\.rrdclean-[0-9a-f]{16}\.tmp$/D', $entry) === 1 && !is_link($file) && is_file($file) && filectime($file) < $before) {
			@unlink($file);
		}
	}
	closedir($handle);
}

/**
 * Copies a file and checks the result. The copy fails when the source changed while it was read.
 * Used as part of Cacti's poller maintenance functionality.
 *
 * @param string $source The file.
 * @param string $copy The name of the copy.
 * @param array $before The result of stat() for the source.
 *
 * @return bool True on success, false otherwise.
 */
function rrdclean_copy_file($source, $copy, $before) {
	if (!copy($source, $copy)) {
		return false;
	}
	$handle = fopen($copy, 'r+');

	// A full disk can become visible only when the data is written out
	if ($handle === false || !fsync($handle) || !fclose($handle)) {
		return false;
	}

	// A move keeps these, so the copy gets them where the system allows it.
	// touch() creates a file that is gone, so the size is checked after it.
	touch($copy, $before['mtime']);
	@chmod($copy, $before['mode'] & 07777);
	@chown($copy, $before['uid']);
	@chgrp($copy, $before['gid']);

	clearstatcache();
	$after = stat($source);

	if ($after === false || $after['mtime'] !== $before['mtime'] || $after['size'] !== $before['size'] || filesize($copy) !== $before['size']) {
		return false;
	}

	return true;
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
