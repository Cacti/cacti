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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Built-in resources for the backup plugin: the list of Cacti backups, for
 * example to check from monitoring that a recent backup exists.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_backup() : array {
	$r = [];

	$r['backups'] = [
		'title'       => 'Backups',
		'description' => 'Cacti backups taken by the backup plugin.',
		'realm'       => ['backups.php'],
		'from'        => 'backups AS b',
		'id'          => 'b.id',
		'fields'      => [
			'id'          => ['sql' => 'b.id',          'type' => 'int',      'description' => 'Backup id.'],
			'filename'    => ['sql' => 'b.filename',    'type' => 'string',   'description' => 'Archive file name.', 'search' => true],
			'dirname'     => ['sql' => 'b.dirname',     'type' => 'string',   'description' => 'Directory.'],
			'type'        => ['sql' => 'b.type',        'type' => 'string',   'description' => 'Backup type.'],
			'version'     => ['sql' => 'b.version',     'type' => 'string',   'description' => 'Cacti version backed up.'],
			'filesize'    => ['sql' => 'b.filesize',    'type' => 'int',      'description' => 'Size, bytes.'],
			'backup_date' => ['sql' => 'b.backup_date', 'type' => 'datetime', 'description' => 'Backup time.'],
		],
		'default_sort' => '-backup_date',
	];

	return [
		'tag'       => 'Backup',
		'resources' => $r,
	];
}
