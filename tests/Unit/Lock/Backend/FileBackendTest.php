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

declare(strict_types = 1);

use Cacti\Lock\Backend\FileBackend;
use Cacti\Lock\Exception\LockBackendFailure;
use Cacti\Lock\Exception\LockMisuse;
use Cacti\Lock\Exception\LockTampered;
use Cacti\Lock\Key;
use Cacti\Lock\Lease;
use Cacti\Lock\Mode;
use Cacti\Lock\Wait;

mutates(FileBackend::class);

beforeEach(function () {
	$this->base = sys_get_temp_dir() . '/cacti-file-backend-' . bin2hex(random_bytes(6));
	$this->dir  = $this->base . '/locks';
	mkdir($this->base, 0700);
	// keeps any stray relative lock path out of the checkout
	$this->cwd = getcwd();
	chdir($this->base);
	$this->held = [];
});

afterEach(function () {
	foreach ($this->held as [$backend, $key]) {
		$backend->release($key);
	}

	chdir($this->cwd);
	exec('chmod -R u+rwx ' . escapeshellarg($this->base) . ' 2>/dev/null; rm -rf ' . escapeshellarg($this->base));
});

/**
 * Claims and remembers the claim so afterEach releases it.
 */
function file_claim(object $test, FileBackend $backend, Key $key, Mode $mode = Mode::Exclusive, ?Wait $wait = null) : ?Lease {
	$lease = $backend->claim($key, $mode, $wait ?? Wait::no(), null);

	if ($lease !== null) {
		$test->held[] = [$backend, $key];
	}

	return $lease;
}

/**
 * Gives $directory to a user other than root when the test runs as root, and
 * returns its owner; skips the test where the file system keeps root as owner.
 */
function file_non_root_owner(string $directory) : int {
	if (fileowner($directory) === 0) {
		chown($directory, 4321);
		clearstatcache();
	}

	$owner = fileowner($directory);

	if ($owner === 0) {
		test()->markTestSkipped('this file system keeps root as the owner');
	}

	return $owner;
}

test('a lock directory is required', function () {
	new FileBackend('');
})->throws(LockMisuse::class, 'The lock directory cannot be empty.');

test('the file backend shares and waits but does not expire', function () {
	$capabilities = (new FileBackend($this->dir))->capabilities();

	expect([$capabilities->shared, $capabilities->blocking, $capabilities->expiring])->toBe([true, true, false]);
});

test('lock files are named by a readable prefix and the hash of the name', function () {
	$backend = new FileBackend($this->dir . '/');

	expect($backend->fileName(Key::named('poller.1')))->toBe('poller.1-' . hash('sha256', 'poller.1') . '.lock')
		->and($backend->fileName(Key::named('a/b c?')))->toBe('a_b_c_-' . hash('sha256', 'a/b c?') . '.lock')
		->and($backend->fileName(Key::named(str_repeat('x', 50))))->toBe(str_repeat('x', 40) . '-' . hash('sha256', str_repeat('x', 50)) . '.lock')
		->and($backend->directory())->toBe($this->dir);
});

describe('the running user', function () {
	test('without the posix extension the backend refuses cleanly unless the running user is given', function () {
		$autoload = dirname(__DIR__, 4) . '/include/vendor/autoload.php';
		$probe    = 'require ' . var_export($autoload, true) . ';'
			. 'foreach ([null, 1000] as $uid) { try { new Cacti\Lock\Backend\FileBackend("/tmp/locks", null, $uid); echo "ok\n"; }'
			. ' catch (Throwable $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; } }';

		exec(escapeshellarg(PHP_BINARY) . ' -d disable_functions=posix_geteuid -r ' . escapeshellarg($probe) . ' 2>&1', $output, $status);

		expect($status)->toBe(0)
			->and($output)->toBe([
				LockBackendFailure::class . ': The file lock backend needs the posix extension to learn which user it runs as.',
				'ok',
			]);
	});

	test('root, the running user and the owner of the parent directory may own the lock directory', function () {
		$backend = new FileBackend($this->dir);

		expect($backend->owners())->toBe(array_values(array_unique([0, posix_geteuid(), fileowner($this->base)])))
			->and((new FileBackend($this->base . '/missing/locks'))->owners())->toBe(array_values(array_unique([0, posix_geteuid()])))
			->and((new FileBackend($this->dir, 4242, 777))->owners())->toBe([0, 777, 4242]);
	});
})->skipOnWindows();

describe('claiming', function () {
	test('the lock directory is created on first use, private to its owner', function () {
		$backend = new FileBackend($this->dir . '/nested');
		$key     = Key::named('poller.1');

		expect(file_claim($this, $backend, $key)?->expiresAt)->toBeNull()
			->and(decoct(fileperms($this->dir . '/nested') & 0777))->toBe(decoct(0700 & ~umask()))
			->and(is_file($this->dir . '/nested/' . $backend->fileName($key)))->toBeTrue();
	});

	test('one exclusive holder at a time, even inside one process', function () {
		$backend = new FileBackend($this->dir);
		$a       = Key::named('poller.1');
		$b       = Key::named('poller.1');

		expect(file_claim($this, $backend, $a))->not->toBeNull()
			->and(file_claim($this, $backend, $a))->not->toBeNull()
			->and(file_claim($this, $backend, $b))->toBeNull()
			->and($backend->holds($a))->toBeTrue()
			->and($backend->holds($b))->toBeFalse()
			->and($backend->renew($a, 5.0)?->expiresAt)->toBeNull()
			->and($backend->renew($b, 5.0))->toBeNull()
			->and($backend->release($b))->toBeFalse()
			->and($backend->release($a))->toBeTrue()
			->and($backend->release($a))->toBeFalse()
			->and(file_claim($this, $backend, $b))->not->toBeNull();
	});

	test('another backend on the same directory sees the same locks', function () {
		file_claim($this, new FileBackend($this->dir), Key::named('poller.1'));

		expect(file_claim($this, new FileBackend($this->dir . '/'), Key::named('poller.1')))->toBeNull();
	});

	test('waiting for a free lock takes it', function () {
		$backend = new FileBackend($this->dir);

		expect(file_claim($this, $backend, Key::named('poller.1'), wait: Wait::yes()))->not->toBeNull()
			->and(file_claim($this, $backend, Key::named('poller.1')))->toBeNull();
	});

	test('shared holders keep an exclusive claim out', function () {
		$backend = new FileBackend($this->dir);
		$r1      = Key::named('graph');
		$r2      = Key::named('graph');
		$w       = Key::named('graph');

		expect(file_claim($this, $backend, $r1, Mode::Shared))->not->toBeNull()
			->and(file_claim($this, $backend, $r2, Mode::Shared, Wait::yes()))->not->toBeNull()
			->and(file_claim($this, $backend, $w))->toBeNull();

		$backend->release($r1);
		$backend->release($r2);

		expect(file_claim($this, $backend, $w))->not->toBeNull()
			->and(file_claim($this, $backend, $r1, Mode::Shared))->toBeNull();
	});

	test('a sole shared holder turns exclusive and back, and a failed upgrade keeps it shared', function () {
		$backend = new FileBackend($this->dir);
		$a       = Key::named('graph');
		$b       = Key::named('graph');
		$c       = Key::named('graph');

		file_claim($this, $backend, $a, Mode::Shared);

		expect(file_claim($this, $backend, $a))->not->toBeNull()
			->and(file_claim($this, $backend, $b, Mode::Shared))->toBeNull()
			->and(file_claim($this, $backend, $a, Mode::Shared))->not->toBeNull()
			->and(file_claim($this, $backend, $b, Mode::Shared))->not->toBeNull()
			->and(file_claim($this, $backend, $a))->toBeNull();

		$backend->release($b);

		expect($backend->holds($a))->toBeTrue()
			->and(file_claim($this, $backend, $c))->toBeNull();
	});

	test('an existing lock file is reused as it is', function () {
		$backend = new FileBackend($this->dir);
		$key     = Key::named('poller.1');
		mkdir($this->dir, 0700);
		file_put_contents($this->dir . '/' . $backend->fileName($key), 'kept');

		file_claim($this, $backend, $key);

		expect(file_get_contents($this->dir . '/' . $backend->fileName($key)))->toBe('kept');
	});

	test('a program started while the lock is held does not keep it once the holder is gone', function () {
		$backend = new FileBackend($this->dir);
		$key     = Key::named('poller.1');
		file_claim($this, $backend, $key);

		$child = proc_open(['sleep', '5'], [], $pipes);

		try {
			// the holder dies without unlocking: only its descriptor goes away
			$handle = (new ReflectionProperty(FileBackend::class, 'open'))->getValue($backend)[$key]['handle'];
			fclose($handle);
			$this->held = [];

			expect(file_claim($this, new FileBackend($this->dir), Key::named('poller.1')))->not->toBeNull();
		} finally {
			proc_terminate($child, 9);
			proc_close($child);
		}
	});
})->skipOnWindows();

describe('a lock directory that cannot be used', function () {
	test('a directory that cannot be created is unusable', function () {
		file_put_contents($this->dir, 'a file');

		expect(fn () => (new FileBackend($this->dir . '/locks'))->claim(Key::named('poller.1'), Mode::Exclusive, Wait::no(), null))
			->toThrow(LockBackendFailure::class, 'Cannot create the lock directory "' . $this->dir . '/locks": mkdir(');
	});

	test('a group-writable lock directory owned by an expected user is unusable, not tampering', function (int $mode) {
		mkdir($this->dir, 0700);
		chmod($this->dir, $mode);
		$owner = fileowner($this->dir);

		expect(fn () => (new FileBackend($this->dir, $owner, $owner + 2))->claim(Key::named('poller.1'), Mode::Exclusive, Wait::no(), null))
			->toThrow(LockBackendFailure::class, sprintf('The lock directory "%s" is writable by its group (mode %o); remove that with chmod g-w.', $this->dir, $mode));
	})->with(['rwxrwx---' => 0770, 'rwx-w----' => 0720]);

	test('a group-writable lock directory owned by an unexpected user is unusable, not tampering', function () {
		mkdir($this->dir, 0700);
		chmod($this->dir, 0770);
		$owner = file_non_root_owner($this->dir);

		expect(fn () => (new FileBackend($this->dir, $owner + 1, $owner + 2))->claim(Key::named('poller.1'), Mode::Exclusive, Wait::no(), null))
			->toThrow(LockBackendFailure::class, 'belongs to uid ' . $owner);
	});

	// A run as root (sudo php poller.php --force) on a cache directory that root
	// owns but the service user's group can write to finds the service user's
	// lock directory: an ownership mismatch, not an attack.
	test('a lock directory owned by an unexpected user is unusable, not tampering', function () {
		mkdir($this->dir, 0700);
		$owner = file_non_root_owner($this->dir);

		expect(fn () => (new FileBackend($this->dir, $owner + 1, $owner + 2))->claim(Key::named('poller.1'), Mode::Exclusive, Wait::no(), null))
			->toThrow(LockBackendFailure::class, sprintf('The lock directory "%s" belongs to uid %d, which is neither root, the running user nor the service user.', $this->dir, $owner));
	});

	test('a lock directory that cannot be entered is unusable', function () {
		mkdir($this->dir, 0600);

		expect(fn () => (new FileBackend($this->dir))->claim(Key::named('poller.1'), Mode::Exclusive, Wait::no(), null))
			->toThrow(LockBackendFailure::class, 'Cannot enter the lock directory "' . $this->dir . '": chdir(');
	})->skip(fn () : bool => posix_geteuid() === 0, 'root enters every directory');

	test('a lock file that cannot be read is unusable', function () {
		$backend = new FileBackend($this->dir);
		$key     = Key::named('poller.1');
		$path    = $this->dir . '/' . $backend->fileName($key);
		mkdir($this->dir, 0700);
		touch($path);
		chmod($path, 0200);

		expect(fn () => $backend->claim($key, Mode::Exclusive, Wait::no(), null))
			->toThrow(LockBackendFailure::class, 'Cannot open the lock file "' . $path . '": fopen(');
	})->skip(fn () : bool => posix_geteuid() === 0, 'root reads every file');

	test('a lock file that cannot be created is unusable', function () {
		mkdir($this->dir, 0500);
		$backend = new FileBackend($this->dir);

		expect(fn () => $backend->claim(Key::named('poller.1'), Mode::Exclusive, Wait::no(), null))
			->toThrow(LockBackendFailure::class, 'Cannot open the lock file');
	})->skip(fn () : bool => posix_geteuid() === 0, 'root writes every directory');

	test('a user who does not own the lock directory never creates a file in it', function () {
		mkdir($this->dir, 0700);
		$owner   = fileowner($this->dir);
		$backend = new FileBackend($this->dir, $owner, $owner + 7);
		$key     = Key::named('poller.1');

		expect(fn () => $backend->claim($key, Mode::Exclusive, Wait::no(), null))
			->toThrow(LockBackendFailure::class, 'The lock file "' . $this->dir . '/' . $backend->fileName($key) . '" does not exist, and only the owner of the lock directory creates lock files.')
			->and(glob($this->dir . '/*'))->toBe([])
			->and($backend->holds($key))->toBeFalse();
	});
})->skipOnWindows();

describe('a lock directory that can still be used', function () {
	test('a lock directory others can only read is accepted', function () {
		mkdir($this->dir, 0755);
		chmod($this->dir, 0755);

		expect(file_claim($this, new FileBackend($this->dir), Key::named('poller.1')))->not->toBeNull();
	});

	test('a lock directory owned by the service user is accepted for another running user', function () {
		mkdir($this->dir, 0700);
		$owner   = fileowner($this->dir);
		$backend = new FileBackend($this->dir, $owner, $owner + 9);
		touch($this->dir . '/' . $backend->fileName(Key::named('poller.1')));

		expect(file_claim($this, $backend, Key::named('poller.1')))->not->toBeNull();
	});

	test('a user who does not own the lock directory still locks an existing lock file', function () {
		mkdir($this->dir, 0700);
		$owner   = fileowner($this->dir);
		$owned   = new FileBackend($this->dir, $owner, $owner);
		$visitor = new FileBackend($this->dir, $owner, $owner + 7);
		$first   = Key::named('poller.1');
		file_claim($this, $owned, $first);
		$owned->release($first);

		expect(file_claim($this, $visitor, Key::named('poller.1')))->not->toBeNull()
			->and(file_claim($this, $owned, Key::named('poller.1')))->toBeNull();
	});
})->skipOnWindows();

describe('tampering', function () {
	test('a lock directory that is a link is tampering', function () {
		mkdir($this->base . '/real', 0700);
		symlink($this->base . '/real', $this->dir);

		expect(fn () => (new FileBackend($this->dir))->claim(Key::named('poller.1'), Mode::Exclusive, Wait::no(), null))
			->toThrow(LockTampered::class, 'The lock directory "' . $this->dir . '" is a symbolic link.')
			->and(glob($this->base . '/real/*'))->toBe([]);
	});

	test('a lock directory everyone can write to is tampering, whoever owns it', function (int $mode) {
		mkdir($this->dir, 0700);
		chmod($this->dir, $mode);
		$owner = fileowner($this->dir);

		expect(fn () => (new FileBackend($this->dir, $owner + 1, $owner + 2))->claim(Key::named('poller.1'), Mode::Exclusive, Wait::no(), null))
			->toThrow(LockTampered::class, sprintf('The lock directory "%s" is writable by others (mode %o).', $this->dir, $mode));
	})->with(['rwx---rwx' => 0707, 'rwxrwxrwx' => 0777, 'rwx----w-' => 0702]);

	test('a lock file planted as a link is tampering', function () {
		$backend = new FileBackend($this->dir);
		$key     = Key::named('poller.1');
		mkdir($this->dir, 0700);
		symlink($this->base . '/target', $this->dir . '/' . $backend->fileName($key));
		error_clear_last();

		expect(fn () => $backend->claim($key, Mode::Exclusive, Wait::no(), null))
			->toThrow(LockTampered::class, 'The lock file "' . $this->dir . '/' . $backend->fileName($key) . '" is not a regular file.')
			->and(file_exists($this->base . '/target'))->toBeFalse()
			->and($backend->holds($key))->toBeFalse()
			->and(error_get_last())->toBeNull();
	});

	test('a lock path that is a pipe or a directory is tampering and never blocks', function (Closure $plant) {
		$backend = new FileBackend($this->dir);
		$key     = Key::named('poller.1');
		$path    = $this->dir . '/' . $backend->fileName($key);
		mkdir($this->dir, 0700);
		$plant($path);

		expect(fn () => $backend->claim($key, Mode::Exclusive, Wait::no(), null))
			->toThrow(LockTampered::class, 'The lock file "' . $path . '" is not a regular file.');
	})->with([
		'pipe'      => static fn (string $path) : bool => posix_mkfifo($path, 0600),
		'directory' => static fn (string $path) : bool => mkdir($path),
	]);
})->skipOnWindows();

describe('checking a path before it is used', function () {
	test('work runs inside the directory only while it is the directory that was checked', function () {
		mkdir($this->dir, 0700);
		mkdir($this->base . '/other', 0700);
		$checked = lstat($this->dir);
		$cwd     = getcwd();

		expect(FileBackend::inside($this->dir, $checked, static fn () : string => (string) getcwd()))->toBe(realpath($this->dir))
			->and(getcwd())->toBe($cwd)
			->and(fn () => FileBackend::inside($this->base . '/other', $checked, static fn () : string => 'ran'))
			->toThrow(LockTampered::class, 'The lock directory "' . $this->base . '/other" changed while it was being entered.')
			->and(getcwd())->toBe($cwd)
			->and(fn () => FileBackend::inside($this->dir, $checked, static fn () => throw new RuntimeException('inner')))
			->toThrow(RuntimeException::class, 'inner')
			->and(getcwd())->toBe($cwd);
	});

	test('a working directory that has gone is not swapped for a guessed one', function () {
		mkdir($this->dir, 0700);
		mkdir($this->base . '/gone', 0700);
		$checked = lstat($this->dir);
		chdir($this->base . '/gone');
		rmdir($this->base . '/gone');

		if (getcwd() !== false) {
			$this->markTestSkipped('This system still reports a working directory that was removed.');
		}

		expect(FileBackend::inside($this->dir, $checked, static fn () : string => 'ran'))->toBe('ran')
			->and(getcwd())->toBe(realpath($this->dir));
	});

	test('a handle matches a path only while the path names that regular file', function () {
		mkdir($this->dir, 0700);
		$path  = $this->dir . '/file';
		$other = $this->dir . '/other';
		file_put_contents($path, '');
		file_put_contents($other, '');
		$handle = fopen($path, 'r');

		expect(FileBackend::sameFile($handle, $path))->toBeTrue();

		rename($other, $path);
		expect(FileBackend::sameFile($handle, $path))->toBeFalse();

		unlink($path);
		expect(FileBackend::sameFile($handle, $path))->toBeFalse();
		fclose($handle);

		$moved  = $this->dir . '/moved';
		$handle = fopen($this->dir . '/second', 'c');
		rename($this->dir . '/second', $moved);
		symlink($moved, $this->dir . '/second');
		expect(FileBackend::sameFile($handle, $this->dir . '/second'))->toBeFalse();
		fclose($handle);

		$directory = fopen($this->dir, 'r');
		expect(FileBackend::sameFile($directory, $this->dir))->toBeFalse();
		fclose($directory);
	});

	test('a lock file is opened only while its name still points to a regular file', function () {
		mkdir($this->dir, 0700);
		$file = $this->dir . '/file';
		$pipe = $this->dir . '/pipe';
		file_put_contents($file, '');
		posix_mkfifo($pipe, 0600);
		$streams = count(get_resources('stream'));
		$handle  = FileBackend::openRegular($file, 'shown');

		expect(fstat($handle)['ino'])->toBe(fileinode($file));
		fclose($handle);

		// A pipe swapped in after the checks opens without blocking but is refused
		expect(fn () => FileBackend::openRegular($pipe, 'shown'))->toThrow(LockTampered::class, 'The lock file "shown" changed while it was being opened.')
			->and(count(get_resources('stream')))->toBe($streams)
			->and(fn () => FileBackend::openRegular($this->dir . '/missing', 'shown'))->toThrow(LockBackendFailure::class, 'Cannot open the lock file "shown": ');
	});

	test('a lock file is opened for writing when the user may write it', function () {
		mkdir($this->dir, 0700);
		$file = $this->dir . '/file';
		file_put_contents($file, 'kept');

		// NFS emulates flock() with fcntl() locks, and an exclusive one needs a writable descriptor.
		$handle = FileBackend::openRegular($file, 'shown');

		expect(stream_get_meta_data($handle)['mode'])->toContain('+')
			->and(flock($handle, LOCK_EX | LOCK_NB))->toBeTrue()
			->and(file_get_contents($file))->toBe('kept');
		fclose($handle);
	});

	test('a lock file the user may not write is opened read-only', function () {
		if (posix_geteuid() === 0) {
			$this->markTestSkipped('root may write any file, so the read-only fallback cannot be reached.');
		}

		mkdir($this->dir, 0700);
		$file = $this->dir . '/file';
		file_put_contents($file, '');
		chmod($file, 0400);
		$handle = FileBackend::openRegular($file, 'shown');

		expect(stream_get_meta_data($handle)['mode'])->not->toContain('+')
			->and(flock($handle, LOCK_EX | LOCK_NB))->toBeTrue();
		fclose($handle);
	});

	test('a program started while a read-only lock file is open does not keep its lock', function () {
		if (posix_geteuid() === 0) {
			$this->markTestSkipped('root may write any file, so the read-only fallback cannot be reached.');
		}

		mkdir($this->dir, 0700);
		$file = $this->dir . '/file';
		file_put_contents($file, '');
		chmod($file, 0400);
		$handle = FileBackend::openRegular($file, 'shown');
		flock($handle, LOCK_EX | LOCK_NB);

		// Linux lists what a program inherited. The mutation run needs this check: its
		// file wrapper turns every flock() into a shared lock, so the one below always works there.
		if (is_dir('/proc/self/fd')) {
			$lister = proc_open(['ls', '-l', '/proc/self/fd'], [1 => ['pipe', 'w']], $output);
			$opened = stream_get_contents($output[1]);
			fclose($output[1]);

			expect(proc_close($lister))->toBe(0)
				->and($opened)->toContain('/proc/')
				->and($opened)->not->toContain($file);
		}

		$child = proc_open(['sleep', '5'], [], $pipes);

		try {
			// closed without unlocking, so a copy of the descriptor in the program would keep the lock
			fclose($handle);
			$other = FileBackend::openRegular($file, 'shown');

			expect(flock($other, LOCK_EX | LOCK_NB))->toBeTrue();
			fclose($other);
		} finally {
			proc_terminate($child, 9);
			proc_close($child);
		}
	});
})->skipOnWindows();
