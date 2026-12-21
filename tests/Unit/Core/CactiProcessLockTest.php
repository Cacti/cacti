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

declare(strict_types = 1);

use Cacti\Lock\Backend\MemoryBackend;
use Cacti\Lock\Locker;

require_once dirname(__DIR__, 3) . '/lib/CactiProcessLock.php';

test('task keys are deterministic and preserve field boundaries', function () {
	$key = CactiProcessLock::key('poller', 'child', 7);

	expect($key)->toBe(CactiProcessLock::key('poller', 'child', 7))
		->and($key)->toStartWith('cacti.process.')
		->and(strlen($key))->toBe(78)
		->and($key)->not->toBe(CactiProcessLock::key('poller:child', '7', 0))
		->and($key)->not->toBe(CactiProcessLock::key('poller', 'child', 8));
});

describe('with an in-memory locker', function () {
	test('only one owner can hold a task lock at a time', function () {
		$factory = new Locker(new MemoryBackend());
		$first   = new CactiProcessLock($factory, 'poller', 'master', 0);
		$second  = new CactiProcessLock($factory, 'poller', 'master', 0);

		expect($first->acquire())->toBeTrue()
			->and($second->acquire())->toBeFalse();

		$first->release();

		expect($second->acquire())->toBeTrue();

		$second->release();
	});

	test('a caller that still passes the connection keeps working', function () {
		$connection = new PDO('sqlite::memory:');
		$lock       = new CactiProcessLock(new Locker(new MemoryBackend()), 'poller', 'master', 0, $connection);

		expect($lock->acquire())->toBeTrue();

		$lock->release();
	});
});

describe('on a PDO connection', function () {
	test('locks use the declared schema and release ownership', function () {
		$connection = new PDO('sqlite::memory:');
		$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

		$first  = CactiProcessLock::fromPdo($connection, 'reports', 'master', 0);
		$second = CactiProcessLock::fromPdo($connection, 'reports', 'master', 0);

		expect($connection->getAttribute(PDO::ATTR_ERRMODE))->toBe(PDO::ERRMODE_SILENT)
			->and($first->acquire())->toBeTrue()
			->and($connection->getAttribute(PDO::ATTR_ERRMODE))->toBe(PDO::ERRMODE_SILENT)
			->and($connection->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'process_locks'")->fetchColumn())->toBe(CactiProcessLock::TABLE)
			->and($second->acquire())->toBeFalse();

		$first->release();

		expect($connection->getAttribute(PDO::ATTR_ERRMODE))->toBe(PDO::ERRMODE_SILENT)
			->and($second->acquire())->toBeTrue();

		$second->release();

		expect($connection->getAttribute(PDO::ATTR_ERRMODE))->toBe(PDO::ERRMODE_SILENT);
	});

	test('locks expire after the declared lifetime so a crashed holder is recovered', function () {
		$connection = new PDO('sqlite::memory:');
		$first      = CactiProcessLock::fromPdo($connection, 'poller', 'child', 3);

		expect($first->acquire())->toBeTrue();

		$expiry = (int) $connection->query('SELECT key_expiration FROM process_locks')->fetchColumn();

		expect($expiry - time())->toBeGreaterThanOrEqual(CactiProcessLock::TTL)->toBeLessThanOrEqual(CactiProcessLock::TTL + 2);

		// The holder dies without releasing: the row stays until it expires.
		$connection->exec('UPDATE process_locks SET key_expiration = ' . time());

		$next = CactiProcessLock::fromPdo($connection, 'poller', 'child', 3);

		expect($next->acquire())->toBeTrue();

		$next->release();
	});

	test('a process lock lasts as long as its caller asks', function (array $ttl, int $seconds) {
		$connection = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
		$lock       = CactiProcessLock::fromPdo($connection, 'plugin', 'thold', 0, ...$ttl);
		$start      = time();

		expect($lock->acquire())->toBeTrue();

		$left = (int) $connection->query('SELECT key_expiration FROM process_locks')->fetchColumn() - $start;

		expect($left)->toBeGreaterThanOrEqual($seconds)->toBeLessThanOrEqual($seconds + 10);
	})->with([
		'default' => [[], CactiProcessLock::TTL],
		'its own' => [[900], 900],
	]);
});

test('the process lock no longer depends on an external lock library', function () {
	$source = file_get_contents(dirname(__DIR__, 3) . '/lib/CactiProcessLock.php');

	expect($source)->not->toContain('Symfony');
});

test('nothing in Cacti or its tests uses the Symfony lock component', function () {
	$root  = dirname(__DIR__, 3);
	$found = [];
	// Third-party code and the separately installed plugin harness are not Cacti's.
	$skip  = ['.git', 'cache', 'include/vendor', 'node_modules', 'plugins', 'tests/tools/plugin-harness', 'vendor'];
	$tree  = new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
		static fn (SplFileInfo $file) : bool => !in_array(substr($file->getPathname(), strlen($root) + 1), $skip, true),
	);

	foreach (new RecursiveIteratorIterator($tree) as $file) {
		if ($file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'Symfony\\' . 'Component\\Lock')) {
			$found[] = substr($file->getPathname(), strlen($root) + 1);
		}
	}

	$composer = json_decode((string) file_get_contents($root . '/composer.json'), true);

	expect($found)->toBe([])
		->and($composer['require'])->not->toHaveKey('symfony/lock')
		->and($composer['require-dev'] ?? [])->not->toHaveKey('symfony/lock');
});
