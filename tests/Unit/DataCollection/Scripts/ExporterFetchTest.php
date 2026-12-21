<?php
declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 4) . '/lib/exporter.php';

/** Fetch once from a loopback server whose response body of PHP code receives $c. */
function exporter_fetch_from(string $respond, array $config = []) : array {
	$code = '$s = stream_socket_server("tcp://127.0.0.1:0"); print stream_socket_get_name($s, false) . "\n";'
		. '$c = stream_socket_accept($s, 10); $request = "";'
		. 'while (($l = fgets($c)) !== false && trim($l) !== "") { $request .= $l; }' . $respond . ' @fclose($c);';
	$process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
	$address = trim((string) fgets($pipes[1]));
	$started = hrtime(true);

	try {
		$body = cacti_exporter_fetch($config + ['url' => 'http://' . $address . '/metrics', 'allow_http' => true]);

		return [$body, (hrtime(true) - $started) / 1000000000];
	} finally {
		proc_terminate($process, 9);
		fclose($pipes[1]);
		proc_close($process);
	}
}

test('an exporter that sends headers slowly cannot hold the script server past the deadline', function () {
	[$body, $seconds] = exporter_fetch_from('fwrite($c, "HTTP/1.1 200 OK\r\n"); for ($i = 0; $i < 8; $i++) { sleep(1); if (@fwrite($c, "X-Pad-$i: 1\r\n") === false) { break; } } @fwrite($c, "\r\na 1\n");');
	expect($body)->toBeNull();
	expect($seconds)->toBeLessThan(4.0);
});

test('an exporter that sends its body slowly cannot hold the script server past the deadline', function () {
	[$body, $seconds] = exporter_fetch_from('fwrite($c, "HTTP/1.1 200 OK\r\n\r\n"); for ($i = 0; $i < 8; $i++) { if (@fwrite($c, "a 1\n") === false) { break; } sleep(1); }');
	expect($body)->toBeNull();
	expect($seconds)->toBeLessThan(4.0);
});

test('complete plain and chunked responses are returned unchanged', function () {
	expect(exporter_fetch_from('fwrite($c, "HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\na 1\n");')[0])->toBe("a 1\n");
	expect(exporter_fetch_from('fwrite($c, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n4\r\na 1\n\r\n0\r\n\r\n");')[0])->toBe("a 1\n");
});

test('incomplete, compressed, redirected and failed responses are refused', function (string $response) {
	expect(exporter_fetch_from('fwrite($c, ' . var_export($response, true) . ');')[0])->toBeNull();
})->with([
	'short body'        => ["HTTP/1.1 200 OK\r\nContent-Length: 9\r\n\r\na 1\n"],
	'truncated chunks'  => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n4\r\na 1\n\r\n"],
	'content encoding'  => ["HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: 4\r\n\r\na 1\n"],
	'redirect'          => ["HTTP/1.1 302 Found\r\nLocation: http://127.0.0.1/\r\nContent-Length: 4\r\n\r\na 1\n"],
	'server error'      => ["HTTP/1.1 500 Error\r\nContent-Length: 4\r\n\r\na 1\n"],
	'partial content'   => ["HTTP/1.1 206 Partial Content\r\nContent-Length: 4\r\n\r\na 1\n"],
]);

test('responses over the size limit are refused with and without a declared length', function () {
	expect(exporter_fetch_from('fwrite($c, "HTTP/1.1 200 OK\r\nContent-Length: 4194305\r\n\r\n" . str_repeat("a", 4194304) . "\n");')[0])->toBeNull();
	expect(exporter_fetch_from('fwrite($c, "HTTP/1.1 200 OK\r\n\r\n" . str_repeat("a", 4194304) . "\n");')[0])->toBeNull();
});
