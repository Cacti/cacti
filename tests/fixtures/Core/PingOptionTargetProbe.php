<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs Net_Ping's ICMP check for each hostname given on the command line with
 * a stub 'ping' first on the PATH, and prints the argv each run handed it.
 * The resolver stub answers every name, so only the hostname check stops a run.
 */

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';

foreach (['PING_ICMP' => 1, 'PING_UDP' => 2, 'PING_TCP' => 3, 'PING_TCP_CLOSED' => 5] as $name => $value) {
	define($name, $value);
}

define('CACTI_SERVER_OS', 'unix');

function __($text, ...$args) {
	return $args ? vsprintf($text, $args) : $text;
}

function cacti_log($message, ...$details) {
}

function html_escape($text) {
	return htmlspecialchars((string) $text, ENT_QUOTES);
}

function cacti_gethostbyname($name) {
	return '192.0.2.10';
}

function cacti_escapeshellarg($value, $quote = true) {
	return escapeshellarg($value);
}

function cacti_escapeshellarg_cmd($value, $quote = true, $strip_env = false) {
	return escapeshellarg($value);
}

function read_config_option($name, $force = false) {
	return '';
}

function cacti_strtolower($value) {
	return strtolower($value);
}

function cacti_strtoupper($value) {
	return strtoupper($value);
}

function is_ipaddress($value = '') {
	return filter_var(explode('%', $value, 2)[0], FILTER_VALIDATE_IP) !== false;
}

require dirname(__DIR__, 3) . '/lib/ping.php';

$dir = sys_get_temp_dir() . '/cacti-ping-stub-' . getmypid();
mkdir($dir, 0700, true);
file_put_contents($dir . '/ping', "#!/bin/sh\nprintf '%s\\n' \"\$@\" > '" . $dir . "/args'\n");
chmod($dir . '/ping', 0700);
putenv('PATH=' . $dir . ':' . getenv('PATH'));

$runs = [];

foreach (array_slice($argv, 1) as $hostname) {
	@unlink($dir . '/args');

	$ping            = new Net_Ping();
	$ping->host      = ['hostname' => $hostname];
	$ping->timeout   = 1000;
	$ping->retries   = 1;
	$ping->ping_type = PING_ICMP;
	$ping->precision = 2;
	$ping->ping_icmp();

	$runs[$hostname] = file_exists($dir . '/args') ? file($dir . '/args', FILE_IGNORE_NEW_LINES) : null;
}

@unlink($dir . '/args');
unlink($dir . '/ping');
rmdir($dir);

print json_encode($runs);
