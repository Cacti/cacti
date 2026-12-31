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

use Cacti\Console\Exception\SpecError;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Names;
use Cacti\Console\Spec\Parameter;
use Cacti\Console\Spec\Positional;
use Cacti\Console\Spec\Setting;

mutates(CommandSpec::class, Flag::class, Names::class, Positional::class, Setting::class);

describe('parameter names', function (): void {
	it('accepts letters, digits, dashes and underscores after a letter or digit', function (string $name): void {
		expect(Names::parameter($name))->toBe($name);
	})->with(['poller', 'ping_method', 'host-id', 'x', '9', 'A1']);

	it('rejects other parameter names', function (string $name): void {
		expect(fn () => Names::parameter($name))->toThrow(SpecError::class, sprintf('"%s" is not a valid parameter name.', $name));
	})->with(['', '-x', '_x', 'a b', 'a=b', "a\n", 'é']);

	it('accepts one character other than a dash, an equals sign or white space as a short name', function (): void {
		expect(Names::short(['p', 'V', '9', 'é']))->toBe(['p', 'V', '9', 'é']);
	});

	it('rejects longer or reserved short names', function (string $name): void {
		expect(fn () => Names::short(['a', $name]))->toThrow(SpecError::class, sprintf('"%s" is not a valid one-character option name.', $name));
	})->with(['', 'ab', '-', '=', ' ', "\t", "\n"]);

	it('accepts lower-case command names joined by colons', function (string $name): void {
		expect(Names::command($name))->toBe($name);
	})->with(['list', 'device:add', 'poller:data-sources:reapply-names', 'a_b:c9']);

	it('rejects other command names', function (string $name): void {
		expect(fn () => Names::command($name))->toThrow(SpecError::class, sprintf('"%s" is not a valid command name.', $name));
	})->with(['', 'Device:add', 'device:', ':add', 'device::add', '-x', 'a b', "list\n"]);
});

describe('parameters', function (): void {
	it('describes a flag', function (): void {
		$flag = new Flag('force', 'Run anyway.', ['f', 'F']);

		expect($flag->name())->toBe('force')
			->and($flag->summary())->toBe('Run anyway.')
			->and($flag->shortNames())->toBe(['f', 'F'])
			->and($flag->takesValue())->toBeFalse()
			->and($flag->defaultValue())->toBeNull();
	});

	it('describes a setting', function (): void {
		$setting = new Setting('poller', 'Poll as this poller.', 'ID', '1');

		expect($setting->name())->toBe('poller')
			->and($setting->summary())->toBe('Poll as this poller.')
			->and($setting->placeholder)->toBe('ID')
			->and($setting->default)->toBe('1')
			->and($setting->shortNames())->toBe([])
			->and($setting->takesValue())->toBeTrue()
			->and($setting->defaultValue())->toBe('1');
	});

	it('describes a positional parameter', function (): void {
		$one = new Positional('device', 'The device.');

		expect($one->name())->toBe('device')
			->and($one->summary())->toBe('The device.');
	});

	it('defaults to no summary, no short names, and a value called VALUE', function (): void {
		$flag       = new Flag('force');
		$setting    = new Setting('poller');
		$positional = new Positional('device');

		expect([$flag->summary(), $setting->summary(), $positional->summary()])->toBe(['', '', ''])
			->and([$flag->shortNames(), $setting->shortNames()])->toBe([[], []])
			->and($setting->placeholder)->toBe('VALUE')
			->and($setting->default)->toBeNull();
	});

	it('checks every name it is given', function (\Closure $build, string $message): void {
		expect($build)->toThrow(SpecError::class, $message);
	})->with([
		'flag'               => [fn () => new Flag('-f'), '"-f" is not a valid parameter name.'],
		'flag short'         => [fn () => new Flag('force', short: ['ff']), '"ff" is not a valid one-character option name.'],
		'setting'            => [fn () => new Setting('a b'), '"a b" is not a valid parameter name.'],
		'positional'         => [fn () => new Positional('_x'), '"_x" is not a valid parameter name.'],
	]);
});

describe('command specs', function (): void {
	it('keeps the name, summary and parameters', function (): void {
		$force = new Flag('force', short: ['f']);
		$spec  = new CommandSpec('device:add', 'Add a device.', parameters: [$force]);

		expect($spec->name)->toBe('device:add')
			->and($spec->summary)->toBe('Add a device.')
			->and($spec->parameters)->toBe([$force])
			->and((new CommandSpec('list', 'List.'))->parameters)->toBe([]);
	});

	it('finds an option by each of its forms', function (): void {
		$poller = new Flag('poller', short: ['p', 'P']);
		$spec   = new CommandSpec('poll', 'Poll.', parameters: [new Positional('device'), $poller]);

		expect($spec->option('--poller'))->toBe($poller)
			->and($spec->option('-p'))->toBe($poller)
			->and($spec->option('-P'))->toBe($poller)
			->and($spec->option('poller'))->toBeNull()
			->and($spec->option('--p'))->toBeNull()
			->and($spec->option('--device'))->toBeNull();
	});

	it('finds any parameter by name and lists the positional ones in order', function (): void {
		$device = new Positional('device');
		$force  = new Flag('force');
		$files  = new Positional('files');
		$spec   = new CommandSpec('poll', 'Poll.', parameters: [$device, $force, $files]);

		expect($spec->parameter('device'))->toBe($device)
			->and($spec->parameter('force'))->toBe($force)
			->and($spec->positionals())->toBe([$device, $files])
			->and(fn () => $spec->parameter('nothing'))->toThrow(SpecError::class, 'The command poll has no parameter "nothing".');
	});

	it('checks the command name', function (): void {
		expect(fn () => new CommandSpec('Bad', 'x'))->toThrow(SpecError::class, '"Bad" is not a valid command name.');
	});

	it('refuses a parameter name used twice', function (array $parameters, string $name): void {
		expect(fn () => new CommandSpec('poll', 'Poll.', parameters: $parameters))
			->toThrow(SpecError::class, sprintf('The command poll cannot name a parameter "%s": the name is taken.', $name));
	})->with([
		'twice'        => [[new Flag('force'), new Positional('force')], 'force'],
	]);

	it('refuses an option form used twice', function (array $parameters, string $form): void {
		expect(fn () => new CommandSpec('poll', 'Poll.', parameters: $parameters))
			->toThrow(SpecError::class, sprintf('The command poll cannot use the option %s: it is taken.', $form));
	})->with([
		'short twice'      => [[new Flag('force', short: ['f']), new Flag('fast', short: ['f'])], '-f'],
		'short in one'     => [[new Flag('force', short: ['f', 'f'])], '-f'],
	]);

	it('refuses parameters of a kind it does not know', function (): void {
		$odd = new class() implements Parameter {
			public function name(): string {
				return 'odd';
			}

			public function summary(): string {
				return '';
			}
		};

		expect(fn () => new CommandSpec('poll', 'Poll.', parameters: [$odd]))
			->toThrow(SpecError::class, 'The command poll has a parameter "odd" of an unknown kind.');
	});

	it('keeps positionals in order, with options anywhere', function (): void {
		$spec = new CommandSpec('copy', 'Copy.', parameters: [new Positional('from'), new Positional('to'), new Flag('x'), new Positional('more')]);

		expect(array_map(static fn (Parameter $parameter): string => $parameter->name(), $spec->positionals()))->toBe(['from', 'to', 'more']);
	});
});
