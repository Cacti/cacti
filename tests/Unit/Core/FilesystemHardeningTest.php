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
require_once CACTI_PATH_LIBRARY . '/CactiFinder.php';
require_once CACTI_PATH_LIBRARY . '/CactiMd5FileFinder.php';

beforeEach(function () {
	$this->root = realpath(sys_get_temp_dir()) . '/cacti-harden-' . bin2hex(random_bytes(8));
	CactiFilesystem::mkdir($this->root);
});

afterEach(function () {
	CactiFilesystem::remove($this->root);
});

it('expands only a bare home marker and never a user name', function () {
	$original = getenv('HOME');
	putenv('HOME=/home/example');

	try {
		expect(CactiPath::tidy('~'))->toBe('/home/example')
			->and(CactiPath::tidy('~/x'))->toBe('/home/example/x')
			->and(CactiPath::tidy('~foo'))->toBe('~foo')
			->and(CactiPath::tidy('~foo/bar'))->toBe('~foo/bar')
			->and(CactiPath::tidy('~\\x', '\\'))->toBe('/home/example/x')
			->and(CactiPath::tidy('~\\x', '/'))->toBe('~\\x');
	} finally {
		putenv($original === false ? 'HOME' : 'HOME=' . $original);
	}
});

it('treats drive and UNC roots as roots that cannot be climbed out of', function () {
	expect(CactiPath::rootOf('//server/share/dir'))->toBe('/')
		->and(CactiPath::tidy('C:\\a\\..\\..', '\\'))->toBe('C:/')
		->and(CactiPath::tidy('\\\\server\\share\\a\\..\\..\\b', '\\'))->toBe('//server/share/b')
		->and(CactiPath::tidy('\\\\server\\share', '\\'))->toBe('//server/share/')
		->and(CactiPath::tidy('\\\\server', '\\'))->toBe('//server/')
		->and(CactiPath::tidy('\\\\?\\C:\\x\\..', '\\'))->toBe('//?/C:/')
		->and(CactiPath::startsAtRoot('\\\\server\\share\\x', '\\'))->toBeTrue()
		->and(CactiPath::startsAtRoot('//server/share/x', '/'))->toBeTrue();

	// A relative remainder lets the root and filename recombine without
	// introducing an extra separator.
	$parts = Closure::bind(fn (string $path, string $separator) => self::parts($path, $separator), null, CactiPath::class);
	expect($parts('\\\\server\\share\\x', '\\'))->toBe(['//server/share/', 'x'])
		->and($parts('D:\\x', '\\'))->toBe(['D:/', 'x']);

	foreach ([['//server/share//logs/x', '\\'], ['D:/logs/x', '\\'], ['///logs/x', '/']] as [$path, $separator]) {
		[$root, $relative] = $parts($path, $separator);
		expect(CactiPath::startsAtRoot($relative, $separator))->toBeFalse()
			->and($relative)->toBe('logs/x')
			->and($root . $relative)->toBe(CactiPath::tidy($path, $separator));
	}
});

it('refuses to remove a root however it is spelled', function () {
	foreach (['/', '/.', '/..', '//', '/a/..', '/a/../..'] as $root) {
		expect(fn () => CactiFilesystem::remove($root))->toThrow(CactiFilesystemException::class, 'Refusing to remove');
	}

	$windows = Closure::bind(fn (string $file) => [CactiPath::rootOf($file), CactiPath::tidy($file, '\\')], null, CactiFilesystem::class);
	expect($windows('C:\\'))->toBe(['', 'C:/']);
});

it('carries the path and the operation in the exception', function () {
	try {
		CactiFilesystem::remove('/');
		$this->fail('expected an exception');
	} catch (CactiFilesystemException $error) {
		expect($error->getPath())->toBe('/')
			->and($error->getOperation())->toBe('remove')
			->and($error)->toBeInstanceOf(RuntimeException::class);
	}

	try {
		CactiFilesystem::readFile("a\0b");
		$this->fail('expected an exception');
	} catch (CactiFilesystemException $error) {
		expect($error->getPath())->toBe('a\\0b')
			->and($error->getMessage())->not->toContain("\0");
	}
});

it('copies onto a symbolic link without writing through it', function () {
	$origin = $this->root . '/origin';
	$secret = $this->root . '/secret';
	$link   = $this->root . '/link';
	file_put_contents($origin, 'new');
	file_put_contents($secret, 'secret');
	symlink($secret, $link);
	touch($secret, 1);

	CactiFilesystem::copy($origin, $link, true);

	expect(is_link($link))->toBeFalse()
		->and(file_get_contents($link))->toBe('new')
		->and(file_get_contents($secret))->toBe('secret')
		->and(glob($this->root . '/.cacti-copy-*'))->toBe([]);
});

it('copies with the final mode and leaves no temporary file behind', function () {
	$origin = $this->root . '/origin';
	file_put_contents($origin, 'abc');
	chmod($origin, 0640);
	touch($origin, 1000);

	CactiFilesystem::copy($origin, $this->root . '/sub/target');
	$mode = fileperms($this->root . '/sub/target') & 0777;

	expect($mode)->toBe(0640 & ~umask())
		->and(filemtime($this->root . '/sub/target'))->toBe(1000)
		->and(scandir($this->root . '/sub'))->toBe(['.', '..', 'target']);
});

it('orders entries byte-wise whatever order they were created in', function () {
	$names = ['b', 'B', 'a', '_', 'é', 'a.txt', 'a-b', '10', '9'];
	$first = $this->root . '/first';
	$last  = $this->root . '/last';
	mkdir($first);
	mkdir($last);

	foreach ($names as $name) {
		touch($first . '/' . $name);
	}

	foreach (array_reverse($names) as $name) {
		touch($last . '/' . $name);
	}

	$list = static fn (string $dir): array => array_map(
		static fn (CactiFinderFile $file): string => $file->pathBelowRoot(),
		iterator_to_array((new CactiFinder())->sortByName()->under($dir), false)
	);

	$expected = $names;
	usort($expected, 'strcmp');

	expect($list($first))->toBe($expected)
		->and($list($last))->toBe($expected);
});

it('writes the same manifest for trees created in a different order', function () {
	foreach (['x' => ['b', 'a', 'B'], 'y' => ['B', 'a', 'b']] as $dir => $files) {
		mkdir($this->root . '/' . $dir . '/sub', 0777, true);

		foreach ($files as $file) {
			file_put_contents($this->root . '/' . $dir . '/' . $file, 'same ' . $file);
			file_put_contents($this->root . '/' . $dir . '/sub/' . $file, 'sub ' . $file);
		}
	}

	$finder = new CactiMd5FileFinder();

	expect(array_keys($finder->findHashes($this->root . '/x', '~^$~')))->toBe(['B', 'a', 'b', 'sub/B', 'sub/a', 'sub/b'])
		->and($finder->findHashes($this->root . '/x', '~^$~'))->toBe($finder->findHashes($this->root . '/y', '~^$~'));
});

it('limits and starts at a depth', function () {
	mkdir($this->root . '/a/b/c', 0777, true);
	touch($this->root . '/top');
	touch($this->root . '/a/mid');
	touch($this->root . '/a/b/low');
	touch($this->root . '/a/b/c/deep');

	$list = fn (CactiFinder $finder): array => array_map(
		static fn (CactiFinderFile $file): string => str_replace(DIRECTORY_SEPARATOR, '/', $file->pathBelowRoot()),
		iterator_to_array($finder->regularFilesOnly()->sortByName()->under($this->root), false)
	);
	$base = new CactiFinder();

	expect($list($base->maxDepth(1)))->toBe(['top'])
		->and($list($base->maxDepth(2)))->toBe(['a/mid', 'top'])
		->and($list($base->minDepth(3)))->toBe(['a/b/c/deep', 'a/b/low'])
		->and($list($base->minDepth(2)->maxDepth(3)))->toBe(['a/b/low', 'a/mid'])
		->and($list($base->maxDepth(0)))->toBe([])
		->and(fn () => $base->maxDepth(-1))->toThrow(InvalidArgumentException::class)
		->and(fn () => $base->minDepth(-1))->toThrow(InvalidArgumentException::class);
});

it('leaves the finder it was called on unchanged', function () {
	$base    = new CactiFinder();
	$refined = $base->maxDepth(1)->regularFilesOnly()->skipUnreadable()->sortByName()->followLinks()->withoutDirectories(['x']);

	expect($refined)->not->toBe($base)
		->and(fn () => iterator_to_array($base))->toThrow(LogicException::class);

	$under = $base->under($this->root);
	expect(fn () => iterator_to_array($base))->toThrow(LogicException::class)
		->and(iterator_to_array($under))->toBe([]);
});

it('follows links only inside the search root and survives cycles', function () {
	$outside = realpath(sys_get_temp_dir()) . '/cacti-outside-' . bin2hex(random_bytes(6));
	mkdir($outside);
	touch($outside . '/escaped');

	try {
		mkdir($this->root . '/real/inner', 0777, true);
		touch($this->root . '/real/inner/file');
		symlink($this->root . '/real', $this->root . '/alias');
		symlink($this->root, $this->root . '/real/inner/loop');
		symlink($outside, $this->root . '/real/out');
		symlink($this->root . '/nowhere', $this->root . '/dangling');

		$list = static fn (CactiFinder $finder): array => array_map(
			static fn (CactiFinderFile $file): string => $file->pathBelowRoot(),
			iterator_to_array($finder->sortByName(), false)
		);
		$plain  = $list((new CactiFinder())->under($this->root));
		$follow = $list((new CactiFinder())->followLinks()->under($this->root));
		$wide   = $list((new CactiFinder())->followLinks(dirname($outside))->under($this->root));

		expect($plain)->not->toContain('real/out/escaped')
			->and($plain)->not->toContain('alias/inner/file')
			->and($follow)->not->toContain('real/out/escaped')
			->and($follow)->toContain('real/out')
			->and($follow)->toContain('dangling')
			->and($follow)->toContain('alias/inner/file')
			->and($follow)->not->toContain('alias/inner/loop/real')
			->and($follow)->not->toContain('real/inner/loop/real')
			->and($wide)->toContain('alias/out/escaped')
			->and($follow)->toContain('real/inner/file');
	} finally {
		CactiFilesystem::remove($outside);
	}
});

it('judges containment by the text of the paths', function () {
	expect(CactiPath::isWithin('/srv/cacti', '/srv/cacti'))->toBeTrue()
		->and(CactiPath::isWithin('/srv/cacti', '/srv/cacti/log/x'))->toBeTrue()
		->and(CactiPath::isWithin('/srv/cacti', 'log/../x'))->toBeTrue()
		->and(CactiPath::isWithin('/srv/cacti/', 'log'))->toBeTrue()
		->and(CactiPath::isWithin('/srv/cacti', '/srv/cacti2'))->toBeFalse()
		->and(CactiPath::isWithin('/srv/cacti', '../etc/passwd'))->toBeFalse()
		->and(CactiPath::isWithin('/srv/cacti', 'a/../../etc'))->toBeFalse()
		->and(CactiPath::isWithin('/srv/cacti', '/srv/cacti/../etc'))->toBeFalse()
		->and(CactiPath::isWithin('/srv/cacti', 'phar:///srv/cacti/x.phar/y'))->toBeFalse()
		->and(CactiPath::isWithin('/srv/cacti', 'data://text/plain,x'))->toBeFalse()
		->and(CactiPath::isWithin('/srv/cacti', 'php://filter/resource=/srv/cacti/x'))->toBeFalse()
		->and(CactiPath::isWithin('phar:///srv', '/srv/cacti'))->toBeFalse()
		->and(CactiPath::isWithin('/srv/cacti', "x\0y"))->toBeFalse()
		->and(CactiPath::isWithin('', 'x'))->toBeFalse()
		->and(CactiPath::isWithin('/srv/cacti', ''))->toBeFalse()
		->and(CactiPath::isWithin('/', '/etc'))->toBeTrue()
		->and(CactiPath::isWithin('rel', 'rel/x'))->toBeTrue()
		->and(CactiPath::isWithin('rel', '/rel/x'))->toBeFalse()
		->and(CactiPath::isWithin('../rel', '../rel/x'))->toBeFalse()
		->and(CactiPath::isWithin('.', 'a/b'))->toBeTrue()
		->and(CactiPath::isWithin('.', '../b'))->toBeFalse()
		->and(CactiPath::isWithin('a', '..'))->toBeFalse();
});

it('compares Windows paths without regard to case and keeps UNC shares apart', function () {
	expect(CactiPath::isWithin('C:\\Cacti', 'c:\\CACTI\\log', '\\'))->toBeTrue()
		->and(CactiPath::isWithin('C:\\Cacti', 'D:\\Cacti\\log', '\\'))->toBeFalse()
		->and(CactiPath::isWithin('C:\\Cacti', 'log\\..\\..\\x', '\\'))->toBeFalse()
		->and(CactiPath::isWithin('\\\\srv\\share\\a', '\\\\SRV\\Share\\a\\b', '\\'))->toBeTrue()
		->and(CactiPath::isWithin('\\\\srv\\share\\a', '\\\\srv\\other\\a\\b', '\\'))->toBeFalse()
		->and(CactiPath::isWithin('/srv/Cacti', '/srv/cacti/x'))->toBe(DIRECTORY_SEPARATOR === '\\');
});

it('resolves a path inside a base and rejects every escape through a link', function () {
	$outside = realpath(sys_get_temp_dir()) . '/cacti-outside-' . bin2hex(random_bytes(6));
	mkdir($outside);

	try {
		mkdir($this->root . '/data');
		file_put_contents($this->root . '/data/file', 'x');
		symlink($outside, $this->root . '/data/escape');
		symlink('file', $this->root . '/data/inside');
		symlink($this->root . '/data/nowhere', $this->root . '/data/dangling');

		$base = $this->root . '/data';

		expect(CactiFilesystem::resolveWithin($base, 'file'))->toBe($base . '/file')
			->and(CactiFilesystem::resolveWithin($base, 'inside'))->toBe($base . '/file')
			->and(CactiFilesystem::resolveWithin($base, 'new/sub/file'))->toBe($base . '/new/sub/file')
			->and(CactiFilesystem::resolveWithin($base, $base . '/file'))->toBe($base . '/file')
			->and(CactiFilesystem::resolveWithin($base, '.'))->toBe($base)
			->and(CactiFilesystem::resolveWithin($base, 'escape'))->toBeNull()
			->and(CactiFilesystem::resolveWithin($base, 'escape/new'))->toBeNull()
			->and(CactiFilesystem::resolveWithin($base, 'dangling'))->toBeNull()
			->and(CactiFilesystem::resolveWithin($base, 'dangling/x'))->toBeNull()
			->and(CactiFilesystem::resolveWithin($base, '../data2'))->toBeNull()
			->and(CactiFilesystem::resolveWithin($base, $outside))->toBeNull()
			->and(CactiFilesystem::resolveWithin($base, 'phar://x'))->toBeNull()
			->and(CactiFilesystem::resolveWithin($base, ''))->toBeNull()
			->and(CactiFilesystem::resolveWithin($base, "a\0b"))->toBeNull()
			->and(CactiFilesystem::resolveWithin($this->root . '/missing', 'x'))->toBeNull()
			->and(CactiFilesystem::resolveWithin('', 'x'))->toBeNull();
	} finally {
		CactiFilesystem::remove($outside);
	}
});

it('writes with fsync, keeps the mode of an existing file and leaves no temporary file', function () {
	$file = $this->root . '/sub/file';

	CactiFilesystem::dumpFile($file, 'one', true);
	chmod($file, 0640);
	CactiFilesystem::dumpFile($file, 'two', true);

	expect(file_get_contents($file))->toBe('two')
		->and(fileperms($file) & 0777)->toBe(0640)
		->and(scandir($this->root . '/sub'))->toBe(['.', '..', 'file']);
});

it('writes through a directory link by resolving the real directory once', function () {
	mkdir($this->root . '/real');
	symlink($this->root . '/real', $this->root . '/dirlink');

	CactiFilesystem::dumpFile($this->root . '/dirlink/file', 'data');

	expect(file_get_contents($this->root . '/real/file'))->toBe('data');
});

it('reports a directory that cannot be resolved or flushed', function () {
	$call = Closure::bind(fn (string $dir) => $this->syncDirectory($dir), new CactiFilesystem(), CactiFilesystem::class);

	expect($call($this->root . '/missing'))->toBeNull()
		->and($call($this->root))->toBeNull()
		->and(fn () => CactiFilesystem::dumpFile($this->root . '/file/x/../../..', 'x'))->not->toThrow(Error::class);
});

it('removes a deep tree, links and read-only entries without following links', function () {
	$deep = $this->root . '/deep';
	$path = $deep;

	for ($level = 0; $level < 60; $level++) {
		$path .= '/d' . $level;
	}

	mkdir($path, 0777, true);
	touch($path . '/leaf');
	$keep = $this->root . '/keep';
	mkdir($keep);
	touch($keep . '/precious');
	symlink($keep, $deep . '/d0/link');
	symlink($this->root . '/nowhere', $deep . '/d0/dangling');

	CactiFilesystem::remove($deep);

	expect(file_exists($deep))->toBeFalse()
		->and(file_exists($keep . '/precious'))->toBeTrue();
});

it('removes entries by Windows rules', function () {
	$remove = Closure::bind(fn (string $path, bool $windows) => $this->removeEntry($path, $windows), new CactiFilesystem(), CactiFilesystem::class);
	mkdir($this->root . '/target');
	mkdir($this->root . '/dir');
	touch($this->root . '/file');
	symlink($this->root . '/target', $this->root . '/dirlink');

	expect($remove($this->root . '/dirlink', true))->toBeTrue()
		->and(is_link($this->root . '/dirlink'))->toBeFalse()
		->and(is_dir($this->root . '/target'))->toBeTrue()
		->and($remove($this->root . '/missing', true))->toBeTrue()
		->and($remove($this->root . '/dir', true))->toBeTrue()
		->and($remove($this->root . '/file', true))->toBeTrue();

	// A read-only directory entry fails the first removal and is made writable for the second.
	mkdir($this->root . '/locked');
	touch($this->root . '/locked/child');

	expect($remove($this->root . '/locked', true))->toBeFalse()
		->and($remove($this->root . '/locked', false))->toBeFalse();
});

it('creates private directories and files whatever the umask', function () {
	$old = umask(0);

	try {
		CactiFilesystem::mkdirPrivate($this->root . '/p/private');
		expect(fileperms($this->root . '/p/private') & 0777)->toBe(0700);

		mkdir($this->root . '/open', 0777);
		chmod($this->root . '/open', 0755);
		CactiFilesystem::mkdirPrivate($this->root . '/open');
		expect(fileperms($this->root . '/open') & 0777)->toBe(0700);

		CactiFilesystem::appendToFile($this->root . '/p/secret.log', 'a', false, 0600);
		CactiFilesystem::appendToFile($this->root . '/p/secret.log', 'b', true, 0644);
		$mode = fileperms($this->root . '/p/secret.log') & 0777;
	} finally {
		umask($old);
	}

	expect($mode)->toBe(0600)
		->and(file_get_contents($this->root . '/p/secret.log'))->toBe('ab')
		->and(CactiFilesystem::exists($this->root . '/open'))->toBeTrue();
});

it('refuses a private directory where a file is in the way', function () {
	touch($this->root . '/file');

	expect(fn () => CactiFilesystem::mkdirPrivate($this->root . '/file/sub'))->toThrow(CactiFilesystemException::class, 'Unable to create directory');
});

it('stops reading at a limit', function () {
	file_put_contents($this->root . '/data', '12345');

	expect(CactiFilesystem::readFile($this->root . '/data', 5))->toBe('12345')
		->and(CactiFilesystem::readFile($this->root . '/data', 100))->toBe('12345')
		->and(CactiFilesystem::readFile($this->root . '/data'))->toBe('12345')
		->and(CactiFilesystem::readFile($this->root . '/data', 0 + 5))->toBe('12345')
		->and(fn () => CactiFilesystem::readFile($this->root . '/data', 4))->toThrow(CactiFilesystemException::class, 'larger than 4 bytes')
		->and(fn () => CactiFilesystem::readFile($this->root . '/data', -1))->toThrow(InvalidArgumentException::class)
		->and(fn () => CactiFilesystem::readFile($this->root . '/missing', 4))->toThrow(CactiFilesystemException::class, 'Unable to read');
});

it('lets a service take the interface and a test replace it', function () {
	$service = static fn (CactiFilesystemInterface $filesystem): string => $filesystem->read('x');
	$fake    = new class () extends CactiFilesystem {
		#[\Override]
		public function read(string $filename, ?int $maxBytes = null): string {
			return 'fake ' . $filename;
		}
	};

	expect($service($fake))->toBe('fake x')
		->and(fn () => $service(new CactiFilesystem()))->toThrow(CactiFilesystemException::class);
});

// A storage whose directories cannot be listed and whose files cannot be opened, as when a
// permission is refused; this does not depend on running as an unprivileged user.
final class CactiRefusingStorage {
	public mixed $context;

	public function url_stat(string $path, int $flags): array|false {
		return ['mode' => str_ends_with($path, '/dir') ? 0040700 : 0100600, 'mtime' => 1];
	}

	public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
		return false;
	}
}

it('reports a directory that cannot be listed and a file that cannot be copied', function () {
	expect(stream_wrapper_register('cactirefuse', CactiRefusingStorage::class))->toBeTrue();

	try {
		expect(fn () => CactiFilesystem::remove('cactirefuse://store/dir'))->toThrow(CactiFilesystemException::class, 'Unable to remove')
			->and(fn () => CactiFilesystem::copy('cactirefuse://store/file', $this->root . '/target', true))->toThrow(CactiFilesystemException::class, 'Unable to copy')
			->and(file_exists($this->root . '/target'))->toBeFalse()
			->and(glob($this->root . '/.cacti-*'))->toBe([]);
	} finally {
		stream_wrapper_unregister('cactirefuse');
	}
});

it('rejects a home directory that is a tilde path', function () {
	$original = getenv('HOME');
	putenv('HOME=~x');

	try {
		expect(fn () => CactiPath::tidy('~/y'))->toThrow(RuntimeException::class, 'home directory');
	} finally {
		putenv($original === false ? 'HOME' : 'HOME=' . $original);
	}
});

it('refuses a private directory that exists as a file', function () {
	touch($this->root . '/file');

	expect(fn () => CactiFilesystem::mkdirPrivate($this->root . '/file'))->toThrow(CactiFilesystemException::class, 'Unable to create directory');
});

it('removes a link put into the tree during removal instead of following it', function () {
	mkdir($this->root . '/tree/sub', 0777, true);
	mkdir($this->root . '/victim');
	touch($this->root . '/victim/keep.txt');
	touch($this->root . '/tree/sub/keep.txt');

	// Swap the directory for a link to the victim between the listing and the removal.
	$swap = Closure::bind(function (string $path) {
		$this->removeTree($path, false);
	}, new class () extends CactiFilesystem {
	}, CactiFilesystem::class);

	rename($this->root . '/tree/sub', $this->root . '/moved');
	symlink($this->root . '/victim', $this->root . '/tree/sub');
	$swap($this->root . '/tree');

	expect(file_exists($this->root . '/victim/keep.txt'))->toBeTrue()
		->and(file_exists($this->root . '/tree'))->toBeFalse();

	$identity = Closure::bind(fn (string $path) => $this->identity($path), new CactiFilesystem(), CactiFilesystem::class);
	mkdir($this->root . '/plain');
	symlink($this->root . '/plain', $this->root . '/plainlink');

	expect($identity($this->root . '/plain'))->toMatch('~^\d+:\d+$~')
		->and($identity($this->root . '/plainlink'))->toBe('link-or-missing')
		->and($identity($this->root . '/missing'))->toBe('link-or-missing');
});

it('refuses a directory that changes while it is being emptied', function () {
	mkdir($this->root . '/tree');
	touch($this->root . '/tree/a');

	// The directory looks different the second time it is checked, as when it was swapped.
	$filesystem = new class () extends CactiFilesystem {
		private int $calls = 0;

		#[\Override]
		protected function identity(string $path): string {
			return ++$this->calls <= 2 ? 'same' : 'swapped';
		}
	};

	expect(fn () => $filesystem->delete($this->root . '/tree'))->toThrow(CactiFilesystemException::class, 'changed during removal')
		->and(file_exists($this->root . '/tree/a'))->toBeTrue();
});

it('writes and copies through the open temporary file and notices a replaced one', function () {
	$check = Closure::bind(fn ($handle, string $path) => $this->checkTemporary($handle, $path), new CactiFilesystem(), CactiFilesystem::class);
	$path  = $this->root . '/temp';
	$other = $this->root . '/other';
	$h     = fopen($path, 'xb');
	touch($other);

	expect($check($h, $path))->toBeNull();

	unlink($path);
	symlink($other, $path);

	expect(fn () => $check($h, $path))->toThrow(CactiFilesystemException::class, 'was replaced');

	unlink($path);

	expect(fn () => $check($h, $path))->toThrow(CactiFilesystemException::class, 'was replaced');
});

it('refuses a dot-dot after a link and a data stream in resolveWithin and isWithin', function () {
	mkdir($this->root . '/base');
	mkdir($this->root . '/out');
	file_put_contents($this->root . '/out/secret', 'SECRET');
	symlink($this->root . '/out', $this->root . '/base/l');

	expect(CactiFilesystem::resolveWithin($this->root . '/base', 'l/../secret'))->toBeNull()
		->and(CactiFilesystem::resolveWithin($this->root . '/base', 'a\\..\\b'))->toBeNull()
		->and(CactiPath::isWithin('/a/b', 'data:text/plain,hi'))->toBeFalse()
		->and(CactiPath::isWithin('C:\\a', 'C:..\\b', '\\'))->toBeFalse()
		->and(CactiPath::isWithin('C:\\a', 'D:foo', '\\'))->toBeFalse()
		->and(CactiPath::isWithin('C:\\a', 'C:\\a\\b', '\\'))->toBeTrue();
});

it('creates an executable append target and reads with a limit of any size', function () {
	CactiFilesystem::appendToFile($this->root . '/run.sh', '#!/bin/sh', false, 0755);
	file_put_contents($this->root . '/data', 'abc');

	expect(fileperms($this->root . '/run.sh') & 0777)->toBe(0755)
		->and(CactiFilesystem::readFile($this->root . '/data', PHP_INT_MAX))->toBe('abc');
});

it('refuses to remove a directory that is a link or missing when it is first checked', function () {
	mkdir($this->root . '/tree');
	touch($this->root . '/tree/a');

	$filesystem = new class () extends CactiFilesystem {
		#[\Override]
		protected function identity(string $path): string {
			return 'link-or-missing';
		}
	};

	expect(fn () => $filesystem->delete($this->root . '/tree'))->toThrow(CactiFilesystemException::class, 'Unable to remove')
		->and(file_exists($this->root . '/tree/a'))->toBeTrue();
});

it('refuses a directory swapped after it was listed, before the first removal', function () {
	mkdir($this->root . '/tree');
	touch($this->root . '/tree/a');

	// Same on the baseline and the first look, different on the one after the listing.
	$filesystem = new class () extends CactiFilesystem {
		private int $calls = 0;

		#[\Override]
		protected function identity(string $path): string {
			return ++$this->calls === 1 ? 'same' : 'swapped';
		}
	};

	expect(fn () => $filesystem->delete($this->root . '/tree'))->toThrow(CactiFilesystemException::class, 'Unable to remove')
		->and(file_exists($this->root . '/tree/a'))->toBeTrue();
});

it('sees a directory replaced by a link even when stat results were cached', function () {
	mkdir($this->root . '/one');
	mkdir($this->root . '/two');
	$identity = Closure::bind(fn (string $path) => $this->identity($path), new CactiFilesystem(), CactiFilesystem::class);
	$first    = $identity($this->root . '/one');

	rmdir($this->root . '/one');
	symlink($this->root . '/two', $this->root . '/one');

	expect($first)->toMatch('~^\d+:\d+$~')
		->and($identity($this->root . '/one'))->toBe('link-or-missing');
});

it('does not chmod a link swapped in after an executable file was created', function () {
	$other = $this->root . '/victim';
	touch($other);
	chmod($other, 0600);

	// Swap the file for a link to the victim once it exists, before the mode is set.
	$filesystem = new class ($other) extends CactiFilesystem {
		public function __construct(private string $victim) {
		}

		#[\Override]
		protected function identity(string $path): string {
			return '';
		}
	};
	$check = Closure::bind(fn ($handle, string $path) => $this->checkTemporary($handle, $path), $filesystem, CactiFilesystem::class);
	$path  = $this->root . '/run.sh';
	$h     = fopen($path, 'xb');
	unlink($path);
	symlink($other, $path);

	expect(fn () => $check($h, $path))->toThrow(CactiFilesystemException::class, 'was replaced')
		->and(fileperms($other) & 0777)->toBe(0600);
});

it('keeps the remaining components after redundant separators and dots', function () {
	expect(CactiPath::tidy('/var//./cacti/log'))->toBe('/var/cacti/log')
		->and(CactiPath::below('/var/', 'cacti', '', '/log'))->toBe('/var/cacti/log')
		->and(CactiPath::below('', 'rra', '', '0', ''))->toBe('rra/0')
		->and(CactiPath::below('file://', '', '/cache', ''))->toBe('file:///cache')
		->and(CactiPath::isWithin("/var/ca\0cti", 'log'))->toBeFalse();
});

it('distinguishes a stream scheme from an absolute stream root', function () {
	expect(CactiPath::rootOf('file://cache'))->toBe('')
		->and(CactiPath::rootOf('file:///cache'))->toBe('file:///')
		->and(CactiPath::below('file:', '/cache'))->toBe('file:/cache');

	// On Windows a slash added after either prefix changes the stream root.
	foreach (['file:\\', 'file:\\\\'] as $prefix) {
		expect(CactiPath::below($prefix, ''))->toBe(CactiPath::below($prefix));
	}
});

it('preserves the drive and first path component of a Windows stream', function () {
	expect(CactiPath::tidy('file://D:/data/../logs', '\\'))->toBe('file://D:/logs')
		->and(CactiPath::tidy('D:/logs/poller', '\\'))->toBe('D:/logs/poller');
});

it('rejects a Windows stream wrapper as the base for a relative file', function () {
	expect(CactiPath::isWithin('file:\\\\', 'traffic.rrd', '\\'))->toBeFalse()
		->and(CactiPath::isWithin('D:\\', 'traffic.rrd', '\\'))->toBeTrue();
});

it('prefers an explicit home to Windows drive and path fallbacks', function () {
	$original = [];

	foreach (['HOME', 'USERPROFILE', 'HOMEDRIVE', 'HOMEPATH'] as $key) {
		$original[$key] = getenv($key);
	}

	try {
		putenv('HOME=/srv/operator');
		putenv('USERPROFILE=/srv/profile');
		putenv('HOMEDRIVE=C:');
		putenv('HOMEPATH=/Users/fallback');

		expect(CactiPath::tidy('~/logs'))->toBe('/srv/operator/logs');
		putenv('HOME');
		expect(CactiPath::tidy('~/logs'))->toBe('/srv/profile/logs');
	} finally {
		foreach ($original as $key => $value) {
			putenv($value === false ? $key : $key . '=' . $value);
		}
	}
});
