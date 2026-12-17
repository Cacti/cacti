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
 * Characterization tests for the lib/functions.php families that delegate to
 * one shared internal helper each: the get_hash_*() lookups, the per-object
 * text_regex_*() log linkers, move_item_up()/move_item_down() and
 * is_cacti_develop()/is_cacti_release().
 *
 * Plugins call these functions directly, so the expectations pin observable
 * behaviour: return values, the SQL each call issues, edge-case input, and the
 * per-function static caches of the text_regex_*() linkers.
 */

require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';

beforeEach(function () : void {
	$this->sharedHelperSessions = $GLOBALS['database_sessions'] ?? [];

	$key = $GLOBALS['database_hostname'] . ':' . $GLOBALS['database_port'] . ':' . $GLOBALS['database_default'];

	$this->sharedHelperDb = new class() extends FakeMySQLPDO {
		/** @var list<string> */
		public array $statements = [];

		public function prepare(string $query, array $options = []) : PDOStatement|false {
			$this->statements[] = (string) preg_replace('/\s+/', ' ', trim($query));

			return parent::prepare($query, $options);
		}
	};

	$GLOBALS['database_sessions'][$key] = $this->sharedHelperDb;
});

afterEach(function () : void {
	$GLOBALS['database_sessions'] = $this->sharedHelperSessions;
});

/**
 * Returns the statements a test database prepared that mention a table.
 *
 * @param object $db    The recording FakeMySQLPDO instance
 * @param string $table The table name to filter on
 *
 * @return list<string> The whitespace-normalized statements, in order
 */
function shared_helper_statements_for(object $db, string $table) : array {
	return array_values(array_filter($db->statements, static fn (string $sql) : bool => preg_match('/\b' . preg_quote($table, '/') . '\b/', $sql) === 1));
}

/**
 * Creates the name tables the text_regex_*() linkers read, with fixed rows.
 *
 * The linkers keep per-function static caches for the whole process, so every
 * test must seed identical data.
 *
 * @param PDO $db The test database
 */
function shared_helper_seed_names(PDO $db) : void {
	foreach (['poller', 'snmp_query', 'graph_templates', 'automation_graph_rules'] as $table) {
		$db->exec("CREATE TABLE $table (id INTEGER, name TEXT)");
		$db->exec("INSERT INTO $table VALUES (1, 'One <b>'), (2, 'Two & Co')");
	}

	$db->exec('CREATE TABLE user_auth (id INTEGER, username TEXT)');
	$db->exec("INSERT INTO user_auth VALUES (1, 'admin'), (2, 'guest <x>')");
}

// get_hash_*()

dataset('hash_lookups', [
	'graph template'              => ['get_hash_graph_template', null, 'graph_templates', 'loose'],
	'graph template explicit'     => ['get_hash_graph_template', 'graph_template', 'graph_templates', 'loose'],
	'graph template item'         => ['get_hash_graph_template', 'graph_template_item', 'graph_templates_item', 'loose'],
	'graph template input'        => ['get_hash_graph_template', 'graph_template_input', 'graph_template_input', 'loose'],
	'data template'               => ['get_hash_data_template', null, 'data_template', 'loose'],
	'data template item'          => ['get_hash_data_template', 'data_template_item', 'data_template_rrd', 'loose'],
	'data input method'           => ['get_hash_data_input', null, 'data_input', 'loose'],
	'data input field'            => ['get_hash_data_input', 'data_input_field', 'data_input_fields', 'loose'],
	'cdef'                        => ['get_hash_cdef', null, 'cdef', 'strict'],
	'cdef item'                   => ['get_hash_cdef', 'cdef_item', 'cdef_items', 'strict'],
	'vdef'                        => ['get_hash_vdef', null, 'vdef', 'strict'],
	'vdef item'                   => ['get_hash_vdef', 'vdef_item', 'vdef_items', 'strict'],
	'data query'                  => ['get_hash_data_query', null, 'snmp_query', 'strict'],
	'data query graph'            => ['get_hash_data_query', 'data_query_graph', 'snmp_query_graph', 'strict'],
	'data query sv data source'   => ['get_hash_data_query', 'data_query_sv_data_source', 'snmp_query_graph_rrd_sv', 'strict'],
	'data query sv graph'         => ['get_hash_data_query', 'data_query_sv_graph', 'snmp_query_graph_sv', 'strict'],
	'gprint'                      => ['get_hash_gprint', false, 'graph_templates_gprint', 'strict'],
	'data source profile'         => ['get_hash_data_source_profile', false, 'data_source_profiles', 'strict'],
	'host template'               => ['get_hash_host_template', false, 'host_template', 'strict'],
	'automation table'            => ['get_hash_automation', 'automation_templates_rules', 'automation_templates_rules', 'strict'],
]);

/**
 * Calls one get_hash_*() function the way the hash_lookups dataset describes.
 *
 * @param string            $function The get_hash_*() function name
 * @param false|null|string $sub_type null for the default sub type, false when
 *                                    the function takes no second argument, or
 *                                    the sub type (table for get_hash_automation)
 * @param int               $id       The row id to look up
 *
 * @return string The returned hash
 */
function shared_helper_call_hash(string $function, false|null|string $sub_type, int $id) : string {
	if ($sub_type === null || $sub_type === false) {
		return $function($id);
	}

	return $function($id, $sub_type);
}

test('get_hash lookups return stored hashes and replace invalid ones', function (string $function, false|null|string $sub_type, string $table, string $family) : void {
	$valid = md5($table);
	$upper = strtoupper(md5('upper' . $table));
	$loose = 'zz' . md5('loose' . $table) . 'zz';

	$this->sharedHelperDb->exec("CREATE TABLE $table (id INTEGER, hash TEXT)");
	$this->sharedHelperDb->exec("INSERT INTO $table VALUES (1, '$valid'), (2, '$upper'), (3, '$loose'), (4, 'abc'), (5, ''), (6, NULL), (8, 'g" . substr($valid, 1) . "')");

	expect(shared_helper_call_hash($function, $sub_type, 1))->toBe($valid)
		->and(shared_helper_call_hash($function, $sub_type, 2))->toBe($upper);

	if ($family === 'loose') {
		// These lookups accept any value that merely contains 32 hex digits.
		expect(shared_helper_call_hash($function, $sub_type, 3))->toBe($loose);
	} else {
		expect(shared_helper_call_hash($function, $sub_type, 3))->not->toBe($loose)->toMatch('/^[0-9a-f]{32}$/');
	}

	foreach ([4, 5, 6, 7, 8] as $id) {
		$hash = shared_helper_call_hash($function, $sub_type, $id);

		expect($hash)->toMatch('/^[0-9a-f]{32}$/')
			->not->toBe($valid)
			->not->toBe(shared_helper_call_hash($function, $sub_type, $id));
	}

	expect(shared_helper_statements_for($this->sharedHelperDb, $table))
		->each->toBe("SELECT hash FROM $table WHERE id = ?")
		->and(shared_helper_statements_for($this->sharedHelperDb, $table))->toHaveCount(13);
})->with('hash_lookups');

test('get_hash lookups with an unknown sub type generate a hash without a query', function (string $function, string $sub_type) : void {
	$first  = $function(1, $sub_type);
	$second = $function(1, $sub_type);

	expect($first)->toMatch('/^[0-9a-f]{32}$/')
		->and($second)->toMatch('/^[0-9a-f]{32}$/')
		->and($first)->not->toBe($second)
		->and(array_filter($this->sharedHelperDb->statements, static fn (string $sql) : bool => str_contains($sql, 'SELECT hash')))->toBe([]);
})->with([
	'graph template wrong case' => ['get_hash_graph_template', 'Graph_Template'],
	'graph template empty'      => ['get_hash_graph_template', ''],
	'data template zero'        => ['get_hash_data_template', '0'],
	'data template of input'    => ['get_hash_data_template', 'data_input_method'],
	'data input padded'         => ['get_hash_data_input', ' data_input_method'],
	'data input table name'     => ['get_hash_data_input', 'data_input_fields'],
	'cdef of vdef'              => ['get_hash_cdef', 'vdef'],
	'vdef unknown'              => ['get_hash_vdef', 'vdef_items'],
	'data query unknown'        => ['get_hash_data_query', 'snmp_query'],
]);

test('get_hash lookups coerce numeric-string ids like the int parameter always did', function () : void {
	$this->sharedHelperDb->exec('CREATE TABLE cdef (id INTEGER, hash TEXT)');
	$this->sharedHelperDb->exec("INSERT INTO cdef VALUES (12, '" . md5('twelve') . "')");

	expect(get_hash_cdef('12'))->toBe(md5('twelve'));
	expect(fn () => get_hash_cdef('twelve'))->toThrow(TypeError::class);
});

// text_regex_*()

dataset('regex_linkers', [
	'poller'          => ['text_regex_poller', ' Poller[', 'pollers.php?action=edit&id=%s'],
	'data query'      => ['text_regex_dataquery', ' DQ[', 'data_queries.php?action=edit&id=%s'],
	'graph templates' => ['text_regex_graphtemplates', ' GT[', 'graph_templates.php?action=template_edit&id=%s'],
	'rule'            => ['text_regex_rule', ' Rule[', 'automation_graph_rules.php?action=edit&id=%s'],
]);

test('text_regex linkers replace each listed id with its cached name', function (string $function, string $prefix, string $url) : void {
	shared_helper_seed_names($this->sharedHelperDb);

	$link = static fn (int $id, string $label) : string => $prefix . "<a href='" . htmle(CACTI_PATH_URL . sprintf($url, $id)) . "'>" . $label . '</a>]';

	expect($function([$prefix . '2, 1, 2]', $prefix, '2, 1, 2', ']']))->toBe($prefix . 'One <b>]' . $prefix . 'Two & Co]')
		->and($function([$prefix . '9]', $prefix, '9', ']'], false))->toBe($prefix . '9]')
		->and($function([$prefix . '1]', $prefix, '1', ']'], '0'))->toBe($prefix . 'One <b>]')
		->and($function([$prefix . '1,9]', $prefix, '1,9', ']'], true))->toBe($link(1, 'One &lt;b&gt;') . $link(9, '9'))
		->and($function([$prefix . '2]', $prefix, '2', ']'], 1))->toBe($link(2, 'Two &amp; Co'))
		->and($function([$prefix . ']', $prefix, '', ']'], true))->toBe($prefix . ']')
		->and($function([$prefix . '0]', $prefix, '0', ']'], true))->toBe($prefix . '0]')
		->and($function(['original', $prefix, '', ']']))->toBe('original')
		// A non-numeric entry survives the empty filter and becomes id 0.
		->and($function(['original', $prefix, 'x, 0', ']']))->toBe($prefix . '0]');

	// The whole-table cache is loaded once per process and never refreshed.
	$this->sharedHelperDb->exec("UPDATE poller SET name = 'Renamed'");
	$this->sharedHelperDb->exec("UPDATE snmp_query SET name = 'Renamed'");
	$this->sharedHelperDb->exec("UPDATE graph_templates SET name = 'Renamed'");
	$this->sharedHelperDb->exec("UPDATE automation_graph_rules SET name = 'Renamed'");
	$this->sharedHelperDb->statements = [];

	expect($function([$prefix . '1]', $prefix, '1', ']']))->toBe($prefix . 'One <b>]')
		->and($this->sharedHelperDb->statements)->toBe([]);
})->with('regex_linkers');

test('text_regex linkers reject a link flag the string parameter cannot accept', function (string $function, string $prefix) : void {
	shared_helper_seed_names($this->sharedHelperDb);

	expect(fn () => $function([$prefix . '1]', $prefix, '1', ']'], null))->toThrow(TypeError::class)
		->and(fn () => $function([$prefix . '1]', $prefix, '1', ']'], []))->toThrow(TypeError::class)
		->and($function([$prefix . ']', $prefix, '', ']'], null))->toBe($prefix . ']');
})->with([
	'poller'          => ['text_regex_poller', ' Poller['],
	'data query'      => ['text_regex_dataquery', ' DQ['],
	'graph templates' => ['text_regex_graphtemplates', ' GT['],
	'rule'            => ['text_regex_rule', ' Rule['],
	'users'           => ['text_regex_users', ' User['],
]);

test('text_regex linkers warn about missing match groups in the same order', function (string $function) : void {
	shared_helper_seed_names($this->sharedHelperDb);

	$warnings = [];

	set_error_handler(static function (int $errno, string $message) use (&$warnings) : bool {
		$warnings[] = $message;

		return true;
	});

	try {
		$thrown = null;

		try {
			$function([1 => ' X[', 3 => ']']);
		} catch (TypeError $e) {
			$thrown = $e;
		}
	} finally {
		restore_error_handler();
	}

	expect($thrown)->toBeInstanceOf(TypeError::class)
		->and($warnings)->toBe(['Undefined array key 0', 'Undefined array key 2']);
})->with(['text_regex_poller', 'text_regex_dataquery', 'text_regex_graphtemplates', 'text_regex_rule']);

test('text_regex_users looks each user up once and caches misses', function () : void {
	shared_helper_seed_names($this->sharedHelperDb);

	$url  = 'user_admin.php?action=user_edit&tab=general&id=%s';
	$link = static fn (int $id, string $label) : string => " User[<a href='" . htmle(CACTI_PATH_URL . sprintf($url, $id)) . "'>" . $label . '</a>]';

	expect(text_regex_users([' User[2,1,2]', ' User[', '2,1,2', ']']))->toBe(' User[admin] User[guest <x>]')
		->and(text_regex_users([' User[1,2]', ' User[', '1,2', ']'], true))->toBe($link(1, 'admin') . $link(2, 'guest &lt;x&gt;'))
		->and(text_regex_users([' User[]', ' User[', '', ']'], true))->toBe(' User[]')
		->and(text_regex_users(['kept', ' User[', '0', ']'], true))->toBe('kept')
		// A missing user caches the false lookup result, which renders empty.
		->and(text_regex_users([' User[9]', ' User[', '9', ']']))->toBe(' User[]')
		->and(text_regex_users([' User[9]', ' User[', '9', ']'], true))->toBe($link(9, ''));

	$this->sharedHelperDb->exec("UPDATE user_auth SET username = 'renamed'");
	$this->sharedHelperDb->exec("INSERT INTO user_auth VALUES (9, 'late')");
	$this->sharedHelperDb->statements = [];

	expect(text_regex_users([' User[1,9]', ' User[', '1,9', ']']))->toBe(' User[admin] User[]')
		->and($this->sharedHelperDb->statements)->toBe([]);
});

// move_item_up() / move_item_down()

/**
 * Creates a sequenced table with two groups and returns a sequence reader.
 *
 * @param PDO $db The test database
 *
 * @return Closure A closure returning the id => sequence map
 */
function shared_helper_seed_sequence(PDO $db) : Closure {
	$db->exec('CREATE TABLE seq_items (id INTEGER, grp INTEGER, sequence INTEGER)');
	$db->exec('INSERT INTO seq_items VALUES (1, 1, 1), (2, 1, 2), (3, 1, 3), (4, 2, 1), (5, 2, 2)');

	return static function () use ($db) : array {
		$rows = $db->query('SELECT id, sequence FROM seq_items ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);

		return array_map('intval', $rows);
	};
}

test('move_item_down swaps sequence with the next item in the group', function () : void {
	$read = shared_helper_seed_sequence($this->sharedHelperDb);

	move_item_down('seq_items', 1, 'grp = 1');
	expect($read())->toBe([1 => 2, 2 => 1, 3 => 3, 4 => 1, 5 => 2]);

	move_item_down('seq_items', 4, ['grp' => 2]);
	expect($read())->toBe([1 => 2, 2 => 1, 3 => 3, 4 => 2, 5 => 1]);

	// The last item has no neighbour, so every sequence stays in place.
	move_item_down('seq_items', 3, 'grp = 1');
	expect($read())->toBe([1 => 2, 2 => 1, 3 => 3, 4 => 2, 5 => 1]);
});

test('move_item_up swaps sequence with the previous item in the group', function () : void {
	$read = shared_helper_seed_sequence($this->sharedHelperDb);

	move_item_up('seq_items', 3, 'grp = 1');
	expect($read())->toBe([1 => 1, 2 => 3, 3 => 2, 4 => 1, 5 => 2]);

	move_item_up('seq_items', 5, ['grp' => 2]);
	expect($read())->toBe([1 => 1, 2 => 3, 3 => 2, 4 => 2, 5 => 1]);

	move_item_up('seq_items', 1, 'grp = 1');
	expect($read())->toBe([1 => 1, 2 => 3, 3 => 2, 4 => 2, 5 => 1]);
});

test('move_item functions issue the same statements in the same order', function (string $function, string $operator, string $order) : void {
	shared_helper_seed_sequence($this->sharedHelperDb);

	$function('seq_items', 2, 'grp = 1');

	expect(shared_helper_statements_for($this->sharedHelperDb, 'seq_items'))->toBe([
		'SELECT sequence FROM seq_items WHERE id = ?',
		"SELECT id FROM seq_items WHERE sequence $operator ? AND grp = 1 ORDER BY sequence $order LIMIT 1",
		'SELECT sequence FROM seq_items WHERE id = ?',
		'SELECT sequence FROM seq_items WHERE id = ?',
		'UPDATE seq_items SET sequence = ? WHERE id = ?',
		'UPDATE seq_items SET sequence = ? WHERE id = ?',
	]);
})->with([
	'down' => ['move_item_down', '>', 'ASC'],
	'up'   => ['move_item_up', '<', 'DESC'],
]);

// is_cacti_develop() / is_cacti_release()

test('is_cacti_develop and is_cacti_release classify version strings', function (mixed $version, bool $develop, bool $release) : void {
	expect(is_cacti_develop($version))->toBe($develop)
		->and(is_cacti_release($version))->toBe($release);
})->with([
	'three part'          => ['1.3.0', false, true],
	'short'               => ['1.3', false, true],
	'release four part'   => ['1.3.0.0', false, true],
	'release numeric 00'  => ['1.3.0.00', false, true],
	'develop'             => ['1.3.0.99', true, false],
	'develop with source' => ['1.3.0.99.1700000000.abc123', true, false],
	'develop numeric 099' => ['1.3.0.099', true, false],
	'patch build'         => ['1.2.3.1', false, false],
	'empty'               => ['', false, true],
	'new install'         => ['new_install', false, true],
	'integer'             => [1, false, true],
	'float'               => [1.5, false, true],
]);

test('is_cacti_develop and is_cacti_release default to the running version every call', function () : void {
	$develop = is_cacti_develop(CACTI_VERSION_FULL);
	$release = is_cacti_release(CACTI_VERSION_FULL);

	expect(is_cacti_develop())->toBe($develop)
		->and(is_cacti_release())->toBe($release)
		->and(is_cacti_develop('1.3.0.99'))->toBeTrue()
		->and(is_cacti_release('1.3.0.99'))->toBeFalse()
		->and(is_cacti_develop('1.3.0'))->toBeFalse()
		->and(is_cacti_release('1.3.0'))->toBeTrue()
		->and(is_cacti_develop())->toBe($develop)
		->and(is_cacti_release())->toBe($release)
		->and(fn () => is_cacti_develop(['1.3.0']))->toThrow(TypeError::class)
		->and(fn () => is_cacti_release(['1.3.0']))->toThrow(TypeError::class);
});
