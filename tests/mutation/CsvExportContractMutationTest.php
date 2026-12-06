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

test('all CSV exporters use cacti_csv_write_row rather than manual quote concatenation', function (): void {
	$root = dirname(__DIR__, 2);

	foreach (['automation_devices.php', 'graph_xport.php', 'color.php', 'host.php'] as $file) {
		$src = file_get_contents($root . '/' . $file);
		Assert::assertIsString($src);
		Assert::assertStringContainsString('cacti_csv_write_row(', $src, "$file must use cacti_csv_write_row()");
	}

	$gx = file_get_contents($root . '/graph_xport.php');
	Assert::assertIsString($gx);
	Assert::assertStringNotContainsString('graph_xport_csv_cell', $gx);
});
