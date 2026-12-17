<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once CACTI_PATH_LIBRARY . '/CactiFinder.php';
require_once CACTI_PATH_LIBRARY . '/CactiFilesystem.php';

beforeEach(function (): void {
	$this->root = sys_get_temp_dir() . '/cacti-native-finder-' . bin2hex(random_bytes(8));
	CactiFilesystem::mkdir([$this->root . '/src/lib', $this->root . '/tmp/lib', $this->root . '/.git']);

	foreach ([
		'file10.txt'       => 'ten',
		'file2.txt'        => 'two!',
		'.env'             => 'hidden',
		'.git/config'      => 'metadata',
		'src/item.php'     => 'hello',
		'src/lib/data.csv' => 'a,b',
		'tmp/lib/log.txt'  => 'hello log',
	] as $name => $contents) {
		file_put_contents($this->root . '/' . $name, $contents);
	}
	$this->finder = (new CactiFinder())->under($this->root);
});

afterEach(function (): void {
	CactiFilesystem::remove($this->root);
});

function cactiFinderNativePaths(CactiFinder $finder): array {
	$paths = array_map(static fn (CactiFinderFile $file) => str_replace(DIRECTORY_SEPARATOR, '/', $file->pathBelowRoot()), iterator_to_array($finder, false));
	sort($paths);

	return $paths;
}

it('reports every entry, hidden ones and version control metadata included', function (): void {
	expect(cactiFinderNativePaths($this->finder))->toBe([
		'.env', '.git', '.git/config', 'file10.txt', 'file2.txt', 'src', 'src/item.php', 'src/lib', 'src/lib/data.csv', 'tmp', 'tmp/lib', 'tmp/lib/log.txt',
	]);
});

it('reads the tree anew on each search and keys entries by their full path', function (): void {
	$finder = $this->finder->regularFilesOnly();
	$items  = iterator_to_array($finder);
	$csv    = $this->root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'data.csv';

	expect($items)->toHaveCount(7)
		->and($items[$csv])->toBeInstanceOf(SplFileInfo::class)
		->and($items[$csv]->getPathname())->toBe($csv);
	unlink($csv);
	expect(iterator_to_array($finder))->toHaveCount(6)->not->toHaveKey($csv);
});

it('leaves out a directory by its name anywhere or by its path below the root', function (): void {
	$finder = $this->finder->regularFilesOnly();

	expect(cactiFinderNativePaths((clone $finder)->withoutDirectories(['src/lib', '.git'])))->toBe(['.env', 'file10.txt', 'file2.txt', 'src/item.php', 'tmp/lib/log.txt'])
		->and(cactiFinderNativePaths((clone $finder)->withoutDirectories(['/lib/', '.git'])))->toBe(['.env', 'file10.txt', 'file2.txt', 'src/item.php'])
		->and(cactiFinderNativePaths((clone $finder)->withoutDirectories(['file2.txt'])))->toContain('file2.txt');
});

it('searches several roots, each with its own relative paths', function (): void {
	$finder = (new CactiFinder())->regularFilesOnly()->under($this->root . '/src')->under($this->root . '/tmp');

	expect(cactiFinderNativePaths($finder))->toBe(['item.php', 'lib/data.csv', 'lib/log.txt']);
});

it('reports a link but never descends into it', function (): void {
	if (!@symlink($this->root . '/src', $this->root . '/alias')) {
		// Whether symlinks can be made here is known only by trying to create one.
		$this->markTestSkipped('Directory symlinks are unavailable.');
	}

	expect(cactiFinderNativePaths($this->finder))->toContain('alias')->not->toContain('alias/item.php')
		->and(cactiFinderNativePaths($this->finder->regularFilesOnly()))->not->toContain('alias');
});

it('fails on a directory that cannot be read unless told to leave it out', function (): void {
	$root = $this->root . '/removed';
	mkdir($root);
	$finder = (new CactiFinder())->under($root);
	rmdir($root);

	expect(fn () => iterator_to_array($finder))->toThrow(UnexpectedValueException::class)
		->and(iterator_to_array($finder->skipUnreadable()))->toBe([]);
});

it('rejects a search without a root or below a missing one', function (): void {
	expect(fn () => iterator_to_array(new CactiFinder()))->toThrow(LogicException::class)
		->and(fn () => $this->finder->under($this->root . '/absent'))->toThrow(RuntimeException::class);
});
