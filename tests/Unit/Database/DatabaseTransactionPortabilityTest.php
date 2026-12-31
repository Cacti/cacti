<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/lib/database.php';

test('the commit path does not depend on the MariaDB in_transaction variable', function () {
	// MySQL answers "Unknown system variable 'in_transaction'", so the guard
	// was always false there and the commit never ran. SQLite has no such
	// variable either: a commit that still asked for it would throw here.
	$file  = tempnam(sys_get_temp_dir(), 'dbtx');
	$pdo   = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$other = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$pdo->exec('CREATE TABLE t (id INTEGER)');

	expect(db_begin_transaction($pdo))->toBeTrue();
	$pdo->exec('INSERT INTO t VALUES (1)');

	expect($pdo->inTransaction())->toBeTrue()
		->and(db_commit_transaction($pdo))->toBeTrue()
		->and($pdo->inTransaction())->toBeFalse();

	// the commit really happened: a second connection sees the row
	expect((int) $other->query('SELECT COUNT(*) FROM t')->fetchColumn())->toBe(1);

	$pdo   = null;
	$other = null;
	unlink($file);
});

test('PDO reports transaction state identically regardless of engine', function () {
	$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

	expect($pdo->inTransaction())->toBeFalse();

	$pdo->beginTransaction();
	expect($pdo->inTransaction())->toBeTrue();

	expect($pdo->commit())->toBeTrue()
		->and($pdo->inTransaction())->toBeFalse();
});

test('committing without an open transaction is refused rather than fatal', function () {
	$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

	// The guard exists because PDO::commit() throws when nothing is open.
	expect($pdo->inTransaction())->toBeFalse()
		->and(db_commit_transaction($pdo))->toBeFalse();
});
