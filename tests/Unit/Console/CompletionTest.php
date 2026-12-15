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
use Cacti\Console\Command\Command;
use Cacti\Console\Completion;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\Console;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Positional;
use Cacti\Console\Testing\ConsoleTester;

mutates(Application::class);

function makeParityApp(): Application {
	$app = new Application('Cacti', '1.3.0');
	$app->add(new class() implements Command {
		public function spec(): CommandSpec {
			return new CommandSpec('device:show', 'Show a device.', aliases: ['show_device'], parameters: [
				new Flag('json', 'Output JSON.', ['j']),
				new Positional('name', 'Device name.'),
			]);
		}

		public function handle(Invocation $in, Console $out): int {
			if ($out->ask('Continue?', 'yes') === 'yes') {
				$out->result((string) $in->positional('name'));
			}

			return 0;
		}
	});

	return $app;
}

describe('shell completion', function (): void {
	it('generates bash, zsh and fish completion scripts', function (string $shell, string $needle, string $optNeedle): void {
		$run = (new ConsoleTester(makeParityApp()))->run(['completion', $shell]);

		expect($run->status)->toBe(0)
			->and($run->output)->toContain($needle)
			->and($run->output)->toContain('device:show')
			->and($run->output)->toContain('show_device')
			->and($run->output)->toContain($optNeedle);
	})->with([
		'bash' => ['bash', 'complete -F _cacti_', '--json'],
		'zsh'  => ['zsh', '#compdef ', '--json'],
		'fish' => ['fish', 'complete -c ', "-l 'json'"],
	]);

	it('rejects an unsupported shell', function (): void {
		$run = (new ConsoleTester(makeParityApp()))->run(['completion', 'tcsh']);

		expect($run->status)->toBe(1)
			->and($run->errors)->toContain('unsupported shell');
	});

	it('resolves the shell from SHELL when omitted', function (): void {
		expect(Completion::resolveShell(null, '/bin/zsh'))->toBe('zsh')
			->and(Completion::resolveShell('Fish', '/bin/bash'))->toBe('fish');
	});
});

describe('JSON formatting and Symfony flag aliases', function (): void {
	it('lists commands as JSON with --format=json', function (): void {
		$run  = (new ConsoleTester(makeParityApp()))->run(['list', '--format=json']);
		$data = json_decode($run->output, true, 512, JSON_THROW_ON_ERROR);

		expect($run->status)->toBe(0)
			->and($data['application'])->toBe(['name' => 'Cacti', 'version' => '1.3.0'])
			->and(array_column($data['commands'], 'name'))->toContain('completion', 'device:show', 'help', 'list');
	});

	it('shows command help as JSON with --format=json', function (): void {
		$run  = (new ConsoleTester(makeParityApp()))->run(['help', '--format=json', 'device:show']);
		$data = json_decode($run->output, true, 512, JSON_THROW_ON_ERROR);

		expect($run->status)->toBe(0)
			->and($data['name'])->toBe('device:show')
			->and($data['aliases'])->toBe(['show_device'])
			->and(array_column($data['parameters'], 'name'))->toBe(['json', 'name']);
	});

	it('shows application overview as JSON with help --format=json', function (): void {
		$run  = (new ConsoleTester(makeParityApp()))->run(['help', '--format=json']);
		$data = json_decode($run->output, true, 512, JSON_THROW_ON_ERROR);

		expect($run->status)->toBe(0)
			->and($data['application']['name'])->toBe('Cacti')
			->and(array_column($data['options'], 'name'))->toContain('ansi', 'no-ansi', 'non-interactive');
	});

	it('rejects an invalid --format value', function (): void {
		$run = (new ConsoleTester(makeParityApp()))->run(['list', '--format=xml']);

		expect($run->status)->toBe(1)
			->and($run->errors)->toContain('invalid argument');
	});

	it('supports -n as a short flag for --non-interactive and --no-ansi / --ansi', function (): void {
		$app = makeParityApp();
		$run = (new ConsoleTester($app))->run(['-n', '--no-ansi', 'device:show', 'r1']);

		expect($run->status)->toBe(0)
			->and(trim($run->output))->toBe('r1');
	});
});

it('reports when shell detection has no environment value', function (): void {
	expect(fn () => Completion::resolveShell(null, ''))->toThrow(\Cacti\Console\Exception\UsageError::class, 'could not detect the shell');
});

it('omits option cases for commands without options', function (string $shell): void {
	$script = Completion::render($shell, 'cacti', ['bare', 'list'], [], ['bare' => [], 'list' => ['--raw']]);

	expect($script)->toContain("'bare'")->toContain("'list')")->toContain('--raw')->not->toContain("'bare')");
})->with(['bash', 'zsh']);
