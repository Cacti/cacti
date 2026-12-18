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
use Cacti\Console\Spec\Setting;

mutates(ArgumentParser::class, Invocation::class);

function console_script_parser_spec(): CommandSpec {
	return new CommandSpec('demo', 'Demo.', parameters: [
		new Flag('all', short: ['a']),
		new Flag('brief', short: ['b']),
		new Flag('verbose', short: ['v']),
		new Setting('cee'),
		new Setting('poller', placeholder: 'ID', default: '1'),
		new Positional('name', required: false),
		new Positional('other', required: false),
		new Positional('third', required: false),
	]);
}

/**
 * @param list<string> $words
 */
function console_script_parse(array $words, ?CommandSpec $spec = null): Invocation {
	return ArgumentParser::parse($spec ?? console_script_parser_spec(), $words);
}

/**
 * @param list<string> $words
 */
function console_script_parse_error(array $words, ?CommandSpec $spec = null): UsageError {
	try {
		console_script_parse($words, $spec);
	} catch (UsageError $error) {
		return $error;
	}

	throw new RuntimeException('The words were accepted.');
}

describe('reading a command line', function (): void {
	it('gives defaults when nothing is given', function (): void {
		$in = console_script_parse([]);

		expect($in->flag('all'))->toBeFalse()
			->and($in->setting('cee'))->toBeNull()
			->and($in->setting('poller'))->toBe('1')
			->and($in->positional('name'))->toBeNull()
			->and($in->spec->name)->toBe('demo');
	});

	it('reads long flags, however often they are given', function (): void {
		$in = console_script_parse(['--all', '--verbose', '--verbose']);

		expect($in->flag('all'))->toBeTrue()
			->and($in->flag('brief'))->toBeFalse()
			->and($in->flag('verbose'))->toBeTrue();
	});

	it('reads a long setting with = or from the next word, whatever it looks like', function (): void {
		expect(console_script_parse(['--cee=x=y'])->setting('cee'))->toBe('x=y')
			->and(console_script_parse(['--cee='])->setting('cee'))->toBe('')
			->and(console_script_parse(['--cee', '--all'])->setting('cee'))->toBe('--all')
			->and(console_script_parse(['--cee', '-'])->setting('cee'))->toBe('-')
			->and(console_script_parse(['--poller=2', '--poller', '3'])->setting('poller'))->toBe('3');
	});

	it('reads a group of short flags, repeats such as -vvv included', function (): void {
		$in = console_script_parse(['-ab', '-vvv']);

		expect($in->flag('all'))->toBeTrue()
			->and($in->flag('brief'))->toBeTrue()
			->and($in->flag('verbose'))->toBeTrue();
	});

	it('leaves the word after an empty attached value alone', function (): void {
		expect(console_script_parse(['--cee=', 'x'])->positional('name'))->toBe('x');
	});

	it('hands positional words to positional parameters in order, mixed with options', function (): void {
		$in = console_script_parse(['first', '--all', 'second', '-']);

		expect($in->positional('name'))->toBe('first')
			->and($in->positional('other'))->toBe('second')
			->and($in->positional('third'))->toBe('-')
			->and($in->flag('all'))->toBeTrue();
	});

	it('takes every word after -- as positional, -- included after the first', function (): void {
		$in = console_script_parse(['--', '-a', '--bee', '--']);

		expect($in->positional('name'))->toBe('-a')
			->and($in->positional('other'))->toBe('--bee')
			->and($in->positional('third'))->toBe('--')
			->and($in->flag('all'))->toBeFalse();
	});

	it('takes a negative number and -h as positional after --, and as an option value anywhere', function (): void {
		$in = console_script_parse(['--cee', '-1', '--', '-1', '-h', '--help']);

		expect($in->setting('cee'))->toBe('-1')
			->and($in->positional('name'))->toBe('-1')
			->and($in->positional('other'))->toBe('-h')
			->and($in->positional('third'))->toBe('--help');
	});

	it('takes an empty word as positional', function (): void {
		expect(console_script_parse([''])->positional('name'))->toBe('');
	});

	it('keeps what came before a mistake when it is lenient', function (array $words, ?string $name): void {
		$in = ArgumentParser::parse(console_script_parser_spec(), $words, true);

		expect($in->positional('name'))->toBe($name)
			->and($in->flag('all'))->toBeTrue()
			->and($in->flag('brief'))->toBeFalse();
	})->with([[['-a', 'x', '--bogus', '-b'], 'x'], [['-az', 'x', '-b'], null], [['-a', '1', '2', '3', '4'], '1']]);
});

describe('refusing a command line', function (): void {
	it('names what is wrong the way getopt does', function (array $words, string $message): void {
		$error = console_script_parse_error($words);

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
		'number without --'        => [['-1'], "invalid option -- '1'"],
		'unknown short in group'   => [['-az'], "invalid option -- 'z'"],
		'whole character'          => [['-é'], "invalid option -- 'é'"],
	]);

	it('reports a byte that is not UTF-8 on its own', function (): void {
		expect(console_script_parse_error(["-a\xff"])->getMessage())->toBe("invalid option -- '\xff'");
	});

	it('refuses positional words a command does not take', function (): void {
		$spec = new CommandSpec('noop', 'Nothing.');

		expect(console_script_parse_error(['x', 'y'], $spec)->getMessage())->toBe("unexpected argument 'x'");
	});
});

describe('reading the result', function (): void {
	it('refuses to read a parameter as another kind, or one the command lacks', function (\Closure $read, string $message): void {
		expect(fn () => $read(console_script_parse([])))->toThrow(SpecError::class, $message);
	})->with([
		'flag as setting'          => [fn (Invocation $in) => $in->setting('all'), 'The parameter "all" of demo is not a Setting.'],
		'setting as flag'          => [fn (Invocation $in) => $in->flag('cee'), 'The parameter "cee" of demo is not a Flag.'],
		'flag as positional'       => [fn (Invocation $in) => $in->positional('all'), 'The parameter "all" of demo is not a Positional.'],
		'unknown'                  => [fn (Invocation $in) => $in->flag('nothing'), 'The command demo has no parameter "nothing".'],
	]);

	it('checks the kind even when a value was given', function (): void {
		$in = console_script_parse(['--cee', 'x', 'word']);

		expect(fn () => $in->positional('cee'))->toThrow(SpecError::class)
			->and(fn () => $in->setting('name'))->toThrow(SpecError::class);
	});
});
