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
*/

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/include/global.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 2) . '/Helpers/BufferedPDOStatement.php';

function plugin_realm_filename_setup(string $plugin, string $file): bool {
	return api_plugin_register_realm($plugin, $file, 'Filename fixture', false);
}

beforeEach()->saveGlobals(
	'database_total_queries', 'database_log', 'database_last_error', 'affected_rows', 'error_logged'
);

test('plugin realm registration retains quoted filenames and existing realm IDs (#7968)', function ($file, $unrelated = null) {
	$db = new FakeMySQLPDO();
	$db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [BufferedPDOStatement::class, []]);
	$db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$db->exec('CREATE TABLE plugin_realms (id INTEGER PRIMARY KEY, plugin TEXT, file TEXT, display TEXT)');
	$db->exec('CREATE TABLE poller (id INTEGER, last_status TEXT, disabled TEXT)');

	if ($unrelated !== null) {
		$db->prepare('INSERT INTO plugin_realms VALUES (6, ?, ?, ?)')->execute(['realm_fixture', $unrelated, 'Unrelated']);
	}
	$db->prepare('INSERT INTO plugin_realms VALUES (7, ?, ?, ?)')->execute(['realm_fixture', $file, 'Old caption']);
	$GLOBALS['database_hostname']      = 'realm-filename-test';
	$GLOBALS['database_port']          = 0;
	$GLOBALS['database_default']       = 'realm-filename-test';
	$GLOBALS['database_sessions']      = ['realm-filename-test:0:realm-filename-test' => $db];
	$GLOBALS['database_total_queries'] = 0;
	expect(plugin_realm_filename_setup('realm_fixture', $file))->toBeTrue();
	$realms = $db->query('SELECT id, file, display FROM plugin_realms')->fetchAll(PDO::FETCH_ASSOC);
	expect($realms)->toHaveCount($unrelated === null ? 1 : 2);
	$target = $db->query('SELECT id, file, display FROM plugin_realms WHERE id = 7')->fetchAll(PDO::FETCH_ASSOC)[0];
	expect((int) $target['id'])->toBe(7);
	expect($target['file'])->toBe($file);
	expect($target['display'])->toBe('Filename fixture');

	if ($unrelated !== null) {
		$other = $db->query('SELECT file, display FROM plugin_realms WHERE id = 6')->fetchAll(PDO::FETCH_ASSOC)[0];
		expect($other['file'])->toBe($unrelated);
		expect($other['display'])->toBe('Unrelated');
	}
})->with([
	'index.php',
	'quote"file.php',
	"quote'file.php",
	'quote"file.php,other.php',
	['foo_bar.php', 'other.php,fooXbar.php'],
	['foo%bar.php', 'other.php,fooZZbar.php'],
	['bang!file.php,third.php', 'other.php,bangfile.php'],
]);
