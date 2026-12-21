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

use Cacti\Console\Text;

/**
 * Lays rows out in columns, the way Cacti's list options print them, but
 * aligned:
 *
 *     Id  Device Template
 *     --  -------------------
 *      1  Cisco Router
 *     12  Generic SNMP Device
 *
 * Columns are two spaces apart and a dashed rule sits under the headings.
 * A column whose values are all numbers is aligned to the right. Values are
 * cleaned of control characters, and line breaks and tabs inside a value
 * become spaces so that every row stays on one line.
 */
final class Table {
	/**
	 * @param list<string>                                        $headings none for a table without a heading
	 * @param iterable<array<array-key, scalar|\Stringable|null>> $rows
	 * @param bool                                                $colour   whether the headings are bold
	 *
	 * @return list<string> the lines, without line ends
	 */
	public static function render(array $headings, iterable $rows, bool $colour = false): array {
		$body = [];

		foreach ($rows as $row) {
			$body[] = array_map(self::cell(...), array_values($row));
		}

		$head    = array_map(self::cell(...), $headings);
		$columns = max(count($head), ...array_map(count(...), [[], ...$body]));
		$widths  = [];
		$numeric = [];

		for ($column = 0; $column < $columns; $column++) {
			$values           = array_column($body, $column);
			$widths[$column]  = max(array_map(mb_strwidth(...), [$head[$column] ?? '', ...$values]));
			$filled           = array_filter($values, static fn (string $value): bool => $value !== '');
			$numeric[$column] = $filled !== [] && array_filter($filled, is_numeric(...)) === $filled;
		}

		$lines = [];

		if ($head !== []) {
			$heading = self::line($head, $widths, []);
			$lines[] = $colour ? Tone::Heading->paint($heading) : $heading;
			$lines[] = implode('  ', array_map(static fn (int $width): string => str_repeat('-', $width), $widths));
		}

		foreach ($body as $row) {
			$lines[] = self::line($row, $widths, $numeric);
		}

		return $lines;
	}

	/**
	 * @param list<string>     $cells
	 * @param array<int, int>  $widths
	 * @param array<int, bool> $right  the columns aligned to the right
	 */
	private static function line(array $cells, array $widths, array $right): string {
		$padded = [];

		foreach ($widths as $column => $width) {
			$cell     = $cells[$column] ?? '';
			$padding  = str_repeat(' ', $width - mb_strwidth($cell));
			$padded[] = ($right[$column] ?? false) ? $padding . $cell : $cell . $padding;
		}

		return rtrim(implode('  ', $padded), ' ');
	}

	private static function cell(mixed $value): string {
		return str_replace(["\r\n", "\n", "\t"], ' ', Text::clean((string) $value));
	}
}
