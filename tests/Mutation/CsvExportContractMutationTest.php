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

test('CSV exporter uses cacti_csv_write_row rather than manual quote concatenation', function (string $file): void {
	$src = file_get_contents(dirname(__DIR__, 2) . '/' . $file);

	expect($src)->toBeString()
		->and($src)->toContain('cacti_csv_write_row(');
})->with([
	'automation_devices.php',
	'graph_xport.php',
	'color.php',
	'host.php',
]);

test('graph_xport.php no longer defines graph_xport_csv_cell', function (): void {
	$gx = file_get_contents(dirname(__DIR__, 2) . '/graph_xport.php');

	expect($gx)->toBeString()
		->and($gx)->not->toContain('graph_xport_csv_cell');
});
