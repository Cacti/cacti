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
use Cacti\Console\Exception\UsageError;
use Cacti\Console\Input\ArgumentParser;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Positional;
use Cacti\Console\Spec\PositionalList;
use Cacti\Console\Spec\RepeatableSetting;
use Cacti\Console\Spec\Setting;

mutates(ArgumentParser::class, Invocation::class);

function console_parser_spec(): CommandSpec {
	return new CommandSpec('demo', 'Demo.', parameters: [
		new Flag('all', short: ['a']),
		new Flag('brief', short: ['b']),
		new Flag('verbose', short: ['v']),
		new Setting('cee', short: ['c']),
		new Setting('poller', placeholder: 'ID', default: '1', short: ['p']),
		new RepeatableSetting('tag', short: ['t']),
		new Positional('name', required: false, default: 'everyone'),
		new PositionalList('rest'),
	]);
}

/**
 * @param list<string> $words
 */
function console_parse(array $words, ?CommandSpec $spec = null): Invocation {
	return ArgumentParser::parse($spec ?? console_parser_spec(), $words);
}

/**
 * @param list<string> $words
 */
function console_parse_error(array $words, ?CommandSpec $spec = null): UsageError {
	try {
		console_parse($words, $spec);
	} catch (UsageError $error) {
		return $error;
	}

	throw new RuntimeException('The words were accepted.');
}

describe('reading a command line', function (): void {
	it('keeps option-like words out of restricted filters unless attached with equals', function (): void {
		$spec = new CommandSpec('remove', 'Remove.', parameters: [
			new RepeatableSetting('filter', allowSeparateDashValue: false),
			new Flag('preserve'),
		]);

		foreach (['--preserve', '--', '-h', '--typo'] as $option) {
			expect(console_parse_error(['--filter', $option], $spec)->getMessage())->toBe("option '--filter' requires an argument");
		}

		expect(console_parse(['--filter', 'edge', '--filter=--preserve'], $spec)->settings('filter'))->toBe(['edge', '--preserve'])
			->and(console_parse(['--tag', '--all'])->settings('tag'))->toBe(['--all'])
			->and(console_parse(['--cee', '--all'])->setting('cee'))->toBe('--all');
	});

	it('gives defaults when nothing is given', function (): void {
		$in = console_parse([]);

		expect($in->flag('all'))->toBeFalse()
			->and($in->count('verbose'))->toBe(0)
			->and($in->setting('cee'))->toBeNull()
			->and($in->setting('poller'))->toBe('1')
			->and($in->settings('tag'))->toBe([])
			->and($in->positional('name'))->toBe('everyone')
			->and($in->positionals('rest'))->toBe([])
			->and($in->given('poller'))->toBeFalse()
			->and($in->given('name'))->toBeFalse()
			->and($in->help)->toBeFalse()
			->and($in->spec->name)->toBe('demo');
	});

	it('reads long flags and counts repeated ones', function (): void {
		$in = console_parse(['--all', '--verbose', '--verbose']);

		expect($in->flag('all'))->toBeTrue()
			->and($in->flag('brief'))->toBeFalse()
			->and($in->count('verbose'))->toBe(2)
			->and($in->given('all'))->toBeTrue();
	});

	it('reads a long setting with = or from the next word, whatever it looks like', function (): void {
		expect(console_parse(['--cee=x=y'])->setting('cee'))->toBe('x=y')
			->and(console_parse(['--cee='])->setting('cee'))->toBe('')
			->and(console_parse(['--cee', '--all'])->setting('cee'))->toBe('--all')
			->and(console_parse(['--cee', '-'])->setting('cee'))->toBe('-')
			->and(console_parse(['--poller=2', '--poller', '3'])->setting('poller'))->toBe('3');
	});

	it('collects every value of a repeatable setting in order', function (): void {
		expect(console_parse(['-t', 'a', '-tb', '--tag=c', '--tag', 'd', '-t=e'])->settings('tag'))->toBe(['a', 'b', 'c', 'd', 'e']);
	});

	it('reads a group of short flags and counts repeats such as -vvv', function (): void {
		$in = console_parse(['-ab', '-vvv']);

		expect($in->flag('all'))->toBeTrue()
			->and($in->flag('brief'))->toBeTrue()
			->and($in->count('verbose'))->toBe(3);
	});

	it('gives a short setting the rest of its group, an = form, or the next word', function (array $words, string $value): void {
		$in = console_parse($words);

		expect($in->setting('cee'))->toBe($value)
			->and($in->flag('all'))->toBe(in_array('-ac', $words, true) || in_array('-acx', $words, true) || in_array('-ac=', $words, true));
	})->with([
		'attached'       => [['-cx'], 'x'],
		'after flags'    => [['-acx'], 'x'],
		'equals'         => [['-c=5'], '5'],
		'double equals'  => [['-c==5'], '=5'],
		'next word'      => [['-ac', 'x'], 'x'],
		'dash word'      => [['-c', '-b'], '-b'],
		'empty equals'   => [['-c=', 'x'], ''],
		'empty in group' => [['-ac=', 'x'], ''],
	]);

	it('leaves the word after an empty attached value alone', function (): void {
		expect(console_parse(['-c=', 'x'])->positional('name'))->toBe('x')
			->and(console_parse(['--cee=', 'x'])->positional('name'))->toBe('x');
	});

	it('gives a value attached to a flag to the setting the flag names, and refuses it otherwise', function (): void {
		$spec  = new CommandSpec('demo', 'Demo.', parameters: [new Flag('force'), new Setting('snmp-version'), new Flag('version', short: ['V'], valueFor: 'snmp-version')]);
		$value = ArgumentParser::parse($spec, ['--version=3']);
		$bare  = ArgumentParser::parse($spec, ['--version', '-V']);

		expect($value->setting('snmp-version'))->toBe('3')
			->and($value->flag('version'))->toBeFalse()
			->and(ArgumentParser::parse($spec, ['--version='])->setting('snmp-version'))->toBe('')
			->and($bare->count('version'))->toBe(2)
			->and($bare->given('snmp-version'))->toBeFalse()
			->and(fn () => ArgumentParser::parse($spec, ['--force=3']))->toThrow(UsageError::class, "option '--force' doesn't allow an argument");
	});

	it('does not read flags after a short setting in the same group', function (): void {
		$in = console_parse(['-cab']);

		expect($in->setting('cee'))->toBe('ab')
			->and($in->flag('all'))->toBeFalse();
	});

	it('hands positional words to positional parameters in order, mixed with options', function (): void {
		$in = console_parse(['first', '--all', 'second', '-', 'third']);

		expect($in->positional('name'))->toBe('first')
			->and($in->positionals('rest'))->toBe(['second', '-', 'third'])
			->and($in->flag('all'))->toBeTrue()
			->and($in->given('name'))->toBeTrue();
	});

	it('takes every word after -- as positional, -- included after the first', function (): void {
		$in = console_parse(['--', '-a', '--bee', '--', 'x']);

		expect($in->positional('name'))->toBe('-a')
			->and($in->positionals('rest'))->toBe(['--bee', '--', 'x'])
			->and($in->flag('all'))->toBeFalse();
	});

	it('takes an empty word as positional', function (): void {
		expect(console_parse([''])->positional('name'))->toBe('');
	});

	it('stops at -h or --help, even in a group, ahead of later mistakes', function (array $words): void {
		$in = console_parse($words);

		expect($in->help)->toBeTrue()
			->and($in->flag('all'))->toBeFalse()
			->and($in->given('all'))->toBeFalse();
	})->with([[['--help', '--bogus']], [['-h', '-z']], [['--all', '-ah', '--nope']], [['--all', '--help']]]);
});

describe('refusing a command line', function (): void {
	it('names what is wrong the way getopt does', function (array $words, string $message): void {
		$error = console_parse_error($words);

		expect($error->getMessage())->toBe($message)
			->and($error->spec?->name)->toBe('demo');
	})->with([
		'unknown long'             => [['--bogus'], "unrecognized option '--bogus'"],
		'unknown long with value'  => [['--bogus=secret'], "unrecognized option '--bogus'"],
		'abbreviated long'         => [['--al'], "unrecognized option '--al'"],
		'empty long'               => [['--=x'], "unrecognized option '--'"],
		'triple dash'              => [['---all'], "unrecognized option '---all'"],
		'flag with value'          => [['--all=1'], "option '--all' doesn't allow an argument"],
		'flag with empty value'    => [['--all='], "option '--all' doesn't allow an argument"],
		'long without value'       => [['--cee'], "option '--cee' requires an argument"],
		'unknown short'            => [['-z'], "invalid option -- 'z'"],
		'unknown short in group'   => [['-az'], "invalid option -- 'z'"],
		'whole character'          => [['-é'], "invalid option -- 'é'"],
		'short without value'      => [['-ac'], "option requires an argument -- 'c'"],
	]);

	it('reports a byte that is not UTF-8 on its own', function (): void {
		expect(console_parse_error(["-a\xff"])->getMessage())->toBe("invalid option -- '\xff'");
	});

	it('requires the required positional parameters', function (): void {
		$spec = new CommandSpec('copy', 'Copy.', parameters: [new Positional('from'), new PositionalList('to', required: true)]);

		expect(console_parse_error([], $spec)->getMessage())->toBe('missing argument FROM')
			->and(console_parse_error(['a'], $spec)->getMessage())->toBe('missing argument TO')
			->and(console_parse(['a', 'b', 'c'], $spec)->positionals('to'))->toBe(['b', 'c']);
	});

	it('refuses positional words a command does not take', function (): void {
		$spec = new CommandSpec('noop', 'Nothing.');

		expect(console_parse_error(['x', 'y'], $spec)->getMessage())->toBe("unexpected argument 'x'");
	});
});

describe('reading the result', function (): void {
	it('refuses to read a parameter as another kind, or one the command lacks', function (\Closure $read, string $message): void {
		expect(fn () => $read(console_parse([])))->toThrow(SpecError::class, $message);
	})->with([
		'flag as setting'          => [fn (Invocation $in) => $in->setting('all'), 'The parameter "all" of demo is not a Setting.'],
		'setting as flag'          => [fn (Invocation $in) => $in->flag('cee'), 'The parameter "cee" of demo is not a Flag.'],
		'setting as count'         => [fn (Invocation $in) => $in->count('cee'), 'The parameter "cee" of demo is not a Flag.'],
		'repeatable as setting'    => [fn (Invocation $in) => $in->setting('tag'), 'The parameter "tag" of demo is not a Setting.'],
		'setting as repeatable'    => [fn (Invocation $in) => $in->settings('cee'), 'The parameter "cee" of demo is not a RepeatableSetting.'],
		'list as positional'       => [fn (Invocation $in) => $in->positional('rest'), 'The parameter "rest" of demo is not a Positional.'],
		'positional as list'       => [fn (Invocation $in) => $in->positionals('name'), 'The parameter "name" of demo is not a PositionalList.'],
		'unknown given'            => [fn (Invocation $in) => $in->given('nothing'), 'The command demo has no parameter "nothing".'],
	]);

	it('checks the kind even when a value was given', function (): void {
		$in = console_parse(['-t', 'x', 'word', 'more']);

		expect(fn () => $in->setting('tag'))->toThrow(SpecError::class)
			->and(fn () => $in->positionals('name'))->toThrow(SpecError::class)
			->and(fn () => $in->positional('rest'))->toThrow(SpecError::class);
	});
});
