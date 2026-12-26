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

namespace Cacti\Console\Input;

use Cacti\Console\Exception\UsageError;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Option;
use Cacti\Console\Spec\PositionalList;
use Cacti\Console\Spec\RepeatableSetting;
use Cacti\Console\Text;

/**
 * Reads a command line the way GNU getopt_long() does.
 *
 * - "--name" or "--name=value"; a value-taking option without "=" takes the
 *   next word, whatever it looks like.
 * - "-abc" sets the flags a, b and c; a value-taking option inside such a
 *   group takes the rest of the word ("-p2") or else the next word ("-p 2").
 *   Cacti's scripts have always been called as "-p=2", so one "=" directly
 *   after a one-character option is dropped, and "-p=" is an empty value.
 * - Options and positional words may be mixed; "--" ends the options and
 *   a lone "-" is a positional word.
 * - "-h" or "--help" stops the reading: the command shows its usage instead
 *   of running, even if later words are wrong.
 *
 * Long options must be written in full; abbreviations are not expanded.
 */
final class ArgumentParser {
	/** @var array<string, list<string>> */
	private array $values = [];

	/** @var array<string, int> how many times each flag was given */
	private array $counts = [];

	/** @var list<string> */
	private array $words;

	private int $next;

	private function __construct(private readonly CommandSpec $spec) {
	}

	/**
	 * Read $words, the command line after the command name, for $spec.
	 *
	 * @param list<string> $words
	 * @param bool         $lenient keep the valid prefix when reading a help request
	 *
	 * @throws UsageError when the words do not fit the command
	 */
	public static function parse(CommandSpec $spec, array $words, bool $lenient = false): Invocation {
		$parser        = new self($spec);
		$parser->words = $words;
		$parser->next  = 0;
		$positional    = [];

		try {
			while (($word = $parser->take()) !== null) {
				if ($word === '--') {
					array_push($positional, ...$parser->rest());
				} elseif ($spec->automaticHelp && ($word === '--help' || $word === '-h')) {
					return new Invocation($spec, help: true);
				} elseif (str_starts_with($word, '--')) {
					$parser->long(substr($word, 2));
				} elseif (strlen($word) > 1 && $word[0] === '-') {
					if ($parser->group(self::characters(substr($word, 1)))) {
						return new Invocation($spec, help: true);
					}
				} else {
					$positional[] = $word;
				}
			}
		} catch (UsageError $error) {
			if (!$lenient) {
				throw $error;
			}
		}

		$parser->bind($positional, $lenient);

		return new Invocation($spec, $parser->values, $parser->counts);
	}

	/**
	 * Split an option group into characters, so "-é" is one option, not two bytes.
	 *
	 * @return list<string>
	 */
	private static function characters(string $group): array {
		return mb_check_encoding($group, 'UTF-8') ? mb_str_split($group, 1, 'UTF-8') : str_split($group);
	}

	/**
	 * "--name" or "--name=value".
	 */
	private function long(string $word): void {
		$parts          = explode('=', $word, 2);
		$value          = $parts[1] ?? null;
		$form           = '--' . $parts[0];
		$option         = $this->spec->option($form) ?? throw $this->error(Text::__('unrecognized option \'%s\'', $form));

		if (!$option->takesValue()) {
			$setting = $this->spec->settingBehind($form);

			if ($value === null) {
				$this->count($option);
			} elseif ($setting !== null) {
				$this->record($setting, $value);
			} else {
				throw $this->error(Text::__('option \'%s\' doesn\'t allow an argument', $form));
			}

			return;
		}

		if ($value === null) {
			$value = $this->take();

			if ($value === null || ($option instanceof RepeatableSetting && !$option->allowSeparateDashValue && str_starts_with($value, '-'))) {
				throw $this->error(Text::__('option \'%s\' requires an argument', $form));
			}
		}

		$this->record($option, $value);
	}

	/**
	 * "-abc", "-p2", "-p=2" or "-p" with the value in the next word.
	 *
	 * @param list<string> $characters
	 *
	 * @return bool whether -h was among them
	 */
	private function group(array $characters): bool {
		foreach ($characters as $offset => $character) {
			if ($this->spec->automaticHelp && $character === 'h') {
				return true;
			}

			$option = $this->spec->option('-' . $character) ?? throw $this->error(Text::__('invalid option -- \'%s\'', $character));

			if (!$option->takesValue()) {
				$this->count($option);

				continue;
			}

			$attached = implode('', array_slice($characters, $offset + 1));

			if ($attached === '') {
				$this->record($option, $this->take() ?? throw $this->error(Text::__('option requires an argument -- \'%s\'', $character)));
			} else {
				$this->record($option, str_starts_with($attached, '=') ? substr($attached, 1) : $attached);
			}

			break;
		}

		return false;
	}

	/**
	 * Hand the positional words to the positional parameters in order.
	 *
	 * @param list<string> $words
	 */
	private function bind(array $words, bool $lenient): void {
		foreach ($this->spec->positionals() as $parameter) {
			$taken = $parameter instanceof PositionalList ? array_splice($words, 0) : array_splice($words, 0, 1);

			if ($taken !== []) {
				$this->values[$parameter->name] = $taken;
			} elseif ($parameter->required) {
				throw $this->error(Text::__('missing argument %s', strtoupper($parameter->name)));
			}
		}

		if (!$lenient && $words !== []) {
			throw $this->error(Text::__('unexpected argument \'%s\'', $words[0]));
		}
	}

	private function count(Option $option): void {
		$this->counts[$option->name()] = ($this->counts[$option->name()] ?? 0) + 1;
	}

	private function record(Option $option, string $value): void {
		$this->values[$option->name()][] = $value;
	}

	private function take(): ?string {
		return $this->words[$this->next++] ?? null;
	}

	/**
	 * @return list<string>
	 */
	private function rest(): array {
		$rest       = array_slice($this->words, $this->next);
		$this->next = count($this->words);

		return $rest;
	}

	private function error(string $message): UsageError {
		return new UsageError($message, $this->spec);
	}
}
