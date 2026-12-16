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

require_once CACTI_PATH_LIBRARY . '/CactiFilesystem.php';

beforeEach(function () {
	$this->root = sys_get_temp_dir() . '/cacti-io-' . bin2hex(random_bytes(8));
	CactiFilesystem::mkdir($this->root);
});

afterEach(function () {
	CactiFilesystem::remove($this->root);
});

it('normalizes paths lexically without stepping above a root', function () {
	expect(CactiPath::tidy('/../../a//./b/../'))->toBe('/a')
		->and(CactiPath::tidy('../a/../../b'))->toBe('../../b')
		->and(CactiPath::tidy('0/../0'))->toBe('0')
		->and(CactiPath::below('', 'file://', '/a', '/b', '..'))->toBe('file:///a')
		->and(CactiPath::rootOf('file:///a/b'))->toBe('file:///')
		->and(CactiPath::rootOf('a/b'))->toBe('')
		->and(CactiPath::startsAtRoot('phar://bundle/something'))->toBeTrue()
		->and(CactiPath::startsAtRoot('a/b'))->toBeFalse()
		->and(CactiPath::startsAtRoot('C:\\data\\logs'))->toBe(DIRECTORY_SEPARATOR === '\\');
});

it('checks every entry before changing files', function () {
	$first  = $this->root . '/first';
	$second = $this->root . '/second';
	touch($first);
	touch($second);
	expect(CactiFilesystem::exists([$first, $second]))->toBeTrue()
		->and(fn () => CactiFilesystem::remove([$first, "bad\0name"]))->toThrow(RuntimeException::class)
		->and(file_exists($first))->toBeTrue()
		->and(fn () => CactiFilesystem::remove($this->root . '/.'))->toThrow(RuntimeException::class)
		->and(fn () => CactiFilesystem::remove('/'))->toThrow(RuntimeException::class)
		->and(fn () => CactiFilesystem::mkdir($first))->toThrow(RuntimeException::class)
		->and(fn () => CactiFilesystem::readFile(''))->toThrow(RuntimeException::class);
	CactiFilesystem::remove([$first, $second, $this->root . '/missing']);
	expect(file_exists($first))->toBeFalse()->and(file_exists($second))->toBeFalse();
});

it('keeps newer copies and refuses to replace a move destination unless forced', function () {
	$old = $this->root . '/old';
	$new = $this->root . '/new';
	CactiFilesystem::dumpFile($old, 'old');
	chmod($old, 0740);
	touch($old, 100);
	CactiFilesystem::appendToFile($new, 'new', true);
	CactiFilesystem::copy($old, $new);
	expect(file_get_contents($new))->toBe('new')
		->and(fn () => CactiFilesystem::rename($old, $new))->toThrow(RuntimeException::class);
	CactiFilesystem::copy($old, $new, true);
	clearstatcache();
	expect(file_get_contents($new))->toBe('old')
		->and(filemtime($new))->toBe(100);

	if (DIRECTORY_SEPARATOR === '/') {
		expect(fileperms($new) & 0777)->toBe(0740 & ~umask());
	}

	CactiFilesystem::rename($old, $new, true);
	expect(file_exists($old))->toBeFalse()
		->and(fn () => CactiFilesystem::copy($old, $new))->toThrow(RuntimeException::class);
});

it('cleans up failed replacements and refuses to escape the temporary directory', function () {
	expect(fn () => CactiFilesystem::dumpFile($this->root . '/folder', 'ok'))->not->toThrow(RuntimeException::class);
	CactiFilesystem::mkdir($this->root . '/dir');
	expect(fn () => CactiFilesystem::dumpFile($this->root . '/dir', 'bad'))->toThrow(RuntimeException::class)
		->and(glob($this->root . '/.cacti-*'))->toBe([])
		->and(fn () => CactiFilesystem::tempnam($this->root, '../tmp'))->toThrow(RuntimeException::class)
		->and(fn () => CactiFilesystem::tempnam($this->root . '/missing', 'tmp'))->toThrow(RuntimeException::class)
		->and(fn () => CactiFilesystem::readFile($this->root))->toThrow(RuntimeException::class)
		->and(fn () => CactiFilesystem::appendToFile($this->root, 'bad'))->toThrow(RuntimeException::class);
});

it('writes through a symbolic link and keeps the permissions of its target', function () {
	$source = $this->root . '/file';
	$link   = $this->root . '/link';
	$broken = $this->root . '/broken';
	$loop   = $this->root . '/loop';
	CactiFilesystem::dumpFile($source, 'before');
	chmod($source, 0640);
	symlink('file', $link);
	symlink('missing', $broken);
	symlink('loop', $loop);
	CactiFilesystem::dumpFile($link, 'after');
	CactiFilesystem::dumpFile($broken, 'created');
	clearstatcache();
	expect(fileperms($source) & 0777)->toBe(0640)
		->and(file_get_contents($source))->toBe('after')
		->and(is_link($link))->toBeTrue()
		->and(is_link($broken))->toBeTrue()
		->and(file_get_contents($this->root . '/missing'))->toBe('created')
		->and(fn () => CactiFilesystem::dumpFile($loop, 'bad'))->toThrow(RuntimeException::class);
})->skip(DIRECTORY_SEPARATOR !== '/');

it('removes a tree without following its links', function () {
	$tree    = $this->root . '/tree';
	$outside = $this->root . '/outside';
	CactiFilesystem::dumpFile($tree . '/nested/data', 'one');
	CactiFilesystem::dumpFile($outside . '/data', 'original');
	symlink($outside, $tree . '/link');
	CactiFilesystem::remove($tree);
	expect(file_exists($tree))->toBeFalse()
		->and(file_get_contents($outside . '/data'))->toBe('original');
})->skip(DIRECTORY_SEPARATOR !== '/');

it('distinguishes local and remote poller path conventions', function () {
	expect(CactiPath::startsAtRoot('C:\\logs\\poller', '\\'))->toBeTrue()
		->and(CactiPath::startsAtRoot('C:\\logs\\poller', '/'))->toBeFalse()
		->and(CactiPath::startsAtRoot('C:relative', '\\'))->toBeFalse()
		->and(CactiFilesystem::default()->isAbsolute(''))->toBeFalse();
});

it('falls back to home drive and path and falls back to the password database', function () {
	$original = [];

	foreach (['HOME', 'USERPROFILE', 'HOMEDRIVE', 'HOMEPATH'] as $name) {
		$original[$name] = getenv($name);
		putenv($name);
	}

	try {
		// With no environment the password database answers for the effective user.
		$entry = posix_getpwuid(posix_geteuid());
		$entry === false
			? expect(fn () => CactiPath::tidy('~/x'))->toThrow(RuntimeException::class)
			: expect(CactiPath::tidy('~/x'))->toBe(CactiPath::tidy($entry['dir']) . '/x');
		putenv('HOME=/home/example');
		expect(CactiPath::tidy('~/x'))->toBe('/home/example/x');
		putenv('HOME');
		putenv('HOMEDRIVE=C:');
		putenv('HOMEPATH=/Users/Example');
		expect(CactiPath::tidy('~/x'))->toBe('C:/Users/Example/x');
	} finally {
		foreach ($original as $name => $value) {
			putenv($value === false ? $name : $name . '=' . $value);
		}
	}
});

it('reports a copy that cannot be made', function () {
	$source = $this->root . '/source';
	touch($source);
	expect(fn () => CactiFilesystem::copy($source, $this->root, true))->toThrow(RuntimeException::class, 'Unable to copy');
});

// Simulate storage that accepts exclusive creation but refuses metadata
// changes, data writes or deletion, including when CI runs as root.
final class CactiFailingStorage {
	public mixed $context;
	public static array $files = [];

	public function url_stat(string $path, int $flags): array|false {
		if ($path === 'cactitest://storage') {
			return ['mode' => 0040700];
		}

		return isset(self::$files[$path]) ? ['mode' => 0100600] : false;
	}

	public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
		self::$files[$path] = true;

		return true;
	}

	public function stream_metadata(string $path, int $option, mixed $value): bool {
		return !str_starts_with(basename($path), 'restricted');
	}

	public function stream_write(string $data): int {
		return 0;
	}

	public function unlink(string $path): bool {
		if (basename($path) === 'locked') {
			return false;
		}

		unset(self::$files[$path]);

		return true;
	}
}

it('cleans up temporary files after permission and write errors and reports unlink errors', function () {
	$dir                        = 'cactitest://storage';
	$locked                     = $dir . '/locked';
	CactiFailingStorage::$files = [$locked => true];
	expect(stream_wrapper_register('cactitest', CactiFailingStorage::class))->toBeTrue();

	try {
		expect(fn () => CactiFilesystem::tempnam($dir, 'restricted'))->toThrow(RuntimeException::class, 'change mode')
			->and(fn () => CactiFilesystem::dumpFile($dir . '/file', 'contents'))->toThrow(CactiFilesystemException::class, 'Unable to resolve')
			->and(fn () => Closure::bind(fn () => $this->fillHandle(fopen($dir . '/file', 'wb'), 'contents', false, $dir . '/file'), new CactiFilesystem(), CactiFilesystem::class)())->toThrow(RuntimeException::class, 'Unable to write')
			->and(fn () => CactiFilesystem::remove($locked))->toThrow(RuntimeException::class, 'Unable to remove')
			->and(array_keys(CactiFailingStorage::$files))->toContain($locked);
	} finally {
		stream_wrapper_unregister('cactitest');
		CactiFailingStorage::$files = [];
	}
});
