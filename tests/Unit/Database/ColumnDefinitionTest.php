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

require_once dirname(__DIR__, 3) . '/lib/database.php';

it('preserves column attributes across add, change and table updates', function (array $attributes, string $expected) : void {
	expect(db_column_definition_prefix(['name' => 'field'] + $attributes))->toBe($expected);
})->with([
	'no type'            => [[], '`field`'],
	'required'           => [['type' => 'int', 'unsigned' => true, 'NULL' => false], '`field` int unsigned NOT NULL'],
	'nullable'           => [['type' => 'text', 'NULL' => true], '`field` text default NULL'],
	'explicit zero'      => [['type' => 'int', 'NULL' => true, 'default' => 0], '`field` int'],
	'timestamp default'  => [['type' => 'timestamp', 'NULL' => true, 'default' => 'CURRENT_TIMESTAMP'], '`field` timestamp'],
]);
