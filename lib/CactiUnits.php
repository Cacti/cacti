<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

/** Localized measurement labels for display after the caller has obtained a sample. */
final class CactiUnits {
	private const PREFIXES = [
		'SI'  => ['', 'k', 'M', 'G', 'T', 'P', 'E', 'Z', 'Y'],
		'IEC' => ['', 'Ki', 'Mi', 'Gi', 'Ti', 'Pi', 'Ei', 'Zi', 'Yi']
	];

	/**
	 * Format a reading without changing its raw value or converting bits to bytes.
	 *
	 * @param mixed  $value     Numeric sample. Missing and non-finite samples display as Unknown.
	 * @param string $unit      B, B/s or bit/s for scalable measurements. s, ms, us and % retain their input unit.
	 * @param int    $precision Fractional digits (0 to 9), rounded halfway away from zero.
	 * @param string $scale     SI (1000) or IEC (1024). Fixed units require SI.
	 *
	 * @return string Plain text using the active Cacti locale.
	 *
	 * @throws InvalidArgumentException For unsupported units, scales or precision.
	 */
	public static function format(mixed $value, string $unit, int $precision, string $scale): string {
		$scalable = in_array($unit, ['B', 'B/s', 'bit/s'], true);

		if (!isset(self::PREFIXES[$scale]) || $precision < 0 || $precision > 9) {
			throw new InvalidArgumentException('Invalid measurement scale or precision');
		}

		if (!$scalable && ($scale !== 'SI' || !in_array($unit, ['s', 'ms', 'us', '%'], true))) {
			throw new InvalidArgumentException('Invalid measurement unit for this scale');
		}

		if (!is_numeric($value) || !is_finite((float) $value)) {
			return __('Unknown');
		}

		$number   = (float) $value;
		$prefixes = self::PREFIXES[$scale];
		$base     = $scale === 'SI' ? 1000 : 1024;
		$index    = 0;

		// Advance when rounding would display e.g. 1000 kB. Scale the unrounded value.
		while ($scalable && isset($prefixes[$index + 1]) && abs(round($number, $precision)) >= $base) {
			$number /= $base;
			$index++;
		}

		$rounded = round($number, $precision);
		$symbol  = $unit === 'us' ? 'µs' : $unit;

		return number_format_i18n($rounded == 0 ? 0 : $rounded, $precision, 0) . ' ' . $prefixes[$index] . $symbol;
	}
}
