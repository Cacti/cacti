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

use Cacti\Console\Command\LegacyScriptCommand;
use Cacti\Console\Exception\SpecError;
use Cacti\Console\Exception\UsageError;
use Cacti\Console\Input\ArgumentParser;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\Console;
use Cacti\Console\Signal\SignalTrap;
use Cacti\Console\Spec\CommandSpec;

/**
 * The command dispatcher behind bin/cacti.
 *
 *     cacti [OPTIONS] COMMAND [ARGUMENTS]
 *
 * The first word that does not start with "-" names the command. A unique
 * abbreviation of each ":"-separated part, in upper or lower case, also names
 * it, so "site:a" finds "site:add". For a script every other word is handed
 * over untouched, wherever it stands.
 *
 * "help" and "list" are part of the dispatcher, so no command may use those
 * names. Every failure is reported as an "ERROR: " line on stderr and exits
 * with 1, or with 128 plus the signal number when a signal ended the script.
 */
final class Application {
	/** @var array<string, LegacyScriptCommand> every name and alias */
	private array $names = [];

	/** @var array<string, LegacyScriptCommand> by primary name */
	private array $commands = [];

	/**
	 * @param ?SignalTrap $trap how scripts hear about signals; null when the platform has no signals
	 */
	public function __construct(private readonly string $name, private readonly string $version, private readonly ?SignalTrap $trap = null) {
	}

	public function name(): string {
		return $this->name;
	}

	public function version(): string {
		return $this->version;
	}

	/**
	 * Register a command under its name and aliases.
	 */
	public function add(LegacyScriptCommand $command): void {
		foreach (self::namesOf($command) as $key) {
			if (isset($this->names[$key]) || BuiltIn::tryFrom($key) !== null) {
				throw new SpecError(sprintf('The command name "%s" is taken.', $key));
			}

			$this->names[$key] = $command;
		}

		$this->commands[$command->name()] = $command;
		ksort($this->commands);
	}

	/**
	 * Run a command line and return the exit status.
	 *
	 * @param list<string> $argv   the program name followed by its arguments, as in $_SERVER['argv']
	 * @param resource     $stdin  open streams with a file descriptor, for a script to use as its own
	 * @param resource     $stdout
	 * @param resource     $stderr
	 */
	public function run(array $argv, mixed $stdin = STDIN, mixed $stdout = STDOUT, mixed $stderr = STDERR): int {
		$program  = basename($argv[0] ?? $this->name);
		$words    = array_slice($argv, 1);
		$position = self::position($words);
		$name     = $words[$position] ?? '';
		$console  = new Console($stdout, $stderr, self::given($words, '--quiet', '-q'), self::given($words, '--silent'));

		array_splice($words, $position, 1);

		try {
			$version = self::given($words, '--version', '-V');

			try {
				$command = $name === '' ? BuiltIn::List : $this->find($name);
			} catch (UsageError $error) {
				// asked for its version, bin/cacti does not mind a name it cannot place
				$command = $version ? BuiltIn::List : throw $error;
			}

			if ($command instanceof LegacyScriptCommand) {
				return $this->guarded($command, static fn (): int => $command->dispatch($words, $stdin, $stdout, $stderr));
			}

			$console->result($version ? $this->name . ' ' . $this->version : $this->answer($command, $words, $program, $name === ''));

			return 0;
		} catch (UsageError $error) {
			if ($error->spec === null || $name === '') {
				$console->fail($error->getMessage(), sprintf('Try \'%s --help\' for more information.', $program));
			} else {
				$console->fail($error->getMessage(), Help::usage($program, $error->spec), sprintf('Try \'%s help %s\' for more information.', $program, $error->spec->name));
			}
		} catch (\Throwable $error) {
			$console->fail($error->getMessage() !== '' ? $error->getMessage() : $error::class);
		}

		return 1;
	}

	/**
	 * Find the command a name or a unique abbreviation of it stands for.
	 *
	 * @throws UsageError when it names no command or more than one
	 */
	public function find(string $name): LegacyScriptCommand|BuiltIn {
		$exact = $this->names[$name] ?? BuiltIn::tryFrom($name);

		if ($exact !== null) {
			return $exact;
		}

		$wanted  = strtolower($name);
		$matches = [];
		$whole   = false;

		// a command matches when its name or its script name does, and is listed by its name
		foreach ([...$this->names, ...array_column(BuiltIn::cases(), null, 'value')] as $candidate => $command) {
			if (self::abbreviates($wanted, $candidate)) {
				$matches[$command instanceof BuiltIn ? $command->value : $command->name()] = $command;

				$whole = $whole || substr_count($candidate, ':') === substr_count($wanted, ':');
			}
		}

		// "poller" begins many names but is none
		if (!$whole) {
			$matches = [];
		}

		if (count($matches) === 1) {
			return reset($matches);
		}

		if ($matches !== []) {
			ksort($matches);

			throw new UsageError(sprintf('\'%s\' could be any of: %s', $name, implode(', ', array_keys($matches))));
		}

		$near = array_filter(
			array_keys($this->commands),
			static fn (string $candidate): bool => str_contains($candidate, $wanted) || levenshtein($wanted, $candidate) <= 2
		);

		throw new UsageError(sprintf('unknown command \'%s\'', $name) . ($near === [] ? '' : sprintf('; did you mean %s?', implode(', ', $near))));
	}

	/**
	 * @return list<string>
	 */
	private static function namesOf(LegacyScriptCommand $command): array {
		return [$command->name(), ...$command->aliases()];
	}

	/**
	 * Where the command name stands among $words; their number when there is none.
	 *
	 * @param list<string> $words
	 */
	private static function position(array $words): int {
		foreach ($words as $position => $word) {
			if (!str_starts_with($word, '-')) {
				return $position;
			}
		}

		return count($words);
	}

	/**
	 * Whether one of bin/cacti's own options stands before any "--".
	 *
	 * It counts wherever it stands and whatever else is wrong. The short form
	 * counts when it begins a word, as in "-Vq".
	 *
	 * @param list<string> $words
	 */
	private static function given(array $words, string $long, string $short = ''): bool {
		foreach ($words as $word) {
			if ($word === '--') {
				return false;
			}

			if ($word === $long || str_starts_with($word, $long . '=') || ($short !== '' && str_starts_with($word, $short))) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether each ":"-separated part of $typed begins that part of $name, which may have more parts.
	 */
	private static function abbreviates(string $typed, string $name): bool {
		$parts = explode(':', $name);

		foreach (explode(':', $typed) as $index => $word) {
			if (!isset($parts[$index]) || !str_starts_with($parts[$index], $word)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Run a script with SIGTERM, SIGINT and SIGHUP passed on to it, and put the old handlers back after.
	 *
	 * @param \Closure(): int $run
	 */
	private function guarded(LegacyScriptCommand $command, \Closure $run): int {
		// without a trap the signal numbers may not be defined either
		if ($this->trap === null) {
			return $run();
		}

		try {
			$this->trap->catch([SIGTERM, SIGINT, SIGHUP], $command->forward(...));

			return $run();
		} finally {
			$this->trap->release();
		}
	}

	/**
	 * What "help", "list" or bin/cacti without a command writes.
	 *
	 * @param list<string> $words the command line without the command name
	 */
	private function answer(BuiltIn $command, array $words, string $program, bool $bare): string {
		$help = self::given($words, '--help', '-h');

		if ($help && !$bare) {
			return implode("\n", Help::command($program, $command->spec()));
		}

		// "cacti --help" shows the list whatever else it was given; "help" overlooks what it does not know
		$arguments = ArgumentParser::parse($command->spec(), $help ? [] : $words, $command === BuiltIn::Help);
		$format    = $arguments->setting('format');

		if ($format !== 'txt' && $format !== 'json') {
			throw new UsageError(sprintf('invalid argument \'%s\' for \'--format\'; use txt or json', $format), $arguments->spec);
		}

		return $command === BuiltIn::Help
			? $this->describe($arguments->positional('command') ?? 'help', $format, $program)
			: $this->list($arguments, $format, $program);
	}

	/**
	 * "help COMMAND"
	 */
	private function describe(string $name, string $format, string $program): string {
		$command = $this->find($name);

		if ($format === 'json') {
			return self::json($this->record($command));
		}

		if ($command instanceof BuiltIn) {
			return implode("\n", Help::command($program, $command->spec()));
		}

		return implode("\n", [sprintf('usage: %s %s [ARGUMENTS]', $program, $command->name()), '', $command->summary(), ...$command->help()]);
	}

	/**
	 * "list [NAMESPACE]", and bin/cacti without a command.
	 */
	private function list(Invocation $arguments, string $format, string $program): string {
		$namespace = $arguments->positional('namespace') ?? '';
		$commands  = [...array_column(BuiltIn::cases(), null, 'value'), ...$this->commands];

		if ($namespace !== '') {
			$namespace = $this->findNamespace($namespace, $arguments->spec);
			$commands  = array_filter($commands, static fn (string $name): bool => str_starts_with($name, $namespace . ':'), ARRAY_FILTER_USE_KEY);
		}

		if ($format === 'json') {
			$payload = [
				'application' => ['name' => $this->name, 'version' => $this->version],
				'commands'    => array_map($this->record(...), array_values($commands)),
			];

			return self::json($payload + ($namespace === '' ? ['namespaces' => self::namespaces(array_keys($commands))] : ['namespace' => $namespace]));
		}

		$raw  = $arguments->flag('raw');
		$rows = [];

		foreach ($commands as $name => $command) {
			$rows[$name] = $command instanceof BuiltIn
				? $command->spec()->summary
				: ($raw ? '' : '[' . implode('|', $command->aliases()) . '] ') . $command->summary();
		}

		if ($raw) {
			return implode("\n", Help::rows($rows, '', '   '));
		}

		return implode("\n", [
			$this->name . ' ' . $this->version,
			'',
			sprintf('usage: %s [OPTIONS] COMMAND [ARGUMENTS]', $program),
			'',
			...Help::options(new CommandSpec('options', '', BuiltIn::common())),
			'',
			'Commands:',
			...Help::rows($rows),
			'',
			sprintf('Run \'%s COMMAND --help\' to see the options of a command.', $program),
		]);
	}

	/**
	 * The namespace a name or a unique abbreviation of it stands for: "device" holds "device:add".
	 */
	private function findNamespace(string $typed, CommandSpec $spec): string {
		$known = [];

		foreach (array_keys($this->commands) as $name) {
			// "poller:data-sources:reapply-names" is in "poller" and in "poller:data-sources"
			for ($end = strrpos($name, ':'); $end !== false; $end = strrpos($name, ':')) {
				$name         = substr($name, 0, $end);
				$known[$name] = $name;
			}
		}

		if (isset($known[$typed])) {
			return $typed;
		}

		$matches = array_values(array_filter($known, static fn (string $name): bool => self::abbreviates($typed, $name)));

		if (count($matches) === 1) {
			return $matches[0];
		}

		throw new UsageError($matches === []
			? sprintf('no commands in the namespace \'%s\'', $typed)
			: sprintf('the namespace \'%s\' could be any of: %s', $typed, implode(', ', $matches)), $spec);
	}

	/**
	 * The command names by the part before their first ":"; those without one are in "_global".
	 *
	 * @param list<string> $names
	 *
	 * @return list<array{id: string, commands: list<string>}>
	 */
	private static function namespaces(array $names): array {
		$groups = [];

		foreach ($names as $name) {
			$id = str_contains($name, ':') ? (string) strstr($name, ':', true) : '_global';

			$groups[$id]['id']         = $id;
			$groups[$id]['commands'][] = $name;
		}

		return array_values($groups);
	}

	/**
	 * One command in the JSON output.
	 *
	 * @return array{name: string, description: string, help: string, hidden: bool}
	 */
	private function record(LegacyScriptCommand|BuiltIn $command): array {
		return [
			'name'        => $command instanceof BuiltIn ? $command->value : $command->name(),
			'description' => $command instanceof BuiltIn ? $command->spec()->summary : $command->summary(),
			'help'        => $command instanceof BuiltIn ? $command->spec()->summary : implode(' ', $command->help()),
			'hidden'      => false,
		];
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private static function json(array $payload): string {
		return json_encode($payload, JSON_THROW_ON_ERROR);
	}
}
