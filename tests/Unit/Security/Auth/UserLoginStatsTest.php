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

/*
 * The readers of user_log: the sign-in counts of scripts/cacti_user_stats.php,
 * Last Login in User Management and the User Log purge, each with its own
 * queries run on rows in SQLite. The User Log shows 0 as Failed, 1 as Success -
 * Password, 2 as Success - Token and 3 as Success - Password Change.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';
require_once dirname(__DIR__, 3) . '/Helpers/Sqlite.php';

/**
 * Run one of the script's counting queries.
 *
 * @param string                           $variable The variable the script stores the count in.
 * @param array<int, array{int, int, int}> $rows     Rows of [user id, result, seconds ago].
 *
 * @return int The count.
 */
function user_stats_count(string $variable, array $rows) : int {
	$source = (string) file_get_contents(dirname(__DIR__, 4) . '/scripts/cacti_user_stats.php');

	expect(preg_match('/^\$' . $variable . ' = db_fetch_cell\("(.*?)"\);/ms', $source, $query))->toBe(1);

	$pdo = cacti_test_sqlite_connection([PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	cacti_test_sqlite_create_function($pdo, 'UNIX_TIMESTAMP', static fn (?int $time = null) : int => $time ?? time());
	$pdo->exec('CREATE TABLE user_log (user_id INTEGER, result INTEGER, time INTEGER)');

	foreach ($rows as [$user_id, $result, $age]) {
		$pdo->prepare('INSERT INTO user_log VALUES (?, ?, ?)')->execute([$user_id, $result, time() - $age]);
	}

	return (int) $pdo->query(strtr($query[1], ['$active_interval' => '600']))->fetchColumn();
}

test('a failed sign-in is counted whether or not its account is known', function (int $user_id) : void {
	expect(user_stats_count('user_logins_invalid', [[$user_id, 0, 10]]))->toBe(1)
		->and(user_stats_count('user_logins_valid', [[$user_id, 0, 10]]))->toBe(0);
})->with(['unknown account' => [0], 'wrong password or code' => [7]]);

test('a sign-in with a password or a token is counted as valid', function (int $result) : void {
	expect(user_stats_count('user_logins_valid', [[7, $result, 10]]))->toBe(1)
		->and(user_stats_count('user_logins_invalid', [[7, $result, 10]]))->toBe(0);
})->with([1, 2]);

test('a password change is neither', function (int $user_id) : void {
	expect(user_stats_count('user_logins_invalid', [[$user_id, 3, 10]]))->toBe(0)
		->and(user_stats_count('user_logins_valid', [[$user_id, 3, 10]]))->toBe(0);
})->with([0, 7]);

test('only the last ten minutes are counted', function () : void {
	expect(user_stats_count('user_logins_invalid', [[7, 0, 590], [7, 0, 700]]))->toBe(1);
});

test('Last Login is the last sign-in, not a failure or a password change', function () : void {
	$source = (string) file_get_contents(dirname(__DIR__, 4) . '/user_admin.php');

	// the row count and the list must agree, or the pages of the list do not
	expect(preg_match_all('/SELECT user_id, MAX\(time\) AS time\s+FROM user_log.*?GROUP BY user_id/s', $source, $queries))->toBe(2);

	$pdo = cacti_test_sqlite_connection([PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$pdo->exec('CREATE TABLE user_log (user_id INTEGER, result INTEGER, time INTEGER);
		INSERT INTO user_log VALUES (7, 1, 10), (7, 2, 20), (7, 0, 30), (7, 3, 40), (8, 0, 50)');

	foreach ($queries[0] as $query) {
		expect($pdo->query($query)->fetchAll(PDO::FETCH_NUM))->toBe([[7, 20]]);
	}
});

test('a purge keeps only the last sign-in of each kind', function () : void {
	$rows = [[7, 1, 1], [7, 1, 2], [7, 2, 3], [7, 2, 4], [7, 0, 5], [7, 3, 6], [7, 3, 7], [0, 3, 8], [9, 1, 9]];

	expect(cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/UserLogPurgeProbe.php', [json_encode($rows, JSON_THROW_ON_ERROR)])['rows'])
		->toBe([[7, 1, 2], [7, 2, 4]]);
});
