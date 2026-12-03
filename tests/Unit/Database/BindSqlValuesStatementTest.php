<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace CactiBindSqlValuesUnit;

require_once dirname(__DIR__, 2) . '/Helpers/BindSqlStatements.php';

/*
 * Each row of tests/fixtures/BindSqlValuesStatements.php names a statement in
 * a production file, the variables it reads and the SQL and values it must
 * send. The statement runs unchanged against recording stubs.
 */

/** @return array<string, array{0: array<string, mixed>}> */
function statement_rows() : array {
	$rows = [];

	foreach (require dirname(__DIR__, 2) . '/fixtures/BindSqlValuesStatements.php' as $index => $row) {
		$rows[$row['file'] . ' #' . $index] = [$row];
	}

	return $rows;
}

/** @return array{0: string, 1: array<int, mixed>, 2: string} */
function only_query() : array {
	expect(Recorder::$queries)->toHaveCount(1);
	[$function, $sql, $params] = Recorder::$queries[0];
	expect(substr_count($sql, '?'))->toBe(count($params))
		->and(array_is_list($params))->toBeTrue();

	return [preg_replace('/\s+/', ' ', trim($sql)), $params, $function];
}

beforeEach(function () : void {
	Recorder::reset();
	$this->session = $_SESSION ?? null;
});

afterEach(function () : void {
	if ($this->session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $this->session;
	}
});

test('a converted statement sends its own SQL and binds every value', function (array $row) : void {
	$_SESSION = $row['session'] ?? [];
	run_statements($row['file'], $row['needles'], $row['locals']);

	[$sql, $params, $function] = only_query();
	expect($function)->toBe($row['function'])
		->and($sql)->toBe($row['sql'])
		->and($params)->toBe($row['params']);
})->with(statement_rows());
