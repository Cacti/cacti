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

/**
 * An open stream the console writes to or reads answers from.
 */
final class Stream {
	/**
	 * @param resource $resource
	 * @param ?bool    $terminal whether it is a terminal; null to ask the stream
	 */
	public function __construct(private readonly mixed $resource, private readonly ?bool $terminal = null) {
	}

	/**
	 * A stream held in memory, for tests and for collecting output.
	 */
	public static function memory(string $contents = '', bool $terminal = false): self {
		$resource = fopen('php://memory', 'w+') ?: throw new \RuntimeException('Cannot open a memory stream.');
		fwrite($resource, $contents);
		rewind($resource);

		return new self($resource, $terminal);
	}

	public function write(string $bytes): void {
		// A closed reader is a normal end to a pipeline such as cacti list | head.
		@fwrite($this->resource, $bytes);
	}

	/**
	 * The next line without its line end, or null at the end of the input.
	 */
	public function readLine(): ?string {
		$line = fgets($this->resource);

		return $line === false ? null : rtrim($line, "\r\n");
	}

	/**
	 * The open stream itself, to hand to a child process.
	 *
	 * @return resource
	 */
	public function resource(): mixed {
		return $this->resource;
	}

	public function isTerminal(): bool {
		return $this->terminal ?? stream_isatty($this->resource);
	}

	/**
	 * Everything written to a memory stream so far.
	 */
	public function contents(): string {
		return stream_get_contents($this->resource, offset: 0) ?: '';
	}
}
