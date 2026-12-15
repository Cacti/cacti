<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

declare(strict_types = 1);

use Cacti\Console\Application;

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
function console_run(Application $application, array $words): ConsoleRun {
	$stdout = console_file();
	$stderr = console_file();
	$status = $application->run(['cacti', ...$words], console_file(), $stdout, $stderr);

	return new ConsoleRun($status, console_read($stdout), console_read($stderr));
}
