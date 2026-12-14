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

test('CSV export writer and CLI change_device parser round-trip end-to-end with BOM, commas, quotes, newlines, empty cells, and formulas', function (): void {
	$tmpFile = tempnam(sys_get_temp_dir(), 'cacti_csv_app_');
	Assert::assertIsString($tmpFile);

	$fh = fopen($tmpFile, 'w');
	Assert::assertIsResource($fh);
	fwrite($fh, "\xEF\xBB\xBF");
	cacti_csv_write_row($fh, ['id', 'description', 'notes']);
	cacti_csv_write_row($fh, ['101', 'Edge, "Core" Router', "Line A\nLine B"]);
	cacti_csv_write_row($fh, ['102', '', '-42.5']);
	cacti_csv_write_row($fh, ['103', '=cmd|calc', '+SUM(A1)']);
	fclose($fh);

	$read = fopen($tmpFile, 'r');
	Assert::assertIsResource($read);

	$rawHeader = fgetcsv($read, 0, ',', '"', '');
	Assert::assertIsArray($rawHeader);

	$map = [
		'id'          => 'id',
		'description' => 'description',
		'notes'       => 'notes',
	];
	$headerErr = null;
	$header    = cacti_csv_parse_header($rawHeader, $map, $headerErr);
	Assert::assertSame(['id', 'description', 'notes'], $header);
	Assert::assertNull($headerErr);

	$seenIds = [];
	$rows    = [];
	$line    = 1;
	$idVal   = static fn(string $v): bool => ctype_digit($v) && (int) $v > 0;
	$conv    = static fn(string $col, string $val): string => $val;

	while (($row = fgetcsv($read, 0, ',', '"', '')) !== false) {
		$line++;
		$fatal   = null;
		$warning = null;
		$rows[]  = cacti_csv_validate_device_row($row, $header, $map, $line, $seenIds, $idVal, $conv, $fatal, $warning);
		Assert::assertNull($fatal);
		Assert::assertNull($warning);
	}

	fclose($read);
	unlink($tmpFile);

	Assert::assertCount(3, $rows);
	Assert::assertSame([
		'status'    => 'ok',
		'device_id' => '101',
		'overrides' => [
			'description' => 'Edge, "Core" Router',
			'notes'       => "Line A\nLine B",
		],
	], $rows[0]);
	Assert::assertSame([
		'status'    => 'ok',
		'device_id' => '102',
		'overrides' => [
			'notes' => '-42.5',
		],
	], $rows[1]);
	Assert::assertSame([
		'status'    => 'ok',
		'device_id' => '103',
		'overrides' => [
			'description' => "'=cmd|calc",
			'notes'       => "'+SUM(A1)",
		],
	], $rows[2]);
});
