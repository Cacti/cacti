<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace CactiSpikekillPurgeFixture;

/*
 * The purge removes the old files that Spikekill made in its backup folder,
 * whatever the folder is called, and leaves every other file alone.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

define(__NAMESPACE__ . '\CACTI_PATH_RRA', sys_get_temp_dir() . '/cacti-purge-' . bin2hex(random_bytes(6)) . '/rra');
define(__NAMESPACE__ . '\CACTI_PATH_BASE', dirname(CACTI_PATH_RRA));

foreach (['cacti_path_is_within', 'data_source_path_within_rra', 'data_source_path_is_clean'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', $function, __NAMESPACE__);
}

foreach (['get_used_rrdfiles', 'spike_folder_holds_rrdfiles', 'is_spike_seed', 'is_spike_backup', 'purge_spike_backups'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/poller_spikekill.php', $function, __NAMESPACE__);
}

function read_config_option(string $name) : string {
	return ['spikekill_backupdir' => $GLOBALS['spike_purge_folder'], 'spikekill_purge' => '3600'][$name];
}

// The real query returns an empty path first, and false when it fails.
function db_fetch_assoc(string $sql) : array|false {
	$GLOBALS['spike_purge_queries'][] = $sql;

	return $GLOBALS['spike_purge_paths'];
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_log(string $message) : void {
	throw new \RuntimeException($message);
}

function spike_purge(string $folder, array $files, array|false $paths) : array {
	is_dir($folder) || mkdir($folder, 0700, true);

	foreach ($files as $file => $content) {
		file_put_contents($folder . '/' . $file, $content);
		touch($folder . '/' . $file, time() - 7200);
	}

	file_put_contents($folder . '/new.backup.0123456789abcdef.rrd', '');

	$GLOBALS['spike_purge_folder']  = $folder;
	$GLOBALS['spike_purge_queries'] = [];
	$GLOBALS['spike_purge_paths']   = $paths;

	if ($paths !== false) {
		$GLOBALS['spike_purge_paths'] = [['path' => '', 'local_data_id' => 0]];

		foreach ($paths as $id => $path) {
			$GLOBALS['spike_purge_paths'][] = ['path' => $path, 'local_data_id' => $id + 1];
		}
	}

	$purged = purge_spike_backups();
	$left   = array_values(array_filter(scandir($folder), static fn (string $file) : bool => is_file($folder . '/' . $file) && $file !== 'new.backup.0123456789abcdef.rrd'));

	expect(is_file($folder . '/new.backup.0123456789abcdef.rrd'))->toBeTrue()
		->and($purged)->toBe(count($files) - count($left));

	return $left;
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('spike_purge_folder', 'spike_purge_paths', 'spike_purge_queries');
});

beforeEach(function () : void {
	$this->base = dirname(CACTI_PATH_RRA);

	mkdir($this->base . '/rra', 0700, true);
});

afterEach(function () : void {
	$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

	foreach ($files as $file) {
		$file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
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

test('the purge keeps the RRDfile of a data source however its path and name are written', function (string $file, string $path) : void {
	$left = spike_purge($this->base . '/rra', [$file => '<!DOCTYPE rrd', 'router_5.rrd.0123456789abcdef' => ''], [str_replace('BASE', $this->base, $path), '<path_rra>/router_5.rrd']);

	expect($left)->toBe([$file]);
})->with([
	'a path without a folder'            => ['r_3.rrd', 'r_3.rrd'],
	'a path relative to the RRA folder'  => ['r_3.rrd', './r_3.rrd'],
	'repeated slashes'                   => ['r_3.rrd', '<path_rra>//r_3.rrd'],
	'dots in the path'                   => ['r_3.rrd', 'BASE/rra/../rra/./r_3.rrd'],
	'blanks around the path'             => ['r_3.rrd', ' <path_rra>/r_3.rrd '],
	'the path of Cacti'                  => ['r_3.rrd', '<path_cacti>/rra/r_3.rrd'],
	'backslashes'                        => ['r_3.rrd', '<path_rra>\\r_3.rrd'],
	'the name of a named backup'         => ['r_4.backup.1234567890.rrd', '<path_rra>/r_4.backup.1234567890.rrd'],
	'the name of a current named backup' => ['r_4.backup.0123456789abcdef.rrd', 'r_4.backup.0123456789abcdef.rrd'],
	'the name of a second copy'          => ['r_4.rrd.0123456789abcdef', 'BASE/rra/r_4.rrd.0123456789abcdef'],
	'the name of a dump'                 => ['r_4.dump.1234567890', '<path_rra>/r_4.dump.1234567890'],
]);

test('the purge keeps the RRDfile of a data source when a link leads to the folder', function () : void {
	rmdir($this->base . '/rra');
	mkdir($this->base . '/disk', 0700, true);
	symlink($this->base . '/disk', $this->base . '/rra');

	expect(spike_purge($this->base . '/disk', ['r_3.rrd' => '', 'r_3.rrd.0123456789abcdef' => ''], ['r_3.rrd']))->toBe(['r_3.rrd']);
});

test('the purge keeps copies that an administrator named', function () : void {
	$files = ['r_1.backup.1.rrd', 'r_1.backup.20261201.rrd', 'r_1.backup.2026120112.rrd', 'r_1.backup.' . (time() - 7300) . '.rrd', 'r_1.backup.old.rrd',
		'r_1.dump.20261201', 'r_1.rrd.1', 'r_1.rrd.20261201', 'r_1.rrd.bak'];
	sort($files, SORT_STRING);

	expect(spike_purge($this->base . '/spikekill', array_fill_keys($files, '<!DOCTYPE rrd'), ['<path_rra>/r_1.rrd']))->toBe($files);
});

test('the purge reads the paths of the data sources once', function () : void {
	$files = [];
	$paths = [];

	for ($i = 1; $i <= 20; $i++) {
		$files['r_' . $i . '.rrd'] = '';
		$paths[]                   = '<path_rra>/r_' . $i . '.rrd';
	}

	expect(spike_purge($this->base . '/spikekill', $files, $paths))->toBe([])
		->and($GLOBALS['spike_purge_queries'])->toHaveCount(1)
		// the two tables can have different collations, which a plain UNION refuses
		->and($GLOBALS['spike_purge_queries'][0])->toContain('CAST(data_source_path AS BINARY)', 'CAST(rrd_path AS BINARY)');
});

test('the purge removes nothing when the data sources cannot be read', function () : void {
	expect(spike_purge($this->base . '/spikekill', ['r_1.backup.0123456789abcdef.rrd' => '', 'r_1.rrd' => ''], false))->toBe(['r_1.backup.0123456789abcdef.rrd', 'r_1.rrd']);
});

test('the purge keeps every plain RRDfile when the folder and the RRA folder share files', function (string $folder, string $path) : void {
	expect(spike_purge($this->base . $folder, ['host_ds_12.rrd' => ''], [11 => str_replace('BASE', $this->base, $path)]))->toBe(['host_ds_12.rrd']);
})->with([
	'the RRA folder'         => ['/rra'],
	'a folder inside it'     => ['/rra/spikekill'],
	'a folder that holds it' => [''],
])->with([
	'a path outside the RRA folder' => ['/elsewhere/host_ds_12.rrd'],
	'a relative path with a folder' => ['sub/host_ds_12.rrd'],
	'a path that climbs out'        => ['<path_rra>/../old/host_ds_12.rrd'],
	'the path of another folder'    => ['<path_rra>/sub/host_ds_12.rrd'],
]);

test('the purge keeps a file that can be the generated RRDfile of a data source', function (string $file, string $path) : void {
	mkdir($this->base . '/spikekill', 0700, true);
	symlink($this->base . '/spikekill', $this->base . '/rra/7');

	// the second data source gives the file a name that a first copy could have
	expect(spike_purge($this->base . '/spikekill', [$file => ''], [11 => $path, 12 => '<path_rra>/8/' . $file]))->toBe([$file]);
})->with([
	'a path outside the RRA folder'  => ['host_ds_12.rrd', '/elsewhere/old.rrd'],
	'a relative path with a folder'  => ['host_ds_12.rrd', 'sub/old.rrd'],
	'no path'                        => ['host_ds_12.rrd', ''],
	'a name that is only the number' => ['12.rrd', '/elsewhere/old.rrd'],
]);

test('the purge compares the name of a first copy with its case', function () : void {
	expect(spike_purge($this->base . '/spikekill', ['Router_5.rrd' => '', 'router_6.rrd' => ''], ['<path_rra>/router_5.rrd', '<path_rra>/router_6.rrd']))->toBe(['Router_5.rrd']);
});

test('the purge keeps a named copy in the RRA folder when no data source has the file it was made from', function () : void {
	$files = ['gone_7.backup.0123456789abcdef.rrd' => '', 'gone_7.rrd.0123456789abcdef' => '', 'r_1.backup.0123456789abcdef.rrd' => ''];

	expect(spike_purge($this->base . '/rra', $files, ['<path_rra>/r_1.rrd']))->toBe(['gone_7.backup.0123456789abcdef.rrd', 'gone_7.rrd.0123456789abcdef']);
});

test('the purge keeps plain RRDfiles when the RRA folder is missing', function () : void {
	rmdir($this->base . '/rra');

	expect(spike_purge($this->base . '/spikekill', ['r_1.rrd' => '', 'r_1.backup.0123456789abcdef.rrd' => ''], ['<path_rra>/r_1.rrd']))->toBe(['r_1.rrd']);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
