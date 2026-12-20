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

use Cacti\Psr\CacheInvalidArgumentException;
use Cacti\Psr\EventDispatcher;
use Cacti\Psr\FileCache;
use Cacti\Psr\HttpClient;
use Cacti\Psr\HttpFactory;
use Cacti\Psr\HttpNetworkException;
use Cacti\Psr\HttpRequestException;
use Cacti\Psr\ListenerProvider;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\StoppableEventInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\UriInterface;

require_once dirname(__DIR__, 3) . '/lib/Psr/ListenerProvider.php';
require_once dirname(__DIR__, 3) . '/lib/Psr/EventDispatcher.php';
require_once dirname(__DIR__, 3) . '/lib/Psr/CacheInvalidArgumentException.php';
require_once dirname(__DIR__, 3) . '/lib/Psr/FileCache.php';
require_once dirname(__DIR__, 3) . '/lib/Psr/HttpFactory.php';
require_once dirname(__DIR__, 3) . '/lib/Psr/HttpRequestException.php';
require_once dirname(__DIR__, 3) . '/lib/Psr/HttpNetworkException.php';
require_once dirname(__DIR__, 3) . '/lib/Psr/HttpClient.php';

test('PSR-14 EventDispatcher and ListenerProvider respect priority and stoppable events', function () : void {
	$event = new class implements StoppableEventInterface {
		/** @var list<string> */
		public array $log    = [];
		public bool $stopped = false;

		public function isPropagationStopped() : bool {
			return $this->stopped;
		}
	};

	$provider = new ListenerProvider();
	$provider->listen($event::class, function (object $e) : void {
		$e->log[] = 'low';
	}, 1);
	$provider->listen($event::class, function (object $e) : void {
		$e->log[]   = 'high';
		$e->stopped = true;
	}, 10);

	$dispatcher = new EventDispatcher($provider);
	$dispatcher->dispatch($event);

	expect($event->log)->toBe(['high']);
});

test('PSR-16 FileCache handles CRUD, TTL expiration, batch ops, and invalid keys', function () : void {
	$dir   = sys_get_temp_dir() . '/cacti-psr16-' . getmypid();
	$clock = new class implements ClockInterface {
		public int $ts = 1734640000;

		public function now() : DateTimeImmutable {
			return DateTimeImmutable::createFromFormat('U', (string) $this->ts) ?: new DateTimeImmutable();
		}
	};

	$cache = new FileCache($dir, $clock);

	try {
		expect($cache->set('poller.1', ['time' => 12.5], 10))->toBeTrue()
			->and($cache->has('poller.1'))->toBeTrue()
			->and($cache->get('poller.1'))->toBe(['time' => 12.5]);

		$clock->ts += 15;
		expect($cache->has('poller.1'))->toBeFalse()
			->and($cache->get('poller.1', 'fallback'))->toBe('fallback');

		expect($cache->setMultiple(['k1' => 'v1', 'k2' => 2]))->toBeTrue()
			->and($cache->getMultiple(['k1', 'k2', 'k3'], null))->toBe(['k1' => 'v1', 'k2' => 2, 'k3' => null])
			->and($cache->deleteMultiple(['k1', 'k2']))->toBeTrue()
			->and($cache->has('k1'))->toBeFalse()
			->and($cache->clear())->toBeTrue();

		expect(fn () => $cache->get('bad/key'))->toThrow(CacheInvalidArgumentException::class);
	} finally {
		$cache->clear();
		@rmdir($dir);
	}
});

test('PSR-17 HttpFactory creates PSR-7 requests, responses, streams, URIs, and uploaded files', function () : void {
	$factory = new HttpFactory();
	$uri     = $factory->createUri('https://example.org/api/v1');
	$stream  = $factory->createStream('{"hello":"world"}');
	$req     = $factory->createRequest('POST', $uri)->withBody($stream);
	$srvReq  = $factory->createServerRequest('GET', $uri, ['REMOTE_ADDR' => '127.0.0.1']);
	$resp    = $factory->createResponse(201, 'Created');
	$file    = $factory->createUploadedFile($factory->createStream('data'), 4, UPLOAD_ERR_OK, 'a.txt', 'text/plain');

	expect($uri)->toBeInstanceOf(UriInterface::class)
		->and($stream)->toBeInstanceOf(StreamInterface::class)
		->and($req)->toBeInstanceOf(RequestInterface::class)
		->and($srvReq)->toBeInstanceOf(ServerRequestInterface::class)
		->and($resp)->toBeInstanceOf(ResponseInterface::class)
		->and($file)->toBeInstanceOf(UploadedFileInterface::class)
		->and((string) $req->getBody())->toBe('{"hello":"world"}')
		->and($resp->getStatusCode())->toBe(201);
});

test('PSR-18 HttpClient enforces SSRF guards and delegates safe requests', function () : void {
	$factory = new HttpFactory();
	$client  = new HttpClient(5, false, fn (RequestInterface $r) : ResponseInterface => $factory->createResponse(200)->withBody($factory->createStream('ok')));

	expect(is_subclass_of(HttpRequestException::class, RequestExceptionInterface::class))->toBeTrue()
		->and(is_subclass_of(HttpNetworkException::class, NetworkExceptionInterface::class))->toBeTrue()
		->and(fn () => $client->sendRequest($factory->createRequest('GET', 'ftp://93.184.216.34/x')))->toThrow(HttpRequestException::class)
		->and(fn () => $client->sendRequest($factory->createRequest('GET', 'http://127.0.0.1/x')))->toThrow(HttpRequestException::class)
		->and(fn () => $client->sendRequest($factory->createRequest('GET', 'https://u:p@93.184.216.34/x')))->toThrow(HttpRequestException::class)
		->and(fn () => $client->sendRequest($factory->createRequest('GET', 'https://invalid.cacti.invalid/x')))->toThrow(HttpNetworkException::class);

	$resp = $client->sendRequest($factory->createRequest('GET', 'https://93.184.216.34/health'));
	expect($resp->getStatusCode())->toBe(200)
		->and((string) $resp->getBody())->toBe('ok');
});
