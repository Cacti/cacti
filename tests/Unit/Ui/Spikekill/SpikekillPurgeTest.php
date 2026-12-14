<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace CactiSpikekillPurgeFixture;

/*
 * The purge removes the old files that Spikekill made in its backup folder,
 * whatever the folder is called, and leaves every other file alone.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

define(__NAMESPACE__ . '\CACTI_PATH_RRA', sys_get_temp_dir() . '/cacti-purge-' . bin2hex(random_bytes(6)) . '/rra');

foreach (['is_spike_backup', 'purge_spike_backups'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/poller_spikekill.php', $function, __NAMESPACE__);
}

function read_config_option(string $name) : string {
	return ['spikekill_backupdir' => $GLOBALS['spike_purge_folder'], 'spikekill_purge' => '3600'][$name];
}

function db_fetch_assoc_prepared(string $sql, array $params) : array {
	return array_values(array_filter($GLOBALS['spike_purge_paths'], static fn (array $row) : bool => basename($row['data_source_path']) === $params[0]));
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_log(string $message) : void {
	throw new \RuntimeException($message);
}

function spike_purge(string $folder, array $files, array $paths) : array {
	mkdir($folder, 0700, true);

	foreach ($files as $file => $content) {
		file_put_contents($folder . '/' . $file, $content);
		touch($folder . '/' . $file, time() - 7200);
	}

	file_put_contents($folder . '/new.backup.0123456789abcdef.rrd', '');

	$GLOBALS['spike_purge_folder'] = $folder;
	$GLOBALS['spike_purge_paths']  = array_map(static fn (string $path) : array => ['data_source_path' => $path], $paths);

	$purged = purge_spike_backups();
	$left   = array_values(array_diff(scandir($folder), ['.', '..', 'new.backup.0123456789abcdef.rrd']));

	expect(is_file($folder . '/new.backup.0123456789abcdef.rrd'))->toBeTrue()
		->and($purged)->toBe(count($files) - count($left));

	return $left;
}

beforeEach(function () : void {
	$this->base = dirname(CACTI_PATH_RRA);
});

afterEach(function () : void {
	$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

	foreach ($files as $file) {
		$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
	}

	rmdir($this->base);
});

test('the purge removes old Spikekill files and no others', function (string $folder) : void {
	$left = spike_purge($this->base . '/' . $folder, [
		'router_5.dump.0123456789abcdef'       => '',
		'router_5.dump.1234567890'             => "<?xml version=\"1.0\"?>\n<!DOCTYPE rrd SYSTEM \"rrdtool.dtd\">\n",
		'router_5.backup.0123456789abcdef.rrd' => '',
		'router_5.backup.1234567890.rrd'       => '',
		'router_5.rrd'                         => '',
		'router_5.rrd.0123456789abcdef'        => '',
		'router_5.rrd.1234567890'              => '',
		'mysql.dump.20261201'                  => '-- MySQL dump',
		'my.rrd'                               => '',
		'my.rrd.txt'                           => '',
		'notes-about-rrd.txt'                  => '',
		'.htaccess'                            => '',
	], ['<path_rra>/router_5.rrd']);

	expect($left)->toBe(['.htaccess', 'my.rrd', 'my.rrd.txt', 'mysql.dump.20261201', 'notes-about-rrd.txt']);
})->with([
	'a folder without rrd in its path' => ['spikekill'],
	'a folder with rrd in its path'    => ['rrdbackup'],
]);

test('the purge keeps the RRDfiles of data sources when the folder is their own', function () : void {
	$left = spike_purge($this->base . '/rra', [
		'router_5.rrd'                  => '',
		'router_6.rrd'                  => '',
		'router_5.rrd.0123456789abcdef' => '',
	], ['<path_rra>/router_5.rrd', $this->base . '/rra/router_6.rrd']);

	expect($left)->toBe(['router_5.rrd', 'router_6.rrd']);
});
