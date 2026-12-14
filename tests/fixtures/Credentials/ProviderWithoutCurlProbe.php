<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Request coverage probe for an installation without the cURL extension.  The
 * probe starts PHP again without its configuration files, so no shared
 * extension is loaded except Xdebug and the tokenizer that request coverage
 * needs, and checks that a provider then reports the missing extension
 * instead of failing with an undefined function.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

if (($argv[1] ?? '') === 'without-curl') {
	require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';

	// Composer's platform check refuses to load without the extensions, so the
	// four provider classes are required directly.
	foreach (['CredentialProvider', 'AbstractProvider', 'DocumentProvider', 'VaultProvider'] as $class) {
		require_once dirname(__DIR__, 3) . '/lib/Credentials/Providers/' . $class . '.php';
	}

	function __($text, ...$args) {
		return $args === [] ? $text : vsprintf($text, $args);
	}

	print json_encode([
		'curl'   => function_exists('curl_init'),
		'result' => (new Cacti\Credentials\Providers\VaultProvider())->test(['address' => 'https://vault.example', 'token' => 's.token']),
	], JSON_THROW_ON_ERROR);

	exit;
}

$command    = [PHP_BINARY, '-n', '-d', 'memory_limit=1G'];
$extensions = ini_get('extension_dir');
$xdebug     = getenv('CACTI_PR_XDEBUG_EXTENSION') ?: $extensions . '/xdebug.so';

if (extension_loaded('xdebug')) {
	if (!is_file($xdebug)) {
		throw new RuntimeException('Cannot find the Xdebug extension at ' . $xdebug);
	}
	array_push($command, '-d', 'zend_extension=' . $xdebug);
}

if (is_file($extensions . '/tokenizer.so')) {
	array_push($command, '-d', 'extension=tokenizer');
}
array_push($command, __FILE__, 'without-curl');

$process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$output  = stream_get_contents($pipes[1]);
$errors  = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);

if (proc_close($process) !== 0) {
	throw new RuntimeException('The provider failed without cURL: ' . $errors . $output);
}
$report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

if ($report['curl'] !== false) {
	throw new RuntimeException('cURL is compiled into this PHP, so its absence cannot be shown');
}

if ($report['result'] !== [false, 'The PHP cURL extension is required to reach external secret providers.']) {
	throw new RuntimeException('A provider without cURL did not report the missing extension: ' . $output);
}

print json_encode(['passed' => 2], JSON_THROW_ON_ERROR) . "\n";
