<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * call_remote_data_collector() issued an outbound file_get_contents() to any
 * hostname stored in the poller table, including loopback and link-local
 * addresses, so an admin could point a remote collector at 127.0.0.1 or the
 * cloud metadata endpoint (169.254.169.254) and turn a status poll into SSRF.
 * The resolved target is now checked against reserved ranges before the fetch,
 * while private LAN ranges (used by legitimate distributed collectors) stay
 * allowed.
 */

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';

/**
 * Stands in for the http and https stream wrappers so that no test can open a
 * socket: it records every URL a fetch would have opened and then refuses it.
 */
class SsrfRecordingWrapper {
	public static array $opened = [];

	/** @var resource|null */
	public $context;

	public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool {
		self::$opened[] = $path;

		return false;
	}

	public function url_stat(string $path, int $flags): array|false {
		return false;
	}
}

function _crdc_body(string $src): string {
	$start = strpos($src, 'function call_remote_data_collector(');
	expect($start)->not->toBeFalse();
	$end = strpos($src, "\nfunction ", $start + 1);

	if ($end === false) {
		$end = strlen($src);
	}

	return substr($src, $start, $end - $start);
}

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$this->conn = new FakeMySQLPDO();
	$this->conn->exec('CREATE TABLE poller (id INTEGER PRIMARY KEY, hostname TEXT)');
	$database_sessions["$database_hostname:$database_port:$database_default"] = $this->conn;

	$this->logfile = tempnam(sys_get_temp_dir(), 'ssrf-collector-log-');

	$config[OPTIONS_CLI]['path_cactilog']          = $this->logfile;
	$config[OPTIONS_CLI]['log_destination']        = 1;
	$config[OPTIONS_CLI]['selective_debug']        = '';
	$config[OPTIONS_CLI]['selective_plugin_debug'] = '';
	$config[OPTIONS_CLI]['log_verbosity']          = POLLER_VERBOSITY_LOW;
	$config[OPTIONS_CLI]['remote_agent_port']      = '';
	$config[OPTIONS_CLI]['remote_agent_ca_file']   = '';
	$config[OPTIONS_CLI]['force_https']            = '';

	// the suite runs without a network; a fetch that got past the guard must
	// still end here instead of opening a socket
	SsrfRecordingWrapper::$opened = [];

	foreach (['http', 'https'] as $scheme) {
		stream_wrapper_unregister($scheme);
		stream_wrapper_register($scheme, SsrfRecordingWrapper::class);
	}
});

afterEach(function () {
	foreach (['http', 'https'] as $scheme) {
		stream_wrapper_unregister($scheme);
		stream_wrapper_restore($scheme);
	}

	unlink($this->logfile);
});

test('the target IP is checked against reserved ranges before the fetch', function (string $hostname, string $address) {
	$this->conn->prepare('INSERT INTO poller (id, hostname) VALUES (7, ?)')->execute([$hostname]);

	expect(call_remote_data_collector(7, '/remote_agent.php?action=polldata'))->toBeFalse()
		// nothing was fetched
		->and(SsrfRecordingWrapper::$opened)->toBe([])
		->and(file_get_contents($this->logfile))->toContain(
			'SECURITY: Refusing Remote Data Collector fetch for PollerID:7 to disallowed address ' . $address . '.'
		);
})->with([
	'loopback'                => ['127.0.0.1', '127.0.0.1'],
	'cloud metadata endpoint' => ['169.254.169.254', '169.254.169.254'],
	'unspecified'             => ['0.0.0.0', '0.0.0.0'],
	'ipv6 loopback'           => ['::1', '::1'],
	'bracketed ipv6 loopback' => ['[::1]', '::1'],
]);

test('the outbound request is pinned to the validated IP, not the hostname', function () {
	// The fetch connects to the resolved and validated IP, so the OS cannot
	// resolve the hostname a second time (DNS rebinding); the hostname rides in
	// the Host header and TLS peer_name instead. Staging that needs a name that
	// resolves to a LAN address and a fetch that completes, and the suite has
	// neither DNS nor a network, so these stay source assertions.
	$body = _crdc_body(file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php'));

	expect($body)->toContain('$connect_host = filter_var($target_ip');
	expect($body)->toContain("get_url_type() . '://' . \$connect_host . \$port . \$url");
	expect($body)->toContain("\$fgc_contextoption['http']['header'] .= 'Host: ' . \$host_header");
	expect($body)->toContain('get_default_contextoption(false, $normalized_host)');

	// the raw hostname must no longer be the connect target in the URL
	expect($body)->not->toContain("'://' . \$url_host");
});

test('reserved and loopback/link-local targets are blocked', function (string $ip) {
	expect(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE))->toBeFalse();
})->with(['127.0.0.1', '169.254.169.254', '0.0.0.0', '::1']);

test('private LAN ranges used by distributed collectors are still allowed', function (string $ip) {
	expect(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE))->not->toBeFalse();
})->with(['10.0.0.5', '172.16.4.4', '192.168.1.10', '8.8.8.8']);
