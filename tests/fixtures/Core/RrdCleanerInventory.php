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

if (($argv[1] ?? '') !== 'interrupted') {
	require $root . '/tests/Helpers/FixtureCoverage.php';
}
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
	if (str_contains($sql, 'RELEASE_LOCK') && isset($GLOBALS['interrupted'])) {
		print 'released ' . $params[0];
	}

	return str_contains($sql, 'GET_LOCK') && failing('lock') ? 0 : 1;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	// An empty result is what the caller gets for a query that failed
	if (failing('sources')) {
		return [];
	}
	$rows = [['id' => 0, 'local_data_id' => 0, 'data_template_id' => 0, 'name_cache' => '', 'data_source_path' => '']];

	foreach ($GLOBALS['sources'] as $index => $path) {
		if ($index >= $params[0]) {
			$rows[] = ['id' => $index + 1, 'local_data_id' => $index + 1, 'data_template_id' => 1, 'name_cache' => '', 'data_source_path' => $path];
		}
	}

	return $rows;
}

function db_begin_transaction() : bool {
	$GLOBALS['before'] = [$GLOBALS['published'], $GLOBALS['queue']];

	return !failing('begin');
}

function db_commit_transaction() : bool {
	return !failing('commit');
}

function db_rollback_transaction() : bool {
	[$GLOBALS['published'], $GLOBALS['queue']] = $GLOBALS['before'];

	return true;
}

function db_execute(string $sql) : bool {
	$sql = trim($sql);

	if (str_starts_with($sql, 'DELETE FROM data_source_purge_action')) {
		$GLOBALS['queue'] = [];
	}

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
		$GLOBALS['published'] = array_keys($GLOBALS['staged'], 0, true);
	}

	return true;
}

function db_execute_prepared(string $sql, array $params = [], bool $log = true) : bool {
	if (failing('batch')) {
		return false;
	}

	// The rows of Data Sources have five columns and the rows of files have three
	$columns = str_contains($sql, 'local_data_id') ? 5 : 3;

	foreach (array_chunk($params, $columns) as $row) {
		$GLOBALS['staged'][$row[0]] = $columns === 5 ? 1 : 0;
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
cacti_fixture_source_function($root . '/lib/functions.php', 'data_source_path_rra_names', '');
require $root . '/lib/rrdcleaner.php';

foreach (['rrdclean_fill_table', 'get_files'] as $function) {
	cacti_fixture_source_function($root . '/rrdcleaner.php', $function, '');
}

function scan(string $fail = '') : array {
	$GLOBALS['fail']      = $fail;
	$GLOBALS['logs']      = [];
	$GLOBALS['published'] = ['stale.rrd'];
	$GLOBALS['queue']     = ['queued.rrd'];
	http_response_code(200);
	rrdclean_fill_table();
	sort($GLOBALS['published']);

	return ['listed' => $GLOBALS['published'], 'queue' => $GLOBALS['queue'], 'status' => http_response_code(), 'logs' => $GLOBALS['logs']];
}

$GLOBALS['sources'] = [];

// "exit" ends the process without "finally", as a fatal error does
if (($argv[1] ?? '') === 'interrupted') {
	$GLOBALS['fail']        = '';
	$GLOBALS['interrupted'] = true;
	rrdclean_publish_inventory((static function () use ($root) : Generator {
		yield ['first.rrd', 1, 1700000000];
		// Loaded here, the coverage report is written after the lock is released
		require $root . '/tests/Helpers/FixtureCoverage.php';
		exit(0);
	})(), '/rra');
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

	foreach (['lock', 'begin', 'clear', 'stage', 'batch', 'sources', 'publish', 'commit'] as $step) {
		$result['failures'][$step] = scan($step);
	}
	$GLOBALS['rra_path']        = $directory . '/absent/';
	$result['failures']['root'] = scan();

	$GLOBALS['rra_path']      = $rra . '/';
	$GLOBALS['settings']      = ['rrd_archive' => $rra];
	$result['archive-is-rra'] = scan()['listed'];

	// Every path below is a spelling of a file that a Data Source uses
	$spelled = $directory . '/spelled';

	foreach (['h', 'real', 'x'] as $name) {
		mkdir($spelled . '/' . $name, 0700, true);
	}

	foreach (['double', 'h/inner', 'full', 'cacti', 'blank', 'dot', 'x/parent', 'h/back', 'real/linked', 'used', 'free', 'h/free'] as $name) {
		file_put_contents($spelled . '/' . $name . '.rrd', 'fixture');
	}
	symlink($spelled . '/real', $spelled . '/alias');
	file_put_contents($spelled . '/behind.rrd', 'fixture');
	symlink($spelled . '/behind.rrd', $spelled . '/link.rrd');
	$GLOBALS['rra_path'] = $spelled . '/';
	$GLOBALS['settings'] = ['rrd_archive' => ''];
	$GLOBALS['sources']  = ['<path_rra>//double.rrd', '<path_rra>/h//inner.rrd', $spelled . '//full.rrd', '<path_cacti>/..' . $spelled . '/cacti.rrd',
		'<path_rra>/blank.rrd ', '<path_rra>/./dot.rrd', '<path_rra>/h/../x/parent.rrd', 'h\\back.rrd', '<path_rra>/alias/linked.rrd', 'used.rrd', 'link.rrd',
		'/elsewhere/free.rrd', '', "<path_rra>/free.rrd\0"];
	$result['spelled']  = scan();
	$GLOBALS['sources'] = [];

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

	// More files than one INSERT holds
	$GLOBALS['published'] = [];
	rrdclean_publish_inventory((static function () : Generator {
		for ($number = 0; $number < 401; $number++) {
			yield ["file$number.rrd", 1, 1700000000];
		}
	})(), '/rra');
	$result['batches'] = count($GLOBALS['published']);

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

$result['interrupted']   = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' interrupted');
$result['archive-paths'] = [];

foreach (['', 'rra/old/', '/data/old', '/', 'D:/old'] as $setting) {
	$result['archive-paths'][] = rrdclean_archive_path('/rra/', $setting, '/cacti/');
}

print json_encode($result, JSON_THROW_ON_ERROR) . "\n";
