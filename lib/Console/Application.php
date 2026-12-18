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

use Cacti\Console\Command\Command;
use Cacti\Console\Command\CapturedScriptCommand;
use Cacti\Console\Command\ScriptBackedCommand;
use Cacti\Console\Exception\Interrupted;
use Cacti\Console\Exception\SpecError;
use Cacti\Console\Exception\UsageError;
use Cacti\Console\Input\ArgumentParser;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\ColourMode;
use Cacti\Console\Output\Console;
use Cacti\Console\Output\Stream;
use Cacti\Console\Output\Table;
use Cacti\Console\Signal\SignalTrap;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Option;
use Cacti\Console\Spec\Positional;
use Cacti\Console\Spec\PositionalList;
use Cacti\Console\Spec\Setting;

/**
 * The command dispatcher behind bin/cacti.
 *
 *     cacti [OPTIONS] COMMAND [ARGUMENTS]
 *
 * The first word that does not start with "-" (or the word after "--") names
 * the command; a unique abbreviation of each ":"-separated part also names it,
 * so "dev:a" finds "device:add". For a legacy script every other word is
 * handed to the script untouched, wherever it stands. For any other command
 * the words before the name are bin/cacti's own options and the words after
 * it are the command's.
 *
 * "help" and "list" are part of the dispatcher, so no command may use those
 * names. Every failure is reported as an "ERROR: " line on stderr and exits
 * with 1, or with 128 plus the signal number when a signal stopped the command.
 */
final class Application {
	/** @var array<string, Command|CapturedScriptCommand> every name and alias */
	private array $names = [];

	/** @var array<string, Command|CapturedScriptCommand> by primary name */
	private array $commands = [];

	/**
	 * @param ?SignalTrap $trap how commands hear about signals; null when the platform has no signals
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
	public function add(Command|CapturedScriptCommand $command): void {
		$names = self::namesOf($command);

		foreach ($names as $key) {
			if (isset($this->names[$key]) || BuiltIn::tryFrom($key) !== null) {
				throw new SpecError(sprintf('The command name "%s" is taken.', $key));
			}

			$this->names[$key] = $command;
		}

		$this->commands[$names[0]] = $command;
		ksort($this->commands);
	}

	/**
	 * The registered commands by name, sorted.
	 *
	 * @return array<string, Command|CapturedScriptCommand>
	 */
	public function commands(): array {
		return $this->commands;
	}

	/**
	 * Run a command line and return the exit status.
	 *
	 * @param list<string> $argv   the program name followed by its arguments, as in $_SERVER['argv']
	 * @param ?Stream      $stdout defaults to STDOUT; likewise $stderr and $stdin
	 */
	public function run(array $argv, ?Stream $stdout = null, ?Stream $stderr = null, ?Stream $stdin = null): int {
		$program = basename($argv[0] ?? $this->name);
		$words   = array_slice($argv, 1);
		$stdout ??= new Stream(STDOUT);
		$stderr ??= new Stream(STDERR);
		$stdin ??= new Stream(STDIN);
		$console = new Console($stdout, $stderr, $stdin);

		try {
			$found    = $this->locate($words);
			$command  = $found[1] ?? null;
			$position = $found[0] ?? count($words);

			if ($command instanceof CapturedScriptCommand) {
				array_splice($words, $position, 1);

				return $this->guarded($command, static fn (): int => $command->dispatch($words, $console));
			}

			$options = $this->options(array_slice($words, 0, $position));

			if ($options->flag('no-ansi')) {
				$colour = ColourMode::Never;
			} elseif ($options->flag('ansi')) {
				$colour = ColourMode::Always;
			} else {
				// --color has a default, so the setting is never null; the cast is for the type checker
				$when   = (string) $options->setting('color'); // @pest-mutate-ignore: RemoveStringCast
				$colour = ColourMode::tryFrom($when) ?? throw new UsageError(Text::__('invalid argument \'%s\' for \'--color\'; use always, never or auto', $when));
			}
			$asking  = $options->flag('non-interactive') ? null : $stdin;
			$level   = $options->flag('quiet') ? Verbosity::None : Verbosity::fromCount($options->count('verbose'));
			$console = new Console($stdout, $stderr, $asking, $level, $colour);

			if ($options->flag('version')) {
				$console->result($options->spec->summary);

				return 0;
			}

			if ($options->help || $command === null) {
				$console->result($this->overview($program));

				return 0;
			}

			$arguments = ArgumentParser::parse($command->spec(), array_slice($words, $position + 1));

			if ($arguments->help) {
				$console->result(implode("\n", Help::command($program, $command->spec())));

				return 0;
			}

			return $command instanceof BuiltIn
				? $this->builtIn($command, $arguments, $console, $program)
				: $this->guarded($command, static fn (): int => $command->handle($arguments, $console));
		} catch (UsageError $error) {
			$console->fail($error->getMessage());
			$console->hint($error->spec === null
				? [Text::__('Try \'%s --help\' for more information.', $program)]
				: [...Help::usage($program, $error->spec), Text::__('Try \'%s help %s\' for more information.', $program, $error->spec->name)]);

			return 1;
		} catch (\Throwable $error) {
			$console->fail(
				$error->getMessage() !== '' ? $error->getMessage() : $error::class,
				[sprintf('%s at %s:%d', $error::class, $error->getFile(), $error->getLine()), ...explode("\n", $error->getTraceAsString())]
			);

			return 1;
		}
	}

	/**
	 * Find the command a name or a unique abbreviation of it stands for.
	 *
	 * @throws UsageError when it names no command or more than one
	 */
	public function find(string $name): Command|CapturedScriptCommand|BuiltIn {
		$exact = $this->names[$name] ?? BuiltIn::tryFrom($name);

		if ($exact !== null) {
			return $exact;
		}

		$parts   = explode(':', strtolower($name));
		$matches = [];

		// a command matches when its name or one of its aliases does, and is listed by its name
		foreach ($this->commands as $command) {
			$names = self::namesOf($command);

			if (array_filter($names, static fn (string $candidate): bool => self::abbreviates($parts, explode(':', $candidate))) !== []) {
				$matches[] = $names[0];
			}
		}

		foreach (BuiltIn::cases() as $builtIn) {
			if (self::abbreviates($parts, [$builtIn->value])) {
				$matches[] = $builtIn->value;
			}
		}

		sort($matches);

		if (count($matches) === 1) {
			return $this->find($matches[0]);
		}

		if ($matches !== []) {
			throw new UsageError(Text::__('\'%s\' could be any of: %s', $name, implode(', ', $matches)));
		}

		$near = array_filter(
			array_keys($this->commands),
			static fn (string $candidate): bool => str_contains($candidate, $name) || levenshtein($name, $candidate) <= 2
		);

		throw new UsageError($near === []
			? Text::__('unknown command \'%s\'', $name)
			: Text::__('unknown command \'%s\'; did you mean %s?', $name, implode(', ', $near)));
	}

	/**
	 * A command's name followed by its aliases.
	 *
	 * @return non-empty-list<string>
	 */
	private static function namesOf(Command|CapturedScriptCommand $command): array {
		return $command instanceof Command
			? [$command->spec()->name, ...$command->spec()->aliases]
			: [$command->name(), ...$command->aliases()];
	}

	/**
	 * The position of the command name among $words and what it names.
	 *
	 * @param list<string> $words
	 *
	 * @return array{0: int, 1: Command|CapturedScriptCommand|BuiltIn}|null
	 */
	private function locate(array $words): ?array {
		$options = $this->spec();
		$value   = false;

		foreach ($words as $position => $word) {
			if ($value) {
				// the value of "--color WHEN", not a command name
				$value = false;
			} elseif ($word === '--') {
				$position++;

				return isset($words[$position]) ? [$position, $this->find($words[$position])] : null;
			} elseif (!str_starts_with($word, '-')) {
				return [$position, $this->find($word)];
			} else {
				$value = $options->option($word)?->takesValue() === true;
			}
		}

		return null;
	}

	/**
	 * @param list<string> $typed
	 * @param list<string> $candidate
	 */
	private static function abbreviates(array $typed, array $candidate): bool {
		if (count($typed) !== count($candidate)) {
			return false;
		}

		foreach ($typed as $index => $part) {
			if (!str_starts_with($candidate[$index], $part)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Run a command with its stop signals caught, and put the old handlers back after.
	 *
	 * A legacy script is handed SIGTERM, SIGINT and SIGHUP; it decides itself
	 * what to do with one that arrives before the script has started. So is
	 * the script a ScriptBackedCommand runs: it is a child process either way,
	 * and bin/cacti ending on the signal would leave it running.
	 *
	 * @param \Closure(): int $run
	 */
	private function guarded(Command|CapturedScriptCommand $command, \Closure $run): int {
		$trap = $this->trap;

		// without a trap the signal numbers may not be defined either
		if ($trap === null) {
			return $run();
		}

		[$signals, $handler] = $command instanceof CapturedScriptCommand || $command instanceof ScriptBackedCommand
			? [[SIGTERM, SIGINT, SIGHUP], $command->forward(...)]
			: [$command->spec()->stopOn, static fn (int $signal): never => throw new Interrupted($signal)];

		if ($signals === []) {
			return $run();
		}

		try {
			$trap->catch($signals, $handler);

			return $run();
		} catch (Interrupted $interrupted) {
			return 128 + $interrupted->signal;
		} finally {
			$trap->release();
		}
	}

	/**
	 * "completion [SHELL]", "help [--format=FORMAT] [COMMAND]" and "list [--raw] [--format=FORMAT] [PREFIX]".
	 */
	private function builtIn(BuiltIn $command, Invocation $arguments, Console $console, string $program): int {
		if ($command === BuiltIn::Completion) {
			$shell                       = Completion::resolveShell($arguments->positional('shell'));
			[$allNames, $commandOptions] = $this->completionMetadata();
			$console->result(Completion::render(
				$shell,
				$program,
				$allNames,
				Completion::optionTokens($this->spec()),
				$commandOptions
			));

			return 0;
		}

		$format = $arguments->setting('format');

		if ($format !== 'txt' && $format !== 'json') {
			throw new UsageError(sprintf(Text::__('invalid argument \'%s\' for \'--format\'; use txt or json'), $format), $arguments->spec);
		}

		if ($command === BuiltIn::Help) {
			$name = $arguments->positional('command');

			if ($name === null) {
				if ($format === 'json') {
					$console->result($this->encodeJson($this->overviewPayload()));
				} else {
					$console->result($this->overview($program));
				}

				return 0;
			}

			$found = $this->find($name);

			if ($format === 'json') {
				$console->result($this->encodeJson($this->commandPayload($found, $program)));
			} else {
				$lines = $found instanceof CapturedScriptCommand
					? [Text::__('usage: %s %s [ARGUMENTS]', $program, $found->name()), '', ...$found->help()]
					: Help::command($program, $found->spec());
				$console->result(implode("\n", $lines));
			}

			return 0;
		}

		$prefix = (string) $arguments->positional('prefix');
		$rows   = array_filter($this->summaries(), static fn (string $name): bool => str_starts_with($name, $prefix), ARRAY_FILTER_USE_KEY);

		if ($rows === []) {
			throw new UsageError(Text::__('no command name starts with \'%s\'', $prefix), $arguments->spec);
		}

		if ($format === 'json') {
			$items = [];

			foreach ($rows as $name => $summary) {
				$entry   = $this->find($name);
				$aliases = $entry instanceof BuiltIn ? [] : ($entry instanceof Command ? $entry->spec()->aliases : $entry->aliases());
				$items[] = [
					'name'    => $name,
					'summary' => $summary,
					'aliases' => $aliases,
				];
			}

			$console->result($this->encodeJson([
				'application' => [
					'name'    => $this->name,
					'version' => $this->version,
				],
				'commands' => $items,
			]));

			return 0;
		}

		$console->result(implode("\n", $arguments->flag('raw') ? array_keys($rows) : Table::render([], array_map(null, array_keys($rows), $rows))));

		return 0;
	}

	/**
	 * @return array{0: list<string>, 1: array<string, list<string>>}
	 */
	private function completionMetadata(): array {
		$allNames       = [];
		$commandOptions = [];

		foreach (BuiltIn::cases() as $builtIn) {
			$allNames[]                      = $builtIn->value;
			$commandOptions[$builtIn->value] = Completion::optionTokens($builtIn->spec());
		}

		foreach ($this->commands as $command) {
			$names = self::namesOf($command);
			$opts  = $command instanceof Command ? Completion::optionTokens($command->spec()) : ['--help', '-h', '--version', '-V', '-q'];

			foreach ($names as $name) {
				$allNames[]            = $name;
				$commandOptions[$name] = $opts;
			}
		}

		sort($allNames);

		return [$allNames, $commandOptions];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function overviewPayload(): array {
		$commands = [];

		foreach ($this->summaries() as $name => $summary) {
			$commands[] = [
				'name'    => $name,
				'summary' => $summary,
			];
		}

		return [
			'application' => [
				'name'    => $this->name,
				'version' => $this->version,
			],
			'options'  => $this->specPayload($this->spec())['parameters'],
			'commands' => $commands,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function commandPayload(Command|CapturedScriptCommand|BuiltIn $found, string $program): array {
		if ($found instanceof CapturedScriptCommand) {
			return [
				'name'    => $found->name(),
				'summary' => $found->summary(),
				'aliases' => $found->aliases(),
				'usage'   => Text::__('usage: %s %s [ARGUMENTS]', $program, $found->name()),
				'help'    => $found->help(),
			];
		}

		return $this->specPayload($found->spec());
	}

	/**
	 * @return array{name: string, summary: string, aliases: list<string>, parameters: list<array<string, mixed>>}
	 */
	private function specPayload(CommandSpec $spec): array {
		$parameters = [];

		foreach ($spec->parameters as $parameter) {
			if ($parameter instanceof Option) {
				$parameters[] = [
					'kind'        => 'option',
					'name'        => $parameter->name(),
					'short'       => $parameter->shortNames(),
					'summary'     => $parameter->summary(),
					'takes_value' => $parameter->takesValue(),
					'default'     => $parameter->defaultValue(),
				];
			} elseif ($parameter instanceof Positional) {
				$parameters[] = [
					'kind'     => 'positional',
					'name'     => $parameter->name,
					'summary'  => $parameter->summary,
					'required' => $parameter->required,
					'default'  => $parameter->default,
				];
			} else {
				// CommandSpec rejects any other parameter kind.
				/** @var PositionalList $parameter */
				$parameters[] = [
					'kind'     => 'positional_list',
					'name'     => $parameter->name,
					'summary'  => $parameter->summary,
					'required' => $parameter->required,
				];
			}
		}

		return [
			'name'       => $spec->name,
			'summary'    => $spec->summary,
			'aliases'    => $spec->aliases,
			'parameters' => $parameters,
		];
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function encodeJson(array $payload): string {
		return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
	}

	/**
	 * The help shown for "cacti", "cacti --help" and "cacti help".
	 */
	private function overview(string $program): string {
		$options = $this->spec();

		return implode("\n", [
			$options->summary,
			'',
			Text::__('usage: %s [OPTIONS] COMMAND [ARGUMENTS]', $program),
			'',
			...Help::options($options),
			'',
			Text::__('Commands:'),
			...Help::rows($this->summaries()),
			'',
			Text::__('Run \'%s help COMMAND\' to see the options of a command.', $program),
		]);
	}

	/**
	 * Every command name with its summary, the built-in ones included, sorted.
	 *
	 * @return array<string, string>
	 */
	private function summaries(): array {
		$rows = [];

		foreach (BuiltIn::cases() as $builtIn) {
			$rows[$builtIn->value] = $builtIn->spec()->summary;
		}

		foreach ($this->commands as $name => $command) {
			$rows[$name] = $command instanceof Command ? $command->spec()->summary : $command->summary();
		}

		ksort($rows);

		return $rows;
	}

	/**
	 * Read the options before the command name.
	 *
	 * @param list<string> $words
	 */
	private function options(array $words): Invocation {
		try {
			return ArgumentParser::parse($this->spec(), $words);
		} catch (UsageError $error) {
			// a mistake here is answered with a pointer to bin/cacti's own help
			throw new UsageError($error->getMessage());
		}
	}

	/**
	 * The options bin/cacti reads before the command name; the summary is the version line.
	 */
	private function spec(): CommandSpec {
		return new CommandSpec('options', $this->name . ' ' . $this->version, parameters: [
			new Flag('version', Text::__('Show the version.'), ['V']),
			new Flag('quiet', Text::__('Write only errors and results.'), ['q']),
			new Flag('verbose', Text::__('Write more; give it two or three times for more still.'), ['v']),
			new Setting('color', Text::__('Colour the output: auto, always or never.'), 'WHEN', 'auto'),
			new Flag('ansi', Text::__('Force ANSI output.')),
			new Flag('no-ansi', Text::__('Disable ANSI output.')),
			new Flag('non-interactive', Text::__('Ask no questions; take the default answers.'), ['n']),
		]);
	}
}
