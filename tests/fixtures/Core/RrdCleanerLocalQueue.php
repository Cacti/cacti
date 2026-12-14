<?php
declare(strict_types = 1);

// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

/*
 * Runs the RRDfile maintenance worker on a temporary RRA directory with local
 * storage. Only the database and the log are replaced.
 */
$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

$directory = realpath(sys_get_temp_dir()) . '/cacti-cleanup-' . bin2hex(random_bytes(8));
$rra       = $directory . '/rra';
define('CACTI_PATH_BASE', $directory);
define('CACTI_PATH_RRA', $rra);
define('CACTI_SERVER_OS', 'unix');

function read_config_option(string $name, bool $force = false) : mixed {
	return '';
}

function cacti_log(string $message, mixed ...$details) : void {
	$reason                       = substr($message, strrpos($message, '": ') + 3);
	$GLOBALS['reasons'][$reason]  = ($GLOBALS['reasons'][$reason] ?? 0) + 1;
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	$GLOBALS['dequeued'][] = $params[0];

	return true;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	if (!str_contains($sql, 'data_template_data')) {
		return [];
	}

	// An empty result is what the real function returns for a query that failed
	if ($GLOBALS['query_fails']) {
		return [];
	}
	$used = array_intersect(array_map('strtolower', $GLOBALS['registered']), array_map('strtolower', $params));

	return array_map(fn ($path) => ['path' => $path], array_merge([''], array_values($used)));
}

function maint_debug(string $message) : void {
}

function api_data_source_remove(mixed $id) : void {
	$GLOBALS['removed'][] = (int) $id;
}

foreach (['cacti_path_is_within', 'data_source_path_within_rra', 'cacti_sizeof', 'cacti_strtolower'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

if (is_file($root . '/lib/rrdcleaner.php')) {
	require $root . '/lib/rrdcleaner.php';
} else {
	cacti_fixture_source_function($root . '/poller_maintenance.php', 'rrdclean_create_path', '');
}

foreach (['rrdclean_queue_local_source', 'rrdclean_proxy_name_is_allowed', 'remove_files'] as $function) {
	cacti_fixture_source_function($root . '/poller_maintenance.php', $function, '');
}

function run_queue(array $names) : array {
	$rows = [];

	foreach ($names as $index => [$name, $action, $id]) {
		$rows[] = ['id' => $index + 1, 'name' => $name, 'local_data_id' => $id, 'action' => $action];
	}
	$GLOBALS['dequeued'] = $GLOBALS['reasons'] = [];
	remove_files($rows);
	ksort($GLOBALS['reasons']);

	return array_column($names, 0);
}

foreach (['/rra/sub', '/rra/archive', '/rra/blocked', '/rra/folder.rrd', '/outside'] as $path) {
	mkdir($directory . $path, 0700, true);
}
$files = ['rra/plain.rrd', 'rra/sub/with space.rrd', 'rra/kept.rrd', 'rra/notes.txt', 'rra/used.rrd', 'rra/absolute.rrd', 'rra/placeholder.rrd',
	'rra/blocked/item.rrd', 'rra/archive/saved.rrd'];

foreach ($files as $file) {
	file_put_contents($directory . '/' . $file, 'fixture');
}
$same_file = is_file($rra . '/USED.rrd');

if (!$same_file) {
	file_put_contents($rra . '/Used.rrd', 'fixture');
}
file_put_contents($directory . '/outside/other.rrd', 'outside');
symlink($directory . '/outside', $rra . '/link');
symlink($directory . '/outside/other.rrd', $rra . '/linked.rrd');
symlink($directory . '/outside', $rra . '/archive/blocked');

try {
	$GLOBALS['archived']    = $GLOBALS['purged'] = 0;
	$GLOBALS['removed']     = [];
	$GLOBALS['query_fails'] = false;
	$GLOBALS['registered']  = ['<path_rra>/used.rrd', $rra . '/absolute.rrd', '<path_cacti>/rra/placeholder.rrd'];
	$queued                 = run_queue([
		['plain.rrd', '1', 0], ['<path_rra>/sub/with space.rrd', '3', 0], ['gone.rrd', '1', 42],
		['used.rrd', '1', 0], ['absolute.rrd', '3', 0], ['placeholder.rrd', '1', 0],
		['../outside/other.rrd', '1', 0], ['<path_cacti>/outside/other.rrd', '3', 0], ['link/other.rrd', '1', 0], ['sub/../../outside/other.rrd', '3', 0],
		['linked.rrd', '3', 0], ['folder.rrd', '1', 0], ['archive/saved.rrd', '1', 0], ['blocked/item.rrd', '3', 0], ['notes.txt', '3', 0],
	]);
	$result = ['queued' => $queued, 'dequeued' => $GLOBALS['dequeued'], 'reasons' => $GLOBALS['reasons'],
		'counts'           => [$GLOBALS['purged'], $GLOBALS['archived']], 'removed' => $GLOBALS['removed'],
		'outside'          => file_get_contents($directory . '/outside/other.rrd'),
		'links'            => [is_link($rra . '/linked.rrd'), is_link($rra . '/link')]];

	$GLOBALS['query_fails'] = true;
	run_queue([['kept.rrd', '1', 0]]);
	$result['unreadable'] = ['kept' => is_file($rra . '/kept.rrd'), 'reasons' => $GLOBALS['reasons']];
} finally {
	$entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
	$left    = [];

	foreach ($entries as $entry) {
		if ($entry->isFile() && !$entry->isLink()) {
			$left[] = substr($entry->getPathname(), strlen($directory) + 1);
		}
		$entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
	}
	rmdir($directory);
}

// A file system that ignores case holds one file for both names
if ($same_file) {
	$left[] = 'rra/Used.rrd';
}
sort($left);
print json_encode($result + ['files' => $left], JSON_THROW_ON_ERROR) . "\n";
