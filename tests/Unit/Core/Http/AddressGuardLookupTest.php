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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

use Cacti\Http\AddressGuard;
use React\Dns\Model\Message;
use React\Dns\RecordNotFoundException;
use React\Dns\Resolver\ResolverInterface;
use React\EventLoop\StreamSelectLoop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

// Only the DNS transport is replaced: the loop, its timer and the promises are real.

/**
 * A resolver that answers from a table, or never answers a name it lacks.
 *
 * @param array<string, array<int, list<string>|Throwable>> $answers Name => type => addresses or error.
 */
function address_guard_test_resolver(array $answers) : object {
	return new class($answers) implements ResolverInterface {
		/** @var list<string> */
		public array $asked = [];

		public int $canceled = 0;

		public function __construct(private array $answers) {
		}

		public function resolve($domain) : PromiseInterface {
			return $this->resolveAll($domain, Message::TYPE_A);
		}

		public function resolveAll($domain, $type) : PromiseInterface {
			$this->asked[] = $domain . '/' . $type;
			$answer        = $this->answers[$domain][$type] ?? null;

			if ($answer === null) {
				return (new Deferred(function () : void {
					$this->canceled++;
				}))->promise();
			}

			return $answer instanceof Throwable ? React\Promise\reject($answer) : React\Promise\resolve($answer);
		}
	};
}

test('both address families of a name are returned as records', function () : void {
	$resolver = address_guard_test_resolver(['idp.example.org' => [Message::TYPE_A => ['93.184.216.34'], Message::TYPE_AAAA => ['2606:2800:220:1::1']]]);

	expect(AddressGuard::lookupWithin('idp.example.org.', 1.0, $resolver, new StreamSelectLoop()))
		->toBe([['ip' => '93.184.216.34'], ['ip' => '2606:2800:220:1::1']])
		->and($resolver->asked)->toBe(['idp.example.org/' . Message::TYPE_A, 'idp.example.org/' . Message::TYPE_AAAA]);
});

test('a lookup that does not finish in time gives up and cancels its queries', function () : void {
	$resolver = address_guard_test_resolver([]);
	$started  = microtime(true);

	expect(AddressGuard::lookupWithin('stalled.example.org.', 0.1, $resolver, new StreamSelectLoop()))->toBe([])
		->and(microtime(true) - $started)->toBeLessThan(0.5)
		->and($resolver->canceled)->toBe(2);
});

test('an answer that arrives later on the loop is still used', function () : void {
	$loop     = new StreamSelectLoop();
	$resolver = new class($loop) implements ResolverInterface {
		public function __construct(private StreamSelectLoop $loop) {
		}

		public function resolve($domain) : PromiseInterface {
			return $this->resolveAll($domain, Message::TYPE_A);
		}

		public function resolveAll($domain, $type) : PromiseInterface {
			$deferred = new Deferred();
			$this->loop->addTimer(0.01, static fn () => $type === Message::TYPE_A ? $deferred->resolve(['93.184.216.34']) : $deferred->reject(new RecordNotFoundException('none')));

			return $deferred->promise();
		}
	};

	expect(AddressGuard::lookupWithin('late.example.org.', 1.0, $resolver, $loop))->toBe([['ip' => '93.184.216.34']]);
});

test('a failed query refuses the name, and a name without records has none', function (array $answers, string $host) : void {
	expect(AddressGuard::lookupWithin($host, 1.0, address_guard_test_resolver($answers), new StreamSelectLoop()))->toBe([]);
})->with([
	'server failure' => [['failed.example.org' => [Message::TYPE_A => new RecordNotFoundException('SERVFAIL', Message::RCODE_SERVER_FAILURE), Message::TYPE_AAAA => []]], 'failed.example.org.'],
	'refused'        => [['failed.example.org' => [Message::TYPE_A => new RecordNotFoundException('REFUSED', Message::RCODE_REFUSED), Message::TYPE_AAAA => []]], 'failed.example.org.'],
	'other error'    => [['failed.example.org' => [Message::TYPE_A => new RuntimeException('timeout'), Message::TYPE_AAAA => []]], 'failed.example.org.'],
	'no such name'   => [['missing.example.org' => [Message::TYPE_A => new RecordNotFoundException('NXDOMAIN', Message::RCODE_NAME_ERROR), Message::TYPE_AAAA => new RecordNotFoundException('NODATA')]], 'missing.example.org.'],
]);

test('a lookup with no time left asks nothing', function () : void {
	$resolver = address_guard_test_resolver([]);

	expect(AddressGuard::lookupWithin('idp.example.org.', 0.0, $resolver, new StreamSelectLoop()))->toBe([])
		->and($resolver->asked)->toBe([]);
});

test('the guard refuses a name whose lookup ran out of time', function () : void {
	expect(AddressGuard::safeAddresses('stalled.example.org.', static fn (string $host) : array => AddressGuard::lookupWithin($host, 0.05, address_guard_test_resolver([]), new StreamSelectLoop())))->toBe([]);
});

test('a short name moves to the next search domain only when the first has no such name', function () : void {
	$search   = ['domains' => ['lab.test'], 'ndots' => 1, 'hosts' => null];
	$missing  = [Message::TYPE_A => new RecordNotFoundException('NXDOMAIN', Message::RCODE_NAME_ERROR), Message::TYPE_AAAA => new RecordNotFoundException('NXDOMAIN', Message::RCODE_NAME_ERROR)];
	$failed   = [Message::TYPE_A => new RecordNotFoundException('SERVFAIL', Message::RCODE_SERVER_FAILURE), Message::TYPE_AAAA => []];
	$answer   = [Message::TYPE_A => ['93.184.216.34'], Message::TYPE_AAAA => []];
	$found    = address_guard_test_resolver(['switch1.lab.test' => $missing, 'switch1' => $answer]);
	$refused  = address_guard_test_resolver(['switch1.lab.test' => $failed, 'switch1' => $answer]);

	expect(AddressGuard::lookupWithin('switch1', 1.0, $found, new StreamSelectLoop(), $search))->toBe([['ip' => '93.184.216.34']])
		->and(AddressGuard::lookupWithin('switch1', 1.0, $refused, new StreamSelectLoop(), $search))->toBe([])
		->and($refused->asked)->toBe(['switch1.lab.test/' . Message::TYPE_A, 'switch1.lab.test/' . Message::TYPE_AAAA]);
});
