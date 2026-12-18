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

/** Restore shared Cacti globals between Pest test cases. */
abstract class CactiTestCase extends TestCase {
	private array $globalState = [];

	protected function setUp() : void {
		parent::setUp();

		foreach ([
			'config', '_SESSION', '_SERVER', '_GET', '_POST', '_REQUEST', '_COOKIE', '_CACTI_REQUEST',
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
		parent::tearDown();
	}
}
