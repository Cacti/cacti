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

/*
 * Plugin repository requests: API calls go through cacti_http() with the
 * GitHub headers, and archive downloads follow GitHub's single redirect to
 * codeload under the same address, scheme and size rules. Downloads run
 * against a local server; the resolver maps the test host names to it.
 */

use Cacti\Plugin\PluginFetcher;

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/include/global.php';
require_once dirname(__DIR__, 3) . '/lib/plugins.php';

/**
 * Starts a PHP built-in server for the download tests.
 *
 * @return array{0: resource, 1: int, 2: string} The process, its port and its request log.
 */
function plugin_fetcher_test_server() : array {
	$dir = sys_get_temp_dir() . '/cacti_fetch_' . bin2hex(random_bytes(4));
	mkdir($dir);
	$log = $dir . '/requests.log';

	file_put_contents($dir . '/router.php', '<?php
$path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
$port = $_SERVER["SERVER_PORT"];
file_put_contents(' . var_export($log, true) . ', $_SERVER["HTTP_HOST"] . $_SERVER["REQUEST_URI"] . " auth=" . ($_SERVER["HTTP_AUTHORIZATION"] ?? "-") . " api=" . ($_SERVER["HTTP_X_GITHUB_API_VERSION"] ?? "-") . "\n", FILE_APPEND);
if (str_starts_with($path, "/repos/cacti/plugin_fixture/tarball")) {
	$path = "/repos/cacti/plugin_fixture/tarball";
}
switch ($path) {
	case "/repos/cacti/plugin_fixture/tarball": header("Location: http://codeload.test:$port/archive", true, 302); break;
	case "/relative": header("Location: /archive", true, 302); break;
	case "/away": header("Location: http://elsewhere.test:$port/archive", true, 302); break;
	case "/https": header("Location: https://codeload.test:$port/archive", true, 302); break;
	case "/porthop": header("Location: http://api.github.test:" . (int) ($_GET["to"] ?? 0) . "/archive", true, 302); break;
	case "/schemehop": header("Location: http://API.github.test:$port/archive", true, 302); break;
	case "/twice": header("Location: http://codeload.test:$port/relative", true, 302); break;
	case "/blocked": header("Location: http://blocked.test:$port/archive", true, 302); break;
	case "/archive": print "ARCHIVE"; break;
	case "/forbidden": http_response_code(403); print "{}"; break;
	case "/big": header("Content-Length: 5000"); print str_repeat("x", 5000); break;
	case "/stream": for ($i = 0; $i < 50; $i++) { print str_repeat("y", 200); flush(); } break;
	default: http_response_code(404); print "{\"message\":\"Not Found\"}";
}');

	for ($attempt = 0; $attempt < 20; $attempt++) {
		$port    = random_int(20000, 60000);
		$process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $dir . '/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

		for ($wait = 0; $wait < 50; $wait++) {
			$socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);

			if ($socket !== false) {
				fclose($socket);

				return [$process, $port, $log];
			}

			usleep(50000);
		}

		proc_terminate($process);
	}

	throw new RuntimeException('Cannot start the test server');
}

/**
 * Returns a fetcher whose resolver sends the test host names to the local server.
 *
 * @param bool $allowHttp Whether plain HTTP is allowed.
 * @param int  $maxBytes  The download size cap.
 *
 * @return PluginFetcher The fetcher.
 */
function plugin_fetcher_test_client(bool $allowHttp = true, int $maxBytes = 1000) : PluginFetcher {
	$resolver = static fn (string $host) : array => in_array($host, ['api.github.test', 'codeload.test', 'elsewhere.test'], true) ? ['127.0.0.1'] : [];

	return new PluginFetcher(null, $resolver, $allowHttp, 'fixture-token', ['codeload.test', 'blocked.test'], $maxBytes);
}

beforeAll(function () {
	[$GLOBALS['plugin_fetch_server'], $GLOBALS['plugin_fetch_port'], $GLOBALS['plugin_fetch_log']] = plugin_fetcher_test_server();
});

afterAll(function () {
	proc_terminate($GLOBALS['plugin_fetch_server']);
	@unlink($GLOBALS['plugin_fetch_log']);
});

beforeEach(function () {
	$this->base = 'http://api.github.test:' . $GLOBALS['plugin_fetch_port'];
	file_put_contents($GLOBALS['plugin_fetch_log'], '');
});

test('a GitHub tarball download follows the redirect to codeload without the token', function () {
	$response = plugin_fetcher_test_client()->download($this->base . '/repos/cacti/plugin_fixture/tarball?ref=v1.0');
	$port     = $GLOBALS['plugin_fetch_port'];

	expect($response)->toBe(['status' => 200, 'body' => 'ARCHIVE', 'error' => ''])
		->and(file($GLOBALS['plugin_fetch_log'], FILE_IGNORE_NEW_LINES))->toBe([
			"api.github.test:$port/repos/cacti/plugin_fixture/tarball?ref=v1.0 auth=- api=2022-11-28",
			"codeload.test:$port/archive auth=- api=2022-11-28",
		]);
});

test('a relative redirect stays on the same host, and plain HTTP never carries the token', function () {
	$response = plugin_fetcher_test_client()->download($this->base . '/relative');

	expect($response['body'])->toBe('ARCHIVE')
		->and(implode("\n", file($GLOBALS['plugin_fetch_log'], FILE_IGNORE_NEW_LINES)))->not->toContain('Bearer');
});

test('a download is refused when it leaves the allowed hosts, schemes or sizes', function (string $path, string $error, bool $allowHttp = true) {
	$response = plugin_fetcher_test_client($allowHttp)->download(($path[0] === '/' ? $this->base : '') . $path);

	expect($response['body'])->toBe('')
		->and($response['error'])->toContain($error);
})->with([
	'another host'          => ['/away', 'unexpected host'],
	'a second redirect'     => ['/twice', 'HTTP 302'],
	'a blocked address'     => ['/blocked', 'disallowed address'],
	'not found'             => ['/missing', 'HTTP 404'],
	'announced too large'   => ['/big', 'size limit'],
	'streamed too large'    => ['/stream', 'size limit'],
	'plain HTTP'            => ['/archive', 'must use HTTPS', false],
	'credentials in URL'    => ['http://user:pw@api.github.test/archive', 'Invalid URL'],
	'no host'               => ['nothing', 'Invalid URL'],
	'unresolvable host'     => ['http://blocked.test/archive', 'disallowed address'],
]);

test('a redirect from HTTP to HTTPS is attempted only over HTTPS', function () {
	// The local server does not speak TLS, so the HTTPS hop fails at the
	// connection; the point is that the hop is attempted as HTTPS.
	$response = plugin_fetcher_test_client()->download($this->base . '/https');

	expect($response['status'])->toBe(0)
		->and($response['error'])->not->toBe('');
});

test('API requests go through cacti_http() with the GitHub headers', function () {
	$calls   = [];
	$http    = static function (string $method, string $url, array $options) use (&$calls) : array {
		$calls[] = [$method, $url, $options];

		return ['success' => true, 'status' => 200, 'body' => '{"ok":true}', 'error' => ''];
	};
	$fetcher = new PluginFetcher($http, null, false, 'secret-token');

	expect($fetcher->request('https://api.github.com/users/cacti/repos'))->toBe(['status' => 200, 'body' => '{"ok":true}', 'error' => '']);

	[$method, $url, $options] = $calls[0];

	expect($method)->toBe('GET')
		->and($url)->toBe('https://api.github.com/users/cacti/repos')
		->and($options['timeout'])->toBe(PluginFetcher::API_TIMEOUT)
		->and($options['headers'])->toContain('X-GitHub-Api-Version: 2022-11-28')
		->and($options['headers'])->toContain('Authorization: Bearer secret-token')
		->and($options['headers'])->toContain('Accept: application/vnd.github+json');
});

test('API requests refuse plain HTTP unless allowed, oversized bodies and failed transfers', function () {
	$big     = static fn () : array => ['success' => true, 'status' => 200, 'body' => str_repeat('x', PluginFetcher::MAX_JSON_BYTES + 1), 'error' => ''];
	$failed  = static fn () : array => ['success' => false, 'status' => 0, 'body' => '', 'error' => 'Target host resolves to a disallowed address'];
	$missing = static fn () : array => ['success' => false, 'status' => 404, 'body' => '{"message":"Not Found"}', 'error' => 'HTTP 404'];

	expect((new PluginFetcher($big, null, false, ''))->request('http://api.github.com/x')['error'])->toContain('HTTPS')
		->and((new PluginFetcher($big, null, true, ''))->request('http://api.github.com/x')['error'])->toContain('size limit')
		->and((new PluginFetcher($failed, null, false, ''))->request('https://api.github.com/x')['error'])->toContain('disallowed')
		->and((new PluginFetcher($missing, null, false, ''))->request('https://api.github.com/x'))->toBe(['status' => 404, 'body' => '{"message":"Not Found"}', 'error' => ''])
		->and((new PluginFetcher($missing, null, false, ''))->headers())->not->toContain('Authorization: Bearer ');
});

test('the default fetcher reads its settings and uses cacti_http()', function () {
	$GLOBALS['config'][OPTIONS_CLI]['github_allow_http']   = 'on';
	$GLOBALS['config'][OPTIONS_CLI]['github_access_token'] = 'configured-token';

	try {
		expect((new PluginFetcher())->headers())->toContain('Authorization: Bearer configured-token');

		// cacti_http() refuses the loopback address, which proves it is the transport.
		expect((new PluginFetcher())->request('http://127.0.0.1:1/x')['error'])->toContain('disallowed');
	} finally {
		unset($GLOBALS['config'][OPTIONS_CLI]['github_allow_http'], $GLOBALS['config'][OPTIONS_CLI]['github_access_token']);
	}
});

test('the transfer callbacks record the Location header and stop oversized bodies', function () {
	$state    = new ArrayObject(['location' => '', 'exceeded' => false]);
	$location = PluginFetcher::locationRecorder($state);
	$guard    = PluginFetcher::sizeGuard($state, 10);

	expect($location(null, "Content-Type: x\r\n"))->toBe(17)
		->and($location(null, "location: https://codeload.github.com/a\r\n"))->toBe(41)
		->and($state['location'])->toBe('https://codeload.github.com/a')
		->and($guard(null, 0, 10))->toBe(0)
		->and($state['exceeded'])->toBeFalse()
		->and($guard(null, 11, 0))->toBe(1)
		->and($state['exceeded'])->toBeTrue();
});

test('redirect targets resolve against the URL that returned them', function () {
	expect(PluginFetcher::absolute('https://codeload.github.com/x', 'https://api.github.com/a'))->toBe('https://codeload.github.com/x')
		->and(PluginFetcher::absolute('/x', 'https://ghe.example:8443/api/v3/a'))->toBe('https://ghe.example:8443/x')
		->and(PluginFetcher::absolute('//evil.example/x', 'https://api.github.com/a'))->toBe('')
		->and(PluginFetcher::absolute('x', 'https://api.github.com/a'))->toBe('')
		->and(PluginFetcher::absolute('/x', 'not a url'))->toBe('');
});

test('plugin_make_github_request reports GitHub rate limits and leaves no temporary file', function (string $type) {
	$before                  = glob(sys_get_temp_dir() . '/curlfile.output.*') ?: [];
	$http                    = static fn () : array => ['success' => false, 'status' => 403, 'body' => '', 'error' => 'HTTP 403'];
	$_SESSION[SESS_MESSAGES] = [];

	$fetcher = $type === 'file'
		? new PluginFetcher(null, static fn () : array => ['127.0.0.1'], true, '', [], 1000)
		: new PluginFetcher($http, null, true, '');
	$url = $type === 'file' ? 'http://api.github.test:' . $GLOBALS['plugin_fetch_port'] . '/forbidden' : 'https://api.github.com/x';

	expect(plugin_make_github_request($url, $type, $fetcher))->toBeFalse();

	if ($type === 'json') {
		expect($_SESSION[SESS_MESSAGES]['rate_limited']['message'])->toContain('rate limited by GitHub');
	}

	expect(glob(sys_get_temp_dir() . '/curlfile.output.*') ?: [])->toBe($before);
})->with(['json', 'file']);

test('plugin_make_github_request returns the decoded API message, the body, or false on errors', function () {
	$message                 = static fn () : array => ['success' => false, 'status' => 429, 'body' => '{"message":"API rate limit exceeded"}', 'error' => 'HTTP 429'];
	$ok                      = static fn () : array => ['success' => true, 'status' => 200, 'body' => '{"a":1}', 'error' => ''];
	$failed                  = static fn () : array => ['success' => false, 'status' => 0, 'body' => '', 'error' => 'timeout'];
	$_SESSION[SESS_MESSAGES] = [];

	expect(plugin_make_github_request('https://x.example/a', 'json', new PluginFetcher($message, null, false, '')))->toBeFalse()
		->and($_SESSION[SESS_MESSAGES]['rate_limited']['message'])->toBe('API rate limit exceeded')
		->and(plugin_make_github_request('https://x.example/a', 'json', new PluginFetcher($ok, null, false, '')))->toBe(['a' => 1])
		->and(plugin_make_github_request('https://x.example/a', 'raw', new PluginFetcher($ok, null, false, '')))->toBe('{"a":1}')
		->and(plugin_make_github_request('https://x.example/a', 'json', new PluginFetcher($failed, null, false, '')))->toBeFalse()
		->and($_SESSION[SESS_MESSAGES]['curl_error']['message'])->toContain('timeout');
});

test('plugin_make_github_request no longer opens its own cURL handle or temporary file', function () {
	$source = file_get_contents(dirname(__DIR__, 3) . '/lib/plugins.php');
	$start  = strpos($source, 'function plugin_make_github_request(');
	$body   = substr($source, $start, strpos($source, "\n}\n", $start) - $start);

	expect($body)->not->toContain('curl_init')
		->and($body)->not->toContain('curl_exec')
		->and($body)->not->toContain('sys_get_temp_dir')
		->and($body)->not->toContain('Google');
});

test('fetching the latest plugins records releases and the default branch, following the tarball redirect', function () {
	require_once dirname(__DIR__, 2) . '/Helpers/PluginServiceHarness.php';

	$h    = new PluginServiceHarness();
	$base = $this->base;

	try {
		$h->db->exec('DROP TABLE plugin_available');
		$h->db->exec('CREATE TABLE plugin_available (plugin TEXT, description TEXT, author TEXT, webpage TEXT, tag_name TEXT, compat TEXT, requires TEXT, published_at TEXT, body TEXT, info TEXT, readme TEXT, changelog TEXT, archive TEXT, is_branch INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (plugin, tag_name))');

		$GLOBALS['config'][OPTIONS_CLI]['github_repository'] = $base;
		$GLOBALS['config'][OPTIONS_CLI]['github_user']       = 'cacti';
		$GLOBALS['config'][OPTIONS_CLI]['github_allow_http'] = 'on';

		$info = base64_encode("[info]\nname = fixture\nversion = 1.0\ncompat = 1.3.0\nlongname = Fixture\nauthor = Cacti tests\n");
		$api  = static function (string $method, string $url) use ($base, $info) : array {
			$path = substr($url, strlen($base));
			$body = match (true) {
				// An empty repository comes first; it has no archive, and the next one is still fetched.
				$path === '/users/cacti/repos'                        => [['full_name' => 'cacti/plugin_empty'], ['full_name' => 'cacti/plugin_fixture']],
				$path === '/repos/cacti/plugin_empty/releases'        => [['tag_name' => 'v9', 'published_at' => '2026-01-01T00:00:00Z', 'body' => '']],
				$path === '/repos/cacti/plugin_empty?rel=develop'     => ['pushed_at' => '2026-02-01T00:00:00Z', 'default_branch' => 'main'],
				$path === '/repos/cacti/plugin_fixture/releases'      => [['tag_name' => 'v1.0', 'published_at' => '2026-01-01T00:00:00Z', 'body' => 'notes']],
				$path === '/repos/cacti/plugin_fixture?rel=develop'   => ['pushed_at' => '2026-02-01T00:00:00Z', 'default_branch' => 'main'],
				str_contains($path, '/contents/INFO')                 => ['content' => $info],
				default                                               => ['message' => 'Not Found'],
			};

			return ['success' => true, 'status' => 200, 'body' => json_encode($body), 'error' => ''];
		};

		$resolver = static fn (string $host) : array => in_array($host, ['api.github.test', 'codeload.test'], true) ? ['127.0.0.1'] : [];
		$fetcher  = new PluginFetcher($api, $resolver, true, '', ['codeload.test'], 1000);
		$progress = [];
		ob_start();

		try {
			$found = plugin_fetch_latest_plugins($fetcher, static function (string $message) use (&$progress) : void {
				$progress[] = $message;
			});
		} finally {
			$output = ob_get_clean();
		}

		expect($progress)->toBe(['Fetched User cacti with key', 'Queueing Plugin cacti/plugin_empty', 'Queueing Plugin cacti/plugin_fixture'])
			->and($output)->toContain("Plugin 'empty' v9 was skipped")
			->and($output)->toContain("Plugin 'empty' main was skipped");

		$rows = $h->db->query('SELECT tag_name, is_branch, compat, archive FROM plugin_available ORDER BY tag_name')->fetchAll();

		$requests = implode("\n", file($GLOBALS['plugin_fetch_log'], FILE_IGNORE_NEW_LINES));

		expect($requests)->toContain('/repos/cacti/plugin_fixture/tarball/refs%2Ftags%2Fv1.0 ')
			->and($requests)->toContain('/repos/cacti/plugin_fixture/tarball/refs%2Fheads%2Fmain ');

		expect(array_keys($found))->toBe(['empty', 'fixture'])
			->and($rows)->toBe([
				['tag_name' => 'main', 'is_branch' => 1, 'compat' => '1.3.0', 'archive' => base64_encode('ARCHIVE')],
				['tag_name' => 'v1.0', 'is_branch' => 0, 'compat' => '1.3.0', 'archive' => base64_encode('ARCHIVE')],
			]);
	} finally {
		unset($GLOBALS['config'][OPTIONS_CLI]['github_repository'], $GLOBALS['config'][OPTIONS_CLI]['github_user'], $GLOBALS['config'][OPTIONS_CLI]['github_allow_http']);
		$h->close();
	}
});

test('repository URLs name the release or branch by its fully qualified ref', function () {
	expect(plugin_repository_ref_urls('https://api.github.com/repos/cacti/plugin_x', 'refs/tags/v1.0'))->toBe([
		'changelog' => 'https://api.github.com/repos/cacti/plugin_x/contents/CHANGELOG.md?ref=refs%2Ftags%2Fv1.0',
		'readme'    => 'https://api.github.com/repos/cacti/plugin_x/contents/README.md?ref=refs%2Ftags%2Fv1.0',
		'info'      => 'https://api.github.com/repos/cacti/plugin_x/contents/INFO?ref=refs%2Ftags%2Fv1.0',
		'archive'   => 'https://api.github.com/repos/cacti/plugin_x/tarball/refs%2Ftags%2Fv1.0',
	])->and(plugin_repository_ref_urls('https://x/r', 'refs/heads/a b')['archive'])->toBe('https://x/r/tarball/refs%2Fheads%2Fa%20b');
});

test('a redirect to the same host on another port is followed without the token', function () {
	[$second, $port2, $log2] = plugin_fetcher_test_server();
	$resolver                = static fn (string $host) : array => ['127.0.0.1'];
	$fetcher                 = new PluginFetcher(null, $resolver, true, 'fixture-token', ['api.github.test'], 1000);

	try {
		$response = $fetcher->download($this->base . '/porthop?to=' . $port2);

		expect($response['body'])->toBe('ARCHIVE')
			->and(file($log2, FILE_IGNORE_NEW_LINES)[0])->toContain('/archive auth=-');

		expect($fetcher->download($this->base . '/schemehop')['body'])->toBe('ARCHIVE');
	} finally {
		proc_terminate($second);
	}
});

test('the token goes only to the exact HTTPS origin it was configured for', function () {
	$origin = PluginFetcher::origin('https://api.github.com/repos/x/tarball');

	expect(PluginFetcher::sendsToken($origin, 'https://API.github.com/archive'))->toBeTrue()
		->and(PluginFetcher::sendsToken($origin, 'https://api.github.com:443/a'))->toBeTrue()
		->and(PluginFetcher::sendsToken($origin, 'https://api.github.com:8443/a'))->toBeFalse()
		->and(PluginFetcher::sendsToken($origin, 'http://api.github.com/a'))->toBeFalse()
		->and(PluginFetcher::sendsToken($origin, 'https://codeload.github.com/a'))->toBeFalse()
		->and(PluginFetcher::sendsToken(PluginFetcher::origin('http://mirror/a'), 'http://mirror/b'))->toBeFalse();

	$calls = [];
	$http  = static function (string $method, string $url, array $options) use (&$calls) : array {
		$calls[] = $options['headers'];

		return ['success' => true, 'status' => 200, 'body' => '{}', 'error' => ''];
	};
	$fetcher = new PluginFetcher($http, null, true, 'secret-token');
	$fetcher->request('http://mirror.lab/x');

	expect($calls[0])->not->toContain('Authorization: Bearer secret-token');
});

test('origins and HTTPS downgrades are classified', function () {
	expect(PluginFetcher::origin('https://API.github.com/x'))->toBe('https://api.github.com:443')
		->and(PluginFetcher::origin('http://api.github.com/x'))->toBe('http://api.github.com:80')
		->and(PluginFetcher::origin('https://api.github.com:8443/x'))->toBe('https://api.github.com:8443')
		->and(PluginFetcher::downgrades('https://api.github.com/a', 'http://api.github.com/b'))->toBeTrue()
		->and(PluginFetcher::downgrades('https://api.github.com/a', 'https://codeload.github.com/b'))->toBeFalse()
		->and(PluginFetcher::downgrades('http://mirror/a', 'http://mirror/b'))->toBeFalse()
		->and(PluginFetcher::downgrades('http://mirror/a', 'https://mirror/b'))->toBeFalse();
});
