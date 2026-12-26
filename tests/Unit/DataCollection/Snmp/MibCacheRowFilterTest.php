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
 * MibCache::exists() returns the table entry OID so select() can build its
 * row filter from it. The method was declared ': bool', which coerced the OID
 * to true, so every row filter began with '1.' instead of the entry OID. The
 * pattern '1.%.<index>' matches unrelated cache rows, so a row lookup such as
 * the one behind the poller runtime notification returned wrong values. These
 * tests drive the real class against an in-memory table.
 */

require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 4) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 4) . '/lib/database.php';
require_once dirname(__DIR__, 4) . '/lib/mib_cache.php';

/**
 * Records the parameters bound to each statement the test connection runs.
 */
class MibCacheRowFilterStatement extends PDOStatement {
	/** @var array<int, array<int, mixed>> */
	public static array $bound = [];

	/**
	 * PDO creates the statement; nothing to initialise here.
	 */
	protected function __construct() {
	}

	/**
	 * Remember the bound parameters, then run the statement.
	 *
	 * @param array<int, mixed>|null $params the values bound to the placeholders
	 *
	 * @return bool whether the statement ran
	 */
	public function execute(?array $params = null) : bool {
		self::$bound[] = $params ?? [];

		return parent::execute($params);
	}
}

/**
 * Seed one CACTI-MIB style table with two columns and two rows.
 *
 * @param PDO $conn the in-memory connection to seed
 *
 * @return void
 */
function mib_cache_row_filter_seed(PDO $conn) : void {
	$conn->exec('CREATE TABLE snmpagent_cache (oid TEXT PRIMARY KEY, name TEXT, mib TEXT, type TEXT,
		otype TEXT, kind TEXT, "max-access" TEXT, value TEXT)');

	$rows = [
		['1.3.6.1.4.1.23925.1.2', 'cactiApplPollerTable', 'SEQUENCE OF', ''],
		['1.3.6.1.4.1.23925.1.2.1', 'cactiApplPollerEntry', 'SEQUENCE', ''],
		['1.3.6.1.4.1.23925.1.2.1.1', 'cactiApplPollerIndex', 'Integer32', ''],
		['1.3.6.1.4.1.23925.1.2.1.2', 'cactiApplPollerHostname', 'DisplayString', ''],
		['1.3.6.1.4.1.23925.1.2.1.1.1', 'cactiApplPollerIndex', 'Integer32', '1'],
		['1.3.6.1.4.1.23925.1.2.1.2.1', 'cactiApplPollerHostname', 'DisplayString', 'main'],
		['1.3.6.1.4.1.23925.1.2.1.1.2', 'cactiApplPollerIndex', 'Integer32', '2'],
		['1.3.6.1.4.1.23925.1.2.1.2.2', 'cactiApplPollerHostname', 'DisplayString', 'remote'],
	];

	$insert = $conn->prepare('INSERT INTO snmpagent_cache (oid, name, mib, type, value) VALUES (?, ?, ?, ?, ?)');

	foreach ($rows as [$oid, $name, $type, $value]) {
		$insert->execute([$oid, $name, 'CACTI-MIB', $type, $value]);
	}

	MibCacheRowFilterStatement::$bound = [];
}

beforeEach(function () {
	global $database_hostname, $database_port, $database_default, $database_sessions;

	$this->db_globals = [$database_sessions, $database_hostname, $database_port, $database_default];

	$database_hostname = 'unit-local';
	$database_port     = 0;
	$database_default  = 'unit-local';

	$this->conn = new PDO('sqlite::memory:');
	$this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	$this->conn->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MibCacheRowFilterStatement::class]);
	mib_cache_row_filter_seed($this->conn);

	$database_sessions = ["$database_hostname:$database_port:$database_default" => $this->conn];
});

// Put the real db_* globals back so later tests in the run do not hit this sqlite handle.
afterEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->db_globals;
});

test('a whole-row select filters on the table entry OID and returns that row', function () {
	$mc = new MibCache();

	$row = $mc->table('cactiApplPollerTable')->row('2')->select();

	expect(end(MibCacheRowFilterStatement::$bound))->toBe(['1.3.6.1.4.1.23925.1.2.1.%.2'])
		->and($row)->toBe([
			'cactiApplPollerIndex'    => '2',
			'cactiApplPollerHostname' => 'remote',
		]);
});

test('a single-column select filters on the table entry OID', function () {
	$mc = new MibCache();

	$value = $mc->table('cactiApplPollerTable')->row('1')->select('cactiApplPollerHostname');

	expect(end(MibCacheRowFilterStatement::$bound))->toBe(['cactiApplPollerHostname', '1.3.6.1.4.1.23925.1.2.1.%.1'])
		->and($value)->toBe('main');
});

test('a column-list select filters on the table entry OID', function () {
	$mc = new MibCache();

	$values = $mc->table('cactiApplPollerTable')->row('2')->select(['cactiApplPollerHostname']);

	expect(end(MibCacheRowFilterStatement::$bound))->toBe(['cactiApplPollerHostname', '1.3.6.1.4.1.23925.1.2.1.%.2'])
		->and($values)->toBe(['cactiApplPollerHostname' => 'remote']);
});

test('a row that is not cached selects nothing', function () {
	$mc = new MibCache();

	expect($mc->table('cactiApplPollerTable')->row('9')->select())->toBeFalse();
});
