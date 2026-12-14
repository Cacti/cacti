<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 +-------------------------------------------------------------------------+
 */


$root = dirname(__DIR__, 3);

/** Column and key names from one CREATE TABLE statement. */
function installer_boost_table_shape(string $sql, string $table) : array {
	expect(preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`' . $table . '` \((.*?)\)\s*ENGINE/s', $sql, $match))->toBe(1);
	preg_match_all('/^\s*(?:`(\w+)`\s+(\w+)|(PRIMARY KEY|KEY `\w+`)\s*\(([^)]*)\))/m', $match[1], $lines, PREG_SET_ORDER);

	return array_map(fn ($l) => strtolower(preg_replace('/\s+/', '', isset($l[3]) ? $l[3] . $l[4] : $l[1] . ' ' . $l[2])), $lines);
}

test('the 1.2.32 migration owns the Boost run-time table definitions', function () use ($root) {
	$upgrade   = file_get_contents($root . '/install/upgrades/1_2_32.php');
	$installer = file_get_contents($root . '/lib/installer.php');
	$schema    = file_get_contents($root . '/cacti.sql');

	expect($upgrade)->toContain('upgrade_1_2_32_boost_tables();')
		->and($installer)->not->toContain('CREATE TABLE IF NOT EXISTS `poller_output_boost_');

	foreach (['poller_output_boost_local_data_ids', 'poller_output_boost_failures'] as $table) {
		expect(installer_boost_table_shape($upgrade, $table))->toBe(installer_boost_table_shape($schema, $table));
	}
});

/** Normalised column definitions of one CREATE TABLE for $table. */
function installer_boost_column_definitions(string $sql, string $table) : array {
	expect(preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`?' . $table . '`? \((.*?)\)\s*ENGINE/s', $sql, $match))->toBe(1);

	$columns = array();

	foreach (preg_split('/,\s*\n/', $match[1]) as $line) {
		$line = strtolower(trim(str_replace(array('`', "\\'"), array('', "'"), $line)));

		if ($line !== '' && !preg_match('/^(primary|unique|key|index)\b/', $line)) {
			$columns[] = preg_replace(array('/\s+/', "/default '(\\d+)'/"), array(' ', 'default $1'), $line);
		}
	}

	return $columns;
}

test('Boost recreates its work table with the cacti.sql column definitions', function () use ($root) {
	$boost  = file_get_contents($root . '/poller_boost.php');
	$schema = file_get_contents($root . '/cacti.sql');

	expect(installer_boost_column_definitions($boost, 'poller_output_boost_local_data_ids'))
		->toBe(installer_boost_column_definitions($schema, 'poller_output_boost_local_data_ids'));
});
