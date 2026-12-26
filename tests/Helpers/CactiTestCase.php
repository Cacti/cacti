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

use PHPUnit\Framework\TestCase;

/** Restore shared Cacti state after Pest's file-level teardown. */
abstract class CactiTestCase extends TestCase {
	/** @var array<string, array{bool, mixed}> */
	private array $globalState = [];

	/** @var array<string, array{bool, mixed}> */
	private array $savedGlobals = [];

	protected function setUp() : void {
		parent::setUp();

		// A previous session or cached setting can change which realm or
		// database a test consults. Preserve absent globals as well as values.
		foreach ([
			'config', '_SESSION', '_SERVER', '_GET', '_POST', '_REQUEST', '_COOKIE', '_CACTI_REQUEST',
			'hash_type_codes', 'cacti_version_codes',
			'database_sessions', 'database_hostname', 'database_port', 'database_default',
		] as $name) {
			$this->globalState[$name] = [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
		}
	}

	protected function tearDown() : void {
		// Pest runs file-level afterEach hooks before calling this method in finally.
		$this->restoreGlobals();
		$this->restoreState($this->globalState);
		$this->globalState = [];

		// A child process that shares stdin can leave it non-blocking. A parallel
		// worker waits on stdin for its next test file and stops when a read fails.
		if (defined('STDIN') && is_resource(STDIN)) {
			stream_set_blocking(STDIN, true);
		}

		parent::tearDown();
	}

	/**
	 * Save additional globals before the first test setup writes them.
	 * tearDown() restores them after file cleanup, including absent keys.
	 *
	 * @param string ...$names Keys in $GLOBALS without the leading dollar sign.
	 */
	protected function saveGlobals(string ...$names) : void {
		foreach ($names as $name) {
			$this->savedGlobals[$name] = [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
		}
	}

	/** Restore extra globals early when a test needs to observe the original state. */
	protected function restoreGlobals() : void {
		$this->restoreState($this->savedGlobals);
		$this->savedGlobals = [];
	}

	/** @param array<string, array{bool, mixed}> $state Presence and value before setup. */
	private function restoreState(array $state) : void {
		foreach ($state as $name => [$present, $value]) {
			if ($present) {
				$GLOBALS[$name] = $value;
			} else {
				unset($GLOBALS[$name]);
			}
		}
	}
}
