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

test('CSV export writer round-trips discovery/color/graph/host style rows through temp stream with fgetcsv', function (): void {
	$tmpFile = tempnam(sys_get_temp_dir(), 'cacti_csv1231_');
	Assert::assertIsString($tmpFile);

	$fh = fopen($tmpFile, 'w');
	Assert::assertIsResource($fh);
	cacti_csv_write_row($fh, ['Host', 'IP', 'System Description', 'Metric']);
	cacti_csv_write_row($fh, ['core,sw01', '2001:db8::1', "Cisco \"IOS\"\nLine2", '-12.34']);
	cacti_csv_write_row($fh, ['host02', '', '=1+1', '']);
	fclose($fh);

	$read = fopen($tmpFile, 'r');
	Assert::assertIsResource($read);
	$rows = [];
	while (($row = fgetcsv($read, 0, ',', '"', '')) !== false) {
		$rows[] = $row;
	}
	fclose($read);
	unlink($tmpFile);

	Assert::assertCount(3, $rows);
	Assert::assertSame(['Host', 'IP', 'System Description', 'Metric'], $rows[0]);
	Assert::assertSame(['core,sw01', '2001:db8::1', "Cisco \"IOS\"\nLine2", '-12.34'], $rows[1]);
	Assert::assertSame(['host02', '', "'=1+1", ''], $rows[2]);
});
