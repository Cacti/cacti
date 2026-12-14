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

/**
 * @param array<int,array<int,mixed>> $rows    Values in the order of the columns
 * @param string                      $columns Column names. The first one is the unique name.
 */
function rrdclean_store_batch(array $rows, string $columns, int $batch) : void {
	$fields = explode(', ', $columns);
	$row    = '(' . implode(', ', array_fill(0, count($fields), '?')) . ')';
	$update = implode(', ', array_map(static fn (string $field) : string => "$field = VALUES($field)", array_slice($fields, 1)));

	if (!db_execute_prepared("INSERT INTO rrdclean_scan ($columns)
		VALUES " . implode(', ', array_fill(0, count($rows), $row)) . "
		ON DUPLICATE KEY UPDATE $update", array_merge(...$rows), false)) {
		throw new RuntimeException('Could not store inventory batch ' . $batch);
	}
}

/**
 * Publish the inventory in one transaction. The scan is collected in a temporary table, which
 * belongs to this connection, so a scan that stops early leaves the list and the queue as they were.
 * The Data Sources are read last, so a file that appears with its Data Source during the scan is known.
 *
 * @param iterable<int,array{string,int,int}> $entries
 * @param string                              $root    Configured RRA directory
 */
function rrdclean_publish_inventory(iterable $entries, string $root) : void {
	// MySQL limits a lock name to 64 characters
	$lock = 'rrdclean:' . substr(hash('sha256', (string) db_fetch_cell('SELECT DATABASE()')), 0, 40);

	if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
		throw new RuntimeException('Another RRD scan is in progress or the database is unavailable');
	}

	// A persistent connection outlives a fatal error, and "finally" does not run after one
	$held = true;
	register_shutdown_function(static function () use (&$held, $lock) : void {
		if ($held) {
			db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
		}
	});

	try {
		if (!db_execute('DROP TEMPORARY TABLE IF EXISTS rrdclean_scan') ||
			!db_execute('CREATE TEMPORARY TABLE rrdclean_scan LIKE data_source_purge_temp')) {
			throw new RuntimeException('Could not initialize the RRD inventory');
		}

		$rows    = [];
		$batch   = 1;
		$skipped = [];

		foreach ($entries as [$name, $size, $mtime]) {
			// Both tables store 128 characters of UTF-8. A shortened or converted name would
			// stand for another file, so leave the file out and report it.
			if (!rrdclean_name_fits($name)) {
				$skipped[] = $name;

				continue;
			}
			$rows[] = [$name, $size, date('Y-m-d H:i:s', $mtime)];

			if (count($rows) === 400) {
				rrdclean_store_batch($rows, 'name, size, last_mod', $batch++);
				$rows = [];
			}
		}

		if ($rows) {
			rrdclean_store_batch($rows, 'name, size, last_mod', $batch);
		}
		rrdclean_store_data_sources($root);
		rrdclean_replace_list();

		if ($skipped) {
			cacti_log('WARNING: RRD cleaner cannot list ' . count($skipped) . ' file(s) whose name is longer than 128 characters or is not valid UTF-8. The first is ' .
				json_encode($skipped[0], JSON_INVALID_UTF8_SUBSTITUTE), false, 'RRDCLEAN');
		}
	} finally {
		db_execute('DROP TEMPORARY TABLE IF EXISTS rrdclean_scan');
		db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
		$held = false;
	}
}

function rrdclean_name_fits(string $name) : bool {
	return preg_match('/^.{1,128}$/usD', $name) === 1;
}

/**
 * Mark the files that a Data Source uses, whatever spelling its path has.
 */
function rrdclean_store_data_sources(string $root) : void {
	$last = 0;

	do {
		// The first row is always present, so a result without it means that the query failed
		$sources = db_fetch_assoc_prepared("SELECT 0 AS id, 0 AS local_data_id, 0 AS data_template_id, '' AS name_cache, '' AS data_source_path
			UNION ALL
			(SELECT id, local_data_id, data_template_id, name_cache, data_source_path
			FROM data_template_data
			WHERE id > ? AND local_data_id > 0
			ORDER BY id
			LIMIT 5000)", [$last]);

		if (!is_array($sources) || !$sources) {
			throw new RuntimeException('Could not read the Data Sources');
		}
		$rows = [];

		foreach ($sources as $source) {
			$last = max($last, (int) $source['id']);

			foreach (data_source_path_rra_names((string) $source['data_source_path'], $root, CACTI_PATH_BASE) as $name) {
				if (rrdclean_name_fits($name)) {
					$rows[] = [$name, $source['local_data_id'], $source['data_template_id'], $source['name_cache'], 1];
				}
			}
		}

		foreach (array_chunk($rows, 400) as $batch => $chunk) {
			rrdclean_store_batch($chunk, 'name, local_data_id, data_template_id, name_cache, in_cacti', $batch + 1);
		}
	} while (count($sources) > 5000);
}

/**
 * Replace the list and empty the queue together, or keep both. The queue is emptied because the new
 * list offers its files again.
 */
function rrdclean_replace_list() : void {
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
 * data_source_path has no index, so one query reads the whole table. It selects
 * every path that ends like a queued file name, also when slashes or blanks follow.
 * The paths are compared here.
 *
 * @param array<int,string> $names Queued names
 * @param string            $root  Configured RRA directory
 *
 * @return array<int|string,bool>|null The used names as keys, or null when the query failed
 */
function rrdclean_names_in_use(array $names, string $root) : ?array {
	if (!$names) {
		return [];
	}
	$files = [];

	foreach ($names as $name) {
		$files[] = substr($name, (int) strrpos('/' . str_replace('\\', '/', $name), '/'));
	}

	// A part of each file name that has the same length for all of them, for one comparison in the query
	$length = min(array_map('mb_strlen', $files));
	$ends   = array_map(static fn (string $file) : string => mb_substr($file, -$length), $files);

	// The first row is always present, so a result without it means that the query failed
	$rows = db_fetch_assoc_prepared("SELECT '' AS path UNION ALL
		SELECT data_source_path FROM data_template_data
		WHERE local_data_id > 0 AND SUBSTR(RTRIM(REPLACE(data_source_path, '/', ' ')), ?) IN (" . implode(', ', array_fill(0, count($ends), '?')) . ')', array_merge([-$length], $ends));

	if (!is_array($rows) || !$rows) {
		return null;
	}
	$used = [];

	foreach ($rows as $row) {
		foreach (data_source_path_rra_names((string) $row['path'], $root, CACTI_PATH_BASE) as $path) {
			$used[mb_strtolower($path)] = true;
		}
	}
	$in_use = [];

	// Some file systems ignore case, so a name that differs only in case counts as used
	foreach ($names as $name) {
		foreach (data_source_path_rra_names($name, $root, CACTI_PATH_BASE) as $path) {
			if (isset($used[mb_strtolower($path)])) {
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
	$resolved = rrdclean_create_path($archive) ? realpath($archive) : false;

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

	return rrdclean_archive_file($source, $target, $archive);
}

/**
 * Move a file into the archive. A file that is already there is kept, and the new one gets a number.
 * A copy between file systems gets its final name only when it is complete.
 */
function rrdclean_archive_file(string $source, string $target, string $archive) : bool {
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
		cacti_log('NOTE: RRDfile Maintenance kept the archived file ' . json_encode(basename($target), JSON_INVALID_UTF8_SUBSTITUTE) . ' and stored the new one as ' . json_encode(basename($final), JSON_INVALID_UTF8_SUBSTITUTE), true, 'MAINT');
	}

	return true;
}

/**
 * Remove the copies that a stopped run left in the archive.
 *
 * @param int $before Remove copies whose last change is older than this time
 */
function rrdclean_remove_old_copies(string $archive, int $before) : void {
	if (!is_dir($archive)) {
		return;
	}
	$handle = @opendir($archive);

	if ($handle === false) {
		cacti_log('WARNING: RRDfile Maintenance cannot list the archive directory ' . json_encode($archive, JSON_INVALID_UTF8_SUBSTITUTE), true, 'MAINT');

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
 * Copy a file and check the result. The copy fails when the source changed while it was read.
 *
 * @param array<int|string,int> $before The result of stat() for the source
 */
function rrdclean_copy_file(string $source, string $copy, array $before) : bool {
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
