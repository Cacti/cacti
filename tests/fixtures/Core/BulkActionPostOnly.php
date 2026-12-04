<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\BulkActionPostOnly;

/*
 * Serves BulkActionPostOnlyRouter.php with `php -S` and sends each bulk action
 * three ways from one logged-in session: as a GET, as a POST without a token,
 * and as a POST carrying the session's token. Only the last may change state.
 * Prints a JSON verdict and exits 1 when any page breaks that rule.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root  = dirname(__DIR__, 3);
$pages = require __DIR__ . '/BulkActionPostOnlyPages.php';
$names = array_slice($argv, 1) ?: array_keys($pages);

$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

if ($socket === false) {
	throw new \RuntimeException('Unable to reserve a port: ' . $errstr);
}
$port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);

$sessions = sys_get_temp_dir() . '/cacti-bulk-action-' . bin2hex(random_bytes(6));
mkdir($sessions, 0700);

$coverageFile = getenv('CACTI_COVERAGE_FILE');
$environment  = getenv();

if ($coverageFile !== false && $coverageFile !== '') {
	mkdir($sessions . '/coverage', 0700);
	unset($environment['CACTI_COVERAGE_FILE']);
	$environment['CACTI_BULK_ACTION_COVERAGE'] = $sessions . '/coverage';
}

// The runners set coverage and memory with -d, which a child does not inherit.
$xdebug = ini_get('xdebug.mode');
$server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $sessions, '-d', 'display_errors=stderr',
	'-d', 'memory_limit=' . ini_get('memory_limit'),
	...($xdebug !== false && $xdebug !== '' ? ['-d', 'xdebug.mode=' . $xdebug] : []),
	'-S', '127.0.0.1:' . $port, __DIR__ . '/BulkActionPostOnlyRouter.php'],
	[0 => ['pipe', 'r'], 1 => ['file', $sessions . '/server.log', 'a'], 2 => ['file', $sessions . '/server.log', 'a']], $pipes, $root, $environment);

if (!is_resource($server)) {
	throw new \RuntimeException('Unable to start the PHP built-in server');
}

register_shutdown_function(static function () use ($server, $sessions, $coverageFile) : void {
	proc_terminate($server);
	proc_close($server);

	if (is_dir($sessions . '/coverage')) {
		$merged = [];

		foreach (glob($sessions . '/coverage/*.json') ?: [] as $report) {
			foreach (json_decode((string) file_get_contents($report), true, 512, JSON_THROW_ON_ERROR) as $file => $data) {
				foreach ($data['lines'] as $line => $hits) {
					$merged[$file]['lines'][$line] = max($hits, $merged[$file]['lines'][$line] ?? -2);
				}
				$merged[$file]['functions'] = array_merge($merged[$file]['functions'] ?? [], $data['functions'] ?? []);
			}
			unlink($report);
		}
		rmdir($sessions . '/coverage');
		file_put_contents((string) $coverageFile, json_encode($merged, JSON_THROW_ON_ERROR));
	}
	array_map('unlink', glob($sessions . '/*') ?: []);
	rmdir($sessions);
});

/**
 * @return array{0: int, 1: string, 2: array<int, string>} Status, body and headers.
 */
function request(int $port, string $method, string $path, array $fields, string $cookie) : array {
	$query   = http_build_query($fields);
	$headers = $cookie !== '' ? ['Cookie: ' . $cookie] : [];
	$options = ['method' => $method, 'ignore_errors' => true, 'timeout' => 10];

	if ($method === 'POST') {
		$headers[]          = 'Content-Type: application/x-www-form-urlencoded';
		$options['content'] = $query;
	} elseif ($query !== '') {
		$path .= '?' . $query;
	}
	$options['header'] = implode("\r\n", $headers);
	$body              = @file_get_contents('http://127.0.0.1:' . $port . $path, false, stream_context_create(['http' => $options]));
	$response          = $http_response_header ?? [];

	return [(int) (explode(' ', $response[0] ?? '')[1] ?? 0), (string) $body, $response];
}

$deadline = microtime(true) + 5;

do {
	$probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);

	if ($probe !== false) {
		fclose($probe);

		break;
	}
	usleep(25000);
} while (microtime(true) < $deadline);

[, $token, $headers] = request($port, 'GET', '/token', [], '');
$cookie              = '';

foreach ($headers as $header) {
	if (preg_match('/^Set-Cookie:\s*([^;]+)/i', $header, $match)) {
		$cookie = $match[1];
	}
}

$verdict = ['pages' => [], 'failures' => []];

foreach ($names as $name) {
	$fields = ['action' => 'actions'] + $pages[$name]['request'];
	$result = [];

	foreach (['get' => ['GET', $fields], 'tokenless' => ['POST', $fields], 'post' => ['POST', $fields + ['__csrf_magic' => $token]]] as $mode => [$method, $sent]) {
		[$status, $body] = request($port, $method, '/' . $name . '.php', $sent, $cookie);
		$decoded         = json_decode($body, true);
		$result[$mode]   = ['status' => $status, 'changes' => array_column($decoded['changes'] ?? [], 0), 'body' => is_array($decoded) ? '' : substr($body, 0, 400)];
	}
	$verdict['pages'][$name] = $result;

	if ($result['get']['status'] !== 405 || $result['get']['changes'] !== []) {
		$verdict['failures'][] = $name . ': GET was not refused';
	}

	if ($result['tokenless']['status'] !== 403 || $result['tokenless']['changes'] !== []) {
		$verdict['failures'][] = $name . ': POST without a token was not refused';
	}

	if (!in_array($pages[$name]['change'], $result['post']['changes'], true)) {
		$verdict['failures'][] = $name . ': POST with a token did not run the action';
	}
}

print json_encode($verdict, JSON_THROW_ON_ERROR) . "\n";

exit($verdict['failures'] === [] ? 0 : 1);
