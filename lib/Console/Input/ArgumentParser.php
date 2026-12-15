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

/**
 * Reads a command line the way GNU getopt_long() does.
 *
 * - "--name" or "--name=value"; a value-taking option without "=" takes the
 *   next word, whatever it looks like.
 * - "-abc" sets the flags a, b and c.
 * - Options and positional words may be mixed; "--" ends the options and
 *   a lone "-" is a positional word.
 *
 * Long options must be written in full; abbreviations are not expanded.
 */
final class ArgumentParser {
	/** @var array<string, string> */
	private array $values = [];

	/** @var array<string, true> */
	private array $flags = [];

	/** @var list<string> */
	private array $words;

	private int $next;

	private function __construct(private readonly CommandSpec $spec) {
	}

	/**
	 * Read $words, the command line after the command name, for $spec.
	 *
	 * @param list<string> $words
	 * @param bool         $lenient stop at the first word that does not fit, and keep what came before it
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
				} elseif (str_starts_with($word, '--')) {
					$parser->long(substr($word, 2));
				} elseif (strlen($word) > 1 && $word[0] === '-') {
					$parser->group(self::characters(substr($word, 1)));
				} else {
					$positional[] = $word;
				}
			}
		} catch (UsageError $error) {
			if (!$lenient) {
				throw $error;
			}
		}

		foreach ($spec->positionals() as $parameter) {
			if ($positional !== []) {
				$parser->values[$parameter->name] = array_shift($positional);
			}
		}

		if ($positional !== [] && !$lenient) {
			throw $parser->error(sprintf('unexpected argument \'%s\'', $positional[0]));
		}

		return new Invocation($spec, $parser->values, $parser->flags);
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
		$option         = $this->spec->option($form) ?? throw $this->error(sprintf('unrecognized option \'%s\'', $form));

		if (!$option->takesValue()) {
			if ($value !== null) {
				throw $this->error(sprintf('option \'%s\' doesn\'t allow an argument', $form));
			}

			$this->flags[$option->name()] = true;

			return;
		}

		$this->values[$option->name()] = $value ?? $this->take() ?? throw $this->error(sprintf('option \'%s\' requires an argument', $form));
	}

	/**
	 * "-abc".
	 *
	 * @param list<string> $characters
	 */
	private function group(array $characters): void {
		foreach ($characters as $character) {
			$option = $this->spec->option('-' . $character) ?? throw $this->error(sprintf('invalid option -- \'%s\'', $character));

			$this->flags[$option->name()] = true;
		}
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
