<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Hardening guard: the MySQL PDO connection disables stacked (multi-)
 * statements, so a SQL injection into an unparameterised query cannot append
 * a second statement (e.g. UPDATE settings -> path_rrdtool -> command
 * execution). Any resequencing that used "SET @seq = 0; UPDATE ..." must run
 * the SET and the UPDATE as separate db_execute() calls instead.
 */

$src = static fn (string $rel): string => file_get_contents(dirname(__DIR__, 4) . "/" . $rel);

test('db_connect_real disables MySQL multi-statements', function () use ($src) {
	expect($src('lib/database.php'))->toMatch('/ATTR_MULTI_STATEMENTS[^\n]*\]\s*=\s*false/');
});

test('resequencing no longer stacks SET and UPDATE in one statement', function () use ($src) {
	foreach (array('tree.php', 'data_queries.php') as $file) {
		$code = $src($file);

		expect($code)->not->toContain('SET @seq = 0; UPDATE')
			->and($code)->not->toContain("SET @seq = 0;\n");

		if (strpos($code, '@seq') !== false) {
			expect($code)->toContain("db_execute('SET @seq := 0')");
		}
	}
});
