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

$called_by_script_server = true;
require_once dirname(__DIR__, 2) . '/scripts/ss_redis.php';

it('returns U on invalid host, invalid socket, or unreachable endpoint', function () {
	expect(ss_redis('', '6379', '', 'clients'))->toBe('U');
	expect(ss_redis('redis.example/bad', '6379', '', 'clients'))->toBe('U');
	expect(ss_redis('localhost', '6379', '', 'clients', '/tmp/bad;sock'))->toBe('U');
	expect(ss_redis('localhost', '6379', '', 'clients', '/tmp/nonexistent-cacti-redis.sock'))->toBe('U');
});

it('parses INFO ALL output and formats all sections with <= 19 char keys', function () {
	$raw = implode("\r\n", [
		'# Clients',
		'connected_clients:18',
		'blocked_clients:2',
		'tracking_clients:1',
		'rejected_connections:0',
		'total_connections_received:450',
		'# Memory',
		'used_memory:1048576',
		'used_memory_rss:2097152',
		'used_memory_peak:3145728',
		'mem_fragmentation_ratio:2.00',
		'maxmemory:134217728',
		'# Stats',
		'instantaneous_ops_per_sec:320',
		'keyspace_hits:9000',
		'keyspace_misses:1000',
		'expired_keys:45',
		'evicted_keys:0',
		'total_commands_processed:120000',
		'sync_full:1',
		'sync_partial_ok:3',
		'total_net_input_bytes:55000',
		'total_net_output_bytes:88000',
		'# Persistence',
		'rdb_changes_since_last_save:12',
		'rdb_last_bgsave_time_sec:1',
		'aof_current_size:4096',
		'aof_base_size:2048',
		'# Replication',
		'connected_slaves:2',
		'master_repl_offset:999111',
		'repl_backlog_size:1048576',
		'# CPU',
		'used_cpu_sys:12.50',
		'used_cpu_user:24.75',
		'# Keyspace',
		'db0:keys=100,expires=10,avg_ttl=1000',
		'db2:keys=55,expires=0,avg_ttl=0',
	]);

	$info = ss_redis_parse_info($raw);
	expect($info['_total_keys'])->toBe('155');

	foreach (['clients', 'memory', 'commands', 'persistence', 'replication', 'cpu_network', 'all'] as $section) {
		$out = ss_redis_format($info, $section);
		expect($out)->not->toBe('U');

		foreach (explode(' ', $out) as $pair) {
			[$k, $v] = explode(':', $pair, 2);
			expect(strlen($k))->toBeLessThanOrEqual(19)
				->and(is_numeric($v))->toBeTrue();
		}
	}

	expect(ss_redis_format($info, 'unknown_section'))->toBe('U');
});

it('distinguishes missing or malformed INFO values from an observed zero', function () {
	$info = ss_redis_parse_info("connected_clients:2\r\nblocked_clients:0\r\ntracking_clients:n/a\r\n");

	expect(ss_redis_format($info, 'clients'))
		->toBe('connected_clients:2 blocked_clients:0 tracking_clients:U rejected_conns:U total_conns_rec:U')
		->and(ss_redis_format($info, 'cpu_network'))->toContain('total_keys:U');
});

it('only sums complete key counts and preserves an empty keyspace', function () {
	$empty   = ss_redis_parse_info("# Keyspace\r\n");
	$partial = ss_redis_parse_info("# Keyspace\r\ndb0:keys=1,expires=0\r\ndb1:keys=2x,expires=0\r\n");

	expect(ss_redis_format($empty, 'cpu_network'))->toContain('total_keys:0')
		->and(ss_redis_format($partial, 'cpu_network'))->toContain('total_keys:U');
});

it('handles RESP2 socket protocol replies including AUTH and error branches', function () {
	[$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

	$infoBody = "connected_clients:7\r\ndb0:keys=12,expires=0\r\n";
	fwrite($server, "+OK\r\n$" . strlen($infoBody) . "\r\n" . $infoBody . "\r\n");

	$out = ss_redis_collect($client, 'redis.example', 's3cr3t', 'clients');
	expect($out)->toContain('connected_clients:7');
	fclose($client);
	fclose($server);

	// AUTH error
	[$c2, $s2] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
	fwrite($s2, "-WRONGPASS invalid password\r\n");
	expect(ss_redis_collect($c2, 'redis.example', 'bad', 'all'))->toBe('U');
	fclose($c2);
	fclose($s2);

	// INFO error & nil bulk & integer
	[$c3, $s3] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
	fwrite($s3, "-ERR unknown command\r\n:42\r\n$-1\r\n?invalid\r\n");
	expect(ss_redis_collect($c3, 'redis.example', '', 'all'))->toBe('U');
	expect(ss_redis_read_reply($c3))->toBe('42');
	expect(ss_redis_read_reply($c3))->toBe('');
	expect(ss_redis_read_reply($c3))->toBeNull();
	fclose($s3);
	expect(ss_redis_read_reply($c3))->toBeNull();
	fclose($c3);

	// Truncated bulk string hits EOF immediately when writer closes
	[$c4, $s4] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
	fwrite($s4, "\$5\r\nab");
	fclose($s4);
	expect(ss_redis_read_reply($c4))->toBeNull();
	fclose($c4);

	// Port clamping, empty section default, and TLS target failure
	expect(ss_redis('127.0.0.1', '0', '', '', '', '1'))->toBe('U');
});

it('refuses a bulk reply longer than the INFO cap without reading it', function () {
	[$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
	fwrite($server, '$' . (SS_REDIS_MAX_REPLY_BYTES + 1) . "\r\n");

	expect(ss_redis_read_reply($client, microtime(true) + 5))->toBeNull();

	fclose($client);
	fclose($server);
});

it('gives up on a reply that does not arrive by the deadline', function () {
	[$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

	// the length arrives, the body trickles in and never completes
	fwrite($server, "\$10\r\nab");

	$start = microtime(true);

	expect(ss_redis_read_reply($client, microtime(true) + 0.3))->toBeNull()
		->and(microtime(true) - $start)->toBeLessThan(2.0);

	fclose($client);
	fclose($server);
});

it('refuses a reply header with no line end within the line limit', function () {
	[$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
	fwrite($server, '+' . str_repeat('a', SS_REDIS_MAX_LINE_BYTES + 10) . "\r\n");

	expect(ss_redis_read_reply($client, microtime(true) + 5))->toBeNull();

	fclose($client);
	fclose($server);
});

it('sends AUTH with a username for Redis 6 ACLs and without one otherwise', function (string $username, string $expected) {
	[$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

	$infoBody = "connected_clients:7\r\n";
	fwrite($server, "+OK\r\n$" . strlen($infoBody) . "\r\n" . $infoBody . "\r\n");

	expect(ss_redis_collect($client, 'redis.example', 's3cr3t', 'clients', $username))->toContain('connected_clients:7');

	stream_set_blocking($server, false);
	$sent = (string) stream_get_contents($server);

	expect($sent)->toStartWith($expected)
		->and($sent)->toEndWith("*2\r\n\$4\r\nINFO\r\n\$3\r\nALL\r\n");

	fclose($client);
	fclose($server);
})->with([
	'username' => ['cacti', "*3\r\n\$4\r\nAUTH\r\n\$5\r\ncacti\r\n\$6\r\ns3cr3t\r\n"],
	'password' => ['', "*2\r\n\$4\r\nAUTH\r\n\$6\r\ns3cr3t\r\n"],
]);

it('keeps the all output under the Script Server response limit', function () {
	$info = [];

	foreach (explode(' ', ss_redis_format([], 'all')) as $pair) {
		[$k] = explode(':', $pair, 2);

		// longer than any counter Redis reports, so it is refused
		$info[$k] = str_repeat('9', 100);
	}

	$info += array_fill_keys(['connected_clients', 'blocked_clients', 'tracking_clients', 'rejected_connections',
		'total_connections_received', 'used_memory', 'used_memory_rss', 'used_memory_peak', 'mem_fragmentation_ratio',
		'maxmemory', 'instantaneous_ops_per_sec', 'keyspace_hits', 'keyspace_misses', 'expired_keys', 'evicted_keys',
		'total_commands_processed', 'rdb_changes_since_last_save', 'rdb_last_bgsave_time_sec', 'aof_current_size',
		'aof_base_size', 'connected_slaves', 'master_repl_offset', 'repl_backlog_size', 'sync_full', 'sync_partial_ok',
		'used_cpu_sys', 'used_cpu_user', 'total_net_input_bytes', 'total_net_output_bytes', '_total_keys'], str_repeat('9', 100));

	$long = ss_redis_format($info, 'all');
	$max  = ss_redis_format(array_map(fn () => str_repeat('9', SS_REDIS_MAX_VALUE_BYTES), $info), 'all');

	expect($long)->not->toContain(str_repeat('9', 100))
		->and(strlen($max))->toBeLessThan(SCRIPT_SERVER_MAX_RESPONSE_LENGTH)
		->and($max)->toContain(str_repeat('9', SS_REDIS_MAX_VALUE_BYTES));
});

it('ships the template source that matches the script, unpackaged', function () {
	$root = dirname(__DIR__, 2);

	// a shipped package has to be signed with the Cacti Group key, so only the source is here
	expect($root . '/install/templates/Redis_Valkey.xml.gz')->not->toBeFile();

	$manifest = json_decode((string) file_get_contents($root . '/install/templates/package.manifest'), true, 512, JSON_THROW_ON_ERROR);
	$found    = array_filter($manifest['manifest'], static fn (array $m) : bool => ($m['filename'] ?? '') === 'Redis_Valkey.xml.gz');

	expect($found)->toBe([]);

	$cacti = simplexml_load_file($root . '/install/templates/source/Redis_Valkey.xml');
	expect($cacti)->toBeInstanceOf(SimpleXMLElement::class);

	$emitted = [];

	foreach (explode(' ', ss_redis_format([], 'all')) as $pair) {
		[$k]         = explode(':', $pair, 2);
		$emitted[$k] = true;
	}

	$params  = array_map(fn (ReflectionParameter $p) : string => $p->getName(), (new ReflectionFunction('ss_redis'))->getParameters());
	$methods = 0;
	$fed     = [];

	foreach ($cacti->children() as $node) {
		if (str_starts_with($node->getName(), 'hash_01')) {
			foreach ($node->items->children() as $dsItem) {
				$dsName = (string) $dsItem->data_source_name;
				expect(strlen($dsName))->toBeLessThanOrEqual(19)
					->and($emitted)->toHaveKey($dsName);
			}

			foreach ($node->data->children() as $item) {
				$fed[(string) $item->data_input_field_id] = true;
			}
		}

		if (str_starts_with($node->getName(), 'hash_03')) {
			$methods++;

			// the method passes the script's arguments in the order ss_redis() takes them
			preg_match_all('/<(\w+)>/', (string) $node->input_string, $args);
			$args = array_values(array_diff($args[1], ['path_cacti']));

			// the section is a literal, not a field
			array_splice($args, 3, 0, ['section']);

			expect($args)->toBe($params);

			foreach ($node->fields->children() as $hash => $field) {
				if ((string) $field->input_output === 'in') {
					// every input has a value in the data template that uses the method
					expect($fed)->toHaveKey($hash);
				}
			}
		}
	}

	expect($methods)->toBe(6);
});

it('gives up on a header that trickles in without a line end by the deadline', function () {
	$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
	expect($server)->not->toBeFalse();

	// a separate process sends one header byte every 50 ms and never a line end
	$address = stream_socket_get_name($server, false);
	$child   = proc_open([PHP_BINARY, '-r', '$s = stream_socket_client("tcp://' . $address . '"); fwrite($s, "+"); for ($i = 0; $i < 60; $i++) { usleep(50000); fwrite($s, "a"); } sleep(1);'],
		[['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);

	$client = stream_socket_accept($server, 5);
	expect($client)->not->toBeFalse();

	$start = microtime(true);
	$reply = ss_redis_read_reply($client, microtime(true) + 0.3);

	expect($reply)->toBeNull()
		->and(microtime(true) - $start)->toBeLessThan(1.0);

	fclose($client);
	fclose($server);
	proc_terminate($child);
	proc_close($child);
});

it('warns and returns U for a username without a password, sending nothing', function () {
	global $config;

	// cacti_log() writes to a temp file and reads its options from the CLI cache
	$saved   = $config;
	$logfile = tempnam(sys_get_temp_dir(), 'ss-redis-log-');

	$config[OPTIONS_CLI]['path_cactilog']          = $logfile;
	$config[OPTIONS_CLI]['log_destination']        = 1;
	$config[OPTIONS_CLI]['selective_debug']        = '';
	$config[OPTIONS_CLI]['selective_plugin_debug'] = '';
	$config[OPTIONS_CLI]['log_verbosity']          = POLLER_VERBOSITY_LOW;

	[$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

	try {
		$out = ss_redis_collect($client, 'redis.example', '', 'clients', 'cacti');

		stream_set_blocking($server, false);

		expect($out)->toBe('U')
			->and((string) stream_get_contents($server))->toBe('')
			->and((string) file_get_contents($logfile))->toContain('WARNING: ss_redis - A username is set for redis.example but no password; set both for an ACL user, or neither');
	} finally {
		fclose($client);
		fclose($server);
		unlink($logfile);
		$config = $saved;
	}
});

it('refuses a username without a password before it opens a connection', function () {
	global $config;

	$saved   = $config;
	$logfile = tempnam(sys_get_temp_dir(), 'ss-redis-log-');

	$config[OPTIONS_CLI]['path_cactilog']          = $logfile;
	$config[OPTIONS_CLI]['log_destination']        = 1;
	$config[OPTIONS_CLI]['selective_debug']        = '';
	$config[OPTIONS_CLI]['selective_plugin_debug'] = '';
	$config[OPTIONS_CLI]['log_verbosity']          = POLLER_VERBOSITY_LOW;

	// a listener on a free port: any connect attempt would be waiting to be accepted
	$listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
	$port     = (string) parse_url('tcp://' . stream_socket_get_name($listener, false), PHP_URL_PORT);

	try {
		expect(ss_redis('127.0.0.1', $port, '', 'clients', '', '0', 'cacti'))->toBe('U')
			->and(@stream_socket_accept($listener, 0))->toBeFalse()
			->and((string) file_get_contents($logfile))->toContain('WARNING: ss_redis - A username is set for 127.0.0.1 but no password');
	} finally {
		fclose($listener);
		unlink($logfile);
		$config = $saved;
	}
});

it('collects over a real TCP connection', function () {
	$server = <<<'PHP'
		$l = stream_socket_server('tcp://127.0.0.1:0');
		fwrite(STDOUT, parse_url('tcp://' . stream_socket_get_name($l, false), PHP_URL_PORT) . "\n");
		$c = stream_socket_accept($l, 10);
		$req = '';
		while (!str_contains($req, "ALL\r\n")) {
			$chunk = fread($c, 1024);
			if ($chunk === '' || $chunk === false) {
				break;
			}
			$req .= $chunk;
		}
		$body = "connected_clients:5\r\n";
		fwrite($c, '$' . strlen($body) . "\r\n" . $body . "\r\n");
		fclose($c);
		PHP;

	$proc = proc_open([PHP_BINARY, '-r', $server], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect($proc)->not->toBeFalse();

	try {
		$port = trim((string) fgets($pipes[1]));

		expect($port)->toMatch('/^\d+$/')
			->and(ss_redis('127.0.0.1', $port, '', 'clients'))->toContain('connected_clients:5');
	} finally {
		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($proc);
	}
});

it('reports no data when the wait deadline has already passed', function () {
	[$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
	fwrite($server, "+OK\r\n");

	// data is readable, but the deadline decides: an expired budget never reads
	expect(ss_redis_wait($client, microtime(true) - 1.0))->toBeFalse()
		->and(ss_redis_wait($client, microtime(true) + 5.0))->toBeTrue();

	fclose($client);
	fclose($server);
});

it('skips INFO lines that have no colon', function () {
	$info = ss_redis_parse_info("garbage line without separator\r\nconnected_clients:3\r\n");

	expect($info)->toHaveKey('connected_clients', '3')
		->and($info)->not->toHaveKey('garbage line without separator');
});

it('numbers the template entries so that the importer keeps every one', function () {
	require_once dirname(__DIR__, 2) . '/lib/xml.php';

	// xml2array() keys the entries by element name, so a repeated name replaces the entry before it
	$cacti   = xml2array((string) file_get_contents(dirname(__DIR__, 2) . '/install/templates/source/Redis_Valkey.xml'));
	$inputs  = [];
	$periods = [];

	foreach ($cacti as $hash => $node) {
		if (str_starts_with($hash, 'hash_01')) {
			$inputs[$node['name']] = count(array_unique(array_column($node['data'], 'data_input_field_id')));
		} elseif (str_starts_with($hash, 'hash_20')) {
			$periods = array_column($node['items'], 'name');
		}
	}

	// host, port, password, username, socket and tls
	expect($inputs)->toHaveCount(6)
		->and(array_unique(array_values($inputs)))->toBe([6])
		->and($periods)->toHaveCount(4);
});

it('stores the fractional CPU counters in a data source type that accepts them', function () {
	$cacti = simplexml_load_file(dirname(__DIR__, 2) . '/install/templates/source/Redis_Valkey.xml');
	$types = [];

	foreach ($cacti->children() as $node) {
		if (str_starts_with($node->getName(), 'hash_01')) {
			foreach ($node->items->children() as $item) {
				$types[(string) $item->data_source_name] = (string) $item->data_source_type_id;
			}
		}
	}

	// INFO reports CPU seconds as 0.123456; RRDtool rejects a whole update that gives DERIVE (3) a fraction
	expect($types['used_cpu_sys'])->toBe('7')
		->and($types['used_cpu_user'])->toBe('7')
		->and($types['total_net_in'])->toBe('3');
});

it('puts an IPv6 address in brackets before the port', function (string $host, string $target) {
	expect(ss_redis_target($host, 6379, false))->toBe('tcp://' . $target)
		->and(ss_redis_target($host, 6379, true))->toBe('tls://' . $target);
})->with([
	'IPv6 address'           => ['2001:db8::7', '[2001:db8::7]:6379'],
	'IPv6 already bracketed' => ['[2001:db8::7]', '[2001:db8::7]:6379'],
	'IPv6 with a zone'       => ['fe80::1%eth0', '[fe80::1%eth0]:6379'],
	'IPv4 address'           => ['192.0.2.7', '192.0.2.7:6379'],
	'host name'              => ['redis.example', 'redis.example:6379'],
]);

it('collects from a server on an IPv6 address', function () {
	$server = @stream_socket_server('tcp://[::1]:0', $errno, $errstr);

	if ($server === false) {
		test()->markTestSkipped('IPv6 loopback is not available: ' . $errstr);
	}

	$port   = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
	$stream = ss_redis_connect('::1', $port);

	expect($stream)->toBeResource();

	fclose($stream);
	fclose($server);
});

it('refuses a port in the host field instead of using it', function () {
	$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
	expect($server)->not->toBeFalse();

	$name = (string) stream_socket_get_name($server, false);

	expect(ss_redis($name, '1', '', 'clients'))->toBe('U');

	$read  = [$server];
	$write = $except = null;

	// a connection to the port in the host field would be waiting here
	expect(stream_select($read, $write, $except, 0))->toBe(0);

	fclose($server);
});

it('accepts a colon in the host only as part of an IPv6 address', function (string $host, bool $ok) {
	expect(ss_redis_host_ok($host))->toBe($ok);
})->with([
	'host name'                 => ['redis.example', true],
	'IPv4 address'              => ['192.0.2.7', true],
	'IPv6 address'              => ['2001:db8::7', true],
	'IPv6 in brackets'          => ['[2001:db8::7]', true],
	'IPv6 with a zone'          => ['fe80::1%eth0', true],
	'zone in brackets'          => ['[fe80::1%eth0]', true],
	'host name and port'        => ['redis.example:6380', false],
	'IPv4 address and port'     => ['192.0.2.7:6380', false],
	'bracketed IPv6 and port'   => ['[2001:db8::7]:6380', false],
	'IPv6 zone and port'        => ['fe80::1%eth0:6380', false],
	'unclosed bracket'          => ['[2001:db8::7', false],
	'IPv4 address in brackets'  => ['[192.0.2.7:1]', false],
]);
