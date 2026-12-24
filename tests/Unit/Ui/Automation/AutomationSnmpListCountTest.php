<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

/*
 * The SNMP Options list pages with the total from the count query. Run that
 * query, as written in automation_snmp.php, against three options that each
 * have networks and items attached.
 */
function automation_snmp_list_total(): mixed {
	$source = file_get_contents(dirname(__DIR__, 4) . '/automation_snmp.php');
	expect(preg_match('/\$total_rows = db_fetch_cell\("(SELECT.*?)"\);/s', $source, $match))->toBe(1);

	$pdo = new PDO('sqlite::memory:');
	$pdo->exec('CREATE TABLE automation_snmp (id INTEGER PRIMARY KEY, name TEXT)');
	$pdo->exec('CREATE TABLE automation_networks (id INTEGER PRIMARY KEY, snmp_id INTEGER)');
	$pdo->exec('CREATE TABLE automation_snmp_items (id INTEGER PRIMARY KEY, snmp_id INTEGER)');
	$pdo->exec("INSERT INTO automation_snmp VALUES (1, 'a'), (2, 'b'), (3, 'c')");
	$pdo->exec('INSERT INTO automation_networks VALUES (1, 1), (2, 1), (3, 2)');
	$pdo->exec('INSERT INTO automation_snmp_items VALUES (1, 1), (2, 2), (3, 2), (4, 3)');

	$sql = str_replace('$sql_where', '', $match[1]);

	// db_fetch_cell() returns the first column of the first row
	return $pdo->query($sql)->fetchColumn();
}

test('the SNMP Options list counts every option for paging', function (): void {
	expect((int) automation_snmp_list_total())->toBe(3);
});
