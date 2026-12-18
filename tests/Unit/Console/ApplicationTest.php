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

use Cacti\Console\Application;
use Cacti\Console\BuiltIn;
use Cacti\Console\Command\Command;
use Cacti\Console\Command\CapturedScriptCommand;
use Cacti\Console\Command\ScriptBackedCommand;
use Cacti\Console\Exception\Interrupted;
use Cacti\Console\Exception\SpecError;
use Cacti\Console\Exception\UsageError;
use Cacti\Console\Help;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\Console;
use Cacti\Console\Output\Stream;
use Cacti\Console\Signal\SignalTrap;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Positional;
use Cacti\Console\Spec\PositionalList;
use Cacti\Console\Spec\RepeatableSetting;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Testing\ConsoleTester;
use Cacti\Console\Testing\TestRun;
use Cacti\Console\Verbosity;

mutates(Application::class, BuiltIn::class, Help::class, ConsoleTester::class, TestRun::class, Interrupted::class, UsageError::class);

/**
 * A command whose behaviour is a closure, for driving the application.
 */
final class ConsoleClosureCommand implements Command {
	/**
	 * @param \Closure(Invocation, Console): int $handle
	 */
	public function __construct(private readonly CommandSpec $spec, private readonly \Closure $handle) {
	}

	public function spec(): CommandSpec {
		return $this->spec;
	}

	public function handle(Invocation $in, Console $out): int {
		return ($this->handle)($in, $out);
	}
}

/**
 * A trap that records what it is asked to do and delivers signals on demand.
 */
final class ConsoleRecordingTrap implements SignalTrap {
	/** @var list<string> */
	public array $calls = [];

	private ?\Closure $handler = null;

	/**
	 * @param ?int $onCatch a signal to deliver as soon as it is caught
	 */
	public function __construct(private readonly ?int $onCatch = null) {
	}

	public function catch(array $signals, \Closure $handler): void {
		$this->calls[] = 'catch ' . implode(',', $signals);
		$this->handler = $handler;

		if ($this->onCatch !== null) {
			$this->deliver($this->onCatch);
		}
	}

	public function release(): void {
		$this->calls[] = 'release';
		$this->handler = null;
	}

	public function deliver(int $signal): void {
		if ($this->handler !== null) {
			($this->handler)($signal);
		}
	}
}

function console_demo_command(?\Closure $handle = null): ConsoleClosureCommand {
	return new ConsoleClosureCommand(
		new CommandSpec('device:show', 'Show a device.', [], [
			new Flag('all', 'Show every field.', ['a']),
			new Setting('poller', 'Poll as this poller.', 'ID', '1', ['p']),
			new RepeatableSetting('field', 'A field to show.', 'NAME'),
			new Positional('device', 'The device.'),
			new PositionalList('more', 'More devices.'),
		], ['show_device']),
		$handle ?? static function (Invocation $in, Console $out): int {
			$out->result(sprintf('device=%s all=%d poller=%s more=%s', $in->positional('device'), (int) $in->flag('all'), $in->setting('poller'), implode(',', $in->positionals('more'))));
			$out->line('low');
			$out->notice('medium');

			return 3;
		}
	);
}

function console_demo_application(?ConsoleRecordingTrap $trap = null): Application {
	$application = new Application('Cacti', '1.3.0', $trap);
	$application->add(console_demo_command());
	$application->add(new ConsoleClosureCommand(new CommandSpec('device:add', 'Add a device.'), static fn (): int => 0));
	$application->add(new ConsoleClosureCommand(new CommandSpec('database:audit', 'Audit the database.', ['--report | --repair']), static fn (): int => 0));

	return $application;
}

describe('running commands', function (): void {
	it('hands a command its parsed words and returns its status', function (): void {
		$run = (new ConsoleTester(console_demo_application()))->run(['device:show', '-a', 'r1', '--poller=2', 'r2', 'r3']);

		expect($run->status)->toBe(3)
			->and($run->output)->toBe("device=r1 all=1 poller=2 more=r2,r3\nlow\n")
			->and($run->errors)->toBe('');
	});

	it('finds a command by an alias or a unique abbreviation of each part', function (array $words): void {
		expect((new ConsoleTester(console_demo_application()))->run($words)->output)->toStartWith('device=r1 ');
	})->with([[['show_device', 'r1']], [['device:sh', 'r1']], [['d:s', 'r1']], [['dev:show', 'r1']], [['DEV:SH', 'r1']], [['show_d', 'r1']], [['sh', 'r1']]]);

	it('reads bin/cacti\'s own options before the command name', function (array $words, string $output): void {
		expect((new ConsoleTester(console_demo_application()))->run([...$words, 'device:show', 'r1'])->output)->toBe($output);
	})->with([
		'quiet'        => [['-q'], "device=r1 all=0 poller=1 more=\n"],
		'quiet long'   => [['--quiet'], "device=r1 all=0 poller=1 more=\n"],
		'verbose'      => [['-v'], "device=r1 all=0 poller=1 more=\nlow\nNOTE: medium\n"],
		'verbose long' => [['--verbose'], "device=r1 all=0 poller=1 more=\nlow\nNOTE: medium\n"],
		'colour'       => [['-v', '--color=always'], "device=r1 all=0 poller=1 more=\nlow\n\e[36mNOTE:\e[0m medium\n"],
		'ansi'         => [['-v', '--ansi'], "device=r1 all=0 poller=1 more=\nlow\n\e[36mNOTE:\e[0m medium\n"],
		'colour word'  => [['--color', 'always', '-v'], "device=r1 all=0 poller=1 more=\nlow\n\e[36mNOTE:\e[0m medium\n"],
		'separator'    => [['--'], "device=r1 all=0 poller=1 more=\nlow\n"],
	]);

	it('sets the verbosity from the count of -v', function (array $words, Verbosity $level): void {
		$seen    = null;
		$command = console_demo_command(static function (Invocation $in, Console $out) use (&$seen): int {
			$seen = $out->verbosity();

			return 0;
		});

		ConsoleTester::of($command)->run([...$words, 'device:show', 'x']);

		expect($seen)->toBe($level);
	})->with([
		[[], Verbosity::Low], [['-v'], Verbosity::Medium], [['-vv'], Verbosity::High], [['-v', '-v', '-v'], Verbosity::Debug], [['-qv'], Verbosity::None],
	]);

	it('asks questions only on a terminal and not with --non-interactive', function (?array $answers, array $words, string $output): void {
		$command = console_demo_command(static function (Invocation $in, Console $out): int {
			$out->result($out->ask('Name', 'default'));

			return 0;
		});

		expect(ConsoleTester::of($command)->run([...$words, 'device:show', 'x'], $answers)->output)->toBe($output);
	})->with([
		'terminal'        => [['typed'], [], "typed\n"],
		'non-interactive' => [['typed'], ['--non-interactive'], "default\n"],
		'no terminal'     => [null, [], "default\n"],
	]);

	it('reports a command that throws as an ERROR line and exits with 1', function (): void {
		$command = console_demo_command(static function (): int {
			throw new RuntimeException("disk full\e");
		});
		$run   = ConsoleTester::of($command)->run(['device:show', 'x']);
		$debug = ConsoleTester::of($command)->run(['-vvv', 'device:show', 'x']);

		expect($run->status)->toBe(1)
			->and($run->errors)->toBe("ERROR: disk full\u{FFFD}\n")
			->and($run->output)->toBe('')
			->and($debug->errors)->toStartWith("ERROR: disk full\u{FFFD}\n  RuntimeException at " . __FILE__ . ':')
			->and($debug->errors)->toContain("\n  #0 ")
			->and($debug->errors)->toEndWith("{main}\n");
	});

	it('names the exception when its message is empty', function (): void {
		$run = ConsoleTester::of(console_demo_command(static function (): int {
			throw new LogicException();
		}))->run(['device:show', 'x']);

		expect($run->errors)->toBe("ERROR: LogicException\n");
	});

	it('reports a question nobody can answer as an ERROR line', function (): void {
		$run = ConsoleTester::of(console_demo_command(static function (Invocation $in, Console $out): int {
			$out->ask('Name');

			return 0;
		}))->run(['device:show', 'x']);

		expect($run->status)->toBe(1)
			->and($run->errors)->toBe("ERROR: \"Name\" has no default answer and there is no terminal to ask on.\n");
	});

	it('answers a command\'s usage error with its usage', function (): void {
		$command = console_demo_command(static function (Invocation $in): int {
			throw new UsageError('the device must be a number', $in->spec);
		});
		$run = ConsoleTester::of($command)->run(['device:show', 'x']);

		expect($run->status)->toBe(1)
			->and($run->errors)->toBe(
				"ERROR: the device must be a number\n"
				. "usage: cacti device:show [--all] [--poller=ID] [--field=NAME ...] DEVICE [MORE...]\n"
				. "Try 'cacti help device:show' for more information.\n"
			);
	});

	it('refuses words the command does not take, with its usage', function (array $words, string $error): void {
		$run = (new ConsoleTester(console_demo_application()))->run($words);

		expect($run->status)->toBe(1)
			->and($run->errors)->toStartWith('ERROR: ' . $error . "\n")
			->and($run->output)->toBe('');
	})->with([
		'missing positional' => [['device:show'], 'missing argument DEVICE'],
		'unknown option'     => [['device:show', '--bogus', 'x'], "unrecognized option '--bogus'"],
		'global after name'  => [['device:show', 'x', '-q'], "invalid option -- 'q'"],
	]);

	it('shows a command\'s help for -h or --help after its name, even before a mistake', function (array $words): void {
		$run = (new ConsoleTester(console_demo_application()))->run($words);

		expect($run->status)->toBe(0)
			->and($run->output)->toBe(implode("\n", [
				'usage: cacti device:show [--all] [--poller=ID] [--field=NAME ...] DEVICE [MORE...]',
				'',
				'Show a device.',
				'',
				'Required:',
				'    DEVICE  The device.',
				'Optional:',
				'    -h, --help       Show this help.',
				'    -a, --all        Show every field.',
				'    -p, --poller=ID  Poll as this poller. (default: 1)',
				'    --field=NAME     A field to show. (may be repeated)',
				'    MORE             More devices.',
			]) . "\n");
	})->with([[['device:show', '--help']], [['device:show', '-h', '--bogus']], [['help', 'device:show']], [['help', 'show_device']]]);

	it('uses the usage lines a command gives instead of deriving one', function (): void {
		$run = (new ConsoleTester(console_demo_application()))->run(['help', 'database:audit']);

		expect($run->output)->toBe("usage: cacti database:audit --report | --repair\n\nAudit the database.\n\nOptional:\n    -h, --help  Show this help.\n");
	});
});

describe('bin/cacti itself', function (): void {
	$overview = implode("\n", [
		'Cacti 1.3.0',
		'',
		'usage: cacti [OPTIONS] COMMAND [ARGUMENTS]',
		'',
		'Optional:',
		'    -h, --help             Show this help.',
		'    -V, --version          Show the version.',
		'    -q, --quiet            Write only errors and results.',
		'    -v, --verbose          Write more; give it two or three times for more still.',
		'    --color=WHEN           Colour the output: auto, always or never. (default: auto)',
		'    --ansi                 Force ANSI output.',
		'    --no-ansi              Disable ANSI output.',
		'    -n, --non-interactive  Ask no questions; take the default answers.',
		'',
		'Commands:',
		'    completion      Dump the shell completion script.',
		'    database:audit  Audit the database.',
		'    device:add      Add a device.',
		'    device:show     Show a device.',
		'    help            Show the usage of a command, or of bin/cacti itself.',
		'    list            List the commands.',
		'',
		"Run 'cacti help COMMAND' to see the options of a command.",
	]) . "\n";

	it('shows its overview with no command, -h, --help or help', function (array $words) use ($overview): void {
		$run = (new ConsoleTester(console_demo_application()))->run($words);

		expect($run->status)->toBe(0)
			->and($run->output)->toBe($overview)
			->and($run->errors)->toBe('');
	})->with([[[]], [['-h']], [['--help']], [['--help', '--bogus', 'device:show']], [['help']], [['h']], [['-q']], [['--']], [['-v', '--']]]);

	it('shows its version for -V or --version, ahead of a command', function (array $words): void {
		$run = (new ConsoleTester(console_demo_application()))->run($words);

		expect($run->status)->toBe(0)
			->and($run->output)->toBe("Cacti 1.3.0\n");
	})->with([[['-V']], [['--version']], [['-qV']], [['-V', 'device:show']]]);

	it('lists the commands, by prefix, or only their names', function (array $words, string $output): void {
		$run = (new ConsoleTester(console_demo_application()))->run($words);

		expect($run->status)->toBe(0)
			->and($run->output)->toBe($output);
	})->with([
		'all'         => [['list'], "completion      Dump the shell completion script.\ndatabase:audit  Audit the database.\ndevice:add      Add a device.\ndevice:show     Show a device.\nhelp            Show the usage of a command, or of bin/cacti itself.\nlist            List the commands.\n"],
		'prefix'      => [['list', 'dev'], "device:add   Add a device.\ndevice:show  Show a device.\n"],
		'raw'         => [['list', '--raw', 'd'], "database:audit\ndevice:add\ndevice:show\n"],
		'abbreviated' => [['l', '--raw', 'de'], "device:add\ndevice:show\n"],
	]);

	it('describes help and list like any command', function (): void {
		$tester = new ConsoleTester(console_demo_application());

		expect($tester->run(['help', 'list'])->output)->toBe("usage: cacti list [--raw] [--format=FORMAT] [PREFIX]\n\nList the commands.\n\nOptional:\n    -h, --help       Show this help.\n    --raw            Write only the names, one to a line.\n    --format=FORMAT  Output format: txt or json. (default: txt)\n    PREFIX           Show only the commands whose name starts with this.\n")
			->and($tester->run(['list', '--help'])->status)->toBe(0)
			->and($tester->run(['help', '-h'])->output)->toStartWith('usage: cacti help [--format=FORMAT] [COMMAND]');
	});

	it('describes a legacy script by pointing at the script\'s own help', function (): void {
		$application = console_demo_application();
		$application->add(new CapturedScriptCommand('poller:rebuild-cache', 'rebuild_poller_cache', '/nonexistent'));

		expect((new ConsoleTester($application))->run(['help', 'poller:rebuild'])->output)->toBe(implode("\n", [
			'usage: cacti poller:rebuild-cache [ARGUMENTS]',
			'',
			'Runs the legacy cli/rebuild_poller_cache.php command.',
			'This compatibility command forwards arguments, input, output, and the exit status to cli/rebuild_poller_cache.php.',
			'It also runs as rebuild_poller_cache.',
			'Its options are those of the script: run it with --help to see them.',
		]) . "\n");
	});

	it('reports mistakes on the command line with a pointer to its help', function (array $words, string $errors): void {
		$run = (new ConsoleTester(console_demo_application()))->run($words);

		expect($run->status)->toBe(1)
			->and($run->output)->toBe('')
			->and($run->errors)->toBe($errors);
	})->with([
		'unknown command'    => [['nope'], "ERROR: unknown command 'nope'\nTry 'cacti --help' for more information.\n"],
		'near miss'          => [['devce:show'], "ERROR: unknown command 'devce:show'; did you mean device:show?\nTry 'cacti --help' for more information.\n"],
		'part of a name'     => [['audit'], "ERROR: unknown command 'audit'; did you mean database:audit?\nTry 'cacti --help' for more information.\n"],
		'two near misses'    => [['device'], "ERROR: unknown command 'device'; did you mean device:add, device:show?\nTry 'cacti --help' for more information.\n"],
		'far miss'           => [['device:addx'], "ERROR: unknown command 'device:addx'; did you mean device:add?\nTry 'cacti --help' for more information.\n"],
		'too far'            => [['xyzzy:zz'], "ERROR: unknown command 'xyzzy:zz'\nTry 'cacti --help' for more information.\n"],
		'three edits'        => [['dexxxe:show'], "ERROR: unknown command 'dexxxe:show'\nTry 'cacti --help' for more information.\n"],
		'dash after --'      => [['--', '-x'], "ERROR: unknown command '-x'\nTry 'cacti --help' for more information.\n"],
		'ambiguous'          => [['d:a'], "ERROR: 'd:a' could be any of: database:audit, device:add\nTry 'cacti --help' for more information.\n"],
		'more parts'         => [['device:show:x'], "ERROR: unknown command 'device:show:x'; did you mean device:show?\nTry 'cacti --help' for more information.\n"],
		'unknown option'     => [['--bogus', 'device:show'], "ERROR: unrecognized option '--bogus'\nTry 'cacti --help' for more information.\n"],
		'a lone dash'        => [['-'], "ERROR: unexpected argument '-'\nTry 'cacti --help' for more information.\n"],
		'colour'             => [['--color=pink'], "ERROR: invalid argument 'pink' for '--color'; use always, never or auto\nTry 'cacti --help' for more information.\n"],
		'unknown in help'    => [['help', 'nope'], "ERROR: unknown command 'nope'\nTry 'cacti --help' for more information.\n"],
		'empty list'         => [['list', 'zz'], "ERROR: no command name starts with 'zz'\nusage: cacti list [--raw] [--format=FORMAT] [PREFIX]\nTry 'cacti help list' for more information.\n"],
	]);

	it('sorts the candidates of an ambiguous name, built-in commands included', function (): void {
		$application = new Application('Cacti', '1');
		$application->add(new ConsoleClosureCommand(new CommandSpec('hosts', 'Hosts.'), static fn (): int => 0));

		expect((new ConsoleTester($application))->run(['h'])->errors)->toStartWith("ERROR: 'h' could be any of: help, hosts\n");
	});

	it('takes its name for usage from the program path', function (): void {
		$stdout = Stream::memory();
		$stderr = Stream::memory();
		$status = console_demo_application()->run(['/usr/share/cacti/bin/cacti-cli', 'nope'], $stdout, $stderr, Stream::memory());

		expect($status)->toBe(1)
			->and($stderr->contents())->toEndWith("Try 'cacti-cli --help' for more information.\n");
	});

	it('names itself after the application without a program path', function (): void {
		$stderr = Stream::memory();
		console_demo_application()->run([], Stream::memory(), $stderr, Stream::memory());

		expect($stderr->contents())->toBe('');
	});

	it('knows its name, version and commands', function (): void {
		$application = console_demo_application();

		expect($application->name())->toBe('Cacti')
			->and($application->version())->toBe('1.3.0')
			->and(array_keys($application->commands()))->toBe(['database:audit', 'device:add', 'device:show'])
			->and($application->find('show_device'))->toBe($application->commands()['device:show'])
			->and($application->find('help'))->toBe(BuiltIn::Help)
			->and($application->find('li'))->toBe(BuiltIn::List);
	});

	it('refuses a name or alias that is taken, help and list included', function (string $name, array $aliases): void {
		$application = console_demo_application();

		expect(fn () => $application->add(new ConsoleClosureCommand(new CommandSpec($name, 'x', aliases: $aliases), static fn (): int => 0)))
			->toThrow(SpecError::class);
	})->with([['device:show', []], ['other', ['show_device']], ['help', []], ['list', []], ['other', ['help']]]);

	it('registers a legacy script under its name and its script name', function (): void {
		$application = new Application('Cacti', '1');
		$legacy      = new CapturedScriptCommand('device:add', 'add_device', '/nonexistent');
		$application->add($legacy);

		expect($application->find('device:add'))->toBe($legacy)
			->and($application->find('add_device'))->toBe($legacy)
			->and(fn () => $application->add(new CapturedScriptCommand('device:other', 'add_device', '/x')))->toThrow(SpecError::class, 'The command name "add_device" is taken.');
	});
});

describe('signals', function (): void {
	it('stops a command on a signal its spec lists, with 128 plus the signal number, and releases the trap', function (): void {
		$trap    = new ConsoleRecordingTrap();
		$command = new ConsoleClosureCommand(
			new CommandSpec('wait', 'Wait.', stopOn: [SIGUSR1, SIGUSR2]),
			static function (Invocation $in, Console $out) use ($trap): int {
				$out->line('started');
				$trap->deliver(SIGUSR2);
				$out->line('not reached');

				return 0;
			}
		);
		$run = ConsoleTester::of($command, $trap)->run(['wait']);

		expect($run->status)->toBe(128 + SIGUSR2)
			->and($run->output)->toBe("started\n")
			->and($trap->calls)->toBe(['catch ' . SIGUSR1 . ',' . SIGUSR2, 'release']);
	});

	it('runs a command to its end when no signal comes', function (): void {
		$trap    = new ConsoleRecordingTrap();
		$command = new ConsoleClosureCommand(new CommandSpec('wait', 'Wait.', stopOn: [SIGTERM]), static fn (): int => 6);

		expect(ConsoleTester::of($command, $trap)->run(['wait'])->status)->toBe(6)
			->and($trap->calls)->toBe(['catch ' . SIGTERM, 'release']);
	});

	it('releases the trap when a stoppable command fails', function (): void {
		$trap    = new ConsoleRecordingTrap();
		$command = new ConsoleClosureCommand(new CommandSpec('wait', 'Wait.', stopOn: [SIGTERM]), static function (): int {
			throw new RuntimeException('broken');
		});

		expect(ConsoleTester::of($command, $trap)->run(['wait'])->status)->toBe(1)
			->and($trap->calls)->toBe(['catch ' . SIGTERM, 'release']);
	});

	it('leaves the trap alone for commands that list no signals', function (): void {
		$trap   = new ConsoleRecordingTrap();
		$status = console_demo_application($trap)->run(['cacti', 'device:add'], Stream::memory(), Stream::memory(), Stream::memory());

		expect($trap->calls)->toBe([])
			->and($status)->toBe(0);
	});

	it('runs a stoppable command without a trap where there are no signals', function (): void {
		$command = new ConsoleClosureCommand(new CommandSpec('wait', 'Wait.', stopOn: [SIGTERM]), static fn (): int => 4);

		expect(ConsoleTester::of($command)->run(['wait'])->status)->toBe(4);
	});

	it('hands a legacy script\'s signals to it, and stops bin/cacti for one that comes before the script starts', function (): void {
		$trap        = new ConsoleRecordingTrap();
		$application = new Application('Cacti', '1', $trap);
		$application->add(new CapturedScriptCommand('silent:run', 'silent', dirname(__DIR__, 2) . '/fixtures/Console'));
		$run = (new ConsoleTester($application))->run(['silent:run', '3']);

		expect($run->status)->toBe(3)
			->and($trap->calls)->toBe(['catch ' . SIGTERM . ',' . SIGINT . ',' . SIGHUP, 'release']);

		// a signal delivered as soon as the trap is set comes before the script has started
		$early       = new ConsoleRecordingTrap(SIGTERM);
		$application = new Application('Cacti', '1', $early);
		$application->add(new CapturedScriptCommand('silent:run', 'silent', dirname(__DIR__, 2) . '/fixtures/Console'));

		expect((new ConsoleTester($application))->run(['silent:run', '3'])->status)->toBe(128 + SIGTERM)
			->and($early->calls)->toBe(['catch ' . SIGTERM . ',' . SIGINT . ',' . SIGHUP, 'release']);
	});

	it('hands the signals of a command that runs a script to that script', function (): void {
		$command = static fn (): ScriptBackedCommand => new class (dirname(__DIR__, 2) . '/fixtures/Console') extends ScriptBackedCommand {
			public function spec(): CommandSpec {
				return self::commandSpec('silent:run', 'Exit with a status.', 'silent', [new Positional('status'), new Positional('wait', required: false)]);
			}
		};
		$trap = new ConsoleRecordingTrap();

		expect(ConsoleTester::of($command(), $trap)->run(['silent:run', '3'])->status)->toBe(3)
			->and($trap->calls)->toBe(['catch ' . SIGTERM . ',' . SIGINT . ',' . SIGHUP, 'release']);

		// a signal that comes before the script has started stops it from starting
		$early   = new ConsoleRecordingTrap(SIGTERM);
		$started = microtime(true);

		expect(ConsoleTester::of($command(), $early)->run(['silent:run', '3', '5000'])->status)->toBe(128 + SIGTERM)
			->and(microtime(true) - $started)->toBeLessThan(4.0);
	});

	it('carries the signal number of an interruption', function (): void {
		$interrupted = new Interrupted(SIGTERM);

		expect($interrupted->signal)->toBe(SIGTERM)
			->and($interrupted->getMessage())->toBe('Interrupted by signal ' . SIGTERM . '.');
	});
});

describe('the tester', function (): void {
	it('reports a run\'s status, output and errors', function (): void {
		$run = new TestRun(2, 'out', 'err');

		expect([$run->status, $run->output, $run->errors])->toBe([2, 'out', 'err']);
	});

	it('runs one command in an application of its own', function (): void {
		$run = ConsoleTester::of(console_demo_command())->run(['--version']);

		expect($run->output)->toBe("test 0.0\n");
	});

	it('types each answer as its own line', function (): void {
		$command = console_demo_command(static function (Invocation $in, Console $out): int {
			$out->result($out->ask('First') . '|' . $out->ask('Second'));

			return 0;
		});

		expect(ConsoleTester::of($command)->run(['device:show', 'x'], ['one', 'two'])->output)->toBe("one|two\n");
	});

	it('makes stdout and stderr look like a terminal when asked', function (): void {
		$command = console_demo_command(static function (Invocation $in, Console $out): int {
			$out->progress('job')->complete();

			return 0;
		});

		expect(ConsoleTester::of($command)->run(['device:show', 'x'], terminal: true)->errors)->toBe("\rjob: 0\e[K\n")
			->and(ConsoleTester::of($command)->run(['device:show', 'x'])->errors)->toBe("job: 0\n");
	});
});

describe('help text', function (): void {
	it('derives a synopsis from the parameters', function (): void {
		$spec = new CommandSpec('copy', 'Copy.', parameters: [
			new Positional('from'),
			new Flag('force'),
			new Positional('to', required: false),
			new PositionalList('rest', required: false),
		]);
		$required = new CommandSpec('cat', 'Cat.', parameters: [new PositionalList('files', required: true)]);

		expect(Help::synopsis($spec))->toBe('[--force] FROM [TO] [REST...]')
			->and(Help::synopsis($required))->toBe('FILES...')
			->and(Help::usage('cacti', new CommandSpec('x', 'X.')))->toBe(['usage: cacti x'])
			->and(Help::usage('cacti', new CommandSpec('x', 'X.', ['--a', '--b'])))->toBe(['usage: cacti x --a', '       cacti x --b']);
	});

	it('leaves the description of an option without a summary to its default', function (): void {
		$spec = new CommandSpec('x', 'X.', parameters: [new Setting('mode', default: 'fast'), new RepeatableSetting('id', placeholder: 'N')]);

		expect(Help::options($spec))->toBe([
			'Optional:',
			'    -h, --help    Show this help.',
			'    --mode=VALUE  (default: fast)',
			'    --id=N        (may be repeated)',
		]);
	});

	it('aligns label rows', function (): void {
		expect(Help::rows(['a' => 'first', 'longer' => 'second', '7' => 'third']))->toBe(['    a       first', '    longer  second', '    7       third']);
	});
});

describe('machine-readable command metadata', function (): void {
	it('reports complete option and operand definitions for aliases', function (): void {
		$run = (new ConsoleTester(console_demo_application()))->run(['help', 'show_device', '--format=json']);

		expect($run->status)->toBe(0)
			->and(json_decode($run->output, true, flags: JSON_THROW_ON_ERROR))->toBe([
				'name'       => 'device:show',
				'summary'    => 'Show a device.',
				'aliases'    => ['show_device'],
				'parameters' => [
					['kind' => 'option', 'name' => 'all', 'short' => ['a'], 'summary' => 'Show every field.', 'takes_value' => false, 'default' => null],
					['kind' => 'option', 'name' => 'poller', 'short' => ['p'], 'summary' => 'Poll as this poller.', 'takes_value' => true, 'default' => '1'],
					['kind' => 'option', 'name' => 'field', 'short' => [], 'summary' => 'A field to show.', 'takes_value' => true, 'default' => null],
					['kind' => 'positional', 'name' => 'device', 'summary' => 'The device.', 'required' => true, 'default' => null],
					['kind' => 'positional_list', 'name' => 'more', 'summary' => 'More devices.', 'required' => false],
				],
			]);
	});

	it('keeps legacy help, aliases and summaries consistent with the command list', function (): void {
		$app    = console_demo_application();
		$legacy = new CapturedScriptCommand('cache:rebuild', 'rebuild_cache', __DIR__);
		$app->add($legacy);
		$tester   = new ConsoleTester($app);
		$help     = $tester->run(['help', '--format=json', 'rebuild_cache']);
		$list     = $tester->run(['list', '--format=json']);
		$overview = $tester->run(['help', '--format=json']);
		$commands = json_decode($list->output, true, flags: JSON_THROW_ON_ERROR)['commands'];
		$data     = json_decode($overview->output, true, flags: JSON_THROW_ON_ERROR);

		expect($help->output)->toBe(json_encode([
			'name'    => 'cache:rebuild',
			'summary' => 'Runs the legacy cli/rebuild_cache.php command.',
			'aliases' => ['rebuild_cache'],
			'usage'   => 'usage: cacti cache:rebuild [ARGUMENTS]',
			'help'    => $legacy->help(),
		], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n")
			->and($commands[0])->toBe(['name' => 'cache:rebuild', 'summary' => $legacy->summary(), 'aliases' => ['rebuild_cache']])
			->and(array_column($commands, 'aliases', 'name')['device:show'])->toBe(['show_device'])
			->and(array_column($commands, 'aliases', 'name')['help'])->toBe([])
			->and($data['application'])->toBe(['name' => 'Cacti', 'version' => '1.3.0'])
			->and($data['commands'])->toBe(array_map(static fn (array $row): array => ['name' => $row['name'], 'summary' => $row['summary']], $commands));
	});

	it('completes sorted names and gives legacy aliases their own options', function (): void {
		$app = console_demo_application();
		$app->add(new CapturedScriptCommand('cache:rebuild', 'rebuild_cache', __DIR__));
		$run = (new ConsoleTester($app))->run(['completion', 'bash']);

		expect($run->status)->toBe(0)
			->and($run->output)->toContain("'cache:rebuild' 'completion' 'database:audit' 'device:add' 'device:show' 'help' 'list' 'rebuild_cache' 'show_device'")
			->and($run->output)->toContain("'rebuild_cache') COMPREPLY=( $(compgen -W '--help -h --version -V -q'")
			->and($run->output)->toContain("'show_device') COMPREPLY=( $(compgen -W '--help -h --all -a --poller -p --field'")
			->and($run->output)->toContain("'list') COMPREPLY=( $(compgen -W '--help -h --raw --format'");
	});
});
