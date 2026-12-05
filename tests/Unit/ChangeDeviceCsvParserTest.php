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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types=1);

use PHPUnit\Framework\Assert;

require_once dirname(__DIR__, 2) . '/lib/functions.php';

test('cacti_csv_parse_header strips UTF-8 BOM, trims names, and rejects missing id, duplicates, and unknown columns', function (): void {
	Assert::assertTrue(function_exists('cacti_csv_parse_header'), 'cacti_csv_parse_header() must exist');

	$map = [
		'id'          => 'id',
		'description' => 'description',
		'hostname'    => 'hostname',
		'notes'       => 'notes',
	];

	$error  = null;
	$header = cacti_csv_parse_header(["\xEF\xBB\xBFid ", ' description', 'notes'], $map, $error);
	Assert::assertSame(['id', 'description', 'notes'], $header);
	Assert::assertNull($error);

	// First column must be id
	$error = null;
	Assert::assertFalse(cacti_csv_parse_header(['description', 'id'], $map, $error));
	Assert::assertSame("ERROR: the first CSV column must be 'id'.", $error);

	// Duplicate headers rejected
	$error = null;
	Assert::assertFalse(cacti_csv_parse_header(['id', 'description', 'description'], $map, $error));
	Assert::assertSame('ERROR: CSV column names must be unique.', $error);

	// Unknown column rejected
	$error = null;
	Assert::assertFalse(cacti_csv_parse_header(['id', 'bogus'], $map, $error));
	Assert::assertSame("ERROR: Unknown CSV column 'bogus'.", $error);
});

test('cacti_csv_validate_device_row handles commas, quotes, embedded newlines, empty cells, duplicate IDs, and malformed row widths', function (): void {
	Assert::assertTrue(function_exists('cacti_csv_validate_device_row'), 'cacti_csv_validate_device_row() must exist');

	$map = [
		'id'          => 'id',
		'description' => 'description',
		'notes'       => 'notes',
	];
	$header      = ['id', 'description', 'notes'];
	$idValidator = static fn(string $v): bool => ctype_digit($v) && (int) $v > 0;
	$converter   = static fn(string $col, string $val) => ($col === 'description' && $val === 'INVALID') ? false : $val;

	$seenIds = [];
	$fatal   = null;
	$warning = null;

	// Empty row skipped
	$emptyRes = cacti_csv_validate_device_row(['   '], $header, $map, 2, $seenIds, $idValidator, $converter, $fatal, $warning);
	Assert::assertSame(['status' => 'empty'], $emptyRes);
	Assert::assertNull($fatal);

	// Valid row with commas, quotes, embedded newlines, and an empty cell
	$fh = fopen('php://temp', 'r+');
	Assert::assertIsResource($fh);
	fputcsv($fh, ['42', 'Core, "Main" Switch', "Line 1\nLine 2"], ',', '"', '');
	rewind($fh);
	$parsedRow = fgetcsv($fh, 0, ',', '"', '');
	fclose($fh);
	Assert::assertIsArray($parsedRow);

	$validRes = cacti_csv_validate_device_row($parsedRow, $header, $map, 3, $seenIds, $idValidator, $converter, $fatal, $warning);
	Assert::assertSame([
		'status'    => 'ok',
		'device_id' => '42',
		'overrides' => [
			'description' => 'Core, "Main" Switch',
			'notes'       => "Line 1\nLine 2",
		],
	], $validRes);

	// Empty cell preserves existing value (omitted from overrides)
	$sparseRes = cacti_csv_validate_device_row(['43', '', 'Only notes'], $header, $map, 4, $seenIds, $idValidator, $converter, $fatal, $warning);
	Assert::assertSame([
		'status'    => 'ok',
		'device_id' => '43',
		'overrides' => ['notes' => 'Only notes'],
	], $sparseRes);

	// Duplicate ID fails fatally
	$dupRes = cacti_csv_validate_device_row(['42', 'Dup', 'Note'], $header, $map, 5, $seenIds, $idValidator, $converter, $fatal, $warning);
	Assert::assertSame(['status' => 'fatal'], $dupRes);
	Assert::assertSame('ERROR: Duplicate device id on line 5: (42)', $fatal);

	// Malformed row width fails fatally
	$fatal    = null;
	$widthRes = cacti_csv_validate_device_row(['44', 'Only two'], $header, $map, 6, $seenIds, $idValidator, $converter, $fatal, $warning);
	Assert::assertSame(['status' => 'fatal'], $widthRes);
	Assert::assertSame('ERROR: CSV line 6 has 2 field(s); expected 3.', $fatal);

	// Invalid override skips row with warning
	$fatal   = null;
	$warning = null;
	$skipRes = cacti_csv_validate_device_row(['45', 'INVALID', 'Keep'], $header, $map, 7, $seenIds, $idValidator, $converter, $fatal, $warning);
	Assert::assertSame(['status' => 'skip'], $skipRes);
	Assert::assertSame("WARNING: skipping line 7 due to invalid value for column 'description'.", $warning);
});
