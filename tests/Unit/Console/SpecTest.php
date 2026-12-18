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
use Cacti\Console\Spec\PositionalList;
use Cacti\Console\Spec\RepeatableSetting;
use Cacti\Console\Spec\Setting;

mutates(CommandSpec::class, Flag::class, Names::class, Positional::class, PositionalList::class, RepeatableSetting::class, Setting::class);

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
		$setting = new Setting('poller', 'Poll as this poller.', 'ID', '1', ['p']);

		expect($setting->name())->toBe('poller')
			->and($setting->summary())->toBe('Poll as this poller.')
			->and($setting->placeholder)->toBe('ID')
			->and($setting->default)->toBe('1')
			->and($setting->shortNames())->toBe(['p'])
			->and($setting->takesValue())->toBeTrue()
			->and($setting->defaultValue())->toBe('1');
	});

	it('describes a repeatable setting', function (): void {
		$setting = new RepeatableSetting('id', 'A device id.', 'ID', ['i']);

		expect($setting->name())->toBe('id')
			->and($setting->summary())->toBe('A device id.')
			->and($setting->placeholder)->toBe('ID')
			->and($setting->shortNames())->toBe(['i'])
			->and($setting->takesValue())->toBeTrue()
			->and($setting->defaultValue())->toBeNull();
	});

	it('describes positional parameters', function (): void {
		$one  = new Positional('device', 'The device.', false, 'all');
		$list = new PositionalList('files', 'Files to read.', true);

		expect($one->name())->toBe('device')
			->and($one->summary())->toBe('The device.')
			->and($one->required)->toBeFalse()
			->and($one->default)->toBe('all')
			->and($list->name())->toBe('files')
			->and($list->summary())->toBe('Files to read.')
			->and($list->required)->toBeTrue();
	});

	it('defaults to no summary, no short names, a value called VALUE and required positionals', function (): void {
		$flag       = new Flag('force');
		$setting    = new Setting('poller');
		$repeatable = new RepeatableSetting('id');
		$positional = new Positional('device');
		$list       = new PositionalList('files');

		expect([$flag->summary(), $setting->summary(), $repeatable->summary(), $positional->summary(), $list->summary()])->toBe(['', '', '', '', ''])
			->and([$flag->shortNames(), $setting->shortNames(), $repeatable->shortNames()])->toBe([[], [], []])
			->and([$setting->placeholder, $repeatable->placeholder])->toBe(['VALUE', 'VALUE'])
			->and($setting->default)->toBeNull()
			->and($positional->required)->toBeTrue()
			->and($positional->default)->toBeNull()
			->and($list->required)->toBeFalse();
	});

	it('checks every name it is given', function (\Closure $build, string $message): void {
		expect($build)->toThrow(SpecError::class, $message);
	})->with([
		'flag'               => [fn () => new Flag('-f'), '"-f" is not a valid parameter name.'],
		'flag short'         => [fn () => new Flag('force', short: ['ff']), '"ff" is not a valid one-character option name.'],
		'setting'            => [fn () => new Setting('a b'), '"a b" is not a valid parameter name.'],
		'setting short'      => [fn () => new Setting('poller', short: ['-']), '"-" is not a valid one-character option name.'],
		'repeatable'         => [fn () => new RepeatableSetting(''), '"" is not a valid parameter name.'],
		'repeatable short'   => [fn () => new RepeatableSetting('id', short: ['=']), '"=" is not a valid one-character option name.'],
		'positional'         => [fn () => new Positional('_x'), '"_x" is not a valid parameter name.'],
		'positional list'    => [fn () => new PositionalList('x y'), '"x y" is not a valid parameter name.'],
	]);
});

describe('command specs', function (): void {
	it('keeps the name, summary, usage, parameters and aliases', function (): void {
		$force = new Flag('force', short: ['f']);
		$spec  = new CommandSpec('device:add', 'Add a device.', ['--ip=IP'], [$force], ['add_device']);

		expect($spec->name)->toBe('device:add')
			->and($spec->summary)->toBe('Add a device.')
			->and($spec->usage)->toBe(['--ip=IP'])
			->and($spec->parameters)->toBe([$force])
			->and($spec->aliases)->toBe(['add_device']);
	});

	it('defaults to no usage lines, parameters or aliases', function (): void {
		$spec = new CommandSpec('list', 'List.');

		expect($spec->usage)->toBe([])
			->and($spec->parameters)->toBe([])
			->and($spec->aliases)->toBe([])
			->and($spec->positionals())->toBe([]);
	});

	it('finds an option by each of its forms', function (): void {
		$poller = new Setting('poller', short: ['p', 'P']);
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
		$files  = new PositionalList('files');
		$spec   = new CommandSpec('poll', 'Poll.', parameters: [$device, $force, $files]);

		expect($spec->parameter('device'))->toBe($device)
			->and($spec->parameter('force'))->toBe($force)
			->and($spec->positionals())->toBe([$device, $files])
			->and(fn () => $spec->parameter('nothing'))->toThrow(SpecError::class, 'The command poll has no parameter "nothing".');
	});

	it('refuses a flag that passes its value to anything but a setting of the command', function (array $others): void {
		expect(fn () => new CommandSpec('poll', 'Poll.', parameters: [new Flag('version', valueFor: 'snmp'), ...$others]))
			->toThrow(SpecError::class, 'The command poll passes a value of --version to "snmp", which is not a setting.');
	})->with([
		'missing' => [[]],
		'a flag'  => [[new Flag('snmp')]],
	]);

	it('checks the command name and its aliases', function (): void {
		expect(fn () => new CommandSpec('Bad', 'x'))->toThrow(SpecError::class, '"Bad" is not a valid command name.')
			->and(fn () => new CommandSpec('good', 'x', aliases: ['good', 'Bad']))->toThrow(SpecError::class, '"Bad" is not a valid command name.');
	});

	it('refuses a parameter name used twice or the reserved name help', function (array $parameters, string $name): void {
		expect(fn () => new CommandSpec('poll', 'Poll.', parameters: $parameters))
			->toThrow(SpecError::class, sprintf('The command poll cannot name a parameter "%s": the name is taken.', $name));
	})->with([
		'twice'        => [[new Flag('force'), new Positional('force')], 'force'],
		'help flag'    => [[new Flag('help')], 'help'],
		'help setting' => [[new Positional('help')], 'help'],
	]);

	it('refuses an option form used twice or the reserved -h', function (array $parameters, string $form): void {
		expect(fn () => new CommandSpec('poll', 'Poll.', parameters: $parameters))
			->toThrow(SpecError::class, sprintf('The command poll cannot use the option %s: it is taken.', $form));
	})->with([
		'short twice'      => [[new Flag('force', short: ['f']), new Flag('fast', short: ['f'])], '-f'],
		'short in one'     => [[new Flag('force', short: ['f', 'f'])], '-f'],
		'reserved -h'      => [[new Setting('host', short: ['h'])], '-h'],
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

	it('accepts optional positionals after required ones and a list at the end', function (): void {
		$spec = new CommandSpec('copy', 'Copy.', parameters: [new Positional('from'), new Positional('to', required: false), new PositionalList('more')]);

		expect(array_map(static fn (Parameter $parameter): string => $parameter->name(), $spec->positionals()))->toBe(['from', 'to', 'more']);
	});

	it('refuses a required positional after an optional one, and anything after a list', function (array $parameters, string $message): void {
		expect(fn () => new CommandSpec('copy', 'Copy.', parameters: $parameters))->toThrow(SpecError::class, $message);
	})->with([
		'required after optional'      => [[new Positional('a', required: false), new Positional('b')], 'The command copy cannot take "b" after "a".'],
		'required list after optional' => [[new Positional('a', required: false), new PositionalList('b', required: true)], 'The command copy cannot take "b" after "a".'],
		'optional after list'          => [[new PositionalList('a'), new Positional('b', required: false)], 'The command copy cannot take "b" after "a".'],
		'list after list'              => [[new PositionalList('a'), new PositionalList('b')], 'The command copy cannot take "b" after "a".'],
	]);

	it('accepts an optional list after an optional positional and options anywhere', function (): void {
		$spec = new CommandSpec('copy', 'Copy.', parameters: [new Positional('a', required: false), new Flag('x'), new PositionalList('b')]);

		expect(count($spec->parameters))->toBe(3);
	});
});
