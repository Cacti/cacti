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
use Cacti\Http\ClientFactory;
use Cacti\Http\ProxySetting;
use Cacti\Http\UnsafeTargetException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;

// The transport is replaced by Guzzle's mock handler, so these tests see the
// exact request and options that would reach cURL without opening a socket.

/**
 * Install a shared client whose transport answers from a queue.
 *
 * @param list<Response|Throwable>                    $queue
 * @param (callable(string, bool): list<string>)|null $resolver
 */
function cacti_http_test_mock(array $queue, ?callable $resolver = null) : MockHandler {
	$mock = new MockHandler($queue);

	ClientFactory::setShared(ClientFactory::create($mock, $resolver));

	return $mock;
}

afterEach(function () : void {
	ClientFactory::setShared(null);
});

test('a successful response is returned with its status and body', function () : void {
	cacti_http_test_mock([new Response(200, [], 'payload')]);

	expect(cacti_http('GET', 'https://8.8.8.8/doc'))
		->toBe(['success' => true, 'status' => 200, 'body' => 'payload', 'error' => '']);
});

test('a status outside 2xx is a failure that still carries the body', function (int $status) : void {
	cacti_http_test_mock([new Response($status, [], 'detail')]);

	expect(cacti_http('GET', 'https://8.8.8.8/'))
		->toBe(['success' => false, 'status' => $status, 'body' => 'detail', 'error' => 'HTTP ' . $status]);
})->with([302, 404, 500]);

test('a redirect is returned to the caller and never followed', function () : void {
	$mock = cacti_http_test_mock([
		new Response(302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
		new Response(200, [], 'must not be fetched'),
	]);

	$result = cacti_http('GET', 'https://8.8.8.8/');

	expect($result['status'])->toBe(302)
		->and($result['success'])->toBeFalse()
		->and($mock->count())->toBe(1);
});

test('the connection is pinned to the validated address', function (string $url, array $addresses, array $pins) : void {
	$mock = cacti_http_test_mock([new Response(200)], static fn (string $host) : array => $addresses);

	cacti_http('GET', $url);

	expect($mock->getLastOptions()['curl'][CURLOPT_RESOLVE])->toBe($pins);
})->with([
	'https default port' => ['https://idp.example.org/token', ['93.184.216.34'], ['idp.example.org:443:93.184.216.34']],
	'http default port'  => ['http://idp.example.org/token', ['93.184.216.34'], ['idp.example.org:80:93.184.216.34']],
	'explicit port'      => ['https://idp.example.org:8443/', ['93.184.216.34'], ['idp.example.org:8443:93.184.216.34']],
	'several addresses'  => ['https://idp.example.org/', ['93.184.216.34', '2606:2800:220:1::1'], ['idp.example.org:443:93.184.216.34,[2606:2800:220:1::1]']],
	'ipv6 literal host'  => ['https://[2001:4860:4860::8888]/', ['2001:4860:4860::8888'], ['[2001:4860:4860::8888]:443:[2001:4860:4860::8888]']],
	'absolute name'      => ['https://idp.example.org./', ['93.184.216.34'], ['idp.example.org.:443:93.184.216.34', 'idp.example.org:443:93.184.216.34']],
]);

test('a host that resolves to an unsafe address is refused before the transport', function () : void {
	$mock = cacti_http_test_mock([new Response(200)], static fn (string $host) : array => []);

	expect(cacti_http('GET', 'https://rebind.example.org/'))->toBe([
		'success' => false,
		'status'  => 0,
		'body'    => '',
		'error'   => 'Target host resolves to a disallowed address',
	])->and($mock->count())->toBe(1);
});

test('an expired request does not start a transfer with unlimited time', function (int $timeout) : void {
	$mock = cacti_http_test_mock([new Response(200)]);

	expect(cacti_http('GET', 'https://8.8.8.8/', ['timeout' => $timeout])['error'])->toBe('Timed out')
		->and($mock->getLastRequest())->toBeNull();
})->with([0, -1]);

test('requests verify TLS, refuse redirects and have finite timeouts', function () : void {
	$mock = cacti_http_test_mock([new Response(200), new Response(200)]);

	cacti_http('GET', 'https://8.8.8.8/');
	$options = $mock->getLastOptions();

	expect($options['verify'])->toBeTrue()
		->and($options['allow_redirects'])->toBeFalse()
		->and($options['timeout'])->toBeGreaterThan(9.5)->toBeLessThanOrEqual(10)
		->and($options['connect_timeout'])->toBe(5)
		->and($options['protocols'])->toBe(['http', 'https'])
		->and($options['http_errors'])->toBeFalse()
		->and($options['decode_content'])->toBeFalse();

	cacti_http('GET', 'https://8.8.8.8/', ['timeout' => '3']);

	expect($mock->getLastOptions()['timeout'])->toBeGreaterThan(2.5)->toBeLessThanOrEqual(3);
});

test('the method, headers and body reach the request', function () : void {
	$mock = cacti_http_test_mock([new Response(200)]);

	cacti_http('post', 'https://8.8.8.8/token', [
		'headers' => ['Content-Type: application/json', 'Authorization: Bearer a:b', 'X-Empty:', 'NoColonLine', 'X-Semi;'],
		'body'    => '{"a":1}',
	]);

	$request = $mock->getLastRequest();

	expect($request->getMethod())->toBe('POST')
		->and((string) $request->getUri())->toBe('https://8.8.8.8/token')
		->and($request->getHeaderLine('Content-Type'))->toBe('application/json')
		->and($request->getHeaderLine('Authorization'))->toBe('Bearer a:b')
		->and($request->hasHeader('X-Empty'))->toBeFalse()
		->and($request->hasHeader('NoColonLine'))->toBeFalse()
		->and($request->hasHeader('X-Semi;'))->toBeFalse()
		->and($request->getHeaderLine('Accept'))->toBe('*/*')
		->and((string) $request->getBody())->toBe('{"a":1}')
		->and($request->getHeaderLine('User-Agent'))->toBe('Cacti');
});

test('a body without a content type is sent as a form post', function () : void {
	$mock = cacti_http_test_mock([new Response(200)]);

	cacti_http('POST', 'https://8.8.8.8/token', ['body' => 'a=1&b=2']);

	expect($mock->getLastRequest()->getHeaderLine('Content-Type'))->toBe('application/x-www-form-urlencoded');
});

test('a transport failure reports the cURL error and never the request URL', function () : void {
	$request = new Request('GET', 'https://user:secret@8.8.8.8/path?token=secret');

	cacti_http_test_mock([
		new ConnectException('cURL error 7: refused for https://user:***@8.8.8.8/path?token=secret', $request, null, ['error' => 'Could not connect to server']),
		new ConnectException('cURL error 7: refused for https://user:***@8.8.8.8/path?token=secret', $request),
	]);

	expect(cacti_http('GET', 'https://user:secret@8.8.8.8/path?token=secret'))
		->toBe(['success' => false, 'status' => 0, 'body' => '', 'error' => 'Could not connect to server'])
		->and(cacti_http('GET', 'https://user:secret@8.8.8.8/path?token=secret'))
		->toBe(['success' => false, 'status' => 0, 'body' => '', 'error' => 'Request failed']);
});

test('a request that cannot be built fails with a fixed message', function (string $url, array $options) : void {
	$mock = cacti_http_test_mock([new Response(200)]);

	expect(cacti_http('GET', $url, $options))
		->toBe(['success' => false, 'status' => 0, 'body' => '', 'error' => 'Invalid request'])
		->and($mock->count())->toBe(1);
})->with([
	'header value with a line break' => ['https://8.8.8.8/', ['headers' => ["Authorization: Bearer secret\r\nX-Injected: 1"]]],
	'header name with a space'       => ['https://8.8.8.8/', ['headers' => ['Bad Name: x']]],
	'path that is not UTF-8'         => ["https://user:secret@8.8.8.8/\xff", []],
]);

test('a caller of the client cannot override the guard through request options', function () : void {
	$mock   = new MockHandler([new Response(200), new Response(200)]);
	$client = ClientFactory::create($mock, static fn (string $host) : array => ['93.184.216.34']);

	$client->request('GET', 'https://idp.example.org/', [
		'verify' => false,
		'curl'   => [
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_URL            => 'http://127.0.0.1/',
			CURLOPT_CONNECT_TO     => ['::127.0.0.1:80'],
			CURLOPT_RESOLVE        => ['idp.example.org:443:127.0.0.1'],
		],
	]);

	$options = $mock->getLastOptions();

	expect($options['curl'])->toBe([CURLOPT_RESOLVE => ['idp.example.org:443:93.184.216.34']])
		->and($options['verify'])->toBeTrue();

	// A CA bundle path is a legitimate verify setting and is kept.
	$client->request('GET', 'https://idp.example.org/', ['verify' => '/etc/ssl/custom.pem']);

	expect($mock->getLastOptions()['verify'])->toBe('/etc/ssl/custom.pem');
});

test('a proxy given as a request or client option is dropped', function () : void {
	$mock   = new MockHandler([new Response(200), new Response(200)]);
	$client = ClientFactory::create($mock, static fn (string $host) : array => ['93.184.216.34'], ['proxy' => 'http://127.0.0.1:3128'], static fn () : string => '');

	$client->request('GET', 'https://idp.example.org/');

	expect($mock->getLastOptions()['proxy'])->toBe('');

	$client->request('GET', 'https://idp.example.org/', ['proxy' => ['https' => 'http://127.0.0.1:3128']]);

	expect($mock->getLastOptions()['proxy'])->toBe('');
});

test('the proxy from the settings is used for every request and the target is still checked', function () : void {
	$mock   = new MockHandler([new Response(200)]);
	$client = ClientFactory::create($mock, static fn (string $host) : array => $host === 'idp.example.org' ? ['93.184.216.34'] : [], [], static fn () : string => 'http://192.168.1.1:8080');

	$client->request('GET', 'https://idp.example.org/', ['proxy' => 'http://127.0.0.1:3128']);

	expect($mock->getLastOptions()['proxy'])->toBe('http://192.168.1.1:8080')
		->and(fn () => $client->request('GET', 'https://internal.example.org/'))->toThrow(UnsafeTargetException::class);
});

test('the proxy settings become a proxy URL', function (string $server, string $user, string $password, string $expected) : void {
	expect(ProxySetting::url($server, $user, $password))->toBe($expected);
})->with([
	'none'                   => ['', 'ignored', 'ignored', ''],
	'blanks only'            => ['  ', '', '', ''],
	'address'                => ['192.168.1.1:8080', '', '', 'http://192.168.1.1:8080'],
	'host name'              => [' proxy.example.org:3128 ', '', '', 'http://proxy.example.org:3128'],
	'bracketed IPv6'         => ['[2001:db8::1]:3128', '', '', 'http://[2001:db8::1]:3128'],
	'with the http scheme'   => ['http://proxy.example.org:3128', '', '', 'http://proxy.example.org:3128'],
	'user'                   => ['10.0.0.1:8080', 'cacti', '', 'http://cacti:@10.0.0.1:8080'],
	'user and password'      => ['10.0.0.1:8080', 'dom\\user', 'p@ss:w/d', 'http://dom%5Cuser:p%40ss%3Aw%2Fd@10.0.0.1:8080'],
]);

test('a request is refused, not sent directly, when the proxy address is not valid', function (string $server) : void {
	$mock   = new MockHandler([new Response(200)]);
	$client = ClientFactory::create($mock, static fn (string $host) : array => ['93.184.216.34'], [], static fn () : string => ProxySetting::url($server, '', ''));

	expect(fn () => $client->request('GET', 'https://idp.example.org/'))->toThrow(UnsafeTargetException::class, 'The Internet Proxy Address is not valid')
		->and($mock->getLastRequest())->toBeNull();
})->with([
	'no port'       => ['proxy.example.org'],
	'port zero'     => ['proxy.example.org:0'],
	'large port'    => ['proxy.example.org:65536'],
	'credentials'   => ['user:secret@proxy.example.org:80'],
	'path'          => ['proxy.example.org:80/x'],
	'other scheme'  => ['socks5://127.0.0.1:1080'],
	'line break'    => ["proxy.example.org:80\nx"],
	'plain IPv6'    => ['2001:db8::1:3128'],
]);

test('the proxy is read from the Cacti settings', function () : void {
	$names = ['settings_proxy_server' => 'proxy.example.org:3128', 'settings_proxy_user' => 'cacti', 'settings_proxy_password' => 'word'];
	$read  = static fn (string $name) : string => $names[$name] ?? '';

	expect(ProxySetting::fromSettings($read))->toBe('http://cacti:word@proxy.example.org:3128')
		->and(ProxySetting::fromSettings(static fn (string $name) : ?string => null))->toBe('');
});

test('a handler given with a request cannot replace the guarded stack', function () : void {
	$guarded = new MockHandler([new Response(204), new Response(204), new Response(204)]);
	$bare    = new MockHandler([new Response(200), new Response(200), new Response(200)]);
	$client  = ClientFactory::create($guarded, static fn (string $host) : array => ['93.184.216.34']);
	$request = new Request('GET', 'https://idp.example.org/');

	expect($client->request('GET', 'https://idp.example.org/', ['handler' => $bare])->getStatusCode())->toBe(204)
		->and($client->send($request, ['handler' => $bare])->getStatusCode())->toBe(204)
		->and($client->sendAsync($request, ['handler' => $bare])->wait()->getStatusCode())->toBe(204)
		->and($bare->count())->toBe(3);
});

test('the client does not hand out its handler stack', function () : void {
	$client = ClientFactory::create(new MockHandler([]));

	expect($client->getConfig('handler'))->toBeNull()
		->and($client->getConfig())->not->toHaveKey('handler')
		->and($client->getConfig('timeout'))->toBe(ClientFactory::TIMEOUT);
});

test('the factory refuses a replacement handler in its defaults', function () : void {
	expect(fn () => ClientFactory::create(null, null, ['handler' => new MockHandler()]))
		->toThrow(InvalidArgumentException::class);
});

test('the middleware refuses a scheme other than http or https', function () : void {
	$client = ClientFactory::create(new MockHandler([new Response(200)]), null, ['protocols' => ['http', 'https', 'ftp']]);

	expect(fn () => $client->sendRequest(new Request('GET', 'ftp://8.8.8.8/file')))
		->toThrow(UnsafeTargetException::class, 'Unsupported URL scheme');
});

test('the factory client is a PSR-18 client that applies the same guard', function () : void {
	$client = ClientFactory::create(new MockHandler([new Response(200)]));

	expect($client)->toBeInstanceOf(ClientInterface::class);

	expect(fn () => $client->sendRequest(new Request('GET', 'http://127.0.0.1/')))
		->toThrow(UnsafeTargetException::class, 'Target host resolves to a disallowed address');

	expect(fn () => $client->sendRequest(new Request('GET', 'http://[::ffff:10.0.0.1]/')))
		->toThrow(UnsafeTargetException::class);
});

test('a redirect hop is checked again when a caller enables redirects', function () : void {
	$mock   = new MockHandler([
		new Response(302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
		new Response(200, [], 'internal'),
	]);
	$client = ClientFactory::create($mock, null, ['allow_redirects' => true]);

	expect(fn () => $client->request('GET', 'https://8.8.8.8/'))
		->toThrow(UnsafeTargetException::class);
});

test('a connection to a named private origin is closed after the request', function () : void {
	$mock   = new MockHandler([new Response(200), new Response(200)]);
	$client = ClientFactory::create($mock, static fn (string $host) : array => ['10.1.2.3'], [], static fn () : string => '');

	$client->request('GET', 'https://idp.example.org/', [ClientFactory::PRIVATE_ORIGINS => ['https://idp.example.org:443']]);

	expect($mock->getLastOptions()['curl'][CURLOPT_FORBID_REUSE] ?? null)->toBeTrue();

	$client->request('GET', 'https://idp.example.org/');

	expect($mock->getLastOptions()['curl'])->not->toHaveKey(CURLOPT_FORBID_REUSE);
});

test('a private address is reachable only at the origin the caller named', function (string $url, array $origins, ?array $pins) : void {
	$mock = cacti_http_test_mock([new Response(200)]);

	$result = cacti_http('GET', $url, ['private_network_origins' => $origins]);

	expect($result['success'])->toBe($pins !== null)
		->and($result['error'])->toBe($pins !== null ? '' : 'Target host resolves to a disallowed address')
		->and($mock->getLastOptions()['curl'][CURLOPT_RESOLVE] ?? null)->toBe($pins);
})->with([
	'named origin'          => ['https://10.1.2.3/doc', ['https://10.1.2.3:443'], ['10.1.2.3:443:10.1.2.3']],
	'ipv6 unique local'     => ['https://[fd12::1]/', ['https://[fd12::1]:443'], ['[fd12::1]:443:[fd12::1]']],
	'no origin'             => ['https://10.1.2.3/doc', [], null],
	'another port'          => ['https://10.1.2.3:8443/', ['https://10.1.2.3:443'], null],
	'another scheme'        => ['http://10.1.2.3:443/', ['https://10.1.2.3:443'], null],
	'another host'          => ['https://10.1.2.4/', ['https://10.1.2.3:443'], null],
	'cloud metadata'        => ['http://169.254.169.254/', ['http://169.254.169.254:80'], null],
	'ipv6 cloud metadata'   => ['http://[fd00:ec2::254]/', ['http://[fd00:ec2::254]:80'], null],
	'private through nat64' => ['http://[64:ff9b::a00:1]/', ['http://[64:ff9b::a00:1]:80'], null],
]);

test('a named origin that also resolves to a reserved address is refused', function (array $records, array $expected) : void {
	expect(AddressGuard::safeAddresses('idp.example.org', static fn () : array => $records, true))->toBe($expected);
})->with([
	'private and public'     => [[['ip' => '10.0.0.1'], ['ip' => '93.184.216.34']], ['10.0.0.1', '93.184.216.34']],
	'private and link local' => [[['ip' => '10.0.0.1'], ['ip' => '169.254.169.254']], []],
	'no records'             => [[], []],
]);

test('a name that only the hosts file holds reaches a named private origin', function () : void {
	$hosts = \React\Dns\Config\HostsFile::loadFromPathBlocking();
	$names = array_filter(
		array_merge($hosts->getHostsForIp('127.0.0.1'), $hosts->getHostsForIp('::1')),
		static fn (string $name) : bool => AddressGuard::isCanonicalHost($name) && !@dns_get_record($name, DNS_A + DNS_AAAA)
	);

	if ($names === []) {
		$this->markTestSkipped('DNS answers every loopback name in the hosts file');
	}

	$name = reset($names);
	$mock = cacti_http_test_mock([new Response(200)]);

	expect(cacti_http('GET', "http://$name/", ['private_network_origins' => ["http://$name:80"]])['error'])->toBe('')
		->and($mock->getLastOptions()['curl'][CURLOPT_RESOLVE][0])->toStartWith("$name:80:")
		->and(AddressGuard::safeAddresses($name))->toBe([]);
});

test('a redirect from a named origin does not carry its permission along', function () : void {
	$mock   = new MockHandler([new Response(302, ['Location' => 'https://10.1.2.4/']), new Response(200)]);
	$client = ClientFactory::create($mock, null, ['allow_redirects' => true], static fn () : string => '');

	expect(fn () => $client->request('GET', 'https://10.1.2.3/', [ClientFactory::PRIVATE_ORIGINS => ['https://10.1.2.3:443']]))
		->toThrow(UnsafeTargetException::class)
		->and($mock->count())->toBe(1);
});

test('a named private origin is reached directly and a public one through the proxy', function (string $address, string $proxy) : void {
	$mock   = new MockHandler([new Response(200)]);
	$client = ClientFactory::create($mock, static fn (string $host) : array => [$address], [], static fn () : string => 'http://192.0.2.1:8080');

	$client->request('GET', 'https://idp.example.org/', [ClientFactory::PRIVATE_ORIGINS => ['https://idp.example.org:443']]);

	expect($mock->getLastOptions()['proxy'])->toBe($proxy);
})->with([
	'private address' => ['10.1.2.3', ''],
	'public address'  => ['93.184.216.34', 'http://192.0.2.1:8080'],
]);

test('address pins bracket IPv6 on both sides', function () : void {
	expect(AddressGuard::pins('[2001:db8::2]', 443, ['2001:db8::2']))->toBe(['[2001:db8::2]:443:[2001:db8::2]'])
		->and(AddressGuard::pins('example.org', 80, ['192.0.2.1', '192.0.2.2']))->toBe(['example.org:80:192.0.2.1,192.0.2.2'])
		->and(AddressGuard::pins('example.org', 80, []))->toBe([]);
});

test('a failure that is not a transport error is reported with its own message', function () : void {
	cacti_http_test_mock([new RuntimeException('the transport is unavailable')]);

	expect(cacti_http('GET', 'https://8.8.8.8/'))->toBe([
		'success' => false,
		'status'  => 0,
		'body'    => '',
		'error'   => 'the transport is unavailable',
	]);
});

test('an asynchronous request goes through the guard and not through a caller handler', function () : void {
	$mock   = new MockHandler([new Response(204)]);
	$client = ClientFactory::create($mock);

	expect($client->requestAsync('GET', 'http://8.8.8.8/', ['handler' => new MockHandler([new Response(500)])])->wait()->getStatusCode())->toBe(204)
		->and($mock->count())->toBe(0);

	expect(fn () => $client->requestAsync('GET', 'http://127.0.0.1/')->wait())
		->toThrow(UnsafeTargetException::class, 'Target host resolves to a disallowed address');
});

test('the IPv4 address of a mapped literal is still available from the function API', function () : void {
	expect(cacti_http_ipv4_mapped_address('::ffff:10.0.0.1'))->toBe('10.0.0.1')
		->and(cacti_http_ipv4_mapped_address('::ffff:8.8.8.8'))->toBe('8.8.8.8')
		->and(cacti_http_ipv4_mapped_address('8.8.8.8'))->toBeNull()
		->and(cacti_http_ipv4_mapped_address('2001:4860:4860::8888'))->toBeNull()
		->and(cacti_http_ipv4_mapped_address('not an address'))->toBeNull();
});

test('non-address input is neither a public nor a private network address', function (string $text) : void {
	expect(AddressGuard::isPublicAddress($text))->toBeFalse()
		->and(AddressGuard::isPrivateNetworkAddress($text))->toBeFalse();
})->with(['', 'example.org', '1.2.3', '8.8.8.8/32', '::ffff:', ' 8.8.8.8']);

test('a response that declares a body over the size limit is refused before it is read', function () : void {
	cacti_http_test_mock([new Response(200, ['Content-Length' => (string) (ClientFactory::MAX_BYTES + 1)], 'short')]);

	expect(cacti_http('GET', 'https://8.8.8.8/'))
		->toBe(['success' => false, 'status' => 0, 'body' => '', 'error' => 'Response exceeds ' . ClientFactory::MAX_BYTES . ' bytes']);
});

test('a response that declares a body within the size limit is returned', function (string $length) : void {
	cacti_http_test_mock([new Response(200, ['Content-Length' => $length], 'payload')]);

	expect(cacti_http('GET', 'https://8.8.8.8/')['body'])->toBe('payload');
})->with(['7', (string) ClientFactory::MAX_BYTES, 'not a number']);

test('the sink stores nothing past its limit and remembers that it went over', function () : void {
	$sink = new Cacti\Http\BoundedSink(8);

	expect($sink->write('12345'))->toBe(5)
		->and($sink->exceeded())->toBeFalse()
		->and($sink->write('6789'))->toBe(0)
		->and($sink->exceeded())->toBeTrue()
		->and($sink->write('6'))->toBe(0)
		->and((string) $sink)->toBe('12345');
});

test('a declared length too long for an integer is over the limit', function () : void {
	$sink = new Cacti\Http\BoundedSink(8);

	expect(fn () => $sink->checkDeclaredLength(new Response(200, ['Content-Length' => '99999999999999999999999'])))->toThrow(LengthException::class)
		->and($sink->exceeded())->toBeTrue();
});

test('the name lookup is given the request timeout and the transfer only what is left of it', function () : void {
	$given = null;
	$mock  = cacti_http_test_mock([new Response(200)], static function (string $host, bool $allowPrivate, ?float $timeout) use (&$given) : array {
		$given = $timeout;
		usleep(200000);

		return ['93.184.216.34'];
	});

	cacti_http('GET', 'https://idp.example.org/', ['timeout' => 2]);
	$options = $mock->getLastOptions();

	expect($given)->toBe(2.0)
		->and($options['timeout'])->toBeLessThan(1.85)->toBeGreaterThan(0)
		->and($options['connect_timeout'])->toBe($options['timeout']);
});

test('a connect timeout longer than the time left is shortened to it', function () : void {
	$mock   = new MockHandler([new Response(200)]);
	$client = ClientFactory::create($mock, static function () : array {
		usleep(100000);

		return ['93.184.216.34'];
	});

	$client->request('GET', 'https://idp.example.org/', ['timeout' => 0.5, 'connect_timeout' => 5]);

	expect($mock->getLastOptions()['connect_timeout'])->toBe($mock->getLastOptions()['timeout'])
		->and($mock->getLastOptions()['timeout'])->toBeLessThan(0.45);
});

test('a name lookup that uses up the timeout fails the request without a transfer', function () : void {
	$mock = cacti_http_test_mock([new Response(200)], static function () : array {
		usleep(1050000);

		return ['93.184.216.34'];
	});

	expect(cacti_http('GET', 'https://idp.example.org/', ['timeout' => 1]))
		->toBe(['success' => false, 'status' => 0, 'body' => '', 'error' => 'Timed out'])
		->and($mock->count())->toBe(1);
});

test('less than a millisecond left after the lookup fails the request rather than lifting the timeout', function () : void {
	$mock   = new MockHandler([new Response(200)]);
	$client = ClientFactory::create($mock, static fn () : array => ['93.184.216.34']);

	// Half a millisecond would reach cURL as a timeout of 0.
	expect(fn () => $client->request('GET', 'https://idp.example.org/', ['timeout' => 0.0005]))->toThrow(ConnectException::class, 'Timed out')
		->and($mock->count())->toBe(1);
});
