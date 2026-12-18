<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);
use Cacti\Console\Output\ScriptOutput;

require_once dirname(__DIR__, 2) . '/Helpers/ConsoleRun.php';

mutates(ScriptOutput::class);

it('writes results to stdout and problems to stderr', function (): void {
	$out     = console_file();
	$err     = console_file();
	$console = new ScriptOutput($out, $err);
	$console->result('one');
	$console->fail('broken', 'try this');

	expect(console_read($out))->toBe("one\n")
		->and(console_read($err))->toBe("ERROR: broken\ntry this\n");
});

it('uses the platform line ending on every line of a result', function (): void {
	$out = console_file();
	(new ScriptOutput($out, console_file()))->result("one\ntwo");
	expect(console_read($out))->toBe('one' . PHP_EOL . 'two' . PHP_EOL);

	$run = console_isolated(ScriptOutput::class, <<<'PHP'
		define(__NAMESPACE__ . '\PHP_EOL', "\r\n");
		$out = fopen('php://output', 'w');
		(new ScriptOutput($out, $out))->result("one\ntwo");
		PHP);

	expect([$run->status, $run->output, $run->errors])->toBe([0, "one\r\ntwo\r\n", '']);
});

it('leaves out results when quiet, and everything when silent', function (bool $quiet, bool $silent, string $errors): void {
	$out     = console_file();
	$err     = console_file();
	$console = new ScriptOutput($out, $err, $quiet, $silent);
	$console->result('one');
	$console->fail('broken', 'try this');

	expect(console_read($out))->toBe('')
		->and(console_read($err))->toBe($errors);
})->with(['quiet' => [true, false, "ERROR: broken\ntry this\n"], 'silent' => [false, true, '']]);

it('keeps terminal controls out of all it writes', function (): void {
	$out     = console_file();
	$err     = console_file();
	$console = new ScriptOutput($out, $err);
	$console->result("a\e[2J");
	$console->fail("b\x07", "c\e]0;title");

	expect(console_read($out))->toBe("a\u{FFFD}[2J\n")
		->and(console_read($err))->toBe("ERROR: b\u{FFFD}\nc\u{FFFD}]0;title\n");
});

it('says nothing when a stream cannot be written', function (): void {
	$closed  = fopen('/dev/null', 'r');
	$console = new ScriptOutput($closed, $closed);
	error_clear_last();
	$noticed = [];
	set_error_handler(static function (int $level, string $message) use (&$noticed): bool {
		if ((error_reporting() & $level) !== 0) {
			$noticed[] = $message;
		}

		return true;
	});

	try {
		$console->result('lost');
		$console->fail('lost');
	} finally {
		restore_error_handler();
	}

	expect($noticed)->toBe([]);
});
