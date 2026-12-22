<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace CactiHttpDnsDeadlineTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 3) . '/Helpers/HttpTestServer.php';

foreach (['stdClass', 'CurlMultiHandle', 'Throwable'] as $type) {
	class_alias($type, __NAMESPACE__ . '\\' . $type);
}

foreach (['cacti_http_multi', 'cacti_http_start', 'cacti_http_finish', 'cacti_http_resolve_async'] as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', $function, __NAMESPACE__);
}

function cacti_http_dns_search_config() {
	return ['domains' => ['hospital.test'], 'ndots' => 1, 'hosts' => null];
}

// Only the DNS transport is replaced; real promises, timers, HTTP and address policy run.
function cacti_http_dns_resolver(\React\EventLoop\LoopInterface $loop) {
	return new class($loop) implements \React\Dns\Resolver\ResolverInterface {
		public function __construct(private \React\EventLoop\LoopInterface $loop) {
		}
		public function resolve($domain) {
			return $this->resolveAll($domain, 1);
		}
		public function resolveAll($domain, $type) {
			$GLOBALS['dns_test_queries'][] = $domain;

			if ($domain === 'fallback.hospital.test') {
				return \React\Promise\resolve([]);
			}

			if ($domain === 'slow.test') {
				$deferred = new \React\Promise\Deferred(function () {
					$GLOBALS['dns_test_canceled']++;
				});

				return $deferred->promise();
			}

			if ($domain === 'mixed.test' && $type === 28) {
				return \React\Promise\resolve(['::ffff:169.254.169.254']);
			}

			return \React\Promise\resolve($type === 1 ? ['127.0.0.1'] : []);
		}
	};
}

test('stalled DNS expires without blocking another transfer and cancels both queries', function () {
	$base                         = \cacti_http_test_server()['url'];
	$GLOBALS['dns_test_canceled'] = 0;
	$start                        = microtime(true);
	$result                       = cacti_http_multi([
		'slow' => ['method' => 'GET', 'url' => 'http://slow.test/', 'options' => ['timeout' => 0.15]],
		'fast' => ['method' => 'GET', 'url' => "$base/stats", 'options' => ['timeout' => 0.08, 'blocked_subnets' => []]],
	], 2);
	expect($result['slow']['error'])->toBe('Timed out')
		->and($result['fast']['success'])->toBeTrue()
		->and(microtime(true) - $start)->toBeLessThan(0.4)
		->and($GLOBALS['dns_test_canceled'])->toBe(2);
});

test('resolved names are pinned and every address family is checked', function () {
	$port   = parse_url(\cacti_http_test_server()['url'], PHP_URL_PORT);
	$result = cacti_http_multi([
		['method' => 'GET', 'url' => "http://fast.test:$port/stats", 'options' => ['blocked_subnets' => ['169.254.0.0/16', '::ffff:169.254.0.0/112']]],
		['method' => 'GET', 'url' => "http://mixed.test:$port/stats", 'options' => ['blocked_subnets' => ['169.254.0.0/16', '::ffff:169.254.0.0/112']]],
	], 2);
	expect($result[0]['success'])->toBeTrue()
		->and($result[1]['error'])->toBe('Target host resolves to a disallowed address');
});

test('short names use search domains while absolute and hosts-file names stay exact', function () {
	$port                        = parse_url(\cacti_http_test_server()['url'], PHP_URL_PORT);
	$GLOBALS['dns_test_queries'] = [];
	$result                      = cacti_http_multi([
		['method' => 'GET', 'url' => "http://switch1:$port/stats", 'options' => ['blocked_subnets' => []]],
		['method' => 'GET', 'url' => "http://fallback:$port/stats", 'options' => ['blocked_subnets' => []]],
	], 2);
	expect($result[0]['success'])->toBeTrue()
		->and($result[1]['success'])->toBeTrue()
		->and($GLOBALS['dns_test_queries'])->toContain('switch1.hospital.test', 'fallback.hospital.test', 'fallback');
	$config = ['domains' => ['hospital.test'], 'ndots' => 1, 'hosts' => new \React\Dns\Config\HostsFile("127.0.0.1 switch1\n")];
	expect(\cacti_http_dns_candidates('switch1', $config))->toBe(['switch1'])
		->and(\cacti_http_dns_candidates('switch2.', $config))->toBe(['switch2.'])
		->and(\cacti_http_dns_candidates('switch2.lab', $config))->toBe(['switch2.lab', 'switch2.lab.hospital.test']);
});

/**
 * A resolver that answers switch1.lab.test with $first and switch1 with an address.
 */
function dns_search_resolver(\Throwable $first) : \React\Dns\Resolver\ResolverInterface {
	return new class($first) implements \React\Dns\Resolver\ResolverInterface {
		/** @var list<string> */
		public array $asked = [];

		public function __construct(private \Throwable $first) {
		}

		public function resolve($domain) {
			return $this->resolveAll($domain, 1);
		}

		public function resolveAll($domain, $type) {
			$this->asked[] = $domain . '/' . $type;

			if ($domain === 'switch1.lab.test') {
				return \React\Promise\reject($this->first);
			}

			return \React\Promise\resolve($type === 1 ? ['93.184.216.34'] : []);
		}
	};
}

test('a short name moves to the next search domain only when the first has no such name', function (\Throwable $first, ?array $ips) {
	$resolver = dns_search_resolver($first);
	$transfer = (object) [
		'dnsCandidates' => ['switch1.lab.test', 'switch1'],
		'dnsCandidate'  => 0,
		'dns'           => (object) ['search' => ['domains' => ['lab.test'], 'ndots' => 1, 'hosts' => null], 'resolver' => $resolver],
	];

	cacti_http_resolve_async($transfer);

	expect($transfer->dnsIps)->toBe($ips);

	if ($ips === []) {
		// a failing server refuses the name instead of trying the next candidate
		expect($resolver->asked)->toBe(['switch1.lab.test/1', 'switch1.lab.test/28']);
	}
})->with([
	'no such name'   => [new \React\Dns\RecordNotFoundException('NXDOMAIN', \React\Dns\Model\Message::RCODE_NAME_ERROR), ['93.184.216.34']],
	'no records'     => [new \React\Dns\RecordNotFoundException('NODATA', \React\Dns\Model\Message::RCODE_OK), ['93.184.216.34']],
	'server failure' => [new \React\Dns\RecordNotFoundException('SERVFAIL', \React\Dns\Model\Message::RCODE_SERVER_FAILURE), []],
	'refused'        => [new \React\Dns\RecordNotFoundException('REFUSED', \React\Dns\Model\Message::RCODE_REFUSED), []],
	'other error'    => [new \RuntimeException('timeout'), []],
]);
