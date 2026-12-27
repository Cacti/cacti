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
 * Issue #9245: since the permission structure was nested by database (#5866),
 * db_get_permissions() looked each granted privilege up among the database
 * names, so only a grant of ALL was ever found by db_has_permissions().
 */

require_once dirname(__DIR__, 2) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/database.php';

/**
 * A connection whose "SHOW GRANTS FOR CURRENT_USER" returns the given grants.
 */
function db_permissions_grants_connection(array $grants) : PDO {
	$conn = new class ('sqlite::memory:') extends PDO {
		public array $grants = [];

		#[\ReturnTypeWillChange]
		public function prepare(string $query, array $options = []) {
			if (stripos($query, 'SHOW GRANTS') === 0) {
				$rows = array_map(fn ($g) => 'SELECT ' . $this->quote($g) . ' AS grants', $this->grants);

				$query = implode(' UNION ALL ', $rows);
			}

			return parent::prepare($query, $options);
		}
	};

	$conn->grants = $grants;

	return $conn;
}

beforeEach(function () {
	global $database_default;

	$this->previous_db = $database_default ?? null;
	$database_default  = 'cacti';
});

afterEach(function () {
	global $database_default;

	$database_default = $this->previous_db;
});

it('finds each privilege of a plain database grant (#9245)', function () {
	$conn = db_permissions_grants_connection([
		'GRANT USAGE ON *.* TO `cactiuser`@`localhost`',
		'GRANT SELECT, INSERT, ALTER, DROP, LOCK TABLES ON `cacti`.* TO `cactiuser`@`localhost`',
	]);

	expect(db_has_permissions('INSERT', false, true, $conn))->toBeTrue()
		->and(db_has_permissions(['ALTER', 'DROP', 'INSERT', 'LOCK TABLES'], false, true, $conn))->toBeTrue()
		->and(db_has_permissions('CREATE', false, true, $conn))->toBeFalse();
});

it('does not treat one missing privilege as a match for the rest', function () {
	$conn = db_permissions_grants_connection([
		'GRANT SELECT ON `cacti`.* TO `cactiuser`@`localhost`',
	]);

	expect(db_has_permissions('SELECT', false, true, $conn))->toBeTrue()
		->and(db_has_permissions('INSERT', false, true, $conn))->toBeFalse();
});

it('still reports every privilege for ALL PRIVILEGES', function () {
	$conn = db_permissions_grants_connection([
		'GRANT ALL PRIVILEGES ON `cacti`.* TO `cactiuser`@`localhost`',
	]);

	expect(db_has_permissions(['ALTER', 'CREATE', 'INSERT'], false, true, $conn))->toBeTrue();
});

it('does not count a table-level grant as a database-wide one', function () {
	$conn = db_permissions_grants_connection([
		'GRANT INSERT ON `cacti`.`host` TO `cactiuser`@`localhost`',
	]);

	$perms = db_get_permissions(true, true, $conn);

	expect(db_has_permissions('INSERT', false, true, $conn))->toBeFalse()
		->and($perms['cacti'])->toHaveKey('INSERT ON host');
});

it('applies a global grant to the cacti database', function () {
	$conn = db_permissions_grants_connection([
		'GRANT SELECT, INSERT ON *.* TO `cactiuser`@`localhost`',
	]);

	expect(db_has_permissions('INSERT', false, true, $conn))->toBeTrue();
});

it('keeps the cacti privileges when ALL is granted on another database', function () {
	$conn = db_permissions_grants_connection([
		'GRANT ALL PRIVILEGES ON `mysql`.* TO `cactiuser`@`localhost`',
		'GRANT SELECT ON `cacti`.* TO `cactiuser`@`localhost`',
	]);

	expect(db_has_permissions('SELECT', false, true, $conn))->toBeTrue()
		->and(db_has_permissions('INSERT', false, true, $conn))->toBeFalse();
});
