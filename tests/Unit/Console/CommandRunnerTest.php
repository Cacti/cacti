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

use Cacti\Console\Command\Command;
use Cacti\Console\Command\InvocationArgv;
use Cacti\Console\CommandRunner;
use Cacti\Console\Exception\Interrupted;
use Cacti\Console\Exception\SpecError;
use Cacti\Console\Input\ArgumentParser;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Output\Stream;
use Cacti\Console\Signal\SignalTrap;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Positional;
use Cacti\Console\Spec\PositionalList;
use Cacti\Console\Spec\RepeatableSetting;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Testing\ConsoleTester;
use Cacti\Console\Verbosity;

mutates(CommandRunner::class, CommandConsole::class, InvocationArgv::class);

/**
 * A command that returns $status and, when given, throws $error.
 */
function runner_probe(int $status = 0, ?Throwable $error = null): Command {
	return new class ($status, $error) implements Command {
		public function __construct(private readonly int $status, private readonly ?Throwable $error) {
		}

		public function spec(): CommandSpec {
			return new CommandSpec('probe:run', 'Probe the runner.', aliases: ['probe'], parameters: [new Flag('loud', 'Be loud.')]);
		}

		public function handle(Invocation $in, CommandConsole $out): int {
			if ($this->error !== null) {
				throw $this->error;
			}

			return $this->status;
		}
	};
}

it('runs a command with the process streams for a cli/ script', function (): void {
	expect(CommandRunner::launch(runner_probe(7), ['probe.php']))->toBe(7);
});

it('names the script it was run as in the usage, the help and the hint', function (): void {
	$runner = new CommandRunner(runner_probe());
	$out    = Stream::memory();
	$err    = Stream::memory();

	expect($runner->command()->spec()->name)->toBe('probe:run')
		->and($runner->run(['/opt/cacti/cli/probe.php', '--help'], new CommandConsole($out, $err)))->toBe(0)
		->and($out->contents())->toStartWith("usage: probe.php [--loud]\n\nProbe the runner.\n")
		->and($runner->run(['probe.php', '--quiet'], new CommandConsole($out, $err)))->toBe(1)
		->and($err->contents())->toBe("ERROR: unrecognized option '--quiet'\nusage: probe.php [--loud]\nTry 'probe.php --help' for more information.\n");
});

it('reports an exception without a message by its class', function (): void {
	$run = ConsoleTester::of(runner_probe(0, new RuntimeException()))->run(['probe']);

	expect($run->status)->toBe(1)
		->and($run->errors)->toBe("ERROR: RuntimeException\n");
});

it('rebuilds the command line from every kind of parameter', function (): void {
	$spec = new CommandSpec('probe:run', 'Probe.', parameters: [
		new Flag('force'),
		new Flag('dry-run'),
		new Setting('host-id'),
		new Setting('unset'),
		new RepeatableSetting('filter'),
		new Positional('device', required: false),
		new Positional('empty', required: false),
		new PositionalList('files'),
	]);

	expect(InvocationArgv::toArgv(ArgumentParser::parse($spec, ['--force', '--host-id=4', '--filter=a', '--filter=b', 'edge', '', 'x.rrd', 'y.rrd'])))
		->toBe(['--force', '--host-id=4', '--filter=a', '--filter=b', 'edge', 'x.rrd', 'y.rrd'])
		->and(InvocationArgv::toArgv(ArgumentParser::parse($spec, [])))->toBe([]);
});

it('counts progress on standard error unless quiet', function (): void {
	$err   = Stream::memory();
	$quiet = Stream::memory();

	(new CommandConsole(Stream::memory(), $err))->progress("files\e[2J", 2)->complete();
	(new CommandConsole(Stream::memory(), $quiet, verbosity: Verbosity::None))->progress('files', 2)->complete();

	expect($err->contents())->toContain('files')->not->toContain("\e")
		->and($quiet->contents())->toBe('');
});

it('asks for text on a terminal and takes the default otherwise', function (): void {
	$err      = Stream::memory();
	$terminal = new CommandConsole(Stream::memory(), $err, Stream::memory("\nedge\n", true));

	expect($terminal->ask('Name', 'core'))->toBe('core')
		->and($terminal->ask('Name'))->toBe('edge')
		->and($err->contents())->toBe('Name [core]: Name: ')
		->and((new CommandConsole(Stream::memory(), Stream::memory()))->ask('Name', 'core'))->toBe('core')
		->and($terminal->verbosity())->toBe(Verbosity::Low);
});

it('refuses a choice whose default is not among the choices', function (): void {
	(new CommandConsole(Stream::memory(), Stream::memory()))->choose('Poller', ['main'], 'remote');
})->throws(SpecError::class, 'The question "Poller" needs choices that include its default.');

it('accepts a choice by its text', function (): void {
	$console = new CommandConsole(Stream::memory(), Stream::memory(), Stream::memory("remote\n", true));

	expect($console->choose('Poller', ['main', 'remote']))->toBe('remote');
});

it('shows the default of a yes or no question in its hint', function (?bool $default, string $hint): void {
	$err     = Stream::memory();
	$console = new CommandConsole(Stream::memory(), $err, Stream::memory("y\n", true));

	expect($console->confirm('Remove', $default))->toBeTrue()
		->and($err->contents())->toBe("Remove $hint: ");
})->with([
	'yes'  => [true, '[Y/n]'],
	'none' => [null, '[y/n]'],
]);

it('takes the default when the input ends at a prompt', function (): void {
	$err     = Stream::memory();
	$console = new CommandConsole(Stream::memory(), $err, Stream::memory('', true));

	expect($console->confirm('Remove', false))->toBeFalse()
		->and($err->contents())->toBe("Remove [y/N]: \n");
});

it('returns 128 plus the signal that stops a command', function (): void {
	$trap = new class implements SignalTrap {
		public ?Closure $handler = null;

		public bool $released = false;

		public function catch(array $signals, Closure $handler): void {
			$this->handler = $handler;
		}

		public function release(): void {
			$this->released = true;
		}
	};

	$command = new class ($trap) implements Command {
		public function __construct(private readonly object $trap) {
		}

		public function spec(): CommandSpec {
			return new CommandSpec('probe:stop', 'Stop.', stopOn: [15]);
		}

		public function handle(Invocation $in, CommandConsole $out): int {
			($this->trap->handler)(15);

			return 0;
		}
	};

	$err = Stream::memory();

	expect((new CommandRunner($command, $trap))->run(['probe.php'], new CommandConsole(Stream::memory(), $err)))->toBe(143)
		->and($trap->released)->toBeTrue()
		->and((new Interrupted(2))->signal)->toBe(2);
});

it('warns on standard error and reads a no', function (): void {
	$err     = Stream::memory();
	$console = new CommandConsole(Stream::memory(), $err, Stream::memory("no\n", true));

	$console->warn('Disk nearly full');

	expect($console->confirm('Remove'))->toBeFalse()
		->and($err->contents())->toBe("WARNING: Disk nearly full\nRemove [y/n]: ");
});
