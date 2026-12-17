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

/*
 * memory_bytes() reads a php.ini size such as "128M" and memory_readable()
 * prints a byte count. The Utilities page compares the two with the
 * recommended memory limit.
 */

require_once dirname(__DIR__, 3) . '/lib/utility.php';

describe('memory_bytes', function () : void {
	it('converts a size with a unit suffix to bytes', function (string $size, float $expected) : void {
		expect(memory_bytes($size))->toBe($expected);
	})->with([
		'bytes'             => ['1024', 1024.0],
		'kilobytes'         => ['512K', 524288.0],
		'lower case kilo'   => ['512k', 524288.0],
		'megabytes'         => ['128M', 134217728.0],
		'gigabytes'         => ['1G', 1073741824.0],
		'lower case giga'   => ['2g', 2147483648.0],
		'fraction'          => ['1.5M', 1572864.0],
		'surrounding space' => [' 2M ', 2097152.0],
		'no limit'          => ['-1', -1.0],
	]);
});

describe('memory_readable', function () : void {
	it('picks the largest unit that keeps the number at or above one', function (int $bytes, string $expected) : void {
		expect(memory_readable($bytes))->toBe($expected);
	})->with([
		'bytes'      => [512, '512bytes'],
		'just below' => [1023, '1023bytes'],
		'one K'      => [1024, '1K'],
		'half step'  => [1536, '1.5K'],
		'one M'      => [1048576, '1M'],
		'one G'      => [1073741824, '1G'],
		'many G'     => [4 * 1073741824, '4G'],
	]);

	it('reads back what memory_bytes parsed', function (string $size) : void {
		expect(memory_readable(memory_bytes($size)))->toBe($size);
	})->with(['64K', '256M', '2G']);
});
