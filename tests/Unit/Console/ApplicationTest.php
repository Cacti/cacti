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
use Cacti\Console\Command\LegacyScriptCommand;
use Cacti\Console\Exception\SpecError;
use Cacti\Console\Exception\UsageError;
use Cacti\Console\Help;
use Cacti\Console\Signal\SignalTrap;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Positional;
use Cacti\Console\Spec\Setting;

require_once dirname(__DIR__, 2) . '/Helpers/ConsoleRun.php';

mutates(Application::class, BuiltIn::class, Help::class, UsageError::class);

/**
 * A trap that records what it is asked to do, and delivers a signal as soon as it is set.
 */
final class ScriptRecordingTrap implements SignalTrap {
	/** @var list<string> */
	public array $calls = [];

	public function __construct(private readonly ?int $signal = null) {
	}

	public function catch(array $signals, \Closure $handler): void {
		$this->calls[] = 'catch ' . implode(',', $signals);

		if ($this->signal !== null) {
			$handler($this->signal);
		}
	}

	public function release(): void {
		$this->calls[] = 'release';
	}
}

function console_application(?SignalTrap $trap = null): Application {
	$application = new Application('Cacti', '1.3.0', $trap);
	$root        = dirname(__DIR__, 2) . '/fixtures/Console';

	foreach (['device:show' => 'probe', 'device:add' => 'silent', 'device-template:add' => 'pwd', 'database:audit' => 'db_audit', 'group:add' => 'add_group', 'group:permissions:add' => 'add_group_perms', 'poller:data-sources:reapply' => 'reapply'] as $name => $script) {
		$application->add(new LegacyScriptCommand($name, $script, $root));
	}

	return $application;
}

/**
 * @param list<string> $words
 */
function console_answer(array $words): ConsoleRun {
	return console_run(console_application(), $words);
}

$overview = implode("\n", [
	'Cacti 1.3.0',
	'',
	'usage: cacti [OPTIONS] COMMAND [ARGUMENTS]',
	'',
	'Optional:',
	'    -h, --help     Show this help.',
	'    -V, --version  Show the version.',
	'    -q, --quiet    Write only errors.',
	'    --silent       Write nothing.',
	'',
	'Commands:',
	'    help                         Show the usage of a command, or of bin/cacti itself.',
	'    list                         List the commands.',
	'    database:audit               [db_audit] Runs the legacy cli/db_audit.php command.',
	'    device-template:add          [pwd] Runs the legacy cli/pwd.php command.',
	'    device:add                   [silent] Runs the legacy cli/silent.php command.',
	'    device:show                  [probe] Runs the legacy cli/probe.php command.',
	'    group:add                    [add_group] Runs the legacy cli/add_group.php command.',
	'    group:permissions:add        [add_group_perms] Runs the legacy cli/add_group_perms.php command.',
	'    poller:data-sources:reapply  [reapply] Runs the legacy cli/reapply.php command.',
	'',
	"Run 'cacti COMMAND --help' to see the options of a command.",
]) . "\n";

describe('finding a command', function () use ($overview): void {
	it('finds a command by its name, its script or a unique abbreviation, in upper or lower case', function (string $name): void {
		$run = console_answer([$name, 'r1']);

		expect($run->output)->toBe('["r1"]')
			->and($run->status)->toBe(23);
	})->with(['device:show', 'probe', 'device:sh', 'd:s', 'prob', 'DEVICE:SHOW', 'Probe', 'D:S']);

	it('answers help and list in any case, or abbreviated', function (array $words) use ($overview): void {
		expect(console_answer($words)->output)->toBe($overview);
	})->with([[['list']], [['LIST']], [['li']]]);

	it('reports a name it cannot place, with a pointer to its help', function (array $words, string $error): void {
		$run = console_answer($words);

		expect($run->status)->toBe(1)
			->and($run->output)->toBe('')
			->and($run->errors)->toBe('ERROR: ' . $error . "\nTry 'cacti --help' for more information.\n");
	})->with([
		'unknown'         => [['nope'], "unknown command 'nope'"],
		'near miss'       => [['Devce:show'], "unknown command 'Devce:show'; did you mean device:show?"],
		'part of a name'  => [['audit'], "unknown command 'audit'; did you mean database:audit?"],
		'namespace'       => [['device'], "unknown command 'device'; did you mean device-template:add, device:add, device:show?"],
		'two edits'       => [['dexxce:show'], "unknown command 'dexxce:show'; did you mean device:show?"],
		'three edits'     => [['dexxxe:show'], "unknown command 'dexxxe:show'"],
		'ambiguous'       => [['d:a'], "'d:a' could be any of: database:audit, device-template:add, device:add"],
		'longer name too' => [['DEVICE:ADD'], "'DEVICE:ADD' could be any of: device-template:add, device:add"],
		'script names'    => [['ADD_GROUP'], "'ADD_GROUP' could be any of: group:add, group:permissions:add"],
		'empty part'      => [['group:'], "'group:' could be any of: group:add, group:permissions:add"],
		'only longer'     => [['p:d'], "unknown command 'p:d'"],
		'pattern'         => [['dev.*:show'], "unknown command 'dev.*:show'"],
		'more parts'      => [['device:show:x'], "unknown command 'device:show:x'; did you mean device:show?"],
		'unknown in help' => [['help', 'nope'], "unknown command 'nope'"],
		'quiet'           => [['-q', 'nope'], "unknown command 'nope'"],
	]);

	it('counts the built-in commands when a name is ambiguous', function (): void {
		$application = new Application('Cacti', '1');
		$application->add(new LegacyScriptCommand('hosts', 'hosts_script', '/nonexistent'));

		expect(console_run($application, ['h'])->errors)->toStartWith("ERROR: 'h' could be any of: help, hosts\n");
	});

	it('refuses a name or script name that is taken, help and list included', function (string $name, string $script): void {
		expect(fn () => console_application()->add(new LegacyScriptCommand($name, $script, '/nonexistent')))->toThrow(SpecError::class, 'is taken.');
	})->with([['device:show', 'other'], ['other', 'probe'], ['help', 'other'], ['other', 'list']]);

	it('knows its name, version and commands', function (): void {
		$application = console_application();

		expect($application->name())->toBe('Cacti')
			->and($application->version())->toBe('1.3.0')
			->and($application->find('probe'))->toBe($application->find('device:show'))
			->and($application->find('help'))->toBe(BuiltIn::Help)
			->and($application->find('li'))->toBe(BuiltIn::List);
	});
});

describe('running a script', function (): void {
	it('hands over every word but the command name, wherever the name stands', function (array $words, array $received): void {
		$run = console_answer($words);

		expect($run->output)->toBe(json_encode($received))
			->and($run->errors)->toBe('probe-error')
			->and($run->status)->toBe(23);
	})->with([
		'options before'  => [['-q', 'probe', '-q', '--version'], ['-q', '-q', '--version']],
		'help before'     => [['--help', 'probe'], ['--help']],
		'version before'  => [['-V', 'device:show'], ['-V']],
		'develop options' => [['-n', '--no-interaction', '--silent', '--ansi', 'probe', '-vvv'], ['-n', '--no-interaction', '--silent', '--ansi', '-vvv']],
		'unknown before'  => [['--bogus', '--color=never', 'probe'], ['--bogus', '--color=never']],
		'separator'       => [['probe', '--', '-h'], ['--', '-h']],
		'name twice'      => [['probe', 'probe'], ['probe']],
		'after separator' => [['-v', '--', 'probe', '-V'], ['-v', '--', '-V']],
		'dash after it'   => [['--', '-x', 'probe'], ['--', '-x']],
		'own help'        => [['probe', '--help', '-1'], ['--help', '-1']],
	]);

	it('reports a script that cannot be started, unless it is silent', function (array $words, string $errors): void {
		$stderr = console_file();

		// memory is no file a child can be given
		expect(console_application()->run(['cacti', ...$words], fopen('php://memory', 'r'), console_file(), $stderr))->toBe(1)
			->and(console_read($stderr))->toBe($errors);
	})->with([
		'normal'             => [['probe'], 'ERROR: Unable to start ' . PHP_BINARY . ".\n"],
		'quiet'              => [['probe', '-q'], 'ERROR: Unable to start ' . PHP_BINARY . ".\n"],
		'silent'             => [['probe', '--silent'], ''],
		'silent for another' => [['probe', '--', '--silent'], 'ERROR: Unable to start ' . PHP_BINARY . ".\n"],
	]);

	it('reports the exception class when signal setup fails without a message', function (): void {
		$trap = new class implements SignalTrap {
			public function catch(array $signals, Closure $handler): void {
				throw new RuntimeException();
			}

			public function release(): void {
			}
		};

		$run = console_run(console_application($trap), ['probe']);
		expect($run->status)->toBe(1)
			->and($run->errors)->toBe("ERROR: RuntimeException\n");
	});

	it('passes signals on while the script runs, and puts the old handlers back', function (): void {
		if (!defined('SIGTERM')) {
			$this->markTestSkipped('ext-pcntl is needed to name the signals.');
		}

		$trap = new ScriptRecordingTrap();
		expect(console_run(console_application($trap), ['silent', '3'])->status)->toBe(3)
			->and($trap->calls)->toBe(['catch 15,2,1', 'release']);

		// a signal that comes before the script starts stops it there
		$early = new ScriptRecordingTrap(15);
		expect(console_run(console_application($early), ['silent', '3'])->status)->toBe(143)
			->and($early->calls)->toBe(['catch 15,2,1', 'release']);

		// built-in commands need no trap
		$idle = new ScriptRecordingTrap();
		console_run(console_application($idle), ['list']);
		expect($idle->calls)->toBe([]);
	});
});

describe('bin/cacti itself', function () use ($overview): void {
	it('shows its overview without a command', function (array $words) use ($overview): void {
		$run = console_answer($words);

		expect($run->status)->toBe(0)
			->and($run->output)->toBe($overview)
			->and($run->errors)->toBe('');
	})->with([[[]], [['']], [['-h']], [['--help', '--bogus']], [['--bogus', '--format=md', '-h']], [['--']], [['-nV']], [['list', '']], [['-n']], [['--no-interaction', '--ansi', '--no-ansi', '-vvv', '--verbose']], [['-v', 'list', '-n']]]);

	it('shows its version', function (array $words): void {
		$run = console_answer($words);

		expect($run->status)->toBe(0)
			->and($run->output)->toBe("Cacti 1.3.0\n");
	})->with([[['-V']], [['--version']], [['-Vn']], [['list', '--version']], [['help', '-V']], [['-Vh']], [['--bogus', '-V']], [['--version=1']], [['-V', 'nope']], [['--version', 'device']]]);

	it('writes nothing when it is told to be quiet or silent', function (array $words, int $status): void {
		$run = console_answer($words);

		expect($run->status)->toBe($status)
			->and($run->output)->toBe('')
			->and($run->errors)->toBe('');
	})->with([
		[['-q'], 0], [['--quiet', 'list'], 0], [['list', '-q'], 0], [['--silent', 'list'], 0], [['list', '--silent'], 0], [['-qV'], 0], [['-Vq', '-q'], 0],
		[['--silent', 'nope'], 1], [['list', '--bogus', '--silent'], 1],
	]);

	it('lists the commands of a namespace, named in full or by a unique abbreviation', function (string $namespace, array $names): void {
		$run = console_answer(['list', $namespace, '--raw']);

		expect($run->status)->toBe(0)
			->and(array_map(static fn (string $line): string => strstr($line, ' ', true), explode("\n", trim($run->output))))->toBe($names);
	})->with([
		'exact'       => ['device', ['device:add', 'device:show']],
		'abbreviated' => ['dat', ['database:audit']],
		'outer'       => ['poller', ['poller:data-sources:reapply']],
		'inner'       => ['poller:data-sources', ['poller:data-sources:reapply']],
		'inner short' => ['p:d', ['poller:data-sources:reapply']],
	]);

	it('lists one command to a line for --raw', function (): void {
		expect(console_answer(['list', 'device', '--raw', '--short'])->output)->toBe(
			"device:add    Runs the legacy cli/silent.php command.\ndevice:show   Runs the legacy cli/probe.php command.\n"
		);
	});

	it('refuses a command line it cannot use, with the usage', function (array $words, string $error, string $usage): void {
		$run = console_answer($words);

		expect($run->status)->toBe(1)
			->and($run->output)->toBe('')
			->and($run->errors)->toBe('ERROR: ' . $error . "\n" . $usage);
	})->with(function (): array {
		$list = "usage: cacti list [--help] [--version] [--quiet] [--silent] [--raw] [--format=FORMAT] [NAMESPACE]\nTry 'cacti help list' for more information.\n";
		$help = "usage: cacti help [--help] [--version] [--quiet] [--silent] [--format=FORMAT] [COMMAND]\nTry 'cacti help help' for more information.\n";

		return [
			'no such namespace'   => [['list', 'zz'], "no commands in the namespace 'zz'", $list],
			'namespace case'      => [['list', 'DEVICE'], "no commands in the namespace 'DEVICE'", $list],
			'ambiguous namespace' => [['list', 'dev'], "the namespace 'dev' could be any of: device-template, device", $list],
			'two namespaces'      => [['list', 'a', 'b'], "unexpected argument 'b'", $list],
			'unknown option'      => [['list', '--bogus'], "unrecognized option '--bogus'", $list],
			'raw with a value'    => [['list', '--raw=1'], "option '--raw' doesn't allow an argument", $list],
			'list format'         => [['list', '--format=xml'], "invalid argument 'xml' for '--format'; use txt or json", $list],
			'help format'         => [['help', '--format=md'], "invalid argument 'md' for '--format'; use txt or json", $help],
			'no command'          => [['--bogus'], "unrecognized option '--bogus'", "Try 'cacti --help' for more information.\n"],
		];
	});

	it('describes a script by pointing at the script\'s own help', function (array $words): void {
		expect(console_answer($words)->output)->toBe(implode("\n", [
			'usage: cacti device:show [ARGUMENTS]',
			'',
			'Runs the legacy cli/probe.php command.',
			'This compatibility command forwards arguments, input, output, and the exit status to cli/probe.php.',
			'It also runs as probe.',
			'Its options are those of the script: run it with --help to see them.',
		]) . "\n");
	})->with([[['help', 'device:show']], [['help', 'PROBE', '--raw']], [['-v', 'help', 'd:s']]]);

	it('describes help and list', function (array $words, string $output): void {
		$run = console_answer($words);

		expect($run->status)->toBe(0)
			->and($run->output)->toStartWith($output);
	})->with([
		[['help'], 'usage: cacti help '], [['help', '-h'], 'usage: cacti help '], [['help', 'help'], 'usage: cacti help '],
		[['help', 'list'], 'usage: cacti list '], [['list', '--help'], 'usage: cacti list '], [['list', '--bogus', '-hx'], 'usage: cacti list '], [['help', 'list', 'extra'], 'usage: cacti list '], [['help', 'list', '--bogus'], 'usage: cacti list '], [['help', '--bogus', 'nope'], 'usage: cacti help '],
	]);

	it('takes its name for usage from the program path, or from the application', function (): void {
		$stderr = console_file();
		$status = console_application()->run(['/usr/share/cacti/bin/cacti-cli', 'nope'], console_file(), console_file(), $stderr);
		$stdout = console_file();
		console_application()->run([], console_file(), $stdout, console_file());

		expect($status)->toBe(1)
			->and(console_read($stderr))->toEndWith("Try 'cacti-cli --help' for more information.\n")
			->and(console_read($stdout))->toContain('usage: Cacti [OPTIONS]');
	});
});

describe('JSON output', function (): void {
	$show = [
		'name'        => 'device:show',
		'description' => 'Runs the legacy cli/probe.php command.',
		'help'        => 'This compatibility command forwards arguments, input, output, and the exit status to cli/probe.php. It also runs as probe. Its options are those of the script: run it with --help to see them.',
		'hidden'      => false,
	];
	$list = ['name' => 'list', 'description' => 'List the commands.', 'help' => 'List the commands.', 'hidden' => false];

	it('describes one command', function (string $name, array $record): void {
		expect(json_decode(console_answer(['help', $name, '--format=json'])->output, true))->toBe($record);
	})->with([['probe', $show], ['list', $list]]);

	it('lists every command and namespace', function () use ($show, $list): void {
		$data = json_decode(console_answer(['list', '--format=json'])->output, true);

		expect(array_keys($data))->toBe(['application', 'commands', 'namespaces'])
			->and($data['application'])->toBe(['name' => 'Cacti', 'version' => '1.3.0'])
			->and(array_column($data['commands'], 'name'))->toBe(['help', 'list', 'database:audit', 'device-template:add', 'device:add', 'device:show', 'group:add', 'group:permissions:add', 'poller:data-sources:reapply'])
			->and($data['commands'])->toBeList()->toContain($show, $list)
			->and($data['namespaces'])->toBe([
				['id' => '_global', 'commands' => ['help', 'list']],
				['id' => 'database', 'commands' => ['database:audit']],
				['id' => 'device-template', 'commands' => ['device-template:add']],
				['id' => 'device', 'commands' => ['device:add', 'device:show']],
				['id' => 'group', 'commands' => ['group:add', 'group:permissions:add']],
				['id' => 'poller', 'commands' => ['poller:data-sources:reapply']],
			]);
	});

	it('names the namespace it was asked for', function (): void {
		$data = json_decode(console_answer(['list', 'device', '--format', 'json'])->output, true);

		expect(array_keys($data))->toBe(['application', 'commands', 'namespace'])
			->and($data['namespace'])->toBe('device')
			->and(array_column($data['commands'], 'name'))->toBe(['device:add', 'device:show']);
	});
});

describe('help text', function (): void {
	$spec = new CommandSpec('copy', 'Copy.', parameters: [
		new Positional('from', 'Where from.', required: false),
		new Flag('force', 'Overwrite.', ['f']),
		new Flag('unused'),
		new Setting('mode', 'How.', 'MODE', 'fast'),
	]);

	it('describes the parameters of a command, without the options that do nothing', function () use ($spec): void {
		expect(Help::command('cacti', $spec))->toBe([
			'usage: cacti copy [--force] [--mode=MODE] [FROM]',
			'',
			'Copy.',
			'',
			'Optional:',
			'    -f, --force  Overwrite.',
			'    --mode=MODE  How. (default: fast)',
			'    FROM         Where from.',
		])
			->and(Help::usage('cacti', new CommandSpec('x', 'X.')))->toBe('usage: cacti x');
	});

	it('aligns label rows', function (): void {
		expect(Help::rows(['a' => 'first', 'longer' => 'second']))->toBe(['    a       first', '    longer  second'])
			->and(Help::rows(['a' => ''], '', '   '))->toBe(['a'])
			->and(Help::rows(['' => 'only']))->toBe(['      only'])
			->and(Help::rows([]))->toBe([]);
	});
});

test('nothing in Cacti or its tests uses the Symfony console component', function (): void {
	$root  = dirname(__DIR__, 3);
	$found = [];
	// Third-party code and the separately installed plugin harness are not Cacti's.
	$skip  = ['.git', 'cache', 'include/vendor', 'node_modules', 'plugins', 'tests/tools/plugin-harness', 'vendor'];
	$tree  = new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
		static fn (SplFileInfo $file) : bool => !in_array(substr($file->getPathname(), strlen($root) + 1), $skip, true),
	);

	foreach (new RecursiveIteratorIterator($tree) as $file) {
		if ($file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'Symfony\\' . 'Component\\Console')) {
			$found[] = substr($file->getPathname(), strlen($root) + 1);
		}
	}

	$composer = json_decode((string) file_get_contents($root . '/composer.json'), true);

	expect($found)->toBe([])
		->and($composer['require'])->not->toHaveKey('symfony/console');
});
