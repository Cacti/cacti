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

use Cacti\Lock\Backend\NamedLockBackend;
use Cacti\Lock\Exception\LockBackendFailure;
use Cacti\Lock\Exception\LockMisuse;
use Cacti\Lock\Key;
use Cacti\Lock\Mode;
use Cacti\Lock\Wait;
use Cacti\Tests\Helpers\Lock\NamedLockServer;

require_once dirname(__DIR__, 3) . '/Helpers/Lock/Autoload.php';

mutates(NamedLockBackend::class);

beforeEach(function () {
	NamedLockServer::$owners = [];
});

test('named locks need a MySQL or MariaDB connection and a sane wait', function (Closure $build, string $message) {
	expect($build)->toThrow(LockMisuse::class, $message);
})->with([
	'sqlite connection' => [fn () => new NamedLockBackend(new PDO('sqlite::memory:')), 'Named locks need a MySQL or MariaDB connection, not "sqlite".'],
	'negative wait'     => [fn () => new NamedLockBackend(new NamedLockServer(), -1), 'The longest named lock wait cannot be negative.'],
]);

test('the named lock backend can wait but neither shares nor expires', function () {
	$capabilities = (new NamedLockBackend(new NamedLockServer()))->capabilities();

	expect([$capabilities->shared, $capabilities->blocking, $capabilities->expiring])->toBe([false, true, false]);
});

describe('server names', function () {
	test('server names carry the database, so installs sharing a server do not collide', function () {
		$main          = new NamedLockServer();
		$other         = new NamedLockServer();
		$other->schema = 'cacti_other';
		$none          = new NamedLockServer();
		$none->schema  = null;

		expect((new NamedLockBackend($main))->serverName(Key::named('poller.1')))->toBe('cacti_main.poller.1')
			->and((new NamedLockBackend($other))->serverName(Key::named('poller.1')))->toBe('cacti_other.poller.1')
			->and((new NamedLockBackend($none))->serverName(Key::named('poller.1')))->toBe('.poller.1');
	});

	test('server names longer than 64 characters are hashed to 64', function () {
		$backend = new NamedLockBackend(new NamedLockServer());
		$fits    = str_repeat('n', 64 - strlen('cacti_main.'));
		$long    = $fits . 'n';

		expect($backend->serverName(Key::named($fits)))->toBe('cacti_main.' . $fits)
			->and($backend->serverName(Key::named($long)))->toBe('cacti.lock.' . substr(hash('sha256', 'cacti_main.' . $long), 0, 53))
			->and(strlen($backend->serverName(Key::named($long))))->toBe(64);
	});

	test('a lock taken through another database does not block this one', function () {
		$main                = new NamedLockBackend(new NamedLockServer());
		$otherServer         = new NamedLockServer();
		$otherServer->schema = 'cacti_other';
		$other               = new NamedLockBackend($otherServer);
		$a                   = Key::named('poller.1');
		$b                   = Key::named('poller.1');

		expect($other->claim($a, Mode::Exclusive, Wait::no(), null))->not->toBeNull()
			->and($main->claim($b, Mode::Exclusive, Wait::no(), null))->not->toBeNull();

		$other->release($a);
		$main->release($b);
	});
});

describe('claiming and releasing', function () {
	test('a free name is taken without waiting and held by this connection', function () {
		$server  = new NamedLockServer();
		$backend = new NamedLockBackend($server);
		$key     = Key::named('poller.1');

		expect($backend->claim($key, Mode::Exclusive, Wait::no(), 30.0)?->expiresAt)->toBeNull()
			->and($server->requests)->toBe([['cacti_main.poller.1', 0]])
			->and(NamedLockServer::$owners)->toBe(['cacti_main.poller.1' => $server->connection])
			->and($backend->holds($key))->toBeTrue()
			->and($backend->renew($key, 30.0))->not->toBeNull()
			->and($backend->renew($key, 30.0)?->expiresAt)->toBeNull();

		$backend->release($key);
	});

	test('another connection gets the name only after release', function () {
		$first  = new NamedLockBackend(new NamedLockServer());
		$second = new NamedLockBackend(new NamedLockServer());
		$a      = Key::named('poller.1');
		$b      = Key::named('poller.1');

		$first->claim($a, Mode::Exclusive, Wait::no(), null);

		expect($second->claim($b, Mode::Exclusive, Wait::no(), null))->toBeNull()
			->and($second->holds($b))->toBeFalse()
			->and($second->renew($b, 5.0))->toBeNull()
			->and($first->release($a))->toBeTrue()
			->and($first->release($a))->toBeFalse()
			->and(NamedLockServer::$owners)->toBe([])
			->and($second->claim($b, Mode::Exclusive, Wait::no(), null))->not->toBeNull();

		$second->release($b);
	});

	test('two keys on one connection exclude each other, although the server would nest them', function () {
		$server = new NamedLockServer();
		$first  = new NamedLockBackend($server);
		$a      = Key::named('poller.1');
		$b      = Key::named('poller.1');

		$first->claim($a, Mode::Exclusive, Wait::no(), null);
		$first->claim($a, Mode::Exclusive, Wait::no(), null);

		$second = new NamedLockBackend($server);

		expect($second->claim($b, Mode::Exclusive, Wait::no(), null))->toBeNull()
			->and(count($server->requests))->toBe(1)
			->and($second->release($b))->toBeFalse()
			->and($first->holds($a))->toBeTrue();

		$first->release($a);

		expect($second->claim($b, Mode::Exclusive, Wait::no(), null))->not->toBeNull();

		$second->release($b);
	});

	test('one connection can hold several names', function () {
		$backend = new NamedLockBackend(new NamedLockServer());
		$a       = Key::named('poller.1');
		$b       = Key::named('poller.2');

		$backend->claim($a, Mode::Exclusive, Wait::no(), null);
		$backend->claim($b, Mode::Exclusive, Wait::no(), null);
		$backend->release($a);

		expect($backend->holds($a))->toBeFalse()
			->and($backend->holds($b))->toBeTrue();

		$backend->release($b);
	});

	test('the connection keeps its error mode', function () {
		$server = new NamedLockServer();
		$server->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
		$backend = new NamedLockBackend($server);
		$key     = Key::named('poller.1');

		$backend->claim($key, Mode::Exclusive, Wait::no(), null);
		$backend->holds($key);
		$backend->release($key);

		expect($server->getAttribute(PDO::ATTR_ERRMODE))->toBe(PDO::ERRMODE_SILENT);
	});
});

describe('waiting', function () {
	test('waiting lets the server wait up to the longest wait', function () {
		$server = new NamedLockServer();
		$one    = Key::named('poller.1');
		$two    = Key::named('poller.2');

		(new NamedLockBackend($server))->claim($one, Mode::Exclusive, Wait::yes(), null);
		(new NamedLockBackend($server, 7))->claim($two, Mode::Exclusive, Wait::yes(), null);

		(new NamedLockBackend($server, 0))->claim(Key::named('poller.3'), Mode::Exclusive, Wait::yes(), null);

		expect($server->requests)->toBe([['cacti_main.poller.1', 31536000], ['cacti_main.poller.2', 7], ['cacti_main.poller.3', 0]]);

		NamedLockServer::$owners = [];
	});

	test('a wait the server gives up on is held elsewhere, and a server error is a backend failure', function () {
		$server               = new NamedLockServer();
		$server->forcedAnswer = 0;

		expect((new NamedLockBackend($server, 1))->claim(Key::named('poller.1'), Mode::Exclusive, Wait::yes(), null))->toBeNull();

		$server->forcedAnswer = null;
		$server->answersNull  = true;
		$backend              = new NamedLockBackend($server);
		$key                  = Key::named('poller.1');

		expect(fn () => $backend->claim($key, Mode::Exclusive, Wait::no(), null))->toThrow(LockBackendFailure::class, 'The database server could not take the named lock "cacti_main.poller.1".')
			->and($backend->holds($key))->toBeFalse();
	});
});

describe('names the server forgot', function () {
	test('a name the server released behind the backend is taken from the server again', function () {
		$server  = new NamedLockServer();
		$backend = new NamedLockBackend($server);
		$key     = Key::named('poller.1');
		$next    = Key::named('poller.1');

		$backend->claim($key, Mode::Exclusive, Wait::no(), null);
		NamedLockServer::$owners = [];

		expect($backend->holds($key))->toBeFalse();

		$backend->claim($key, Mode::Exclusive, Wait::no(), null);
		NamedLockServer::$owners = [];

		expect($backend->claim($next, Mode::Exclusive, Wait::no(), null))->not->toBeNull()
			->and($server->requests)->toBe([['cacti_main.poller.1', 0], ['cacti_main.poller.1', 0], ['cacti_main.poller.1', 0]])
			->and($backend->holds($key))->toBeFalse()
			->and($backend->release($key))->toBeFalse()
			->and($backend->holds($next))->toBeTrue();

		$backend->release($next);
	});

	test('a stale record is dropped even when the server then refuses', function () {
		$server  = new NamedLockServer();
		$backend = new NamedLockBackend($server);

		$backend->claim(Key::named('poller.1'), Mode::Exclusive, Wait::no(), null);
		NamedLockServer::$owners['cacti_main.poller.1'] = $server->connection + 50;

		expect($backend->claim(Key::named('poller.1'), Mode::Exclusive, Wait::no(), null))->toBeNull();

		$server->statements = [];

		expect($backend->claim(Key::named('poller.1'), Mode::Exclusive, Wait::no(), null))->toBeNull()
			->and($server->statements)->toBe(['SELECT GET_LOCK(?, ?)']);
	});

	test('releasing forgets the name, so the next owner goes straight to the server', function () {
		$server  = new NamedLockServer();
		$backend = new NamedLockBackend($server);
		$key     = Key::named('poller.1');

		$backend->claim($key, Mode::Exclusive, Wait::no(), null);
		$backend->release($key);
		$server->statements = [];
		$next               = Key::named('poller.1');
		$backend->claim($next, Mode::Exclusive, Wait::no(), null);

		expect($server->statements)->toBe(['SELECT GET_LOCK(?, ?)']);

		$backend->release($next);
	});
});
