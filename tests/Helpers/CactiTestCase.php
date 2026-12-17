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
	private array $globalState = [];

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
		foreach ($this->globalState as $name => [$present, $value]) {
			if ($present) {
				$GLOBALS[$name] = $value;
			} else {
				unset($GLOBALS[$name]);
			}
		}

		$this->globalState = [];

		// A child process that shares stdin can leave it non-blocking. A parallel
		// worker waits on stdin for its next test file and stops when a read fails.
		if (defined('STDIN') && is_resource(STDIN)) {
			stream_set_blocking(STDIN, true);
		}

		parent::tearDown();
	}

	/**
	 * Remember globals a test file writes beyond the ones setUp() saves, so
	 * restoreGlobals() can put them back. Call it first in beforeEach(),
	 * before any setup writes them.
	 */
	protected function saveGlobals(string ...$names) : void {
		foreach ($names as $name) {
			$this->savedGlobals[$name] = [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
		}
	}

	/** Put back the globals saveGlobals() remembered; call it in afterEach(). */
	protected function restoreGlobals() : void {
		foreach ($this->savedGlobals as $name => [$present, $value]) {
			if ($present) {
				$GLOBALS[$name] = $value;
			} else {
				unset($GLOBALS[$name]);
			}
		}

		$this->savedGlobals = [];
	}
}
