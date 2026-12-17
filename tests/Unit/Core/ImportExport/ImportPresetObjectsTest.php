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

declare(strict_types = 1);

/*
 * Import of CDEFs, VDEFs, GPRINT presets and data source profiles against a
 * sqlite copy of their tables. Each importer returns the hash cache that later
 * objects resolve their dependencies through and fills import_debug_info, which
 * is what the operator reads after an import or a preview.
 */

require_once dirname(__DIR__, 3) . '/Fixtures/Core/TemplateExchangeFixture.php';
require_once dirname(__DIR__, 4) . '/lib/import.php';
require_once dirname(__DIR__, 4) . '/lib/xml.php';
require_once dirname(__DIR__, 4) . '/lib/vdef.php';

const IMPORT_PRESET_CDEF_HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

/** The hash element name an item of $type carries in a current-release file. */
function import_preset_item_hash(string $type, string $hash): string {
	return 'hash_' . get_hash_version($type) . $hash;
}

/** Runs $callback with the import log silenced and returns its result. */
function import_preset_log_quietly(callable $callback): mixed {
	$result = null;

	template_exchange_capture_log(function () use ($callback, &$result): void {
		$result = $callback();
	});

	return $result;
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('ignorable_hashes', 'import_debug_info', 'import_messages', 'preview_only');
});

beforeEach(function (): void {
	$this->conn  = new TemplateExchangePDO();
	$this->prior = template_exchange_wire($this->conn, ['preview_only', 'import_messages', 'import_debug_info', 'ignorable_hashes']);

	global $fields_cdef_edit, $fields_grprint_presets_edit, $fields_profile_edit;

	// column types are cached per connection object, and tests drop columns to make a save fail
	db_column_type_cache_reset();

	template_exchange_table($this->conn, 'cdef', ['id INTEGER PRIMARY KEY', 'hash TEXT'], $fields_cdef_edit);
	template_exchange_table($this->conn, 'vdef', ['id INTEGER PRIMARY KEY', 'hash TEXT'], preset_vdef_form_list());
	template_exchange_table($this->conn, 'graph_templates_gprint', ['id INTEGER PRIMARY KEY', 'hash TEXT'], $fields_grprint_presets_edit);
	template_exchange_table($this->conn, 'data_source_profiles', ['id INTEGER PRIMARY KEY', 'hash TEXT'], $fields_profile_edit);
	$this->conn->exec('CREATE TABLE cdef_items (id INTEGER PRIMARY KEY, hash TEXT, cdef_id INTEGER, sequence INTEGER, type INTEGER, value TEXT)');
	$this->conn->exec('CREATE TABLE vdef_items (id INTEGER PRIMARY KEY, hash TEXT, vdef_id INTEGER, sequence INTEGER, type INTEGER, value TEXT)');
	$this->conn->exec('CREATE TABLE data_source_profiles_cf (data_source_profile_id INTEGER, consolidation_function_id INTEGER, PRIMARY KEY (data_source_profile_id, consolidation_function_id))');
	$this->conn->exec('CREATE TABLE data_source_profiles_rra (id INTEGER PRIMARY KEY, data_source_profile_id INTEGER, name TEXT, steps INTEGER, rows INTEGER)');
	$this->conn->exec('CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, data_source_profile_id INTEGER)');

	$GLOBALS['preview_only']      = false;
	$GLOBALS['import_messages']   = [];
	$GLOBALS['import_debug_info'] = [];
	$GLOBALS['ignorable_hashes']  = [];

	$this->count = fn (string $table): int => (int) $this->conn->query("SELECT COUNT(*) FROM $table")->fetchColumn();
});

afterEach(function (): void {
	template_exchange_restore($this->prior);
});

describe('xml_to_cdef', function () {
	test('saves a CDEF with its items and records both in the hash cache', function () {
		$item  = import_preset_item_hash('cdef_item', str_repeat('1', 32));
		$xml   = ['name' => 'Bytes &amp; Bits', 'items' => [$item => ['sequence' => '1', 'type' => '4', 'value' => 'CURRENT_DATA_SOURCE']]];
		$cache = [];

		$result = xml_to_cdef(IMPORT_PRESET_CDEF_HASH, $xml, $cache);

		$row = $this->conn->query('SELECT * FROM cdef')->fetch(PDO::FETCH_ASSOC);
		$id  = (int) $row['id'];

		expect($row['name'])->toBe('Bytes & Bits')
			->and($row['hash'])->toBe(IMPORT_PRESET_CDEF_HASH)
			->and((int) $result['cdef'][IMPORT_PRESET_CDEF_HASH])->toBe($id)
			->and($this->conn->query('SELECT cdef_id, value FROM cdef_items')->fetch(PDO::FETCH_ASSOC))
			->toBe(['cdef_id' => $id, 'value' => 'CURRENT_DATA_SOURCE'])
			->and($result['cdef_item'])->toHaveKey(str_repeat('1', 32))
			->and($GLOBALS['import_debug_info'])->toMatchArray(['type' => 'new', 'title' => 'Bytes &amp; Bits', 'result' => 'success']);
	});

	test('writes nothing in preview mode and says so', function () {
		$GLOBALS['preview_only'] = true;

		$item  = import_preset_item_hash('cdef_item', str_repeat('1', 32));
		$xml   = ['name' => 'Preview', 'items' => [$item => ['sequence' => '1', 'type' => '4', 'value' => 'x']]];
		$cache = [];

		xml_to_cdef(IMPORT_PRESET_CDEF_HASH, $xml, $cache);

		expect(($this->count)('cdef'))->toBe(0)
			->and(($this->count)('cdef_items'))->toBe(0)
			->and($GLOBALS['import_debug_info'])->toMatchArray(['type' => 'new', 'result' => 'preview']);
	});

	test('reports a second import of the same CDEF as unchanged, and a renamed one as updated', function () {
		$item  = import_preset_item_hash('cdef_item', str_repeat('1', 32));
		$xml   = ['name' => 'Same', 'items' => [$item => ['sequence' => '1', 'type' => '4', 'value' => 'x']]];
		$cache = [];

		xml_to_cdef(IMPORT_PRESET_CDEF_HASH, $xml, $cache);
		xml_to_cdef(IMPORT_PRESET_CDEF_HASH, $xml, $cache);

		expect($GLOBALS['import_debug_info']['type'])->toBe('unchanged')
			->and(($this->count)('cdef'))->toBe(1)
			->and(($this->count)('cdef_items'))->toBe(1);

		$xml['name'] = 'Renamed';
		xml_to_cdef(IMPORT_PRESET_CDEF_HASH, $xml, $cache);

		expect($GLOBALS['import_debug_info']['type'])->toBe('updated')
			->and($this->conn->query('SELECT name FROM cdef')->fetchColumn())->toBe('Renamed');
	});

	test('resolves an inherited CDEF item to the id of the CDEF it names', function () {
		$this->conn->exec("INSERT INTO cdef (id, hash, name) VALUES (7, '" . str_repeat('c', 32) . "', 'Base')");

		$item  = import_preset_item_hash('cdef_item', str_repeat('2', 32));
		$xml   = ['name' => 'Derived', 'items' => [$item => ['sequence' => '1', 'type' => '5', 'value' => import_preset_item_hash('cdef', str_repeat('c', 32))]]];
		$cache = [];

		xml_to_cdef(IMPORT_PRESET_CDEF_HASH, $xml, $cache);

		expect($this->conn->query('SELECT value FROM cdef_items')->fetchColumn())->toBe('7');
	});

	test('reports a changed item as an update even when the CDEF itself is unchanged', function () {
		$item  = import_preset_item_hash('cdef_item', str_repeat('1', 32));
		$xml   = ['name' => 'Same', 'items' => [$item => ['sequence' => '1', 'type' => '4', 'value' => 'x']]];
		$cache = [];

		xml_to_cdef(IMPORT_PRESET_CDEF_HASH, $xml, $cache);

		$xml['items'][$item]['value'] = 'y';
		xml_to_cdef(IMPORT_PRESET_CDEF_HASH, $xml, $cache);

		expect($GLOBALS['import_debug_info']['type'])->toBe('updated')
			->and(($this->count)('cdef_items'))->toBe(1)
			->and($this->conn->query('SELECT value FROM cdef_items')->fetchColumn())->toBe('y');
	});

	test('stops without recording anything when the CDEF cannot be saved', function () {
		$this->conn->exec('ALTER TABLE cdef DROP COLUMN name');
		db_column_type_cache_reset();

		$xml   = ['name' => 'Lost', 'items' => []];
		$cache = [];

		$result = import_preset_log_quietly(fn () => xml_to_cdef(IMPORT_PRESET_CDEF_HASH, $xml, $cache));

		expect($result)->toBeFalse()
			->and($cache)->toBe([])
			->and($GLOBALS['import_debug_info'])->toBe([]);
	});

	test('stops at an item that cannot be saved and does not report the import as done', function () {
		$this->conn->exec('ALTER TABLE cdef_items DROP COLUMN value');
		db_column_type_cache_reset();

		$item  = import_preset_item_hash('cdef_item', str_repeat('1', 32));
		$xml   = ['name' => 'Half', 'items' => [$item => ['sequence' => '1', 'type' => '4', 'value' => 'x']]];
		$cache = [];

		$result = import_preset_log_quietly(fn () => xml_to_cdef(IMPORT_PRESET_CDEF_HASH, $xml, $cache));

		expect($result)->toBeFalse()
			->and($cache)->not->toHaveKey('cdef_item')
			->and($GLOBALS['import_debug_info'])->toBe([]);
	});

	test('skips an inherited item whose hash is invalid and marks the import damaged', function () {
		$item  = import_preset_item_hash('cdef_item', str_repeat('2', 32));
		$xml   = ['name' => 'Broken', 'items' => [$item => ['sequence' => '1', 'type' => '5', 'value' => 'not-a-hash']]];
		$cache = [];

		template_exchange_capture_log(function () use (&$xml, &$cache) {
			xml_to_cdef(IMPORT_PRESET_CDEF_HASH, $xml, $cache);
		});

		expect(($this->count)('cdef_items'))->toBe(0)
			->and($GLOBALS['import_debug_info']['type'])->toBe('damaged');
	});

	test('refuses the whole CDEF when an item hash cannot be parsed', function () {
		$xml   = ['name' => 'Bad', 'items' => ['hash_zz' => ['sequence' => '1', 'type' => '4', 'value' => 'x']]];
		$cache = [];

		$result = template_exchange_capture_log(function () use (&$xml, &$cache, &$returned) {
			$returned = xml_to_cdef(IMPORT_PRESET_CDEF_HASH, $xml, $cache);
		});

		expect($returned)->toBeFalse()
			->and($GLOBALS['import_messages'])->toContain(7);
	});
});

describe('xml_to_vdef', function () {
	test('saves a VDEF with its items', function () {
		$item  = import_preset_item_hash('vdef_item', str_repeat('3', 32));
		$xml   = ['name' => 'Maximum', 'items' => [$item => ['sequence' => '1', 'type' => '1', 'value' => '4']]];
		$cache = [];

		$result = xml_to_vdef(str_repeat('d', 32), $xml, $cache);
		$id     = (int) $this->conn->query('SELECT id FROM vdef')->fetchColumn();

		expect((int) $result['vdef'][str_repeat('d', 32)])->toBe($id)
			->and($this->conn->query('SELECT vdef_id, value FROM vdef_items')->fetch(PDO::FETCH_ASSOC))->toBe(['vdef_id' => $id, 'value' => '4'])
			->and($GLOBALS['import_debug_info'])->toMatchArray(['type' => 'new', 'result' => 'success', 'title' => 'Maximum']);
	});

	test('writes nothing in preview mode', function () {
		$GLOBALS['preview_only'] = true;

		$item  = import_preset_item_hash('vdef_item', str_repeat('3', 32));
		$xml   = ['name' => 'Maximum', 'items' => [$item => ['sequence' => '1', 'type' => '1', 'value' => '4']]];
		$cache = [];

		xml_to_vdef(str_repeat('d', 32), $xml, $cache);

		expect(($this->count)('vdef'))->toBe(0)
			->and(($this->count)('vdef_items'))->toBe(0)
			->and($GLOBALS['import_debug_info']['result'])->toBe('preview');
	});

	test('reports a changed item as an update even when the VDEF itself is unchanged', function () {
		$item  = import_preset_item_hash('vdef_item', str_repeat('3', 32));
		$xml   = ['name' => 'Maximum', 'items' => [$item => ['sequence' => '1', 'type' => '1', 'value' => '4']]];
		$cache = [];

		xml_to_vdef(str_repeat('d', 32), $xml, $cache);

		$xml['items'][$item]['value'] = '5';
		xml_to_vdef(str_repeat('d', 32), $xml, $cache);

		expect($GLOBALS['import_debug_info']['type'])->toBe('updated')
			->and(($this->count)('vdef_items'))->toBe(1)
			->and($this->conn->query('SELECT value FROM vdef_items')->fetchColumn())->toBe('5');
	});

	test('stops without recording anything when the VDEF cannot be saved', function () {
		$this->conn->exec('ALTER TABLE vdef DROP COLUMN name');
		db_column_type_cache_reset();

		$xml   = ['name' => 'Lost', 'items' => []];
		$cache = [];

		$result = import_preset_log_quietly(fn () => xml_to_vdef(str_repeat('d', 32), $xml, $cache));

		expect($result)->toBeFalse()
			->and($cache)->toBe([])
			->and($GLOBALS['import_debug_info'])->toBe([]);
	});

	test('stops at a VDEF item that cannot be saved and does not report the import as done', function () {
		$this->conn->exec('ALTER TABLE vdef_items DROP COLUMN value');
		db_column_type_cache_reset();

		$item  = import_preset_item_hash('vdef_item', str_repeat('3', 32));
		$xml   = ['name' => 'Half', 'items' => [$item => ['sequence' => '1', 'type' => '1', 'value' => '4']]];
		$cache = [];

		$result = import_preset_log_quietly(fn () => xml_to_vdef(str_repeat('d', 32), $xml, $cache));

		expect($result)->toBeFalse()
			->and($cache)->not->toHaveKey('vdef_item')
			->and($GLOBALS['import_debug_info'])->toBe([]);
	});

	test('returns false when an item hash cannot be parsed', function () {
		$xml   = ['name' => 'Bad', 'items' => ['nonsense' => ['sequence' => '1', 'type' => '1', 'value' => '4']]];
		$cache = [];

		template_exchange_capture_log(function () use (&$xml, &$cache, &$returned) {
			$returned = xml_to_vdef(str_repeat('d', 32), $xml, $cache);
		});

		expect($returned)->toBeFalse();
	});
});

describe('xml_to_gprint_preset', function () {
	test('saves a preset and reports an unchanged re-import', function () {
		$xml   = ['name' => 'Exact', 'gprint_text' => '%8.0lf%s'];
		$cache = [];
		$hash  = str_repeat('e', 32);

		$result = xml_to_gprint_preset($hash, $xml, $cache);

		expect((int) $result['gprint_preset'][$hash])->toBe(1)
			->and($GLOBALS['import_debug_info']['type'])->toBe('new');

		xml_to_gprint_preset($hash, $xml, $cache);

		expect($GLOBALS['import_debug_info']['type'])->toBe('unchanged')
			->and(($this->count)('graph_templates_gprint'))->toBe(1);

		$xml['gprint_text'] = '%8.2lf%s';
		xml_to_gprint_preset($hash, $xml, $cache);

		expect($GLOBALS['import_debug_info']['type'])->toBe('updated')
			->and($this->conn->query('SELECT gprint_text FROM graph_templates_gprint')->fetchColumn())->toBe('%8.2lf%s');
	});

	test('decodes entities in the text it stores', function () {
		$xml   = ['name' => 'A &amp; B', 'gprint_text' => '&lt;%s&gt;'];
		$cache = [];

		xml_to_gprint_preset(str_repeat('e', 32), $xml, $cache);

		expect($this->conn->query('SELECT name, gprint_text FROM graph_templates_gprint')->fetch(PDO::FETCH_ASSOC))
			->toBe(['name' => 'A & B', 'gprint_text' => '<%s>']);
	});
});

describe('xml_to_data_source_profile', function () {
	test('is only for a profile imported with a template, so a plain import returns false', function () {
		$xml   = ['name' => 'Profile'];
		$cache = [];

		expect(xml_to_data_source_profile(str_repeat('f', 32), $xml, $cache, false, 1))->toBeFalse()
			->and(($this->count)('data_source_profiles'))->toBe(0);
	});

	test('imports a copy under a new name with its consolidation functions', function () {
		$xml = [
			'name'      => 'Fast',
			'step'      => '30',
			'heartbeat' => '120',
			'cf_items'  => '1|3',
			'items'     => [],
		];
		$cache = [];
		$hash  = str_repeat('f', 32);

		$result = xml_to_data_source_profile($hash, $xml, $cache, true, 1);
		$row    = $this->conn->query('SELECT * FROM data_source_profiles')->fetch(PDO::FETCH_ASSOC);

		expect($row['name'])->toBe('Fast (imported)')
			->and($row['hash'])->not->toBe($hash)
			->and((int) $result['data_source_profiles'][$hash])->toBe((int) $row['id'])
			->and($this->conn->query('SELECT consolidation_function_id FROM data_source_profiles_cf ORDER BY 1')->fetchAll(PDO::FETCH_COLUMN))->toBe([1, 3])
			->and($GLOBALS['import_debug_info'])->toMatchArray(['type' => 'new', 'title' => 'Fast (imported)', 'result' => 'success']);
	});
});

describe('xml_to_data_source_profile when the profile cannot be saved', function () {
	test('reports the import as failed and records no profile', function () {
		$this->conn->exec('ALTER TABLE data_source_profiles DROP COLUMN heartbeat');
		db_column_type_cache_reset();

		$xml   = ['name' => 'Fast', 'step' => '30', 'heartbeat' => '120', 'cf_items' => '', 'items' => []];
		$cache = [];

		import_preset_log_quietly(fn () => xml_to_data_source_profile(str_repeat('f', 32), $xml, $cache, true, 1));

		expect($GLOBALS['import_debug_info']['result'])->toBe('fail')
			->and(($this->count)('data_source_profiles'))->toBe(0);
	});
});

describe('xml_detect_ignorable_hash_cache', function () {
	test('marks a system data input method carrying an unknown snmp port field as ignorable', function () {
		$input = 'hash_070015' . str_repeat('9', 32);
		$xml   = ['fields' => [$input => ['type_code' => 'snmp_port']]];

		expect(xml_detect_ignorable_hash_cache('3eb92bb845b9660a7445cf9740726522', $xml))->toBeTrue()
			->and($GLOBALS['ignorable_hashes'])->toBe([$input => str_repeat('9', 32)]);
	});

	test('keeps the two valid snmp port fields', function (string $port) {
		$xml = ['fields' => ['hash_070015' . $port => ['type_code' => 'snmp_port']]];

		expect(xml_detect_ignorable_hash_cache('3eb92bb845b9660a7445cf9740726522', $xml))->toBeFalse()
			->and($GLOBALS['ignorable_hashes'])->toBe([]);
	})->with([
		'first'  => ['c1f36ee60c3dc98945556d57f26e475b'],
		'second' => ['fc64b99742ec417cc424dbf8c7692d36'],
	]);

	test('leaves a data input method that is not a system one alone', function () {
		$xml = ['fields' => ['hash_070015' . str_repeat('9', 32) => ['type_code' => 'snmp_port']]];

		expect(xml_detect_ignorable_hash_cache(str_repeat('0', 32), $xml))->toBeFalse();
	});
});

afterEach(function () : void {
	$this->restoreGlobals();
});
