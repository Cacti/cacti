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

use PHPUnit\Event\EventFacadeIsSealedException;
use PHPUnit\Event\Facade;
use PHPUnit\Event\TestRunner\BootstrapFinished;
use PHPUnit\Event\TestRunner\BootstrapFinishedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Event\TestRunner\ExecutionStartedSubscriber;
use PHPUnit\Event\TestSuite\Loaded;
use PHPUnit\Event\TestSuite\LoadedSubscriber;

/**
 * Fail a test run that ends before PHPUnit reports its result.
 *
 * A test or the code it loads can call exit() or die(). That ends the PHP
 * process with status 0 partway through the run, with no summary line, so CI
 * stays green while the remaining test files never run. The guard watches two
 * stretches of a run: loading the test files (including their data providers),
 * from the end of the bootstrap to PHPUnit's "suite loaded" event, and running
 * the tests, from "execution started" to "execution finished". If the process
 * shuts down inside either, it leaves with a failure status and names the cause.
 * Between them, and when PHPUnit only lists tests, nothing is at risk.
 *
 * Only a real run is watched: a script that merely loads the test bootstrap
 * (an isolated probe, for instance) never sees these events and may exit freely.
 */
final class RunCompletionGuard {
	private static bool $armed      = false;
	private static bool $registered = false;
	private static bool $finished   = true;
	private static int $owner       = 0;

	/**
	 * Watch the current run. Call once from a test bootstrap file.
	 *
	 * @return void
	 */
	public static function arm() : void {
		// An end-to-end script loads the test bootstrap on an install without PHPUnit
		if (self::$armed || !class_exists(Facade::class)) {
			return;
		}

		self::$armed = true;

		$facade = Facade::instance();

		try {
			$facade->registerSubscriber(new class () implements BootstrapFinishedSubscriber {
				public function notify(BootstrapFinished $event) : void {
					RunCompletionGuard::watch();
				}
			});
		} catch (EventFacadeIsSealedException) {
			// Parallel runs load the bootstrap after PHPUnit stops taking subscribers.
			// They need no guard: ParaTest fails the run when a worker exits early.
			return;
		}

		$facade->registerSubscriber(new class () implements LoadedSubscriber {
			public function notify(Loaded $event) : void {
				RunCompletionGuard::finish();
			}
		});

		$facade->registerSubscriber(new class () implements ExecutionStartedSubscriber {
			public function notify(ExecutionStarted $event) : void {
				RunCompletionGuard::watch();
			}
		});

		$facade->registerSubscriber(new class () implements ExecutionFinishedSubscriber {
			public function notify(ExecutionFinished $event) : void {
				RunCompletionGuard::finish();
			}
		});
	}

	/**
	 * Start watching a stretch of the run. The shutdown function is added once.
	 *
	 * @return void
	 */
	public static function watch() : void {
		self::$finished = false;
		self::$owner    = (int) getmypid();

		if (!self::$registered) {
			self::$registered = true;

			register_shutdown_function([self::class, 'verify']);
		}
	}

	/**
	 * Record that the watched stretch ended in the way PHPUnit reports.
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

		fwrite(STDERR, "\nThe test run ended before PHPUnit reported its result. A test, a data provider or a test file called exit() or die(), or PHPUnit could not load the tests it was given.\n");

		exit(1);
	}
}
