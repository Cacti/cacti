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
 * Reports how much of a job is done.
 *
 *     Rebuilding poller cache: 42 of 120 (35%)
 *
 * On a terminal the one line is rewritten in place (carriage return, then
 * ECMA-48 EL, "erase in line") each time the count changes. Into a file or
 * a pipe, such as cron mail, a line is written each time another tenth of
 * the job is done, and at the end; a job of unknown size writes only the
 * final count.
 */
final class Progress {
	private int $done;

	/** @var ?string the text last written, null before the first */
	private ?string $shown;

	private int $tenths;

	private bool $finished;

	/**
	 * @param \Closure(string): void $write  writes to the stream the report goes to
	 * @param ?int                   $total  the amount of work, or null when it is not known
	 * @param bool                   $redraw whether the stream is a terminal
	 */
	public function __construct(
		private readonly \Closure $write,
		private readonly string $label,
		private readonly ?int $total,
		private readonly bool $redraw,
		private readonly string $newline = "\n",
	) {
		$this->done     = 0;
		$this->shown    = null;
		$this->tenths   = 0;
		$this->finished = false;
	}

	/**
	 * Count $amount more units of work done.
	 */
	public function add(int $amount = 1): void {
		$this->reach($this->done + $amount);
	}

	/**
	 * Set the count of work done.
	 */
	public function reach(int $done): void {
		if (!$this->finished) {
			$this->done = max(0, $done);
			$this->show();
		}
	}

	/**
	 * Write the final count and end the line; later calls do nothing.
	 */
	public function complete(): void {
		if (!$this->finished) {
			$this->finished = true;
			$this->show();
		}
	}

	public function count(): int {
		return $this->done;
	}

	private function show(): void {
		$text = $this->text();

		if ($this->redraw) {
			if ($text !== $this->shown) {
				($this->write)("\r" . $text . "\e[K");
				$this->shown = $text;
			}

			if ($this->finished) {
				($this->write)($this->newline);
			}

			return;
		}

		$tenths = intdiv($this->percent(), 10);

		if (($this->total !== null && $tenths > $this->tenths) || ($this->finished && $text !== $this->shown)) {
			($this->write)($text . $this->newline);
			$this->shown  = $text;
			$this->tenths = $tenths;
		}
	}

	private function text(): string {
		if ($this->total === null) {
			return sprintf('%s: %d', $this->label, $this->done);
		}

		return sprintf('%s: %d of %d (%d%%)', $this->label, $this->done, $this->total, $this->percent());
	}

	private function percent(): int {
		return $this->total > 0 ? min(100, intdiv($this->done * 100, $this->total)) : 100;
	}
}
