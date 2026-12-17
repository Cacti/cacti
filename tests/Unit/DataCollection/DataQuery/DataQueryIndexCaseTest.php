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
 * The database ignores upper and lower case in host_snmp_cache. Two rows of a
 * data query that differ only in case must keep their own index.
 */

require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 4) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 4) . '/lib/database.php';
require_once dirname(__DIR__, 4) . '/lib/data_query.php';

beforeEach(function (): void {
	global $database_hostname, $database_port, $database_default, $database_sessions;

	$this->saved = [$database_sessions, $database_hostname, $database_port, $database_default];

	$database_hostname = 'index-case';
	$database_port     = 0;
	$database_default  = 'index-case';

	$db = new PDO('sqlite::memory:');
	$db->exec('CREATE TABLE host_snmp_cache (host_id INTEGER, snmp_query_id INTEGER, field_name TEXT COLLATE NOCASE, field_value TEXT COLLATE NOCASE, snmp_index TEXT COLLATE NOCASE)');
	$db->exec("INSERT INTO host_snmp_cache VALUES (7, 4, 'path', '/data', '1'), (7, 4, 'path', '/Data', '2'), (7, 4, 'path', '/VAR', '3'), (8, 4, 'path', '/DATA', '9')");

	$database_sessions = ["$database_hostname:$database_port:$database_default" => $db];
});

afterEach(function (): void {
	global $database_hostname, $database_port, $database_default, $database_sessions;

	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->saved;
});

it('finds the row with exactly this value first', function (string $value, string $index): void {
	expect(data_query_index('path', $value, 7, 4))->toBe($index);
})->with([['/data', '1'], ['/Data', '2'], ['/DATA', '1'], ['/var', '3']]);

it('finds nothing for an unknown value', function (): void {
	expect((string) data_query_index('path', '/opt', 7, 4))->toBe('');
});
