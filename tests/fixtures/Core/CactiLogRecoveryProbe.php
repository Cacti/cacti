<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/bootstrap-unit.php';

$log = tempnam(sys_get_temp_dir(), 'cacti-log-');

$config[OPTIONS_CLI] = array_replace($config[OPTIONS_CLI] ?? [], [
	'path_cactilog'          => $log,
	'log_destination'        => 1,
	'log_verbosity'          => POLLER_VERBOSITY_LOW,
	'selective_debug'        => '',
	'selective_plugin_debug' => '',
]);

$database_log = true;
$thrown       = '';

try {
	cacti_log(new stdClass(), false, 'TEST');
} catch (Throwable $e) {
	$thrown = get_class($e);
}

$logged = cacti_log('after', false, 'TEST');
$lines  = array_map(fn ($line) => substr(trim($line), -strlen('TEST after')), file($log));

unlink($log);

print json_encode(['thrown' => $thrown, 'logged' => $logged, 'lines' => $lines, 'database_log' => $database_log], JSON_THROW_ON_ERROR);
