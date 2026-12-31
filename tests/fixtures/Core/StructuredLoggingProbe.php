<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Run in a separate PHP process so these filesystem failures cannot affect
// another test. Keep real files, locking, rollback and rotation in the loop.
namespace Cacti\Logging {
	function fopen($path, $mode) {
		return $GLOBALS['fault'] === 'open' ? false : \fopen($path, $mode);
	}

	function fstat($stream) {
		return $GLOBALS['fault'] === 'identity' ? false : \fstat($stream);
	}

	// Another process creates the log right after this one found no file.
	function file_exists($path) {
		if ($GLOBALS['fault'] === 'race' && !\file_exists($path)) {
			touch($path);
			chmod($path, 0600);

			return false;
		}

		return \file_exists($path);
	}

	function fseek($stream, $offset, $whence) {
		return $GLOBALS['fault'] === 'seek' ? -1 : \fseek($stream, $offset, $whence);
	}

	function fwrite($stream, $line) {
		if ($GLOBALS['fault'] === 'partial') {
			\fwrite($stream, substr($line, 0, 5));
			trigger_error('write failed', E_USER_WARNING);
		}

		return \fwrite($stream, $line);
	}

	function error_log($message) {
		$GLOBALS['notices']++;

		throw new \RuntimeException('Fallback unavailable');
	}

	function rename($from, $to) {
		return $GLOBALS['fault'] !== 'rename' && \rename($from, $to);
	}

	function unlink($path) {
		return $GLOBALS['fault'] !== 'expire' && \unlink($path);
	}
}

namespace Cacti\Test\StructuredLogging {
	use Cacti\Logging\Dispatcher;
	use Cacti\Logging\JsonFile;
	use DateTime;

	require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
	require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
	require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';

	function read_config_option($key) {
		return match ($key) {
			'path_cactilog'    => '/var/log/cacti.log',
			'logrotate_retain' => 7,
			default            => '',
		};
	}

	function set_config_option($key, $value) {
	}

	function logrotate_file_rotate() {
		return 0;
	}

	function logrotate_file_clean() {
		return 0;
	}

	function cacti_log($message) {
		$GLOBALS['stats'] = $message;
	}

	function verify(bool $condition, string $message) : void {
		if (!$condition) {
			throw new \RuntimeException($message);
		}
	}

	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/poller_maintenance.php', 'logrotate_rotatenow', __NAMESPACE__);
	$dir = realpath(sys_get_temp_dir()) . '/cacti-logging-' . bin2hex(random_bytes(8));
	mkdir($dir, 0700);

	try {
		$GLOBALS['config']['log_json_dir'] = $dir;
		$path                              = $dir . '/cacti.jsonl';
		$factory                           = static fn () => new JsonFile($dir);
		$notices                           = 0;
		$fault                             = '';
		Dispatcher::dispatch($factory, 'first');
		$before = file_get_contents($path);
		verify(json_decode($before, true)['message'] === 'first', 'Expected initial log entry');

		foreach (['open', 'identity', 'seek', 'partial'] as $fault) {
			$count = Dispatcher::dropped();
			Dispatcher::dispatch($factory, 'failed');
			verify(Dispatcher::dropped() === $count + 1 && file_get_contents($path) === $before, "Failed to isolate $fault");
		}

		verify($notices === 1, 'Repeated failures must throttle the fallback');
		Dispatcher::dispatch(static fn () => new JsonFile('relative'), 'bad path');
		verify(Dispatcher::dropped() === 5, 'Relative paths must fail');

		$fault = 'rename';
		logrotate_rotatenow();
		verify(Dispatcher::dropped() === 6 && is_file($path), 'Failed rotation must keep the active file');
		$old = $path . '-20000101';
		touch($old);
		chmod($old, 0600);
		$fault = 'expire';
		logrotate_rotatenow();
		verify(Dispatcher::dropped() === 7 && is_file($old) && !file_exists($path), 'Expiry failure must preserve the archive');
		verify(str_contains($stats, 'LOGMAINT STATS:'), 'Maintenance must still log statistics');

		$fault = '';
		Dispatcher::dispatch($factory, 'recovered');
		$date    = new DateTime('2026-01-01');
		$archive = $path . '-20260101';
		touch($archive);

		for ($i = 1; $i <= 99; $i++) {
			touch($archive . '-' . $i);
		}

		Dispatcher::rotate($dir, '', $date, 0);
		verify(Dispatcher::dropped() === 8 && json_decode(file_get_contents($path), true)['message'] === 'recovered', 'Archive collisions must not overwrite files');

		\unlink($path);
		$fault = 'race';
		Dispatcher::dispatch($factory, 'raced');
		verify(Dispatcher::dropped() === 8 && json_decode(file_get_contents($path), true)['message'] === 'raced', 'A file that another process created first must be used');
	} finally {
		foreach (glob($dir . '/*') as $file) {
			unlink($file);
		}

		rmdir($dir);
	}
}
