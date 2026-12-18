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

namespace Cacti\Console;

use Cacti\Console\Exception\UsageError;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Option;

/**
 * Generates shell completion scripts for bash, zsh and fish.
 */
final class Completion {
	/**
	 * @param list<string>                $commands        all command names and aliases, sorted
	 * @param list<string>                $global_options  top-level option tokens (--help, -h, ...)
	 * @param array<string, list<string>> $command_options command name/alias => option tokens
	 */
	public static function render(string $shell, string $program, array $commands, array $global_options, array $command_options): string {
		return match ($shell) {
			'bash'  => self::bash($program, $commands, $global_options, $command_options),
			'zsh'   => self::zsh($program, $commands, $global_options, $command_options),
			'fish'  => self::fish($program, $commands, $global_options, $command_options),
			default => throw new UsageError(Text::__('unsupported shell \'%s\'; use bash, zsh or fish', $shell)),
		};
	}

	/**
	 * Resolve the shell name from an explicit argument or the SHELL environment variable.
	 */
	public static function resolveShell(?string $shell, ?string $env_shell = null): string {
		if ($shell !== null && $shell !== '') {
			return strtolower($shell);
		}

		$detected = $env_shell ?? (getenv('SHELL') ?: '');

		if ($detected === '') {
			throw new UsageError(Text::__('could not detect the shell; pass bash, zsh or fish'));
		}

		return strtolower(basename($detected));
	}

	/**
	 * Extract long and short option tokens from a CommandSpec.
	 *
	 * @return list<string>
	 */
	public static function optionTokens(CommandSpec $spec): array {
		$tokens = ['--help', '-h'];

		foreach ($spec->parameters as $parameter) {
			if (!$parameter instanceof Option) {
				continue;
			}

			$tokens[] = '--' . $parameter->name();

			foreach ($parameter->shortNames() as $short) {
				$tokens[] = '-' . $short;
			}
		}

		return $tokens;
	}

	/**
	 * @param list<string>                $commands
	 * @param list<string>                $global_options
	 * @param array<string, list<string>> $command_options
	 */
	private static function bash(string $program, array $commands, array $global_options, array $command_options): string {
		$fn       = '_cacti_' . preg_replace('/[^A-Za-z0-9_]/', '_', $program);
		$cmd_list = implode(' ', array_map(self::shQuote(...), $commands));
		$globals  = implode(' ', array_map(self::shQuote(...), $global_options));
		$cases    = [];

		foreach ($command_options as $name => $opts) {
			if ($opts === []) {
				continue;
			}
			$cases[] = sprintf('        %s) COMPREPLY=( $(compgen -W %s -- "$cur") ); return 0 ;;', self::shQuote($name), self::shQuote(implode(' ', $opts)));
		}

		$case_block = $cases === [] ? '' : "    case \"\$cmd\" in\n" . implode("\n", $cases) . "\n    esac\n";

		return implode("\n", [
			"# bash completion for $program",
			"$fn() {",
			'    local cur cmd word i',
			'    COMPREPLY=()',
			'    cur="${COMP_WORDS[COMP_CWORD]}"',
			'    cmd=""',
			'    for ((i = 1; i < COMP_CWORD; i++)); do',
			'        word="${COMP_WORDS[i]}"',
			'        if [[ "$word" != -* ]]; then',
			'            cmd="$word"',
			'            break',
			'        fi',
			'    done',
			'    if [[ -z "$cmd" ]]; then',
			'        if [[ "$cur" == -* ]]; then',
			"            COMPREPLY=( $(compgen -W $globals -- \"\$cur\") )",
			'        else',
			"            COMPREPLY=( $(compgen -W $cmd_list -- \"\$cur\") )",
			'        fi',
			'        return 0',
			'    fi',
			$case_block . '    return 0',
			'}',
			"complete -F $fn " . self::shQuote($program),
		]);
	}

	/**
	 * @param list<string>                $commands
	 * @param list<string>                $global_options
	 * @param array<string, list<string>> $command_options
	 */
	private static function zsh(string $program, array $commands, array $global_options, array $command_options): string {
		$fn       = '_cacti_' . preg_replace('/[^A-Za-z0-9_]/', '_', $program);
		$cmd_list = implode(' ', array_map(self::shQuote(...), $commands));
		$globals  = implode(' ', array_map(self::shQuote(...), $global_options));
		$cases    = [];

		foreach ($command_options as $name => $opts) {
			if ($opts === []) {
				continue;
			}
			$cases[] = sprintf('        %s) compadd -- %s ;;', self::shQuote($name), implode(' ', array_map(self::shQuote(...), $opts)));
		}

		$case_block = $cases === [] ? '' : "    case \"\$cmd\" in\n" . implode("\n", $cases) . "\n    esac\n";

		return implode("\n", [
			"#compdef $program",
			"$fn() {",
			'    local cmd word i',
			'    cmd=""',
			'    for ((i = 2; i < CURRENT; i++)); do',
			'        word="${words[i]}"',
			'        if [[ "$word" != -* ]]; then',
			'            cmd="$word"',
			'            break',
			'        fi',
			'    done',
			'    if [[ -z "$cmd" ]]; then',
			'        if [[ "${words[CURRENT]}" == -* ]]; then',
			"            compadd -- $globals",
			'        else',
			"            compadd -- $cmd_list",
			'        fi',
			'        return 0',
			'    fi',
			$case_block . '    return 0',
			'}',
			"compdef $fn " . self::shQuote($program),
		]);
	}

	/**
	 * @param list<string>                $commands
	 * @param list<string>                $global_options
	 * @param array<string, list<string>> $command_options
	 */
	private static function fish(string $program, array $commands, array $global_options, array $command_options): string {
		$prog  = self::shQuote($program);
		$lines = ["# fish completion for $program", "complete -c $prog -f"];

		foreach ($global_options as $opt) {
			if (str_starts_with($opt, '--')) {
				$lines[] = sprintf('complete -c %s -n "__fish_use_subcommand" -l %s', $prog, self::shQuote(substr($opt, 2)));
			} elseif (str_starts_with($opt, '-') && strlen($opt) === 2) {
				$lines[] = sprintf('complete -c %s -n "__fish_use_subcommand" -s %s', $prog, self::shQuote(substr($opt, 1)));
			}
		}

		foreach ($commands as $cmd) {
			$lines[] = sprintf('complete -c %s -n "__fish_use_subcommand" -a %s', $prog, self::shQuote($cmd));

			foreach ($command_options[$cmd] ?? [] as $opt) {
				$cond = self::shQuote('__fish_seen_subcommand_from ' . $cmd);

				if (str_starts_with($opt, '--')) {
					$lines[] = sprintf('complete -c %s -n %s -l %s', $prog, $cond, self::shQuote(substr($opt, 2)));
				} elseif (str_starts_with($opt, '-') && strlen($opt) === 2) {
					$lines[] = sprintf('complete -c %s -n %s -s %s', $prog, $cond, self::shQuote(substr($opt, 1)));
				}
			}
		}

		return implode("\n", $lines);
	}

	private static function shQuote(string $value): string {
		return "'" . str_replace("'", "'\"'\"'", $value) . "'";
	}
}
