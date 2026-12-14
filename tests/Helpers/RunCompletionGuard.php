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

namespace Cacti\Tests\Helpers;

use PHPUnit\Event\Facade;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Event\TestRunner\ExecutionStartedSubscriber;

/**
 * Fail a test run that ends before PHPUnit reports its result.
 *
 * A test or the code it loads can call exit() or die(). That ends the PHP
 * process with status 0 partway through the run, with no summary line, so CI
 * stays green while the remaining test files never run. PHPUnit announces the
 * start and the end of every run it completes; if the process shuts down after
 * the first without the second, leave with a failure status and name the cause.
 *
 * Only a real run is watched: a script that merely loads the test bootstrap
 * (an isolated probe, for instance) never sees these events and may exit freely.
 */
final class RunCompletionGuard {
	private static bool $armed    = false;
	private static bool $finished = false;
	private static int $owner     = 0;

	/**
	 * Watch the current run. Call once from a test bootstrap file.
	 *
	 * @return void
	 */
	public static function arm() : void {
		if (self::$armed) {
			return;
		}

		self::$armed = true;

		Facade::instance()->registerSubscriber(new class () implements ExecutionStartedSubscriber {
			public function notify(ExecutionStarted $event) : void {
				RunCompletionGuard::watch();
			}
		});

		Facade::instance()->registerSubscriber(new class () implements ExecutionFinishedSubscriber {
			public function notify(ExecutionFinished $event) : void {
				RunCompletionGuard::finish();
			}
		});
	}

	/**
	 * Start watching once PHPUnit begins the run.
	 *
	 * @return void
	 */
	public static function watch() : void {
		self::$owner = (int) getmypid();

		register_shutdown_function([self::class, 'verify']);
	}

	/**
	 * Record that PHPUnit finished the run.
	 *
	 * @return void
	 */
	public static function finish() : void {
		self::$finished = true;
	}

	/**
	 * Turn an unfinished run into a failure. Runs at process shutdown.
	 *
	 * @return void
	 */
	public static function verify() : void {
		// A forked child inherits this shutdown function and may exit on its own.
		if (self::$finished || getmypid() !== self::$owner) {
			return;
		}

		fwrite(STDERR, "\nThe test run ended before PHPUnit reported its result. A test, or code it loaded, called exit() or die().\n");

		exit(1);
	}
}
