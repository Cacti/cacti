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
 * get_item(), get_sequence(), item_belongs_to_parent() and the move_item_*()
 * functions put table and column names into their SQL, where they cannot be
 * bound. A name that is not a plain identifier must not reach the database, and
 * a filter that cannot be applied must not select or change the rows of another
 * group.
 */

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/lib/functions.php';
require_once dirname(__DIR__, 4) . '/lib/database.php';

beforeEach(function () : void {
	$this->sessions = $GLOBALS['database_sessions'] ?? [];

	$this->db = new class() extends FakeMySQLPDO {
		/** @var list<string> */
		public array $statements = [];

		public function prepare(string $query, array $options = []) : PDOStatement|false {
			$this->statements[] = (string) preg_replace('/\s+/', ' ', trim($query));

			return parent::prepare($query, $options);
		}
	};

	// group 1 holds ids 1 to 3 and group 2 holds ids 4 and 5
	$this->db->exec('CREATE TABLE seq_items (id INTEGER, grp INTEGER, sequence INTEGER)');
	$this->db->exec('INSERT INTO seq_items VALUES (1, 1, 1), (2, 1, 2), (3, 1, 3), (4, 2, 4), (5, 2, 5)');

	$this->order = fn () : array => array_map('intval', $this->db->query('SELECT id, sequence FROM seq_items ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR));

	$GLOBALS['database_sessions'][$GLOBALS['database_hostname'] . ':' . $GLOBALS['database_port'] . ':' . $GLOBALS['database_default']] = $this->db;
});

afterEach(function () : void {
	$GLOBALS['database_sessions'] = $this->sessions;
});

dataset('unsafe identifiers', [
	'a second statement' => 'seq_items; DELETE FROM seq_items',
	'a comment'          => 'seq_items -- ',
	'a subquery'         => '(SELECT 1)',
	'a backtick'         => 'seq_items`',
	'a qualified name'   => 'other.seq_items',
	'an empty name'      => ''
]);

dataset('moves', ['move_item_down', 'move_item_up']);

test('an unsafe table name never reaches the database', function (string $name) : void {
	expect(get_item($name, 'sequence', 2, ['grp' => 1], 'next'))->toBe(2)
		->and(get_sequence(0, 'sequence', $name, ['grp' => 1]))->toBe(0)
		->and(get_sequence(2, 'sequence', $name, ['grp' => 1]))->toBe(0)
		->and(item_belongs_to_parent($name, 2, ['grp' => 1], 'mismatch'))->toBeFalse()
		->and($this->db->statements)->toBe([]);
})->with('unsafe identifiers');

test('an unsafe column name never reaches the database', function (string $name) : void {
	expect(get_item('seq_items', $name, 2, ['grp' => 1], 'next'))->toBe(2)
		->and(get_sequence(0, $name, 'seq_items', ['grp' => 1]))->toBe(0)
		->and(get_sequence(2, $name, 'seq_items', ['grp' => 1]))->toBe(0)
		->and($this->db->statements)->toBe([]);
})->with('unsafe identifiers');

test('a move in an unsafe table sends nothing', function (string $move, string $name) : void {
	$move($name, 2, ['grp' => 1]);

	expect($this->db->statements)->toBe([])
		->and(($this->order)())->toBe([1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5]);
})->with('moves')->with('unsafe identifiers');

test('a move with an unusable filter leaves every group as it was', function (string $move, int $id) : void {
	// without the filter, item 3 would trade places with item 4 of the other group
	$move('seq_items', $id, ['grp;' => 1]);

	expect(($this->order)())->toBe([1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5]);
})->with([
	'down' => ['move_item_down', 3],
	'up'   => ['move_item_up', 4]
]);

test('an unusable filter never proves that an item belongs to its parent', function () : void {
	expect(item_belongs_to_parent('seq_items', 1, ['grp' => 1], 'mismatch'))->toBeTrue()
		->and(item_belongs_to_parent('seq_items', 1, ['grp' => 1, 'bad;' => 1], 'mismatch'))->toBeFalse();
});

test('the first and the last item of a group stay in place without a write', function (string $move, int $id) : void {
	$move('seq_items', $id, ['grp' => 1]);

	expect(($this->order)())->toBe([1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5])
		->and($this->db->statements)->each->not->toStartWith('UPDATE');
})->with([
	'the last item down' => ['move_item_down', 3],
	'the first item up'  => ['move_item_up', 1]
]);

test('a safe name still finds neighbours and sequences inside the group', function (array|string $group) : void {
	expect(get_item('seq_items', 'sequence', 2, $group, 'next'))->toBe(3)
		->and(get_item('seq_items', 'sequence', 2, $group, 'previous'))->toBe(1)
		->and(get_item('seq_items', 'sequence', 3, $group, 'next'))->toBe(3)
		->and(get_item('seq_items', 'sequence', 2, $group, 'sideways'))->toBe(2)
		->and((int) get_sequence(0, 'sequence', 'seq_items', $group))->toBe(4)
		->and((int) get_sequence(2, 'sequence', 'seq_items', $group))->toBe(2);
})->with([
	'bound values'   => [['grp' => 1]],
	'a where clause' => 'grp = 1'
]);

test('a group that matches no items starts at sequence 1', function (array $group) : void {
	expect(get_sequence(0, 'sequence', 'seq_items', $group))->toBe(1);
})->with([
	'an empty group'     => [['grp' => 9]],
	'an unusable filter' => [['grp;' => 1]]
]);
