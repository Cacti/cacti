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

use Cacti\Console\Exception\NoAnswer;
use Cacti\Console\Exception\SpecError;
use Cacti\Console\Output\ColourMode;
use Cacti\Console\Output\Console;
use Cacti\Console\Output\Stream;
use Cacti\Console\Output\Tone;
use Cacti\Console\Verbosity;

mutates(Console::class, Stream::class, ColourMode::class, Tone::class);

/**
 * A console over memory streams.
 *
 * @param list<string>|null $answers lines typed at the prompts; null for no input at all
 *
 * @return array{Console, Stream, Stream}
 */
function console_memory(Verbosity $verbosity = Verbosity::Low, ColourMode $colour = ColourMode::Never, ?array $answers = null, bool $terminal = false, bool $inputTerminal = true, string $newline = "\n"): array {
	$out = Stream::memory(terminal: $terminal);
	$err = Stream::memory(terminal: $terminal);
	$in  = $answers === null ? null : Stream::memory(implode('', array_map(static fn (string $line): string => $line . "\n", $answers)), $inputTerminal);

	return [new Console($out, $err, $in, $verbosity, $colour, $newline), $out, $err];
}

describe('streams', function (): void {
	it('keeps temporary streams in the parent even before they spill to disk', function (): void {
		$console = new Console(new Stream(fopen('php://temp', 'w+')), new Stream(tmpfile()), new Stream(tmpfile()));

		expect($console->descriptors())->toBeNull();
	});

	it('collects what is written to memory and reads lines without their ends', function (): void {
		$stream = Stream::memory("one\r\ntwo\nthree");

		expect($stream->readLine())->toBe('one')
			->and($stream->readLine())->toBe('two')
			->and($stream->readLine())->toBe('three')
			->and($stream->readLine())->toBeNull();

		$stream->write('!');

		expect($stream->contents())->toBe("one\r\ntwo\nthree!");
	});

	it('reports a terminal as told, or asks the stream', function (): void {
		$file = fopen('php://memory', 'w+');

		expect(Stream::memory()->isTerminal())->toBeFalse()
			->and(Stream::memory(terminal: true)->isTerminal())->toBeTrue()
			->and((new Stream($file))->isTerminal())->toBeFalse()
			->and((new Stream($file, true))->isTerminal())->toBeTrue();
	});
});

describe('colour', function (): void {
	it('paints with ECMA-48 SGR parameters and a reset', function (): void {
		expect(Tone::Error->paint('ERROR:'))->toBe("\e[1;31mERROR:\e[0m")
			->and(Tone::Warning->paint('w'))->toBe("\e[33mw\e[0m")
			->and(Tone::Note->paint('n'))->toBe("\e[36mn\e[0m")
			->and(Tone::Heading->paint('h'))->toBe("\e[1mh\e[0m");
	});

	it('colours always, never, or on a terminal unless NO_COLOR or a dumb TERM', function (): void {
		$terminal = Stream::memory(terminal: true);
		$file     = Stream::memory();
		$saved    = [getenv('NO_COLOR'), getenv('TERM')];

		try {
			putenv('NO_COLOR');
			putenv('TERM=xterm');
			$auto = [ColourMode::Auto->colours($terminal), ColourMode::Auto->colours($file)];
			putenv('NO_COLOR=1');
			$noColour = ColourMode::Auto->colours($terminal);
			putenv('NO_COLOR=');
			$emptyNoColour = ColourMode::Auto->colours($terminal);
			putenv('TERM=dumb');
			$dumb = ColourMode::Auto->colours($terminal);
			putenv('TERM');
			$noTerm = ColourMode::Auto->colours($terminal);
		} finally {
			putenv($saved[0] === false ? 'NO_COLOR' : 'NO_COLOR=' . $saved[0]);
			putenv($saved[1] === false ? 'TERM' : 'TERM=' . $saved[1]);
		}

		expect($auto)->toBe([true, false])
			->and($noColour)->toBeFalse()
			->and($emptyNoColour)->toBeTrue()
			->and($dumb)->toBeFalse()
			->and($noTerm)->toBeTrue()
			->and(ColourMode::Always->colours($file))->toBeTrue()
			->and(ColourMode::Never->colours($terminal))->toBeFalse()
			->and(ColourMode::from('auto'))->toBe(ColourMode::Auto)
			->and(ColourMode::from('always'))->toBe(ColourMode::Always)
			->and(ColourMode::from('never'))->toBe(ColourMode::Never);
	});
});

describe('writing', function (): void {
	it('writes lines, results and notices to stdout, cleaned', function (): void {
		[$console, $out, $err] = console_memory(Verbosity::Medium);

		$console->line("plain \e[31mred");
		$console->line(['one', 'two']);
		$console->line('.', newline: false);
		$console->line('.', newline: false);
		$console->result("id\x07 7");
		$console->notice('detail');

		expect($out->contents())->toBe("plain \u{FFFD}[31mred\none\ntwo\n..id\u{FFFD} 7\nNOTE: detail\n")
			->and($err->contents())->toBe('');
	});

	it('writes warnings, errors and hints to stderr, cleaned', function (): void {
		[$console, $out, $err] = console_memory();

		$console->warn("careful\e]0;x");
		$console->fail('broken');
		$console->hint(['usage: x', "try\x1b"]);
		$console->hint('one more');

		expect($err->contents())->toBe("WARNING: careful\u{FFFD}]0;x\nERROR: broken\nusage: x\ntry\u{FFFD}\none more\n")
			->and($out->contents())->toBe('');
	});

	it('does not repeat a tag the message already starts with', function (): void {
		[$console, $out, $err] = console_memory(Verbosity::Medium);

		$console->warn('WARNING: careful');
		$console->fail('ERROR: broken');
		$console->notice('NOTE: detail');
		$console->fail('ERRORS: kept');

		expect($err->contents())->toBe("WARNING: careful\nERROR: broken\nERROR: ERRORS: kept\n")
			->and($out->contents())->toBe("NOTE: detail\n");
	});

	it('keeps a message that starts with the tag but has no space after it', function (): void {
		[$console, , $err] = console_memory(Verbosity::Medium);

		$console->fail('ERROR:broken');

		expect($err->contents())->toBe("ERROR: ERROR:broken\n");
	});

	it('leaves each kind of message out below its verbosity', function (Verbosity $verbosity, string $out, string $err): void {
		[$console, $stdout, $stderr] = console_memory($verbosity);

		$console->line('low');
		$console->line('medium', Verbosity::Medium);
		$console->line('high', Verbosity::High);
		$console->notice('note');
		$console->result('result');
		$console->table(['T'], [['1']]);
		$console->table(['D'], [['2']], Verbosity::Debug);
		$console->warn('warn');
		$console->fail('fail', ['detail']);
		$console->hint('hint');
		$console->progress('job', 1)->complete();

		expect($stdout->contents())->toBe($out)
			->and($stderr->contents())->toBe($err);
	})->with([
		'none'   => [Verbosity::None, "result\n", "ERROR: fail\nhint\n"],
		'low'    => [Verbosity::Low, "low\nresult\nT\n-\n1\n", "WARNING: warn\nERROR: fail\nhint\njob: 0 of 1 (0%)\n"],
		'medium' => [Verbosity::Medium, "low\nmedium\nNOTE: note\nresult\nT\n-\n1\n", "WARNING: warn\nERROR: fail\nhint\njob: 0 of 1 (0%)\n"],
		'high'   => [Verbosity::High, "low\nmedium\nhigh\nNOTE: note\nresult\nT\n-\n1\n", "WARNING: warn\nERROR: fail\nhint\njob: 0 of 1 (0%)\n"],
		'debug'  => [Verbosity::Debug, "low\nmedium\nhigh\nNOTE: note\nresult\nT\n-\n1\nD\n-\n2\n", "WARNING: warn\nERROR: fail\n  detail\nhint\njob: 0 of 1 (0%)\n"],
	]);

	it('shows the details of an error only from debug verbosity, cleaned and indented', function (): void {
		[$console, , $err] = console_memory(Verbosity::High);

		$console->fail('first', ['hidden']);
		$console->setVerbosity(Verbosity::Debug);
		$console->fail('second', ["at x\e", 'trace']);
		$console->setVerbosity(Verbosity::None);
		$console->warn('not shown');

		expect($err->contents())->toBe("ERROR: first\nERROR: second\n  at x\u{FFFD}\n  trace\n")
			->and($console->verbosity())->toBe(Verbosity::None);
	});

	it('colours only the tags it writes, and the table headings', function (): void {
		[$console, $out, $err] = console_memory(Verbosity::Medium, ColourMode::Always);

		$console->notice('n');
		$console->table(['Id'], [['1']]);
		$console->warn('w');
		$console->fail('f');

		expect($out->contents())->toBe("\e[36mNOTE:\e[0m n\n\e[1mId\e[0m\n--\n 1\n")
			->and($err->contents())->toBe("\e[33mWARNING:\e[0m w\n\e[1;31mERROR:\e[0m f\n");
	});

	it('decides colour for each stream on its own', function (): void {
		$out     = Stream::memory(terminal: true);
		$err     = Stream::memory();
		$console = new Console($out, $err, null, Verbosity::Medium, ColourMode::Auto);
		$saved   = [getenv('NO_COLOR'), getenv('TERM')];

		try {
			putenv('NO_COLOR');
			putenv('TERM=xterm');
			$console->notice('n');
			$console->fail('f');
		} finally {
			putenv($saved[0] === false ? 'NO_COLOR' : 'NO_COLOR=' . $saved[0]);
			putenv($saved[1] === false ? 'TERM' : 'TERM=' . $saved[1]);
		}

		expect($out->contents())->toBe("\e[36mNOTE:\e[0m n\n")
			->and($err->contents())->toBe("ERROR: f\n");
	});

	it('ends lines with the line end it was given', function (): void {
		[$console, $out, $err] = console_memory(newline: "\r\n");

		$console->line('a');
		$console->result('b');
		$console->fail('c');

		expect($out->contents())->toBe("a\r\nb\r\n")
			->and($err->contents())->toBe("ERROR: c\r\n");
	});

	it('passes legacy output through untouched, to the stream it came on', function (): void {
		[$console, $out, $err] = console_memory(Verbosity::None);

		$console->passthrough("\e[1mbold\r");
		$console->passthrough("\e[31merr", true);
		$console->passthrough('more');

		expect($out->contents())->toBe("\e[1mbold\rmore")
			->and($err->contents())->toBe("\e[31merr");
	});

	it('writes progress on stderr, quietly with -q', function (): void {
		[$console, $out, $err] = console_memory();
		[$quiet, , $quietErr]  = console_memory(Verbosity::None);

		$progress = $console->progress("job\e", 2);
		$progress->add(2);
		$silent = $quiet->progress('job', 2);
		$silent->add(2);
		$silent->complete();

		expect($err->contents())->toBe("job\u{FFFD}: 2 of 2 (100%)\n")
			->and($out->contents())->toBe('')
			->and($silent->count())->toBe(2)
			->and($quietErr->contents())->toBe('');
	});

	it('redraws progress in place when stderr is a terminal', function (): void {
		[$console, , $err] = console_memory(terminal: true);

		$progress = $console->progress('job');
		$progress->add();
		$progress->complete();

		expect($err->contents())->toBe("\rjob: 1\e[K\n");
	});
});

describe('terminals', function (): void {
	it('is interactive only with an input that is a terminal', function (): void {
		expect(console_memory(answers: [])[0]->isInteractive())->toBeTrue()
			->and(console_memory(answers: [], inputTerminal: false)[0]->isInteractive())->toBeFalse()
			->and(console_memory()[0]->isInteractive())->toBeFalse();
	});

	it('owns the terminal only when stdin, stdout and stderr all are one', function (): void {
		$terminal = static fn (): Stream => Stream::memory(terminal: true);
		$file     = static fn (): Stream => Stream::memory();

		expect((new Console($terminal(), $terminal(), $terminal()))->ownsTerminal())->toBeTrue()
			->and((new Console($file(), $terminal(), $terminal()))->ownsTerminal())->toBeFalse()
			->and((new Console($terminal(), $file(), $terminal()))->ownsTerminal())->toBeFalse()
			->and((new Console($terminal(), $terminal(), $file()))->ownsTerminal())->toBeFalse()
			->and((new Console($terminal(), $terminal()))->ownsTerminal())->toBeFalse();
	});

	it('defaults to Low verbosity, automatic colour and no one to ask', function (): void {
		$console = new Console(Stream::memory(), Stream::memory());

		expect($console->verbosity())->toBe(Verbosity::Low)
			->and($console->isInteractive())->toBeFalse();
	});
});

describe('questions', function (): void {
	it('asks for text, offering the default', function (): void {
		[$console, $out, $err] = console_memory(answers: ['  router-1  ', '']);

		expect($console->ask('Device name', 'none'))->toBe('router-1')
			->and($console->ask("Device \e name", 'none'))->toBe('none')
			->and($err->contents())->toBe("Device name [none]: Device \u{FFFD} name [none]: ")
			->and($out->contents())->toBe('');
	});

	it('reads an answer of only spaces as empty', function (): void {
		[$console] = console_memory(answers: ['   ', "\t"]);

		expect($console->ask('Name', 'kept'))->toBe('kept')
			->and($console->confirm('Go?', true))->toBeTrue();
	});

	it('asks again for an empty answer when there is no default', function (): void {
		[$console, , $err] = console_memory(answers: ['', '0']);

		expect($console->ask('Name'))->toBe('0')
			->and($err->contents())->toBe("Name: Please type an answer.\nName: ");
	});

	it('takes yes or no in any case and asks again for anything else', function (): void {
		[$console, , $err] = console_memory(answers: ['Y', 'yes', 'N', 'No', 'maybe', 'yes', '', '']);

		expect($console->confirm('Go?'))->toBeTrue()
			->and($console->confirm('Go?', false))->toBeTrue()
			->and($console->confirm('Go?', true))->toBeFalse()
			->and($console->confirm('Go?'))->toBeFalse()
			->and($console->confirm('Go?'))->toBeTrue()
			->and($console->confirm('Go?', true))->toBeTrue()
			->and($console->confirm('Go?', false))->toBeFalse()
			->and($err->contents())->toBe('Go? [y/n]: Go? [y/N]: Go? [Y/n]: Go? [y/n]: Go? [y/n]: Please answer yes or no.' . "\n" . 'Go? [y/n]: Go? [Y/n]: Go? [y/N]: ');
	});

	it('lists the choices and takes a number or the text of one', function (): void {
		[$console, , $err] = console_memory(answers: ['2', 'cmd.php', '', '0', '3', 'x', '1x', '1']);

		expect($console->choose('Poller', ['cmd.php', "spine\e"]))->toBe("spine\e")
			->and($console->choose('Poller', ['spine', 'cmd.php']))->toBe('cmd.php')
			->and($console->choose('Poller', ['spine', 'cmd.php'], 'spine'))->toBe('spine')
			->and($console->choose('Poller', ['a', 'b']))->toBe('a')
			->and($err->contents())->toBe(
				"  1) cmd.php\n  2) spine\u{FFFD}\nPoller: "
				. "  1) spine\n  2) cmd.php\nPoller: "
				. "  1) spine\n  2) cmd.php\nPoller [spine]: "
				. "  1) a\n  2) b\nPoller: "
				. "Please choose one of the numbers shown.\nPoller: Please choose one of the numbers shown.\nPoller: "
				. "Please choose one of the numbers shown.\nPoller: Please choose one of the numbers shown.\nPoller: "
			);
	});

	it('refuses choices that are empty or leave out the default', function (): void {
		[$console] = console_memory(answers: []);

		expect(fn () => $console->choose('Pick', []))->toThrow(SpecError::class, 'The question "Pick" needs choices that include its default.')
			->and(fn () => $console->choose('Pick', ['a'], 'b'))->toThrow(SpecError::class);
	});

	it('takes the defaults without asking when nobody is there', function (?array $answers, bool $inputTerminal): void {
		[$console, $out, $err] = console_memory(answers: $answers, inputTerminal: $inputTerminal);

		expect($console->ask('Name', 'x'))->toBe('x')
			->and($console->confirm('Go?', false))->toBeFalse()
			->and($console->confirm('Go?', true))->toBeTrue()
			->and($console->choose('Pick', ['a', 'b'], 'b'))->toBe('b')
			->and($err->contents())->toBe('')
			->and($out->contents())->toBe('');
	})->with([
		'no input'           => [null, true],
		'input not terminal' => [['typed'], false],
	]);

	it('fails a question without a default when nobody is there', function (\Closure $ask): void {
		[$console] = console_memory();

		expect(fn () => $ask($console))->toThrow(NoAnswer::class, '"Na' . "\u{FFFD}" . 'me" has no default answer and there is no terminal to ask on.');
	})->with([
		'ask'     => [fn (Console $console) => $console->ask("Na\eme")],
		'confirm' => [fn (Console $console) => $console->confirm("Na\eme")],
		'choose'  => [fn (Console $console) => $console->choose("Na\eme", ['a'])],
	]);

	it('takes the default, or fails, when the input ends', function (): void {
		[$console, , $err] = console_memory(answers: []);

		expect($console->ask('Name', 'x'))->toBe('x')
			->and(fn () => $console->confirm('Go?'))->toThrow(NoAnswer::class)
			->and($err->contents())->toBe("Name [x]: \nGo? [y/n]: \n");
	});
});
