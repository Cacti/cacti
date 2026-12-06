<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * IPv6 handling in the reverse DNS lookup, the Remote Data Collector URL, the
 * proxy header client address and the RRDtool proxy connection.  The DNS and
 * RRDtool proxy cases talk to real servers on ::1 run as child processes.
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

if (!function_exists('db_fetch_cell_prepared')) {
	function db_fetch_cell_prepared($sql, $params = array(), $col_name = '', $log = true) {
		return $GLOBALS['ipv6_helpers_poller_hostname'] ?? '';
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

/* Answers a test HTTP request in place of the network, recording the URL. */
class Ipv6HelpersHttpRecorder {
	public static $urls = array();
	public $context;
	private $body = 'collector-ok';

	public function stream_open($path, $mode, $options, &$opened_path) {
		self::$urls[] = $path;

		return true;
	}

	public function stream_read($count) {
		$chunk      = substr($this->body, 0, $count);
		$this->body = (string) substr($this->body, strlen($chunk));

		return $chunk;
	}

	public function stream_eof() {
		return $this->body === '';
	}

	public function stream_stat() {
		return array();
	}
}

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

test('call_remote_data_collector brackets an IPv6 poller address in the URL', function () {
	$GLOBALS['ipv6_helpers_poller_hostname'] = '2001:db8::5';
	Ipv6HelpersHttpRecorder::$urls = array();

	stream_wrapper_unregister('http');
	stream_wrapper_register('http', 'Ipv6HelpersHttpRecorder');

	try {
		$output = call_remote_data_collector(1, '/remote_agent.php?action=ping');
	} finally {
		stream_wrapper_restore('http');
	}

	expect(Ipv6HelpersHttpRecorder::$urls)->toHaveCount(1)
		->and(parse_url(Ipv6HelpersHttpRecorder::$urls[0], PHP_URL_HOST))->toBe('[2001:db8::5]')
		->and(parse_url(Ipv6HelpersHttpRecorder::$urls[0], PHP_URL_PATH))->toBe('/remote_agent.php')
		->and($output)->toBe('collector-ok');
});

test('call_remote_data_collector leaves an IPv4 poller address unchanged', function () {
	$GLOBALS['ipv6_helpers_poller_hostname'] = '192.0.2.5';
	Ipv6HelpersHttpRecorder::$urls = array();

	stream_wrapper_unregister('http');
	stream_wrapper_register('http', 'Ipv6HelpersHttpRecorder');

	try {
		call_remote_data_collector(1, '/remote_agent.php?action=ping');
	} finally {
		stream_wrapper_restore('http');
	}

	expect(Ipv6HelpersHttpRecorder::$urls)->toBe(array(get_url_type() . '://192.0.2.5/remote_agent.php?action=ping'));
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
