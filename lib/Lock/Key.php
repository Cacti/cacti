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

namespace Cacti\Lock;

use Cacti\Lock\Exception\LockMisuse;

/**
 * The name of a lock together with a token that tells this claim apart from
 * every other claim on the same name.
 *
 * Backends record the token so that only the claimant can extend or give
 * back what it holds. Keys are compared by identity; a backend that needs
 * per-claim state keeps it in its own map keyed by the Key object.
 */
final readonly class Key {
	private function __construct(public string $name, public string $token) {
	}

	/**
	 * A new claim on $name with a fresh 32-character hexadecimal token.
	 */
	public static function named(string $name) : self {
		if ($name === '') {
			throw new LockMisuse('A lock needs a name.');
		}

		return new self($name, bin2hex(random_bytes(16)));
	}
}
