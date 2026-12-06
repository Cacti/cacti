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

test('cacti_csv_safe guards formulas while preserving negative numbers and empty cells', function (): void {
	Assert::assertSame("'=cmd|' /C calc'!A0", cacti_csv_safe("=cmd|' /C calc'!A0"));
	Assert::assertSame("'+SUM(A1:A2)", cacti_csv_safe('+SUM(A1:A2)'));
	Assert::assertSame("'-1+1", cacti_csv_safe('-1+1'));
	Assert::assertSame("'@SUM(1,2)", cacti_csv_safe('@SUM(1,2)'));
	Assert::assertSame("'\t=1+1", cacti_csv_safe("\t=1+1"));
	Assert::assertSame("'\r=1+1", cacti_csv_safe("\r=1+1"));
	Assert::assertSame("' =1+1", cacti_csv_safe(' =1+1'));
	Assert::assertSame("'\n=1+1", cacti_csv_safe("\n=1+1"));

	// Negative and positive numeric values must round-trip untouched
	Assert::assertSame('-42', cacti_csv_safe(-42));
	Assert::assertSame('-3.14', cacti_csv_safe('-3.14'));
	Assert::assertSame(' -12.5', cacti_csv_safe(' -12.5'));
	Assert::assertSame('', cacti_csv_safe(''));
	Assert::assertNull(cacti_csv_safe(null));
});

test('cacti_csv_write_row encodes commas, quotes, embedded newlines, empty cells, formulas, and negative numbers', function (): void {
	Assert::assertTrue(function_exists('cacti_csv_write_row'), 'cacti_csv_write_row() must exist');

	$fh = fopen('php://temp', 'r+');
	Assert::assertIsResource($fh);

	cacti_csv_write_row($fh, [
		'core,switch',
		'say "hello"',
		"line1\nline2",
		'',
		'=1+1',
		'-99.5',
	]);

	rewind($fh);
	$raw = stream_get_contents($fh);
	Assert::assertIsString($raw);
	rewind($fh);
	$parsed = fgetcsv($fh, 0, ',', '"', '');
	fclose($fh);

	Assert::assertSame([
		'core,switch',
		'say "hello"',
		"line1\nline2",
		'',
		"'=1+1",
		'-99.5',
	], $parsed);
});
