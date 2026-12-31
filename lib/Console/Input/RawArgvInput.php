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

namespace Cacti\Console\Input;

/**
 * Inspect argv without interpreting options that belong to legacy scripts.
 */
final class RawArgvInput {
	/**
	 * @param array<string, mixed> $server
	 *
	 * @return list<string>
	 */
	public static function arguments(array $server): array {
		return array_values($server['argv'] ?? []);
	}

	/**
	 * Where the command name stands among $words; their number when there is none.
	 *
	 * @param list<string> $words
	 */
	public static function position(array $words): int {
		foreach ($words as $position => $word) {
			if (!str_starts_with($word, '-')) {
				return $position;
			}
		}

		return count($words);
	}

	/**
	 * Whether one of bin/cacti's own options stands before any "--".
	 *
	 * It counts wherever it stands and whatever else is wrong. The short form
	 * counts when it begins a word, as in "-Vq".
	 *
	 * @param list<string> $words
	 */
	public static function given(array $words, string $long, ?string $short = null): bool {
		foreach ($words as $word) {
			if ($word === '--') {
				return false;
			}

			if ($word === $long || str_starts_with($word, $long . '=') || ($short !== null && str_starts_with($word, $short))) {
				return true;
			}
		}

		return false;
	}
}
