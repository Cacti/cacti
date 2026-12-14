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
*/

/*
 * The plugin archive reader accepts only regular files and directories and
 * caps sizes and entry counts; the writer produces archives it can read back.
 */

use Cacti\Plugin\PluginArchive;
use Cacti\Plugin\PluginException;

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/include/global.php';
require_once dirname(__DIR__, 3) . '/lib/plugins.php';
require_once dirname(__DIR__, 2) . '/Helpers/PluginServiceHarness.php';

test('build and entries round-trip a plugin directory, skipping links', function () {
	$root = sys_get_temp_dir() . '/cacti_plugin_archive_' . bin2hex(random_bytes(6));
	$long = str_repeat('d', 120);
	mkdir($root . '/sub/' . $long, 0755, true);
	mkdir($root . '/empty');
	file_put_contents($root . '/INFO', 'info');
	file_put_contents($root . '/sub/' . $long . '/deep.php', 'deep');
	symlink('/etc/passwd', $root . '/link');

	try {
		$entries = PluginArchive::entries(PluginArchive::build($root));
		$map     = array_column($entries, 'type', 'path');
		ksort($map);

		expect($map)->toBe([
			'INFO'                           => 'file',
			'empty'                          => 'dir',
			'sub'                            => 'dir',
			'sub/' . $long                   => 'dir',
			'sub/' . $long . '/deep.php'     => 'file',
		])->and(array_column($entries, 'data', 'path')['sub/' . $long . '/deep.php'])->toBe('deep');
	} finally {
		PluginServiceHarness::removeTree($root);
	}
});

test('build refuses a missing directory', function () {
	PluginArchive::build('/nonexistent/' . bin2hex(random_bytes(4)));
})->throws(PluginException::class, 'missing');

test('entries reads plain tar, ustar prefixes, GNU long names and pax paths', function () {
	$gz  = PluginServiceHarness::tarball([
		['./a.txt', 'A'],
		['././@LongLink', 'long/name.txt' . "\0", 'L'],
		['ignored', 'L'],
		['PaxHeaders/x', "21 path=pax/path.txt\n", 'x'],
		['ignored2', 'P'],
		['d/', '', '5'],
		['./', '', '5'],
	]);
	$tar = gzdecode($gz);

	// A ustar prefix field joins the name.
	$prefixed = PluginServiceHarness::tarball([['file.txt', 'F']]);
	$raw      = gzdecode($prefixed);
	$raw      = substr_replace($raw, str_pad('pre/fix', 155, "\0"), 345, 155);
	$raw      = substr_replace($raw, '        ', 148, 8);
	$raw      = substr_replace($raw, sprintf("%06o\0 ", array_sum(array_map(ord(...), str_split(substr($raw, 0, 512))))), 148, 8);

	expect(array_column(PluginArchive::entries($tar), 'data', 'path'))->toBe(['a.txt' => 'A', 'long/name.txt' => 'L', 'pax/path.txt' => 'P', 'd' => ''])
		->and(array_column(PluginArchive::entries($raw), 'path'))->toBe(['pre/fix/file.txt']);
});

test('entries refuses links, devices and malformed archives', function (string $archive, string $reason) {
	expect(fn () => PluginArchive::entries($archive))->toThrow(PluginException::class, $reason);
})->with([
	'symbolic link' => [PluginServiceHarness::tarball([['l', '', '2', 'x']]), 'link or special file'],
	'hard link'     => [PluginServiceHarness::tarball([['l', '', '1', 'x']]), 'link or special file'],
	'device'        => [PluginServiceHarness::tarball([['l', '', '3']]), 'link or special file'],
	'fifo'          => [PluginServiceHarness::tarball([['l', '', '6']]), 'link or special file'],
	'bad gzip'      => ["\x1f\x8b" . 'not gzip', 'decompressed'],
	'bad checksum'  => [substr_replace(gzdecode(PluginServiceHarness::tarball([['a', 'A']])), '0000001', 148, 7), 'corrupt'],
	'bad size'      => [(function () {
		$raw = gzdecode(PluginServiceHarness::tarball([['a', 'A']]));
		$raw = substr_replace($raw, 'zzzzzzzzzzz', 124, 11);
		$raw = substr_replace($raw, '        ', 148, 8);

		return substr_replace($raw, sprintf("%06o\0 ", array_sum(array_map(ord(...), str_split(substr($raw, 0, 512))))), 148, 8);
	})(), 'corrupt'],
	'truncated'     => [substr(gzdecode(PluginServiceHarness::tarball([['a', str_repeat('A', 2000)]])), 0, 1024), 'truncated'],
]);

test('entries enforces the size and entry limits', function () {
	$files = [];

	for ($i = 0; $i < 5; $i++) {
		$files[] = ['f' . $i, 'x'];
	}

	$archive = PluginServiceHarness::tarball($files);

	expect(fn () => PluginArchive::entries($archive, PluginArchive::MAX_EXPANDED_BYTES, 4))->toThrow(PluginException::class, 'too many')
		->and(fn () => PluginArchive::entries($archive, 1024))->toThrow(PluginException::class, 'size limit')
		->and(fn () => PluginArchive::entries(gzdecode($archive), 1024))->toThrow(PluginException::class, 'size limit')
		->and(fn () => PluginArchive::entries(str_repeat("\0", PluginArchive::MAX_ARCHIVE_BYTES + 1)))->toThrow(PluginException::class, 'larger than');

	expect(PluginArchive::entries($archive, PluginArchive::MAX_EXPANDED_BYTES, 5))->toHaveCount(5);
});

test('a pax record without a path or with a bad length is ignored', function () {
	$archive = PluginServiceHarness::tarball([['h', "x path\n", 'x'], ['plain', 'P'], ['h2', "0 \n", 'x'], ['plain2', 'Q']]);

	expect(array_column(PluginArchive::entries($archive), 'path'))->toBe(['plain', 'plain2']);
});

test('build reports a file it cannot read', function () {
	$root = sys_get_temp_dir() . '/cacti_plugin_archive_' . bin2hex(random_bytes(6));
	mkdir($root);
	file_put_contents($root . '/secret', 'x');
	chmod($root . '/secret', 0);

	try {
		expect(fn () => PluginArchive::build($root))->toThrow(PluginException::class, 'could not be read');
	} finally {
		chmod($root . '/secret', 0600);
		PluginServiceHarness::removeTree($root);
	}
})->skip(fn () => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root reads any file');

test('a pax record without a separator ends the header', function () {
	expect(array_column(PluginArchive::entries(PluginServiceHarness::tarball([['h', 'nospace', 'x'], ['plain', 'P']])), 'path'))->toBe(['plain']);
});

test('a GNU header is not read as having a ustar prefix', function () {
	$raw = gzdecode(PluginServiceHarness::tarball([['file.txt', 'F']]));
	$raw = substr_replace($raw, "ustar  \0", 257, 8);
	$raw = substr_replace($raw, str_pad('junk', 155, "\0"), 345, 155);
	$raw = substr_replace($raw, '        ', 148, 8);
	$raw = substr_replace($raw, sprintf("%06o\0 ", array_sum(array_map(ord(...), str_split(substr($raw, 0, 512))))), 148, 8);

	expect(array_column(PluginArchive::entries($raw), 'path'))->toBe(['file.txt']);
});

test('archives record and return permission bits', function () {
	$root = sys_get_temp_dir() . '/cacti_plugin_modes_' . bin2hex(random_bytes(6));
	mkdir($root . '/private', 0700, true);
	file_put_contents($root . '/secret.php', 'x');
	chmod($root . '/secret.php', 0600);
	chmod($root . '/private', 0700);

	try {
		$modes = array_column(PluginArchive::entries(PluginArchive::build($root)), 'mode', 'path');

		expect($modes['secret.php'])->toBe(0600)
			->and($modes['private'])->toBe(0700);
	} finally {
		PluginServiceHarness::removeTree($root);
	}
});

test('an unreadable mode field falls back to a default', function () {
	$raw = gzdecode(PluginServiceHarness::tarball([['file.txt', 'F'], ['dir/', '', '5']]));

	foreach ([0, 1024] as $offset) {
		$raw = substr_replace($raw, 'zzzzzzz' . "\0", $offset + 100, 8);
		$raw = substr_replace($raw, '        ', $offset + 148, 8);
		$raw = substr_replace($raw, sprintf("%06o\0 ", array_sum(array_map(ord(...), str_split(substr($raw, $offset, 512))))), $offset + 148, 8);
	}

	expect(array_column(PluginArchive::entries($raw), 'mode', 'path'))->toBe(['file.txt' => 0644, 'dir' => 0755]);
});
