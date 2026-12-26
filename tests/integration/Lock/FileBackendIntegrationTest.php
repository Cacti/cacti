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

/*
 * The file lock store against a hostile lock directory, with real processes:
 * a link planted in place of a lock file, a directory other users can write
 * to, and a lock path swapped between a file and a link while another
 * process keeps taking the lock.
 */

use Cacti\Lock\Backend\FileBackend;
use Cacti\Lock\Exception\LockBackendFailure;
use Cacti\Lock\Exception\LockError;
use Cacti\Lock\Exception\LockTampered;
use Cacti\Lock\Key;
use Cacti\Lock\Mode;
use Cacti\Lock\Wait;
use Cacti\Tests\Helpers\Lock\LockProcess;

require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/Helpers/Lock/Autoload.php';

// The setup below needs POSIX modes, so it skips itself on Windows before it
// runs; a ->skipOnWindows() on the tests would only be checked after it.
beforeEach(function () {
	if (PHP_OS_FAMILY === 'Windows') {
		test()->markTestSkipped('POSIX file system semantics');
	}

	$this->base   = sys_get_temp_dir() . '/cacti-flock-safety-' . bin2hex(random_bytes(6));
	$this->locks  = $this->base . '/locks';
	$this->victim = $this->base . '/victim';
	mkdir($this->locks, 0700, true);
	mkdir($this->victim, 0700);
	$this->env = ['CACTI_LOCK_FLOCK_DIR' => $this->locks];
});

afterEach(function () {
	LockProcess::stopAll();

	exec('rm -rf ' . escapeshellarg($this->base));
});

test('a process refuses a lock file planted as a link and never creates the link target', function () {
	$path = $this->locks . '/' . (new FileBackend($this->locks))->fileName(Key::named('poller.1'));
	symlink($this->victim . '/planted', $path);

	$holder = LockProcess::holder('file', 'poller.1', 'try', 0, env: $this->env);

	expect($holder->wait())->toBe(4)
		->and($holder->output())->toContain('LockTampered: The lock file')
		->and($holder->output())->toContain('is not a regular file')
		->and(file_exists($this->victim . '/planted'))->toBeFalse();
});

test('a process refuses a lock directory that other users can write to', function () {
	chmod($this->locks, 0777);

	$holder = LockProcess::holder('file', 'poller.1', 'try', 0, env: $this->env);

	expect($holder->wait())->toBe(4)
		->and($holder->output())->toContain('LockTampered')
		->and($holder->output())->toContain('is writable by others (mode 777)')
		->and(glob($this->locks . '/*'))->toBe([]);
});

test('a claim uses the regular file restored by another process after a link was resolved', function () {
	$backend = new FileBackend($this->locks);
	$key     = Key::named('poller.1');
	$path    = realpath($this->locks) . '/' . $backend->fileName($key);
	$target  = $this->victim . '/target';
	touch($target);
	touch($path . '.new');
	symlink($target, $path);

	// A rename in this process would also invalidate PHP's cached resolution.
	expect(realpath($path))->toBe(realpath($target));
	$restore = new LockProcess([PHP_BINARY, '-r', 'exit(rename($argv[1], $argv[2]) ? 0 : 1);', $path . '.new', $path]);
	expect($restore->wait())->toBe(0, $restore->output());

	expect($backend->claim($key, Mode::Exclusive, Wait::no(), null))->not->toBeNull();
	expect($backend->release($key))->toBeTrue();
});

test('a lock path swapped for a link after the check is never locked through the link', function () {
	$backend = new FileBackend($this->locks);
	$path    = $this->locks . '/' . $backend->fileName(Key::named('poller.1'));
	$target  = $this->victim . '/target';
	file_put_contents($target, '');
	$targetInode = fileinode($target);
	$open        = new ReflectionProperty(FileBackend::class, 'open');

	$swapper = new LockProcess([PHP_BINARY, dirname(__DIR__, 2) . '/fixtures/Lock/lock_path_swapper.php', $path, $target, '60']);
	expect($swapper->waitFor('READY'))->toBeTrue($swapper->output());
	preg_match('/READY (\d+)/', $swapper->output(), $ready);
	$fileInode = (int) $ready[1];

	$taken      = [];
	$tampering  = [];
	$openFailed = [];
	$deadline   = microtime(true) + 30;
	$sampled    = 0;
	$bothSeenAt = null;

	// Keep trying until both a lock on the real file and a refusal of the link
	// have been seen, however slowly this process runs (coverage, busy host),
	// then keep sampling for at least 1.5 s and 2,000 claims so the checks
	// below cover many swaps.
	while (microtime(true) < $deadline && $swapper->running()) {
		if ($bothSeenAt === null && $taken !== [] && $tampering !== []) {
			$bothSeenAt = microtime(true);
		}

		if ($bothSeenAt !== null && microtime(true) - $bothSeenAt >= 1.5 && $sampled >= 2000) {
			break;
		}

		$sampled += $bothSeenAt === null ? 0 : 1;
		$key      = Key::named('poller.1');

		try {
			if ($backend->claim($key, Mode::Exclusive, Wait::no(), null) !== null) {
				$taken[] = fstat($open->getValue($backend)[$key]['handle'])['ino'];
				$backend->release($key);
			}
		} catch (LockTampered $e) {
			$tampering[str_replace($path, '…', $e->getMessage())] = true;
		} catch (LockBackendFailure $e) {
			// Some shared file systems (bind mounts) can show a rename as a brief
			// gap; that is tolerated on top of the refusals, never instead of them.
			$openFailed[(string) preg_replace('/": .*$/s', '"', str_replace($path, '…', $e->getMessage()))] = true;
		}
	}

	$swapper->kill();

	expect($taken)->not->toBeEmpty('No claim landed on the regular file within 30 seconds of swapping')
		->and(array_keys($tampering))->not->toBeEmpty('No claim was refused for the link within 30 seconds of swapping')
		->and($sampled)->toBeGreaterThanOrEqual(2000, 'Fewer than 2,000 claims were sampled after both outcomes within 30 seconds')
		->and(array_diff(array_keys($tampering), ['The lock file "…" is not a regular file.', 'The lock file "…" changed while it was being opened.']))->toBe([])
		->and(array_diff(array_keys($openFailed), ['Cannot open the lock file "…"']))->toBe([])
		->and(array_unique($taken))->toBe([$fileInode])
		->and(in_array($targetInode, $taken, true))->toBeFalse();
});

test('root never creates a file in the service user\'s lock directory, even through a planted link', function () {
	$base = (getenv('CACTI_LOCK_CACHE_DIR') ?: sys_get_temp_dir()) . '/root-no-create-' . bin2hex(random_bytes(4));
	$dir  = $base . '/locks';
	$safe = $base . '/root-only';
	mkdir($dir, 0700, true);
	mkdir($safe, 0700);
	chown($dir, 65534);
	clearstatcache();

	if (fileowner($dir) !== 65534) {
		exec('rm -rf ' . escapeshellarg($base));
		test()->markTestSkipped('this file system keeps root as the owner');
	}

	$backend = new FileBackend($dir, 65534);
	$path    = $dir . '/' . $backend->fileName(Key::named('poller.1'));

	try {
		// a missing lock file is not created
		expect(fn () => $backend->claim(Key::named('poller.1'), Mode::Exclusive, Wait::no(), null))
			->toThrow(LockBackendFailure::class, 'does not exist, and only the owner of the lock directory creates lock files')
			->and(glob($dir . '/*'))->toBe([]);

		// a dangling link is refused and its target never appears
		symlink($safe . '/created', $path);

		expect(fn () => $backend->claim(Key::named('poller.1'), Mode::Exclusive, Wait::no(), null))->toThrow(LockTampered::class)
			->and(file_exists($safe . '/created'))->toBeFalse();

		unlink($path);

		// nor while the path keeps changing between a missing file and the link
		$swapper = new LockProcess([PHP_BINARY, dirname(__DIR__, 2) . '/fixtures/Lock/lock_path_swapper.php', $path, $safe . '/created', '2', 'missing']);
		expect($swapper->waitFor('READY'))->toBeTrue($swapper->output());

		while ($swapper->running()) {
			$key = Key::named('poller.1');

			try {
				$backend->claim($key, Mode::Exclusive, Wait::no(), null) === null || $backend->release($key);
			} catch (LockError) {
				// refused, as it should be
			}
		}

		expect(file_exists($safe . '/created'))->toBeFalse();
	} finally {
		exec('rm -rf ' . escapeshellarg($base));
	}
})->group('root')->skip(fn () : bool => posix_geteuid() !== 0, 'Needs root');
