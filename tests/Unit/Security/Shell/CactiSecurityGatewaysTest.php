<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/Helpers/HttpContextCapture.php';

$functionsSource = file_get_contents(__DIR__ . '/../../../../lib/functions.php');
$helpSource      = file_get_contents(__DIR__ . '/../../../../help.php');
$pluginsSource   = file_get_contents(__DIR__ . '/../../../../lib/plugins.php');

test('cacti_exec is defined and rejects empty binary', function () use ($functionsSource) {
	$start = strpos($functionsSource, 'function cacti_exec(');
	expect($start)->not->toBeFalse();

	/* New implementation guards with trim() and returns -1; it does not
	 * throw because callers are expected to log and move on. */
	$body = substr($functionsSource, $start, 900);
	expect($body)->toContain("trim(\$binary) === ''");
	expect($body)->not->toContain('cacti_escapeshellcmd');
});

test('cacti_exec uses proc_open with argv array to bypass the shell', function () use ($functionsSource) {
	$start = strpos($functionsSource, 'function cacti_exec(');
	$body  = substr($functionsSource, $start, 3000);

	/* argv array passed directly — no shell, no escaping needed */
	expect($body)->toContain('proc_open($argv, $descriptors, $pipes)');
	expect($body)->toContain('array_merge(array($binary), array_values($args))');
});

test('cacti_exec uses non-blocking I/O with stream_select on stdout and stderr', function () use ($functionsSource) {
	$start = strpos($functionsSource, 'function cacti_exec(');
	$body  = substr($functionsSource, $start, strpos($functionsSource, "\n}\n", $start) - $start);

	expect($body)->toContain('stream_set_blocking($pipes[1], false)');
	expect($body)->toContain('stream_set_blocking($pipes[2], false)');
	expect($body)->toContain('stream_select($read, $write, $except,');

	// more than a pipe holds, on both channels at once
	$output = array();
	$code   = 'for ($i = 0; $i < 300; $i++) { fwrite(STDERR, str_repeat("e", 1024)); fwrite(STDOUT, str_repeat("o", 1023) . "\n"); } exit(3);';

	expect(cacti_exec(PHP_BINARY, array('-r', $code), $output, '', 20))->toBe(3)
		->and($output)->toHaveCount(300)
		->and(array_unique(array_map('strlen', $output)))->toBe(array(1023));
});

test('cacti_exec hands arguments over without a shell', function () {
	$output = array();
	$args   = array('a b', '$(id)', '`id`', "it's", '"', '; id', '*');

	expect(cacti_exec(PHP_BINARY, array_merge(array('-r', 'print json_encode(array_slice($argv, 1));', '--'), $args), $output))->toBe(0)
		->and(json_decode($output[0], true))->toBe($args);
});

test('cacti_exec returns empty array on empty stdout not array with empty string', function () {
	$output = array('left over');

	expect(cacti_exec(PHP_BINARY, array('-r', ''), $output))->toBe(0)
		->and($output)->toBe(array())
		->and(cacti_exec(PHP_BINARY, array('-r', 'print "\n";'), $output))->toBe(0)
		->and($output)->toBe(array());
});

test('cacti_http rejects non-http(s) schemes', function () use ($functionsSource) {
	$start = strpos($functionsSource, 'function cacti_http(');
	expect($start)->not->toBeFalse();

	$body = substr($functionsSource, $start, 2200);
	expect($body)->toContain("\$scheme !== 'http' && \$scheme !== 'https'");
});

test('cacti_http verifies the certificate on https when allow_unsafe_https is off', function () {
	[[$url, $context]] = \HttpContextCapture\http_context('https://docs.cacti.net/index.md', '');

	expect($url)->toBe('https://docs.cacti.net/index.md')
		->and($context['ssl'])->toBe(array('verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false));
});

test('allow_unsafe_https is on by default and is the only setting that relaxes the check', function () use ($functionsSource) {
	$settings = file_get_contents(__DIR__ . '/../../../../include/global_settings.php');

	expect($settings)->toMatch("/'allow_unsafe_https' => array\((?:(?!=> array\().)*?'default' => 'on',/s");

	[[, $context]] = \HttpContextCapture\http_context('https://docs.cacti.net/index.md', 'on');

	expect($context['ssl'])->toBe(array('verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true));

	// no request switches the check off by itself
	expect($functionsSource)->not->toMatch("/'verify_peer(?:_name)?'\s*=>\s*(?:false|0)\b/")
		->and($functionsSource)->not->toMatch("/'allow_self_signed'\s*=>\s*(?:true|1)\b/");
});

test('cacti_http disables redirect following', function () use ($functionsSource) {
	$start = strpos($functionsSource, 'function cacti_http(');
	$body  = substr($functionsSource, $start, 2200);

	expect($body)->toContain("'follow_location' => 0");
	expect($body)->toContain("'max_redirects'   => 0");
});

test('cacti_http honours host allowlist when supplied', function () use ($functionsSource) {
	$start = strpos($functionsSource, 'function cacti_http(');
	$body  = substr($functionsSource, $start, 2200);

	expect($body)->toContain('!in_array($host_lower, $allowed, true)');
});

test('cacti_plugin_path rejects unsafe plugin names', function () use ($functionsSource) {
	$start = strpos($functionsSource, 'function cacti_plugin_path(');
	expect($start)->not->toBeFalse();

	$body = substr($functionsSource, $start, 1200);
	expect($body)->toContain("preg_match('/^[A-Za-z0-9_-]+$/', \$plugin)");
});

test('cacti_plugin_path realpaths the plugin base', function () use ($functionsSource) {
	$start = strpos($functionsSource, 'function cacti_plugin_path(');
	$body  = substr($functionsSource, $start, 1200);

	expect($body)->toContain("realpath(\$config['base_path'] . '/plugins/' . \$plugin)");
});

test('cacti_plugin_path routes the relative path through validate_relative_path_within', function () use ($functionsSource) {
	$start = strpos($functionsSource, 'function cacti_plugin_path(');
	$body  = substr($functionsSource, $start, 1200);

	expect($body)->toContain('validate_relative_path_within((string) $relative, $plugin_base)');
});

test('help.php uses cacti_http for the docs fetch', function () use ($helpSource) {
	expect($helpSource)->toContain("cacti_http('https://docs.cacti.net/' . \$page, 2, array('docs.cacti.net'), \$response_code, array('deny_private' => true))");
});

test('lib/plugins.php routes plugin setup.php includes through cacti_plugin_path', function () use ($pluginsSource) {
	expect($pluginsSource)->toContain("cacti_plugin_path(\$plugin, 'setup.php')");
	expect($pluginsSource)->toContain("cacti_plugin_path(\$hdata['name'], \$hdata['file'])");
	expect($pluginsSource)->toContain("cacti_plugin_path(\$plugin_name, \$plugin_file)");
});
