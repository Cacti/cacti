<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/bootstrap-unit.php';

// A message that reads as text while cacti_log() checks it, and acts when it is written
class LateMessage implements Stringable {
	private int $reads = 0;

	public function __construct(private Closure $action) {
	}

	public function __toString() : string {
		if (++$this->reads > 2) {
			($this->action)();
		}

		return 'late';
	}
}

$log = tempnam(sys_get_temp_dir(), 'cacti-log-');

register_shutdown_function(static fn () => unlink($log));

$config[OPTIONS_CLI] = array_replace($config[OPTIONS_CLI] ?? [], [
	'path_cactilog'          => $log,
	'log_destination'        => 1,
	'log_verbosity'          => POLLER_VERBOSITY_LOW,
	'selective_debug'        => '',
	'selective_plugin_debug' => '',
]);

if (($argv[1] ?? '') === 'recursion') {
	cacti_log(new LateMessage(static fn () => cacti_log('nested')), false, 'TEST');
	print 'finished';

	return;
}

$database_log = true;
$result       = [];

foreach ([
	'before the write' => [new stdClass(), ''],
	'during the write' => [new LateMessage(static fn () => throw new RuntimeException('late')), ''],
	'below the level'  => ['quiet', POLLER_VERBOSITY_DEBUG],
] as $case => [$message, $level]) {
	$thrown = '';

	try {
		cacti_log($message, false, 'TEST', $level);
	} catch (Throwable $e) {
		$thrown = get_class($e);
	}

	$result[$case] = ['thrown' => $thrown, 'logged' => cacti_log('after ' . $case, false, 'TEST'), 'database_log' => $database_log];
}

$result['lines'] = array_map(fn ($line) => substr(trim($line), strpos($line, 'TEST')), file($log));

print json_encode($result, JSON_THROW_ON_ERROR);
