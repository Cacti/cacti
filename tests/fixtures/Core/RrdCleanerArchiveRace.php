<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Test\RrdCleanerArchiveRace;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

/*
 * Archives one file while the functions below do, at one step, what another
 * run or the file system could do.
 */
$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

function cacti_log(string $message, mixed ...$details) : void {
	$GLOBALS['logs'][] = $message;
}

function cacti_log_safe_value(string $value) : string {
	return $value;
}

function stat(string $path) : array|false {
	$stat = @\stat($path);

	// Another device number makes the archive a different file system
	if ($stat !== false && is_dir($path) && in_array($GLOBALS['case'], ['copied', 'stuck', 'full', 'unsynced', 'refused', 'vanished', 'emptied'], true)) {
		$stat['dev']++;
	}

	return $stat;
}

function rrdclean_create_path(string $path) : bool {
	if ($GLOBALS['case'] === 'folder' && basename($path) === 'sub') {
		mkdir(dirname($path) . '/other', 0700);
		symlink(dirname($path) . '/other', $path);
	}

	return is_dir($path);
}

function copy(string $from, string $to) : bool {
	return \copy($from, $to) && $GLOBALS['case'] !== 'full';
}

function touch(string $path, int $time) : bool {
	if ($GLOBALS['case'] === 'vanished') {
		\unlink($path);
	}

	return \touch($path, $time);
}

function opendir(string $path) : mixed {
	return $GLOBALS['case'] === 'unlisted' ? false : \opendir($path);
}

function fsync(mixed $handle) : bool {
	return $GLOBALS['case'] !== 'unsynced';
}

function fopen(string $path, string $mode) : mixed {
	if ($GLOBALS['case'] === 'name' && !file_exists($path) && basename($path) === 'item.rrd') {
		file_put_contents($path, 'other');
	}

	return \fopen($path, $mode);
}

function rename(string $from, string $to) : bool {
	if ($GLOBALS['case'] === 'emptied') {
		file_put_contents($from, '');
	}

	if ($GLOBALS['case'] === 'taken') {
		\unlink($from);
	}

	return $GLOBALS['case'] !== 'refused' && @\rename($from, $to);
}

function unlink(string $path) : bool {
	if ($path === $GLOBALS['source'] && $GLOBALS['case'] === 'stuck') {
		return false;
	}

	if ($path === $GLOBALS['source'] && $GLOBALS['case'] === 'copied') {
		\unlink($path);
	}

	return @\unlink($path);
}

function time() : int {
	return \time() + $GLOBALS['later'];
}

function read_config_option(string $name, bool $force = false) : string {
	return $name === 'storage_location' ? $GLOBALS['storage'] : $GLOBALS['archive'];
}

function db_fetch_cell(string $sql) : string {
	return $GLOBALS['queued'];
}

function db_fetch_assoc(string $sql) : array {
	return [['id' => 1, 'name' => 'item.rrd', 'local_data_id' => 0, 'action' => '1']];
}

function cacti_sizeof(array $rows) : int {
	return count($rows);
}

function set_config_option(string $name, mixed $value) : void {
}

// The Data Sources cannot be read, so the worker stops
function remove_files(array $rows) : bool {
	if (++$GLOBALS['batches'] > 1) {
		throw new \RuntimeException('The purge loop did not end');
	}

	return false;
}

function maint_debug(string $message) : void {
}

\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_path_is_within', __NAMESPACE__);

foreach (['rrdclean_archive_path', 'rrdclean_path_within_rra', 'rrdclean_path_has_link', 'rrdclean_source_is_file', 'rrdclean_apply_local_action', 'rrdclean_archive_file', 'rrdclean_copy_file', 'rrdclean_remove_old_copies'] as $function) {
	\cacti_fixture_source_function($root . '/lib/rrdcleaner.php', $function, __NAMESPACE__);
}
\cacti_fixture_source_function($root . '/poller_maintenance.php', 'rrdfile_purge', __NAMESPACE__);
$result = [];

foreach (['taken', 'copied', 'stuck', 'name', 'link', 'folder', 'gone', 'full', 'unsynced', 'refused', 'vanished', 'emptied'] as $case) {
	$directory         = realpath(sys_get_temp_dir()) . '/cacti-archive-' . bin2hex(random_bytes(8));
	$GLOBALS['case']   = $case;
	$name              = $case === 'folder' ? 'sub/item.rrd' : 'item.rrd';
	$GLOBALS['source'] = $directory . '/rra/' . $name;
	$archive           = $directory . '/archive';
	mkdir($archive, 0700, true);
	mkdir(dirname($GLOBALS['source']), 0700, true);
	file_put_contents($GLOBALS['source'], 'sample');

	if ($case === 'link') {
		symlink($directory . '/absent', $archive . '/item.rrd');
	}
	if ($case === 'gone') {
		\unlink($GLOBALS['source']);
	}

	// These are refused earlier when they are there from the start, so start one step later
	$moved = in_array($case, ['link', 'gone'], true) ? rrdclean_archive_file($GLOBALS['source'], $archive . '/' . $name, $archive) :
		rrdclean_apply_local_action($GLOBALS['source'], $directory . '/rra', $archive, 3);
	clearstatcache();
	$result[$case] = ['moved' => $moved, 'source' => is_file($GLOBALS['source']), 'archive' => []];

	foreach (array_diff(scandir($archive), ['.', '..']) as $name) {
		$file                             = $archive . '/' . $name;
		$result[$case]['archive'][$name]  = is_link($file) ? 'link' : (is_dir($file) ? array_values(array_diff(scandir($file), ['.', '..'])) : file_get_contents($file));
		is_dir($file) && !is_link($file) ? rmdir($file) : \unlink($file);
	}

	if ($result[$case]['source']) {
		\unlink($GLOBALS['source']);
	}
	rmdir($archive);

	if ($case === 'folder') {
		rmdir($directory . '/rra/sub');
	}
	rmdir($directory . '/rra');
	rmdir($directory);
}

// A run with nothing to do also removes old copies, but not those of the last day or those of an RRDtool proxy
$GLOBALS['archive'] = realpath(sys_get_temp_dir()) . '/cacti-archive-' . bin2hex(random_bytes(8));
$config             = ['rra_path' => $GLOBALS['archive'], 'base_path' => $GLOBALS['archive']];
$copy               = $GLOBALS['archive'] . '/.rrdclean-0123456789abcdef.tmp';
define('CACTI_PATH_RRA', $GLOBALS['archive']);
define('CACTI_PATH_BASE', $GLOBALS['archive']);
mkdir($GLOBALS['archive'], 0700);
file_put_contents($copy, 'sample');
\touch($copy, 1700000000);

$GLOBALS['queued'] = '0';

foreach (['recent' => [86000, ''], 'proxy' => [90000, '1'], 'old' => [90000, '']] as $case => [$GLOBALS['later'], $GLOBALS['storage']]) {
	rrdfile_purge(false);
	clearstatcache();
	$result['copy'][$case] = is_file($copy);
}

if (is_file($copy)) {
	\unlink($copy);
}
rmdir($GLOBALS['archive']);

// Only an archive directory that exists and cannot be listed is reported
$GLOBALS['case'] = 'unlisted';
$GLOBALS['logs'] = [];
rrdclean_remove_old_copies(__DIR__, 0);
rrdclean_remove_old_copies(__DIR__ . '/absent', 0);
$result['unlisted'] = $GLOBALS['logs'];

$GLOBALS['queued']  = '1';
$GLOBALS['batches'] = $GLOBALS['purged'] = $GLOBALS['archived'] = $GLOBALS['poller_start'] = 0;
rrdfile_purge(false);
$result['batches'] = $GLOBALS['batches'];
print json_encode($result, JSON_THROW_ON_ERROR) . "\n";
