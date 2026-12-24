<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The import results list each dependency by its friendly name, which
 * hash_to_friendly_name() reads from the table of the dependency's type.
 */

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/lib/import.php';

beforeEach(function (): void {
	$conn = FakeMySQLPDO::forCurrentSession();
	$conn->exec('CREATE TABLE data_source_profiles (id INTEGER PRIMARY KEY, hash TEXT, name TEXT)');
	$conn->exec("INSERT INTO data_source_profiles VALUES (1, '" . str_repeat('e', 32) . "', 'Five Minute <Collection>')");

	$GLOBALS['hash_type_codes']     = ['data_source_profile' => '18'];
	$GLOBALS['cacti_version_codes'] = [CACTI_VERSION => '0101'];
});

test('a data source profile dependency is named from the profile table', function (): void {
	expect(hash_to_friendly_name('hash_180101' . str_repeat('e', 32), false))->toBe('Five Minute &lt;Collection&gt;');
});
