<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

declare(strict_types = 1);

use Cacti\Console\ScriptApplication;

/**
 * What one command line left behind.
 */
final readonly class ConsoleRun {
	public function __construct(public int $status, public string $output, public string $errors) {
	}
}

/**
 * A temporary file holding $text, read from its start.
 *
 * @return resource
 */
function console_file(string $text = ''): mixed {
	$file = tmpfile();
	fwrite($file, $text);
	rewind($file);

	return $file;
}

/**
 * Everything in a temporary file.
 *
 * @param resource $file
 */
function console_read(mixed $file): string {
	rewind($file);

	return (string) stream_get_contents($file);
}

/**
 * Run a command line inside this process. A script still gets real files.
 *
 * @param list<string> $words
 */
function console_run(ScriptApplication $application, array $words): ConsoleRun {
	$stdout = console_file();
	$stderr = console_file();
	$status = $application->run(['cacti', ...$words], console_file(), $stdout, $stderr);

	return new ConsoleRun($status, console_read($stdout), console_read($stderr));
}

/**
 * Run the current class source in a fresh interpreter for process-wide settings.
 * Pass it on stdin so the child sees exactly the implementation under test.
 *
 * @param class-string $class
 */
function console_isolated(string $class, string $exercise, string ...$options): ConsoleRun {
	$source = file_get_contents((new ReflectionClass($class))->getFileName());
	$stdin  = console_file($source . "\n" . $exercise);
	$stdout = console_file();
	$stderr = console_file();
	$child  = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=' . dirname(__DIR__, 2) . '/include/vendor/autoload.php', ...$options], [$stdin, $stdout, $stderr], $pipes);

	return new ConsoleRun(proc_close($child), console_read($stdout), console_read($stderr));
}

/**
 * An input stream that calls $onStart when a child is given it.
 */
final class ConsoleSignallingStream {
	public static ?\Closure $onStart = null;

	/** @var resource|null */
	public mixed $context = null;

	/** @var resource */
	private mixed $file;

	public function stream_eof(): bool {
		return feof($this->file);
	}

	public function stream_open(): bool {
		$this->file = console_file();

		return true;
	}

	/**
	 * @return resource
	 */
	public function stream_cast(): mixed {
		(self::$onStart)();

		return $this->file;
	}
}
