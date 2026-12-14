<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

// These tests use real files in a temporary directory. They need no database.
require_once dirname(__DIR__, 4) . '/lib/rrdcleaner.php';

beforeEach(function () {
	$this->tmp     = realpath(sys_get_temp_dir()) . '/rrdclean-' . bin2hex(random_bytes(8));
	$this->root    = $this->tmp . '/rra';
	$this->archive = $this->root . '/saved/archive';
	$this->other   = '';
	mkdir($this->root, 0700, true);
	$this->original_config = $GLOBALS['config'];
	$GLOBALS['config']     = array_merge($GLOBALS['config'], ['rra_path' => $this->root, 'base_path' => $this->tmp, 'cacti_server_os' => 'unix']);
});

afterEach(function () {
	$GLOBALS['config'] = $this->original_config;

	foreach (array_filter([$this->tmp, $this->other], 'is_dir') as $directory) {
		$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

		foreach ($files as $file) {
			$file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}
		rmdir($directory);
	}
});

test('local discovery streams only the eligible files and prunes the configured archive', function () {
	$root = $this->root;

	foreach (['saved/archive', 'saved/archive-old', 'other/archive', '.hidden', 'nested', 'example.rrd'] as $dir) {
		mkdir("$root/$dir", 0700, true);
	}
	$expected = ['plain.rrd', "nested/host's file.rrd", '.hidden/counter.rrd', 'other/archive/valid.rrd', 'saved/archive-old/valid.rrd'];

	foreach (array_merge($expected, ['other.txt', 'notsuffixrrd', 'saved/archive/excluded.rrd']) as $name) {
		file_put_contents("$root/$name", 'sample');
		touch("$root/$name", 1700000000);
	}
	mkdir($this->tmp . '/outside');
	file_put_contents($this->tmp . '/outside/external.rrd', 'outside');
	symlink($this->tmp . '/outside', "$root/linkdir");
	symlink($this->tmp . '/outside/external.rrd', "$root/linkfile.rrd");

	foreach ([$this->archive, 'rra/saved/archive'] as $configured) {
		$rows  = iterator_to_array(rrdclean_local_entries($root, rrdclean_archive_path($root, $configured, $this->tmp)), false);
		$names = array_column($rows, 0);
		sort($names);
		sort($expected);
		expect($names)->toBe($expected);

		foreach ($rows as [, $size, $mtime]) {
			expect($size)->toBe(6)->and($mtime)->toBe(1700000000);
		}
	}
});

test('local cleanup rechecks the queued source and the archive destination', function () {
	$root    = $this->root;
	$archive = $this->archive;
	mkdir("$root/nested", 0700);
	mkdir($this->tmp . '/outside', 0700);
	file_put_contents($this->tmp . '/outside/keep.rrd', 'outside');
	$file = "$root/nested/item.rrd";
	file_put_contents($file, 'sample');
	$apply = fn () => rrdclean_apply_local_action($file, $root, $archive, 3);

	unlink($file);
	symlink($this->tmp . '/outside/keep.rrd', $file);
	expect($apply())->toBeFalse()->and(rrdclean_apply_local_action($file, $root, $archive, 1))->toBeFalse()
		->and(is_link($file))->toBeTrue()->and(is_dir($archive))->toBeFalse();
	unlink($file);
	file_put_contents($file, 'sample');
	mkdir($archive, 0700, true);
	symlink($this->tmp . '/outside', "$archive/nested");
	expect($apply())->toBeFalse()->and(file_get_contents($file))->toBe('sample')
		->and(file_exists($this->tmp . '/outside/item.rrd'))->toBeFalse();
	unlink("$archive/nested");
	symlink($this->tmp . '/absent', "$archive/nested");
	expect($apply())->toBeFalse()->and(file_exists($this->tmp . '/absent'))->toBeFalse();
	unlink("$archive/nested");

	// A link to another file of the RRA directory is neither deleted nor archived
	symlink($file, "$root/link.rrd");

	foreach ([1, 3] as $action) {
		expect(rrdclean_apply_local_action("$root/link.rrd", $root, $archive, $action))->toBeFalse()
			->and(is_link("$root/link.rrd"))->toBeTrue();
	}

	// Neither a name with a parent part nor a root that is gone gives a file
	expect(rrdclean_apply_local_action("$root/nested/../nested/item.rrd", $root, $archive, 1))->toBeFalse()
		->and(rrdclean_apply_local_action($this->tmp . '/gone/item.rrd', $this->tmp . '/gone', $archive, 1))->toBeFalse()
		->and(rrdclean_names_in_use([], $root))->toBe([]);

	// Nothing is created behind a link in the archive
	mkdir("$root/linked/deep", 0700, true);
	file_put_contents("$root/linked/deep/item.rrd", 'sample');
	symlink($this->tmp . '/outside', "$archive/linked");
	expect(rrdclean_apply_local_action("$root/linked/deep/item.rrd", $root, $archive, 3))->toBeFalse()
		->and(is_dir($this->tmp . '/outside/deep'))->toBeFalse();

	expect($apply())->toBeTrue()->and(file_exists($file))->toBeFalse()
		->and(file_get_contents("$archive/nested/item.rrd"))->toBe('sample')
		->and(rrdclean_apply_local_action("$archive/nested/item.rrd", $root, $archive, 1))->toBeFalse();
	file_put_contents($file, 'delete');
	expect(rrdclean_apply_local_action($file, $root, $archive, 1))->toBeTrue()
		->and(file_exists($file))->toBeFalse()->and(file_get_contents($this->tmp . '/outside/keep.rrd'))->toBe('outside');
});

test('local cleanup works when the RRA directory and the archive are reached through symlinks', function () {
	$volume = $this->tmp . '/volume';
	mkdir("$volume/rra/nested", 0700, true);
	mkdir("$volume/archive", 0700, true);
	mkdir($this->tmp . '/outside', 0700);
	rmdir($this->root);
	symlink("$volume/rra", $this->root);
	symlink("$volume/archive", $this->tmp . '/archive-link');
	$root    = $this->root;
	$archive = $this->tmp . '/archive-link';

	foreach (['remove.rrd', 'nested/move.rrd', 'nested/kept.rrd'] as $name) {
		file_put_contents("$root/$name", $name);
	}

	$names = array_column(iterator_to_array(rrdclean_local_entries($root, $archive), false), 0);
	sort($names);
	expect($names)->toBe(['nested/kept.rrd', 'nested/move.rrd', 'remove.rrd']);

	expect(rrdclean_apply_local_action("$root/remove.rrd", $root, $archive, 1))->toBeTrue()
		->and(file_exists("$volume/rra/remove.rrd"))->toBeFalse()
		->and(rrdclean_apply_local_action("$root/nested/move.rrd", $root, $archive, 3))->toBeTrue()
		->and(file_get_contents("$volume/archive/nested/move.rrd"))->toBe('nested/move.rrd')
		->and(file_exists("$volume/rra/nested/move.rrd"))->toBeFalse();

	// A Data Source can name its file by the configured path or by the resolved one.
	foreach (["$root/nested/kept.rrd", "$volume/rra/nested/kept.rrd"] as $path) {
		expect(data_source_path_rra_names($path, $root, $this->tmp))->toBe(['nested/kept.rrd']);
	}

	// Links below the resolved directories are still refused.
	file_put_contents($this->tmp . '/outside/keep.rrd', 'outside');
	symlink($this->tmp . '/outside/keep.rrd', "$root/link.rrd");
	symlink($this->tmp . '/outside', "$root/linkdir");
	symlink($this->tmp . '/outside', "$volume/archive/redirected");
	mkdir("$root/redirected", 0700);
	file_put_contents("$root/redirected/item.rrd", 'item');
	expect(rrdclean_apply_local_action("$root/link.rrd", $root, $archive, 1))->toBeFalse()
		->and(rrdclean_apply_local_action("$root/linkdir/keep.rrd", $root, $archive, 1))->toBeFalse()
		->and(rrdclean_apply_local_action("$root/redirected/item.rrd", $root, $archive, 3))->toBeFalse()
		->and(file_get_contents($this->tmp . '/outside/keep.rrd'))->toBe('outside')
		->and(file_exists($this->tmp . '/outside/item.rrd'))->toBeFalse()
		->and(file_get_contents("$root/redirected/item.rrd"))->toBe('item');
});

test('a stored path gives one name for every spelling of a file', function (string $path, array $names) {
	expect(data_source_path_rra_names($path, '/srv/cacti/rra/', '/srv/cacti'))->toBe($names);
})->with([
	['<path_rra>/h/item.rrd', ['h/item.rrd']],
	['h/item.rrd', ['h/item.rrd']],
	['<path_rra>//h///item.rrd', ['h/item.rrd']],
	['<path_rra>/h/item.rrd ', ['h/item.rrd']],
	['<path_rra>/./h/x/../item.rrd', ['h/item.rrd']],
	['<path_cacti>/rra//h/item.rrd', ['h/item.rrd']],
	['/srv/cacti//rra/h/item.rrd', ['h/item.rrd']],
	['/SRV/Cacti/rra/h/item.rrd', ['h/item.rrd']],
	['<path_rra>\\h\\item.rrd', ['\\h\\item.rrd', 'h/item.rrd']],
	['/srv/cacti/rra-old/h/item.rrd', []],
	['/srv/cacti/rra', []],
	['D:/elsewhere/item.rrd', []],
	["h/item.rrd\0", []],
	['', []],
]);

test('old copies of a stopped run are removed from the archive and nothing else', function () {
	$name  = '.rrdclean-0123456789abcdef.tmp';
	$other = ['.rrdclean-0123456789abcdef.tmp.rrd', '.rrdclean-0123456789abcde.tmp', 'rrdclean-0123456789abcdef.tmp', '.rrdclean-0123456789ABCDEF.tmp', 'item.rrd'];
	mkdir($this->archive . '/sub', 0700, true);
	mkdir($this->archive . '/.rrdclean-00000000000000aa.tmp');
	symlink($this->archive . '/item.rrd', $this->archive . '/.rrdclean-00000000000000bb.tmp');

	foreach (array_merge([$name, 'sub/' . $name], $other) as $file) {
		file_put_contents($this->archive . '/' . $file, 'sample');
		// A finished copy has the old modification time of its source
		touch($this->archive . '/' . $file, 1700000000);
	}
	rrdclean_remove_old_copies($this->archive, time() - 60);
	expect(is_file($this->archive . '/' . $name))->toBeTrue();

	rrdclean_remove_old_copies($this->archive, time() + 60);
	$left = array_values(array_diff(scandir($this->archive), ['.', '..']));
	$kept = array_merge($other, ['sub', '.rrdclean-00000000000000aa.tmp', '.rrdclean-00000000000000bb.tmp']);
	sort($left);
	sort($kept);
	expect($left)->toBe($kept)->and(is_file($this->archive . '/sub/' . $name))->toBeTrue();
	rrdclean_remove_old_copies($this->archive . '/absent', time());
});

test('an archive on another file system gets complete files only', function () {
	if (!is_dir('/dev/shm') || !is_writable('/dev/shm') || stat('/dev/shm')['dev'] === stat($this->root)['dev']) {
		$this->markTestSkipped('This system has no second file system for the test');
	}
	$this->other = '/dev/shm/rrdclean-' . bin2hex(random_bytes(8));
	mkdir($this->other, 0700);
	$file = $this->root . '/item.rrd';
	file_put_contents($file, 'sample');
	touch($file, 1700000000);
	chmod($file, 0640);

	expect(rrdclean_apply_local_action($file, $this->root, $this->other, 3))->toBeTrue();
	clearstatcache();
	expect(file_exists($file))->toBeFalse()
		->and(scandir($this->other))->toBe(['.', '..', 'item.rrd'])
		->and(file_get_contents($this->other . '/item.rrd'))->toBe('sample')
		->and(filemtime($this->other . '/item.rrd'))->toBe(1700000000)
		->and(fileperms($this->other . '/item.rrd') & 0777)->toBe(0640);

	// The size differs from the first look at the file, as it does after an update or on a full disk
	file_put_contents($file, 'changed');
	$before = ['size' => 3] + stat($file);
	expect(rrdclean_copy_file($file, $this->other . '/copy', $before))->toBeFalse();

	chmod($file, 0000);

	if (!is_readable($file)) {
		unlink($this->other . '/copy');
		set_error_handler(static fn () => true);

		try {
			expect(rrdclean_apply_local_action($file, $this->root, $this->other, 3))->toBeFalse();
		} finally {
			restore_error_handler();
		}
		expect(scandir($this->other))->toBe(['.', '..', 'item.rrd'])->and(is_file($file))->toBeTrue();
	}
});
