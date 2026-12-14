<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

/*
 * Runs the scan of the RRD cleaner page on a temporary RRA directory. The
 * database functions below keep the rows that the scan stores and publishes,
 * and can fail at one step.
 */
$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';

function read_config_option(string $name, bool $force = false) : mixed {
	return $GLOBALS['settings'][$name] ?? '';
}

function cacti_log(string $message, mixed ...$details) : void {
	$GLOBALS['logs'][] = $message;
}

function failing(string $step) : bool {
	return $GLOBALS['fail'] === $step;
}

function db_fetch_cell(string $sql) : string {
	return 'cacti';
}

function db_fetch_cell_prepared(string $sql, array $params = []) : int {
	return str_contains($sql, 'GET_LOCK') && failing('lock') ? 0 : 1;
}

function db_execute(string $sql) : bool {
	$sql = trim($sql);

	if (str_starts_with($sql, 'DELETE FROM data_source_purge_temp')) {
		$GLOBALS['published'] = [];

		return !failing('clear');
	}

	if (str_starts_with($sql, 'CREATE TEMPORARY TABLE')) {
		$GLOBALS['staged'] = [];

		return !failing('stage');
	}

	if (str_starts_with($sql, 'INSERT INTO data_source_purge_temp')) {
		if (failing('publish')) {
			return false;
		}
		$GLOBALS['published'] = $GLOBALS['staged'];
	}

	return true;
}

function db_execute_prepared(string $sql, array $params = [], bool $log = true) : bool {
	if (failing('batch')) {
		return false;
	}

	foreach (array_chunk($params, 3) as [$name]) {
		$GLOBALS['staged'][] = $name;
	}

	return true;
}

function rrd_init() : string {
	return 'pipe';
}

function rrd_close(mixed $pipe) : void {
}

function rrdtool_execute(string $command, mixed ...$arguments) : string|bool {
	return $command === 'rrd-list' && !failing('proxy') ? $GLOBALS['listing'] : false;
}

$config = ['base_path' => '/cacti'];

foreach (['cacti_sizeof', 'cacti_log_safe_value'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}
require $root . '/lib/rrdcleaner.php';

foreach (['rrdclean_fill_table', 'get_files'] as $function) {
	cacti_fixture_source_function($root . '/rrdcleaner.php', $function, '');
}

function scan(string $fail = '') : array {
	$GLOBALS['fail']      = $fail;
	$GLOBALS['logs']      = [];
	$GLOBALS['published'] = ['stale.rrd'];
	http_response_code(200);
	rrdclean_fill_table();
	sort($GLOBALS['published']);

	return ['listed' => $GLOBALS['published'], 'status' => http_response_code(), 'logs' => $GLOBALS['logs']];
}

$directory = realpath(sys_get_temp_dir()) . '/cacti-scan-' . bin2hex(random_bytes(8));
$rra       = $directory . '/rra';

foreach (['/rra/sub/archive', '/rra/archive', '/rra/folder.rrd', '/outside'] as $path) {
	mkdir($directory . $path, 0700, true);
}
$files = ['rra/plain.rrd', "rra/host's file.rrd", 'rra/sub/archive/valid.rrd', 'rra/archive/saved.rrd', 'rra/notes.txt', 'rra/nosuffixrrd',
	'rra/' . str_repeat('n', 125) . '.rrd', 'outside/other.rrd'];

try {
	foreach ($files as $file) {
		file_put_contents($directory . '/' . $file, 'fixture');
	}
	symlink($directory . '/outside', $rra . '/linked');
	symlink($directory . '/outside/other.rrd', $rra . '/linked.rrd');

	$GLOBALS['rra_path'] = $rra . '/';
	$GLOBALS['settings'] = ['rrd_archive' => ''];
	$result              = ['local' => scan()];

	foreach (['lock', 'clear', 'stage', 'batch', 'publish'] as $step) {
		$result['failures'][$step] = scan($step);
	}
	$GLOBALS['rra_path']        = $directory . '/absent/';
	$result['failures']['root'] = scan();

	$GLOBALS['rra_path']      = $rra . '/';
	$GLOBALS['settings']      = ['rrd_archive' => $rra];
	$result['archive-is-rra'] = scan()['listed'];

	// Subdirectories that this user cannot read, or can read but not search.
	$restricted = $directory . '/restricted';

	foreach (['closed', 'unsearchable', 'open'] as $name) {
		mkdir($restricted . '/' . $name, 0700, true);
		file_put_contents($restricted . '/' . $name . '/item.rrd', 'fixture');
	}
	chmod($restricted . '/closed', 0000);
	chmod($restricted . '/unsearchable', 0400);
	clearstatcache();
	$result['reads-everything'] = is_readable($restricted . '/closed');
	$GLOBALS['rra_path']        = $restricted . '/';
	$GLOBALS['settings']        = ['rrd_archive' => ''];
	$result['restricted']       = scan();
	chmod($restricted, 0000);
	$result['restricted-root'] = scan();

	foreach (['', '/closed', '/unsearchable'] as $name) {
		chmod($restricted . $name, 0700);
	}

	// The first file that the scan reports is the signal to change what it has not read yet.
	$changing = $directory . '/changing';

	foreach (['a', 'b', 'c', 'd'] as $name) {
		mkdir($changing . '/' . $name, 0700, true);
		file_put_contents($changing . '/' . $name . '/item.rrd', 'fixture');
		file_put_contents($changing . '/' . $name . '/other.rrd', 'fixture');
	}
	$GLOBALS['logs'] = [];
	$found           = [];

	foreach (rrdclean_local_entries($changing, $changing . '/archive') as [$name]) {
		$found[] = $name;

		if (count($found) > 1) {
			continue;
		}
		$current = dirname($name);
		$others  = array_values(array_diff(['a', 'b', 'c', 'd'], [$current]));
		unlink($changing . '/' . $current . '/' . (basename($name) === 'item.rrd' ? 'other.rrd' : 'item.rrd'));

		foreach ([$others[0], $others[1]] as $gone) {
			unlink($changing . '/' . $gone . '/item.rrd');
			unlink($changing . '/' . $gone . '/other.rrd');
			rmdir($changing . '/' . $gone);
		}
		symlink($directory . '/outside', $changing . '/' . $others[1]);
		$expected = [$name, $others[2] . '/item.rrd', $others[2] . '/other.rrd'];
	}
	sort($found);
	sort($expected);
	$result['changing'] = ['listed' => $found === $expected, 'logs' => $GLOBALS['logs']];

	$GLOBALS['rra_path']         = '/rra/';
	$GLOBALS['settings']         = ['storage_location' => '1'];
	$GLOBALS['listing']          = "/rra/one.rrd,10,1700000000\r\n/rra/a,b.rrd,20,1700000001\n\nnot a record\n/rra/it's.rrd,30,1700000002\n/rra/short.rrd,40\n";
	$result['proxy']             = scan()['listed'];
	$result['failures']['proxy'] = scan('proxy');
} finally {
	$entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

	foreach ($entries as $entry) {
		$entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
	}
	rmdir($directory);
}

$result['archive-paths'] = [];

foreach (['', 'rra/old/', '/data/old', '/', 'D:/old'] as $setting) {
	$result['archive-paths'][] = rrdclean_archive_path('/rra/', $setting, '/cacti/');
}

print json_encode($result, JSON_THROW_ON_ERROR) . "\n";
