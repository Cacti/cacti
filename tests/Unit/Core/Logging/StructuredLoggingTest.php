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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

use Cacti\Logging\Dispatcher;
use Cacti\Logging\JsonFile;
use Cacti\Logging\LogEvent;
use Cacti\Logging\Logger;
use Cacti\Logging\Sink;

beforeEach(function () {
	global $config;

	$this->savedConfig = $config;
	$this->dir         = realpath(sys_get_temp_dir()) . '/cacti-events-' . bin2hex(random_bytes(8));
	$this->json        = $this->dir . '/cacti.jsonl';
	$this->text        = tempnam(sys_get_temp_dir(), 'cacti-log-');

	mkdir($this->dir, 0700);
	unset($config['log_json_dir']);
	$config[OPTIONS_CLI]['path_cactilog']          = $this->text;
	$config[OPTIONS_CLI]['log_destination']        = 1;
	$config[OPTIONS_CLI]['selective_debug']        = '';
	$config[OPTIONS_CLI]['selective_plugin_debug'] = '';
	$config[OPTIONS_CLI]['log_verbosity']          = POLLER_VERBOSITY_LOW;
});

afterEach(function () {
	$GLOBALS['config'] = $this->savedConfig;

	foreach (glob($this->dir . '/*') as $path) {
		unlink($path);
	}

	rmdir($this->dir);
	unlink($this->text);
});

test('structured copies follow the file destination and verbosity without changing text logging', function () {
	global $config;

	expect(cacti_log('legacy'))->toBeTrue();
	$config['log_json_dir'] = $this->dir;
	(new Logger())->debug('hidden');
	$config[OPTIONS_CLI]['log_destination'] = 3;
	cacti_log('syslog only');
	$config[OPTIONS_CLI]['log_destination'] = 1;
	$config[OPTIONS_CLI]['log_verbosity']   = POLLER_VERBOSITY_NONE;
	cacti_log('disabled');
	expect(file_exists($this->json))->toBeFalse();

	$config[OPTIONS_CLI]['log_verbosity']   = POLLER_VERBOSITY_LOW;
	$config[OPTIONS_CLI]['log_destination'] = 2;
	$array                                  = ['message' => 'sample', 'device_id' => 5, 'extra' => 'text only'];
	cacti_log($array);
	unset($config['log_json_dir']);
	cacti_log('after');
	expect(file_get_contents($this->text))->toContain('legacy', json_encode($array), 'after')->not->toContain('hidden', 'syslog only', 'disabled');
	expect(file($this->json))->toHaveCount(1);
	expect(json_decode(file_get_contents($this->json), true)['device_ids'])->toBe([5]);
	expect(file_get_contents($this->json))->not->toContain('text only');
});

test('the PSR logger emits one event for each level and only interpolates allowed fields', function () {
	global $config;

	$config['log_json_dir']               = $this->dir;
	$config[OPTIONS_CLI]['log_verbosity'] = POLLER_VERBOSITY_DEBUG;
	$logger                               = new Logger('ENGINE');

	foreach (LogEvent::LEVELS as $level) {
		$logger->log($level, "Device[42] took {duration_ms} ms\r\n{unsafe}", [
			'duration_ms' => 123, 'device_ids' => [8, 9], 'unsafe' => 'private', 'severity' => 'override',
		]);
	}

	$rows = array_map(fn ($line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR), file($this->json));
	expect(array_column($rows, 'severity'))->toBe(LogEvent::LEVELS);
	expect($rows[0])->toMatchArray([
		'app'     => 'ENGINE', 'schema_version' => 1, 'device_ids' => [8, 9],
		'message' => "Device[42] took 123 ms\r\n{unsafe}", 'metadata' => ['duration_ms' => 123],
	]);
	expect($rows[0]['timestamp'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/');
	expect(file_get_contents($this->text))->toContain('ENGINE ERROR: Device[42]')->not->toContain('private');
	expect(fn () => $logger->log('bad', 'ignored'))->toThrow(Psr\Log\InvalidArgumentException::class);
});

test('legacy tags retain multiple references and syslog precedence', function () {
	$fields = LogEvent::legacy('NOTICE: STATS: WARNING: ERROR: Device[1] Device[2,3] DS[4] DQ[5] Graph[6] Poller[7]', 'TEST')->fields();
	expect($fields)->toMatchArray([
		'severity'        => 'error', 'category' => 'stats', 'device_ids' => [1, 2, 3],
		'data_source_ids' => [4], 'data_query_ids' => [5], 'graph_ids' => [6], 'poller_ids' => [7],
	]);
});

test('scalar legacy messages reach the mirror like the text log', function () {
	global $config;

	$config['log_json_dir'] = $this->dir;
	$dropped                = Dispatcher::dropped();

	foreach ([12, 1.5, true] as $value) {
		cacti_log($value);
	}

	expect(Dispatcher::dropped())->toBe($dropped);
	expect(array_map(fn ($line) => json_decode($line, true)['message'], file($this->json)))->toBe(['12', '1.5', '1']);
	expect(file($this->text))->toHaveCount(3);
});

test('structured data is bounded and invalid UTF-8 cannot break framing', function () {
	$context          = ['device_ids' => range(1, 200), 'count' => INF];
	$context['cycle'] = &$context;
	$event            = new LogEvent('info', "\xff\n" . str_repeat('x', 10000), $context, 'TEST');
	(new JsonFile($this->dir))->write($event);
	expect(file($this->json))->toHaveCount(1);
	$row = json_decode(file_get_contents($this->json), true, 512, JSON_THROW_ON_ERROR);
	expect($row)->not->toHaveKey('metadata');
	expect($row['truncated'])->toBeTrue();
	expect($row['device_ids'])->toHaveCount(32);
	expect($row['message'])->toStartWith("\u{fffd}\n");
});

test('sensitive messages and exception context stay out of the mirror', function (string $message) {
	$event = new LogEvent('warning', $message, ['exception' => new RuntimeException('private')], 'TEST');
	expect($event->fields()['message'])->toBe('[redacted]');
	expect(json_encode($event->fields()))->not->toContain('private');
})->with(['Authorization: Basic private', 'cookie: private', 'community=private', 'mysql:private',
	'password = "private data"', 'token=private', 'https://user:private@host', 'auth_pass=private']);

test('rotation keeps same-day archives and expires only dated regular files', function () {
	$sink = new JsonFile($this->dir);
	$date = new DateTimeImmutable('2026-03-05');
	touch($this->json . '-20250101');
	chmod($this->json . '-20250101', 0600);
	touch($this->json . '-20250101.other');
	$sink->write(LogEvent::legacy('one', 'TEST'));
	$sink->rotate($date, 0);
	expect(file_exists($this->json . '-20250101'))->toBeTrue();
	$sink->write(LogEvent::legacy('two', 'TEST'));
	$sink->rotate($date, 7);
	expect(file_exists($this->json . '-20250101'))->toBeFalse();
	expect(file_exists($this->json . '-20250101.other'))->toBeTrue();
	expect(file_get_contents($this->json . '-20260305'))->toContain('one');
	expect(file_get_contents($this->json . '-20260305-1'))->toContain('two');
});

test('unavailable optional destination leaves the original log intact', function (string $failure) {
	$GLOBALS['config']['log_json_dir'] = $this->dir;
	$before                            = Dispatcher::dropped();

	if ($failure === 'lock') {
		$lock = fopen($this->json . '.lock', 'wb');
		chmod($this->json . '.lock', 0600);
		flock($lock, LOCK_EX);
	} elseif ($failure === 'permissions') {
		chmod($this->dir, 0777);
	} elseif ($failure === 'link') {
		symlink($this->text, $this->json);
	} else {
		link($this->text, $this->json);
	}

	expect(cacti_log('still works'))->toBeTrue();
	expect(Dispatcher::dropped())->toBe($before + 1);
	expect(file_get_contents($this->text))->toContain('still works')->not->toContain('schema_version');

	if (isset($lock)) {
		fclose($lock);
	}
})->with(['lock', 'permissions', 'link', 'hardlink'])->skip(PHP_OS_FAMILY === 'Windows');

test('nested and throwing sinks cannot recurse or disable subsequent writes', function () {
	$before = Dispatcher::dropped();
	$sink   = new class implements Sink {
		public function write(LogEvent $event) : void {
			Dispatcher::dispatch(fn () => $this, $event);

			throw new RuntimeException('private');
		}
	};
	$event = LogEvent::legacy('recovered', 'TEST');
	Dispatcher::dispatch(fn () => $sink, $event);
	expect(Dispatcher::dropped())->toBe($before + 2);
	Dispatcher::dispatch(fn () => new JsonFile($this->dir), $event);
	expect(file_get_contents($this->json))->toContain('recovered');
});

test('suppressed PSR messages stay lazy and accepted messages render once', function () {
	$GLOBALS['config']['log_json_dir'] = $this->dir;
	$message                           = new class implements Stringable {
		public int $calls = 0;

		public function __toString() : string {
			$this->calls++;

			return 'accepted';
		}
	};
	$logger = new Logger();
	$logger->debug($message);
	expect($message->calls)->toBe(0);
	$logger->info($message);
	expect($message->calls)->toBe(1);
	expect(file_get_contents($this->json))->toContain('accepted');
});

test('rotation refuses to modify the primary log directory', function () {
	touch($this->json);
	chmod($this->json, 0600);
	Dispatcher::rotate($this->dir, $this->dir . '/cacti.log', new DateTimeImmutable(), 1);
	expect(file_exists($this->json))->toBeTrue();
	expect(file_exists($this->json . '.lock'))->toBeFalse();
});

test('a recursive or broken PSR string conversion cannot stop a poll', function () {
	$GLOBALS['config']['log_json_dir'] = $this->dir;
	(new Logger())->info(new class implements Stringable {
		public function __toString() : string {
			cacti_log('nested');

			throw new RuntimeException('sensitive');
		}
	});
	cacti_log('next');
	expect(file_get_contents($this->json))->toContain('[unavailable]', 'next')->not->toContain('sensitive', 'nested');
});

test('a web root cannot be used as the JSON output directory', function () {
	$old = $_SERVER['DOCUMENT_ROOT'] ?? null;

	try {
		$_SERVER['DOCUMENT_ROOT']          = $this->dir;
		$GLOBALS['config']['log_json_dir'] = $this->dir;
		cacti_log('outside only');
		expect(file_exists($this->json))->toBeFalse();
	} finally {
		if ($old === null) {
			unset($_SERVER['DOCUMENT_ROOT']);
		} else {
			$_SERVER['DOCUMENT_ROOT'] = $old;
		}
	}
});

test('a sink that cannot load is isolated and the caller error handler is restored', function () {
	$before  = Dispatcher::dropped();
	$handler = static fn () => true;
	set_error_handler($handler);

	try {
		Dispatcher::dispatch(static fn () => throw new Error('missing sink'), 'ignored');
		$previous = set_error_handler($handler);
		restore_error_handler();
		expect($previous)->toBe($handler);
		expect(Dispatcher::dropped())->toBe($before + 1);
	} finally {
		restore_error_handler();
	}
});

/**
 * Run PHP code in processes of its own with the logging classes loaded.
 *
 * @return list<string> What each process printed.
 */
function structured_log_processes(int $count, string $code, string ...$arguments) : array {
	$load = '';

	foreach (['Sink', 'LogEvent', 'JsonFile', 'Dispatcher'] as $class) {
		$load .= 'require ' . var_export(dirname(__DIR__, 4) . '/lib/Logging/' . $class . '.php', true) . ';';
	}

	$processes = [];
	$output    = [];

	for ($i = 0; $i < $count; $i++) {
		$process     = proc_open([PHP_BINARY, '-d', 'error_log=/dev/null', '-r', $load . $code, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		$processes[] = [$process, $pipes];
	}

	foreach ($processes as [$process, $pipes]) {
		$output[] = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
		array_map('fclose', $pipes);
		proc_close($process);
	}

	return $output;
}

test('processes that log at the same time keep every event', function () {
	$code = 'for ($i = 0; $i < 60; $i++) { \Cacti\Logging\Dispatcher::dispatch(fn () => new \Cacti\Logging\JsonFile($argv[1]), "event " . $i); } print \Cacti\Logging\Dispatcher::dropped();';

	expect(structured_log_processes(8, $code, $this->dir))->toBe(array_fill(0, 8, '0'))
		->and(file($this->json))->toHaveCount(480);
});

test('a process that loses the race to create the log opens the file of the winner', function () {
	// The first look reports no file, and another process then creates it.
	$code = 'eval("namespace Cacti\\\\Logging; function file_exists(string \\$path) : bool { static \\$raced = []; if (!isset(\\$raced[\\$path]) && !\\\\file_exists(\\$path)) { \\$raced[\\$path] = 1; touch(\\$path); chmod(\\$path, 0600); return false; } return \\\\file_exists(\\$path); }");'
		. '\Cacti\Logging\Dispatcher::dispatch(fn () => new \Cacti\Logging\JsonFile($argv[1]), "raced"); print \Cacti\Logging\Dispatcher::dropped();';

	expect(structured_log_processes(1, $code, $this->dir))->toBe(['0'])
		->and(json_decode(file_get_contents($this->json), true)['message'])->toBe('raced');
});

test('a link that appears while the log is created is refused', function () {
	$target = $this->text;
	$code   = 'eval("namespace Cacti\\\\Logging; function file_exists(string \\$path) : bool { if (str_ends_with(\\$path, \".jsonl\") && !is_link(\\$path)) { symlink(\\$GLOBALS[\"argv\"][2], \\$path); } return false; } function is_link(string \\$path) : bool { static \\$seen = 0; return \\$seen++ > 1 && \\\\is_link(\\$path); }");'
		. '\Cacti\Logging\Dispatcher::dispatch(fn () => new \Cacti\Logging\JsonFile($argv[1]), "linked"); print \Cacti\Logging\Dispatcher::dropped();';

	expect(structured_log_processes(1, $code, $this->dir, $target))->toBe(['1'])
		->and(file_get_contents($target))->toBe('');
});

test('a long message is cut between characters', function () {
	$event = LogEvent::legacy(str_repeat('a', 8191) . 'é' . str_repeat('b', 10), str_repeat('c', 127) . 'é');
	$data  = $event->fields();

	expect($data['message'])->toBe(str_repeat('a', 8191))
		->and($data['app'])->toBe(str_repeat('c', 127))
		->and($data['truncated'])->toBeTrue();
});

test('a long message of invalid bytes keeps its start', function () {
	$message = LogEvent::legacy('abc' . str_repeat("\x80", 9000), 'CMDPHP')->fields()['message'];

	expect(strlen($message))->toBe(8192)->and($message)->toStartWith('abc');
});

test('a lock that stays held delays a process only once', function () {
	$lock = fopen($this->json . '.lock', 'wb');
	chmod($this->json . '.lock', 0600);
	expect(flock($lock, LOCK_EX))->toBeTrue();

	$code = '$start = hrtime(true); for ($i = 0; $i < 30; $i++) { \Cacti\Logging\Dispatcher::dispatch(fn () => new \Cacti\Logging\JsonFile($argv[1]), "event " . $i); } print json_encode([\Cacti\Logging\Dispatcher::dropped(), (hrtime(true) - $start) / 1e9]);';

	try {
		[$dropped, $seconds] = json_decode(structured_log_processes(1, $code, $this->dir)[0], true);
	} finally {
		fclose($lock);
	}

	// Thirty full waits take three seconds.
	expect($dropped)->toBe(30)->and($seconds)->toBeGreaterThan(0.09)->toBeLessThan(1.5);
});
