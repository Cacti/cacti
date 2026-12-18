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

namespace Cacti\Console\Output;

use Cacti\Console\Exception\NoAnswer;
use Cacti\Console\Exception\SpecError;
use Cacti\Console\Text;
use Cacti\Console\Verbosity;

/**
 * What a command writes and asks, by kind of message.
 *
 * Results and ordinary lines go to stdout; ERROR, WARNING, prompts and
 * progress go to stderr, so a script reading the output sees only results.
 * Every piece of text is passed through Text::clean() before it is written,
 * so a device description or a database value cannot drive the terminal.
 * Only the console adds colour, and only to the tags it writes itself.
 *
 * | method        | stream | written from verbosity |
 * |---------------|--------|------------------------|
 * | result()      | stdout | always                 |
 * | line()        | stdout | Low (by default)       |
 * | notice()      | stdout | Medium                 |
 * | table()       | stdout | Low (by default)       |
 * | fail()        | stderr | always                 |
 * | hint()        | stderr | always                 |
 * | warn()        | stderr | Low                    |
 * | progress()    | stderr | Low                    |
 * | ask() and co. | stderr | when interactive       |
 */
final class Console {
	/**
	 * @param ?Stream $in      where answers are read; null when nobody may be asked
	 * @param string  $newline the line end, "\n" unless a script has always used PHP_EOL
	 */
	public function __construct(
		private readonly Stream $out,
		private readonly Stream $err,
		private readonly ?Stream $in = null,
		private Verbosity $verbosity = Verbosity::Low,
		private readonly ColourMode $colour = ColourMode::Auto,
		private readonly string $newline = "\n",
	) {
	}

	/**
	 * A child can inherit regular files, terminals and pipes directly. Memory
	 * streams have no descriptor, so collect the child's output in that case.
	 *
	 * @return array{resource, resource, resource}|null
	 */
	public function descriptors(): ?array {
		if ($this->in === null) {
			return null;
		}

		$streams = [$this->in->resource(), $this->out->resource(), $this->err->resource()];

		foreach ($streams as $stream) {
			if (in_array(stream_get_meta_data($stream)['stream_type'], ['MEMORY', 'TEMP'], true)) {
				return null;
			}
		}

		return $streams;
	}

	public function verbosity(): Verbosity {
		return $this->verbosity;
	}

	public function setVerbosity(Verbosity $verbosity): void {
		$this->verbosity = $verbosity;
	}

	/**
	 * Where answers are read, or null when nobody may be asked.
	 */
	public function input(): ?Stream {
		return $this->in;
	}

	/**
	 * Whether questions are put to someone; without a terminal they take their defaults.
	 */
	public function isInteractive(): bool {
		return $this->in?->isTerminal() === true;
	}

	/**
	 * Whether stdin, stdout and stderr are all a terminal that can be handed to a child.
	 */
	public function ownsTerminal(): bool {
		return $this->isInteractive() && $this->out->isTerminal() && $this->err->isTerminal();
	}

	/**
	 * Ordinary output: one line, or one per element of a list.
	 *
	 * @param string|list<string> $text
	 * @param bool                $newline false to leave the line open, as for a row of dots
	 */
	public function line(string|array $text, Verbosity $from = Verbosity::Low, bool $newline = true): void {
		if ($this->verbosity->shows($from)) {
			foreach ((array) $text as $line) {
				$this->out->write(Text::clean($line) . ($newline ? $this->newline : ''));
			}
		}
	}

	/**
	 * The outcome a caller acts on, such as a new id; written even with -q.
	 */
	public function result(string $text): void {
		$this->out->write(Text::clean($text) . $this->newline);
	}

	/**
	 * A detail of what is being done, shown from -v: "NOTE: ...".
	 */
	public function notice(string $text): void {
		$this->tagged($this->out, Verbosity::Medium, Tone::Note, 'NOTE:', $text);
	}

	/**
	 * Something the operator should know but that does not stop the command: "WARNING: ...".
	 */
	public function warn(string $text): void {
		$this->tagged($this->err, Verbosity::Low, Tone::Warning, 'WARNING:', $text);
	}

	/**
	 * Lines on stderr that go with an error, such as a usage line; written even with -q.
	 *
	 * @param string|list<string> $text
	 */
	public function hint(string|array $text): void {
		foreach ((array) $text as $line) {
			$this->err->write(Text::clean($line) . $this->newline);
		}
	}

	/**
	 * Why the command failed: "ERROR: ...", written even with -q.
	 *
	 * @param list<string> $details lines shown under it only at debug verbosity (-vvv)
	 */
	public function fail(string $text, array $details = []): void {
		$this->tagged($this->err, Verbosity::None, Tone::Error, 'ERROR:', $text);

		if ($this->verbosity->shows(Verbosity::Debug)) {
			foreach ($details as $detail) {
				$this->err->write('  ' . Text::clean($detail) . $this->newline);
			}
		}
	}

	/**
	 * Rows in aligned columns under a heading; see Table.
	 *
	 * @param list<string>                                        $headings
	 * @param iterable<array<array-key, scalar|\Stringable|null>> $rows
	 */
	public function table(array $headings, iterable $rows, Verbosity $from = Verbosity::Low): void {
		if ($this->verbosity->shows($from)) {
			foreach (Table::render($headings, $rows, $this->colour->colours($this->out)) as $line) {
				$this->out->write($line . $this->newline);
			}
		}
	}

	/**
	 * A count of work done, on stderr; see Progress.
	 *
	 * @param ?int $total the amount of work, or null when it is not known
	 */
	public function progress(string $label, ?int $total = null): Progress {
		$write = $this->verbosity->shows(Verbosity::Low) ? $this->err->write(...) : static function (string $text): void {
		};

		return new Progress($write, Text::clean($label), $total, $this->err->isTerminal(), $this->newline);
	}

	/**
	 * Bytes from a legacy script, written exactly as received.
	 */
	public function passthrough(string $bytes, bool $toError = false): void {
		($toError ? $this->err : $this->out)->write($bytes);
	}

	/**
	 * Ask for a line of text; an empty answer takes $default.
	 *
	 * @throws NoAnswer when nobody can be asked and there is no default
	 */
	public function ask(string $question, ?string $default = null): string {
		$hint = $default === null ? '' : ' [' . $default . ']';

		return $this->prompt($question, $hint, $default, Text::__('Please type an answer.'), static fn (string $answer): string => $answer);
	}

	/**
	 * Ask a yes or no question: y, yes, n or no, in any case.
	 *
	 * @throws NoAnswer when nobody can be asked and there is no default
	 */
	public function confirm(string $question, ?bool $default = null): bool {
		$hint = match ($default) {
			true  => ' [Y/n]',
			false => ' [y/N]',
			null  => ' [y/n]',
		};

		return $this->prompt($question, $hint, $default, Text::__('Please answer yes or no.'), static fn (string $answer): ?bool => match (strtolower($answer)) {
			'y', 'yes' => true,
			'n', 'no'  => false,
			default    => null,
		});
	}

	/**
	 * Ask for one of $choices, by its number in the list shown or by its text.
	 *
	 * @param list<string> $choices
	 *
	 * @throws NoAnswer when nobody can be asked and there is no default
	 */
	public function choose(string $question, array $choices, ?string $default = null): string {
		if ($choices === [] || ($default !== null && !in_array($default, $choices, true))) {
			throw new SpecError(sprintf('The question "%s" needs choices that include its default.', $question));
		}

		if ($this->isInteractive()) {
			foreach ($choices as $number => $choice) {
				$this->err->write(sprintf('  %d) %s', $number + 1, Text::clean($choice)) . $this->newline);
			}
		}

		$hint = $default === null ? '' : ' [' . $default . ']';

		return $this->prompt($question, $hint, $default, Text::__('Please choose one of the numbers shown.'), static fn (string $answer): ?string => in_array($answer, $choices, true) ? $answer : (ctype_digit($answer) ? $choices[intval($answer) - 1] ?? null : null));
	}

	/**
	 * Put the question until an answer reads, the input ends or nobody is there.
	 *
	 * @template T of string|bool
	 *
	 * @param T|null                     $default
	 * @param \Closure(string): (T|null) $read    turns a non-empty answer into a value, or null to ask again
	 *
	 * @return T
	 */
	private function prompt(string $question, string $hint, mixed $default, string $retry, \Closure $read): mixed {
		$unanswered = new NoAnswer(Text::__('"%s" has no default answer and there is no terminal to ask on.', Text::clean($question)));
		$in         = $this->in;

		if ($in === null || !$in->isTerminal()) {
			return $default ?? throw $unanswered;
		}

		do {
			$this->err->write(Text::clean($question . $hint) . ': ');
			$answer = $in->readLine();

			if ($answer === null) {
				// the input ended; finish the prompt line before anything else is written
				$this->err->write($this->newline);

				return $default ?? throw $unanswered;
			}

			$value = trim($answer) === '' ? $default : $read(trim($answer));

			if ($value === null) {
				$this->err->write($retry . $this->newline);
			}
		} while ($value === null);

		return $value;
	}

	private function tagged(Stream $stream, Verbosity $from, Tone $tone, string $tag, string $text): void {
		if ($this->verbosity->shows($from)) {
			// The scripts' messages already begin "ERROR: " or "WARNING: "; print the tag once.
			if (str_starts_with($text, $tag . ' ')) {
				$text = substr($text, strlen($tag) + 1);
			}

			$stream->write(($this->colour->colours($stream) ? $tone->paint($tag) : $tag) . ' ' . Text::clean($text) . $this->newline);
		}
	}
}
