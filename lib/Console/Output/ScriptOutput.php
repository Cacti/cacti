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

use Cacti\Console\Text;

/**
 * What bin/cacti itself writes: results to stdout, problems to stderr.
 *
 * Every piece of text is passed through Text::clean() first, so a word of the
 * command line cannot drive the terminal.
 */
final readonly class ScriptOutput {
	/**
	 * @param resource $out
	 * @param resource $err
	 * @param bool     $quiet  whether results are left out
	 * @param bool     $silent whether results and problems are left out
	 */
	public function __construct(private mixed $out, private mixed $err, private bool $quiet = false, private bool $silent = false) {
	}

	/**
	 * What the command was asked for.
	 */
	public function result(string $text): void {
		if (!$this->quiet && !$this->silent) {
			$this->write($this->out, $text);
		}
	}

	/**
	 * Why the command failed: "ERROR: ...", and lines that help to correct it.
	 */
	public function fail(string $text, string ...$hints): void {
		if (!$this->silent) {
			$this->write($this->err, 'ERROR: ' . $text);

			foreach ($hints as $hint) {
				$this->write($this->err, $hint);
			}
		}
	}

	/**
	 * A reader that has gone, as in "bin/cacti list | head -1", is no error:
	 * the rest of the text is dropped without PHP's notice.
	 *
	 * @param resource $stream
	 */
	private function write(mixed $stream, string $text): void {
		@fwrite($stream, str_replace("\n", PHP_EOL, Text::clean($text) . "\n"));
	}
}
