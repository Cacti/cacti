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

namespace Cacti\Console\Signal;

/**
 * Catches signals with ext-pcntl, delivered as they arrive.
 *
 * The handlers and the asynchronous-delivery setting that were in place
 * before catch() come back with release(), so a script that installed its
 * own SIGTERM handler gets it back once the command is done.
 */
final class PcntlSignalTrap implements SignalTrap {
	/** @var array<int, mixed> the handler each caught signal had before */
	private array $previous = [];

	/** whether signals were delivered asynchronously before the first catch(), null when nothing is caught */
	private ?bool $wasAsync;

	/**
	 * A trap when ext-pcntl is loaded; null where there are no signals, as on Windows.
	 */
	public static function whenAvailable(): ?self {
		return \function_exists('pcntl_signal') ? new self() : null;
	}

	public function __construct() {
		$this->wasAsync = null;
	}

	#[\Override]
	public function catch(array $signals, \Closure $handler): void {
		$async            = pcntl_async_signals(true);
		$this->wasAsync ??= $async;

		foreach ($signals as $signal) {
			$this->previous[$signal] ??= pcntl_signal_get_handler($signal);
			pcntl_signal($signal, $handler);
		}
	}

	#[\Override]
	public function release(): void {
		foreach ($this->previous as $signal => $handler) {
			pcntl_signal($signal, $handler);
		}

		if ($this->wasAsync !== null) {
			pcntl_async_signals($this->wasAsync);
		}

		$this->wasAsync = null;
		$this->previous = [];
	}
}
