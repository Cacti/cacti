<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * IPv6 handling in the reverse DNS lookup, the proxy header client address and
 * the RRDtool proxy connection.  The DNS and RRDtool proxy cases talk to real
 * servers on ::1 run as child processes.
 */

foreach (array(
	'CACTI_WEB'               => false,
	'OPTIONS_CLI'             => 'options_cli',
	'OPTIONS_WEB'             => 'options_web',
	'POLLER_VERBOSITY_NONE'   => 1,
	'POLLER_VERBOSITY_LOW'    => 2,
	'POLLER_VERBOSITY_MEDIUM' => 3,
	'POLLER_VERBOSITY_HIGH'   => 4,
	'POLLER_VERBOSITY_DEBUG'  => 5,
	'POLLER_VERBOSITY_DEVDBG' => 6,
) as $ipv6_constant => $ipv6_value) {
	if (!defined($ipv6_constant)) {
		define($ipv6_constant, $ipv6_value);
	}
}

if (!function_exists('api_plugin_hook_function')) {
	function api_plugin_hook_function($name, $parm = '') {
		return $parm;
	}
}

/* lib/rrd.php reads a setting when it loads */
$GLOBALS['config']['is_web']               = false;
$GLOBALS['config']['poller_id']            = 1;
$GLOBALS['config']['config_options_array'] = array('log_verbosity' => POLLER_VERBOSITY_NONE, 'storage_location' => 0);

require_once dirname(__DIR__, 3) . '/lib/functions.php';
require_once dirname(__DIR__, 3) . '/lib/rrd.php';
require_once dirname(__DIR__, 3) . '/lib/api_automation.php';

/**
 * Starts a PHP child process running $code and returns [process, stdout pipe, first line].
 */
function ipv6_helpers_child($code) {
	$process = proc_open(array(PHP_BINARY, '-r', $code), array(1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
	$line    = trim((string) fgets($pipes[1]));

	return array($process, $pipes[1], $line);
}

function ipv6_helpers_stop($child) {
	fclose($child[1]);
	proc_terminate($child[0]);
	proc_close($child[0]);
}

/* A DNS server on udp [::1]:53 that answers one PTR query with host.example.com. */
function ipv6_helpers_dns_server() {
	$code = <<<'PHP'
$server = @stream_socket_server('udp://[::1]:53', $errno, $errstr, STREAM_SERVER_BIND);
if ($server === false) { echo "unavailable\n"; exit; }
echo "ready\n";
$read = array($server); $write = $except = null;
if (!stream_select($read, $write, $except, 5)) { exit; }
$query = stream_socket_recvfrom($server, 512, 0, $peer);
stream_socket_sendto($server, $query . "\xC0\x0C\0\x0C\0\1\0\0\x0E\x10\0\x12\4host\7example\3com\0", 0, $peer);
PHP;

	return ipv6_helpers_child($code);
}

/* A TCP server standing in for an RRDtool proxy: it reports the connection and ends the key exchange. */
function ipv6_helpers_rrdp_server($bind = '[::1]') {
	$code = '$bind = ' . var_export($bind, true) . ';' . <<<'PHP'
$server = @stream_socket_server('tcp://' . $bind . ':0', $errno, $errstr);
if ($server === false) { echo "unavailable\n"; exit; }
$name = stream_socket_get_name($server, false);
echo substr($name, strrpos($name, ':') + 1) . "\n";
$read = array($server); $write = $except = null;
if (!stream_select($read, $write, $except, 5)) { exit; }
$client = stream_socket_accept($server, 1);
echo "accepted\n";
$data = '';
while (strpos($data, "_EOT_\r\n") === false && !feof($client)) { $data .= fread($client, 1000); }
fwrite($client, "_EOT_\r\n");
fclose($client);
PHP;

	return ipv6_helpers_child($code);
}

/* A local TCP port with nothing listening on it. */
function ipv6_helpers_closed_port() {
	$probe = stream_socket_server('tcp://127.0.0.1:0');
	$name  = stream_socket_get_name($probe, false);
	fclose($probe);

	return (int) substr($name, strrpos($name, ':') + 1);
}

function ipv6_helpers_rrdp_options($server, $port, $backup = '', $backup_port = 40301) {
	global $config;

	$config['is_web']               = false;
	$config['config_options_array'] = array(
		'log_verbosity'           => POLLER_VERBOSITY_NONE,
		'rrdp_load_balancing'     => '',
		'rrdp_server'             => $server,
		'rrdp_port'               => $port,
		'rrdp_server_backup'      => $backup,
		'rrdp_port_backup'        => $backup_port,
		'rrdp_fingerprint'        => 'none',
		'rrdp_fingerprint_backup' => 'none',
		'rsa_public_key'          => 'none',
	);
}

beforeEach(function () {
	global $config;

	$config['is_web']               = false;
	$config['poller_id']            = 1;
	$config['config_options_array'] = array('log_verbosity' => POLLER_VERBOSITY_NONE);
});

test('cacti_format_ipv6_colon brackets an IPv6 literal with a zone index', function () {
	expect(cacti_format_ipv6_colon('fe80::1%eth0'))->toBe('[fe80::1%eth0]')
		->and(cacti_format_ipv6_colon('2001:db8::1'))->toBe('[2001:db8::1]')
		->and(cacti_format_ipv6_colon('[2001:db8::1]'))->toBe('[2001:db8::1]')
		->and(cacti_format_ipv6_colon('[fe80::1%eth0]'))->toBe('[fe80::1%eth0]')
		->and(cacti_format_ipv6_colon('192.0.2.1'))->toBe('192.0.2.1')
		->and(cacti_format_ipv6_colon('dns.example.com'))->toBe('dns.example.com')
		->and(cacti_format_ipv6_colon('host%eth0'))->toBe('host%eth0')
		->and(cacti_format_ipv6_colon('fe80::1%'))->toBe('fe80::1%')
		->and(cacti_format_ipv6_colon('::1%a b;c'))->toBe('::1%a b;c')
		->and(cacti_format_ipv6_colon('fe80::1%eth0]'))->toBe('fe80::1%eth0]');
});

test('get_dns_from_ip queries a DNS server given as an IPv6 address', function () {
	$dns = ipv6_helpers_dns_server();

	try {
		if ($dns[2] !== 'ready') {
			$this->markTestSkipped('udp [::1]:53 cannot be bound here; the workflow lowers the privileged port limit');
		}

		expect(get_dns_from_ip('192.0.2.10', '::1', 2000))->toBe('HOST.EXAMPLE.COM');
	} finally {
		ipv6_helpers_stop($dns);
	}
});

test('automation_get_dns_from_ip queries a DNS server given as an IPv6 address', function () {
	$dns = ipv6_helpers_dns_server();

	try {
		if ($dns[2] !== 'ready') {
			$this->markTestSkipped('udp [::1]:53 cannot be bound here; the workflow lowers the privileged port limit');
		}

		expect(strtoupper(automation_get_dns_from_ip('192.0.2.10', '::1', 2000)))->toBe('HOST.EXAMPLE.COM');
	} finally {
		ipv6_helpers_stop($dns);
	}
});

test('get_client_addr ignores whitespace around proxy header addresses', function (string $header, $expected) {
	global $config, $allowed_proxy_headers;

	$allowed_proxy_headers   = array('HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR');
	$config['proxy_headers'] = array('HTTP_X_FORWARDED_FOR');

	$saved = $_SERVER;
	$_SERVER['REMOTE_ADDR']          = '192.0.2.200';
	$_SERVER['HTTP_X_FORWARDED_FOR'] = $header;

	try {
		expect(get_client_addr())->toBe($expected);
	} finally {
		$_SERVER = $saved;
		unset($config['proxy_headers']);
	}
})->with(array(
	'proxy appended after an unknown hop'  => array('unknown, 2001:db8::2', '2001:db8::2'),
	'space before the separator'           => array('2001:db8::2 , 198.51.100.7', '2001:db8::2'),
	'first valid entry still wins'         => array('198.51.100.7, 2001:db8::2', '198.51.100.7'),
	'no valid entry falls back to the peer' => array('unknown, not-an-ip', '192.0.2.200'),
));

test('get_client_addr reads forwarded headers only from a listed proxy', function (string $peer, string $header, $expected) {
	global $config, $allowed_proxy_headers;

	$allowed_proxy_headers     = array('HTTP_X_FORWARDED_FOR', 'HTTP_CLIENT_IP', 'REMOTE_ADDR');
	$config['proxy_headers']   = array('HTTP_X_FORWARDED_FOR', 'HTTP_CLIENT_IP');
	$config['trusted_proxies'] = array('192.0.2.200', '10.0.0.0/8', '2001:db8:1::/48');

	$saved = $_SERVER;
	$_SERVER['REMOTE_ADDR']          = $peer;
	$_SERVER['HTTP_X_FORWARDED_FOR'] = $header;
	$_SERVER['HTTP_CLIENT_IP']       = '203.0.113.50';

	try {
		expect(get_client_addr())->toBe($expected);
	} finally {
		$_SERVER = $saved;
		unset($config['proxy_headers'], $config['trusted_proxies']);
	}
})->with(array(
	'peer that is not listed'             => array('198.51.100.7', '203.0.113.9', '198.51.100.7'),
	'listed proxy'                        => array('192.0.2.200', '203.0.113.9', '203.0.113.9'),
	'entry sent by the client'            => array('192.0.2.200', '198.51.100.1, 203.0.113.9', '203.0.113.9'),
	'chain of listed proxies'             => array('192.0.2.200', '198.51.100.1, 203.0.113.9 , 10.1.2.3', '203.0.113.9'),
	'IPv6 proxy and client'               => array('2001:db8:1::5', '2001:db8:2::9', '2001:db8:2::9'),
	'entry that is not an address'        => array('192.0.2.200', '203.0.113.9, unknown', '203.0.113.50'),
	'no forwarded header uses the next'   => array('192.0.2.200', '', '203.0.113.50'),
	'peer address missing'                => array('', '203.0.113.9', false),
));

test('get_client_addr returns a listed proxy that names no other client', function () {
	global $config, $allowed_proxy_headers;

	$allowed_proxy_headers     = array('HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR');
	$config['trusted_proxies'] = array('192.0.2.200', '10.0.0.0/8');

	$saved = $_SERVER;
	$_SERVER['REMOTE_ADDR']          = '192.0.2.200';
	$_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.4';

	try {
		$config['proxy_headers'] = true;
		expect(get_client_addr())->toBe('192.0.2.200');

		/* the list does not enable the headers */
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';
		$config['proxy_headers']         = null;
		expect(get_client_addr())->toBe('192.0.2.200');
	} finally {
		$_SERVER = $saved;
		unset($config['proxy_headers'], $config['trusted_proxies']);
	}
});

test('__rrd_proxy_init connects to an RRDtool proxy given as an IPv6 address', function (string $form) {
	$proxy = ipv6_helpers_rrdp_server();

	try {
		if (!ctype_digit($proxy[2])) {
			$this->markTestSkipped('tcp [::1] cannot be bound here');
		}

		ipv6_helpers_rrdp_options($form, (int) $proxy[2]);

		__rrd_proxy_init('POLLER');

		expect(trim((string) fgets($proxy[1])))->toBe('accepted');
	} finally {
		ipv6_helpers_stop($proxy);
	}
})->with(array(
	'bare'      => array('::1'),
	'bracketed' => array('[::1]'),
));

test('__rrd_proxy_init falls back to a backup RRDtool proxy given as an IPv6 address', function () {
	$proxy = ipv6_helpers_rrdp_server();

	try {
		if (!ctype_digit($proxy[2])) {
			$this->markTestSkipped('tcp [::1] cannot be bound here');
		}

		ipv6_helpers_rrdp_options('127.0.0.1', ipv6_helpers_closed_port(), '::1', (int) $proxy[2]);

		__rrd_proxy_init('POLLER');

		expect(trim((string) fgets($proxy[1])))->toBe('accepted');
	} finally {
		ipv6_helpers_stop($proxy);
	}
});

test('__rrd_proxy_init still connects to an IPv4 RRDtool proxy', function () {
	$proxy = ipv6_helpers_rrdp_server('127.0.0.1');

	try {
		ipv6_helpers_rrdp_options('127.0.0.1', (int) $proxy[2]);

		__rrd_proxy_init('POLLER');

		expect(trim((string) fgets($proxy[1])))->toBe('accepted');
	} finally {
		ipv6_helpers_stop($proxy);
	}
});
