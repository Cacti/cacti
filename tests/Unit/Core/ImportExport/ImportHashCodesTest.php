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
 * The importer reads the object type and the Cacti release out of every hash.
 * A hash it cannot place, or one written by a newer release, must be refused
 * and reported, because the importer cannot know what the newer file means.
 */

require_once dirname(__DIR__, 3) . '/Fixtures/Core/TemplateExchangeFixture.php';
require_once dirname(__DIR__, 4) . '/lib/import.php';
require_once dirname(__DIR__, 4) . '/lib/xml.php';

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('import_messages', 'legacy_template');
});

beforeEach(function (): void {
	$this->prior = [];

	foreach (['import_messages', 'legacy_template'] as $name) {
		$this->prior[$name] = [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
	}

	$this->prior += template_exchange_load_forms();

	$GLOBALS['import_messages'] = [];
	$GLOBALS['legacy_template'] = false;
});

afterEach(function (): void {
	template_exchange_restore($this->prior);
});

/**
 * Runs $callback with the import log silenced and returns its result.
 */
function import_hash_codes_quietly(callable $callback): mixed {
	$result = null;

	template_exchange_capture_log(function () use ($callback, &$result): void {
		$result = $callback();
	});

	return $result;
}

describe('check_hash_type', function () {
	test('maps a type code to the object type it stands for', function (string $code, string $type) {
		expect(check_hash_type($code))->toBe($type)
			->and($GLOBALS['import_messages'])->toBe([]);
	})->with([
		'graph template'      => ['00', 'graph_template'],
		'data template'       => ['01', 'data_template'],
		'cdef'                => ['05', 'cdef'],
		'gprint preset'       => ['06', 'gprint_preset'],
		'vdef'                => ['18', 'vdef'],
		'data source profile' => ['20', 'data_source_profile'],
	]);

	test('refuses a code no object type uses and records the parse error', function (string $code) {
		expect(check_hash_type($code))->toBeFalse()
			->and($GLOBALS['import_messages'])->toBe([18]);
	})->with([
		'unassigned number' => ['99'],
		'hex letters'       => ['ff'],
		'empty'             => [''],
	]);
});

describe('check_hash_version', function () {
	test('returns the release a version code was written by', function (string $code, string $version) {
		expect(import_hash_codes_quietly(fn () => check_hash_version($code)))->toBe($version)
			->and($GLOBALS['import_messages'])->toBe([]);
	})->with([
		'oldest numbered release' => ['0000', '0.8.4'],
		'first release letter'    => ['0002', '0.8.5a'],
		'0.8.7'                   => ['0014', '0.8.7'],
	]);

	test('accepts the code of the running release', function () {
		global $cacti_version_codes;

		$code = $cacti_version_codes[CACTI_VERSION];

		expect(import_hash_codes_quietly(fn () => check_hash_version($code)))->toBe(CACTI_VERSION);
	});

	test('refuses a hash written by a newer release', function () {
		global $cacti_version_codes;

		$newest = (string) max(array_filter($cacti_version_codes, 'is_numeric'));
		$newer  = str_pad((string) ((int) $newest + 1), 4, '0', STR_PAD_LEFT);

		expect(import_hash_codes_quietly(fn () => check_hash_version($newer)))->toBeFalse()
			->and($GLOBALS['import_messages'])->toBe([16]);
	});

	test('refuses a hash from a listed release that is newer than the running one', function () {
		global $cacti_version_codes;

		// make the running release older than 1.2.31, which the table lists
		$cacti_version_codes[CACTI_VERSION] = $cacti_version_codes['0.8.7'];

		expect(import_hash_codes_quietly(fn () => check_hash_version($cacti_version_codes['1.2.31'])))->toBeFalse()
			->and($GLOBALS['import_messages'])->toBe([17]);
	});

	test('refuses a code that is not a known release', function (string $code) {
		expect(import_hash_codes_quietly(fn () => check_hash_version($code)))->toBeFalse()
			->and($GLOBALS['import_messages'])->toBe([16]);
	})->with([
		'beyond the table' => ['9999'],
		'not a number'     => ['zzzz'],
		'empty'            => [''],
	]);

	test('reports a running release that has no code', function () {
		global $cacti_version_codes;

		unset($cacti_version_codes[CACTI_VERSION]);

		expect(import_hash_codes_quietly(fn () => check_hash_version('0014')))->toBeFalse()
			->and($GLOBALS['import_messages'])->toBe([15]);
	});
});

describe('get_version_index', function () {
	test('is the position of a release in the version table', function () {
		global $cacti_version_codes;

		$versions = array_keys($cacti_version_codes);

		expect(get_version_index($versions[0]))->toBe(0)
			->and(get_version_index('0.8.4'))->toBe(array_search('0.8.4', $versions, true))
			->and(get_version_index(CACTI_VERSION))->toBe(array_search(CACTI_VERSION, $versions, true));
	});

	test('orders releases the way they were published', function () {
		expect(get_version_index('0.8.6a'))->toBeGreaterThan(get_version_index('0.8.5a'))
			->and(get_version_index('0.8.7'))->toBeGreaterThan(get_version_index('0.8.6j'));
	});

	test('is minus one for a release that never existed', function (string $version) {
		expect(get_version_index($version))->toBe(-1);
	})->with(['future' => ['99.0.0'], 'empty' => [''], 'text' => ['latest']]);
});

describe('parse_xml_hash', function () {
	test('splits a versioned hash into type, release and the 32 character hash', function () {
		$parsed = import_hash_codes_quietly(fn () => parse_xml_hash('hash_050014' . str_repeat('a', 32)));

		expect($parsed)->toBe(['type' => 'cdef', 'version' => '0.8.7', 'hash' => str_repeat('a', 32)]);
	});

	test('flags a template from before 1.2.3 as legacy', function () {
		import_hash_codes_quietly(fn () => parse_xml_hash('hash_050014' . str_repeat('b', 32)));

		expect($GLOBALS['legacy_template'])->toBeTrue();
	});

	test('leaves a template from the running release alone', function () {
		$parsed = import_hash_codes_quietly(fn () => parse_xml_hash('hash_' . get_hash_version('cdef') . str_repeat('b', 32)));

		expect($GLOBALS['legacy_template'])->toBeFalse()
			->and($parsed['version'])->toBe(CACTI_VERSION);
	});

	test('refuses text that is not a hash and tells the user the XML did not parse', function (string $hash) {
		expect(import_hash_codes_quietly(fn () => parse_xml_hash($hash)))->toBeFalse()
			->and($GLOBALS['import_messages'])->toBe([7]);
	})->with([
		'too short'    => ['hash_0500'],
		'not hex'      => ['hash_05' . str_repeat('z', 32)],
		'no prefix'    => [str_repeat('a', 34)],
		'empty string' => [''],
	]);

	test('reads a hash that carries no release as one written before releases were recorded', function () {
		global $cacti_version_codes;

		$parsed = import_hash_codes_quietly(fn () => parse_xml_hash('hash_05' . str_repeat('a', 32)));

		expect($parsed)->toBe(['type' => 'cdef', 'version' => array_key_last(array_filter($cacti_version_codes, fn ($code) => $code === '0101')), 'hash' => str_repeat('a', 32)])
			->and($GLOBALS['legacy_template'])->toBeTrue()
			->and($GLOBALS['import_messages'])->toBe([]);
	});

	test('refuses a hash whose object type is unknown and records both parse errors', function (string $hash) {
		expect(import_hash_codes_quietly(fn () => parse_xml_hash($hash)))->toBeFalse()
			->and($GLOBALS['import_messages'])->toBe([18, 7]);
	})->with([
		'with a release'    => ['hash_990014' . str_repeat('a', 32)],
		'without a release' => ['hash_99' . str_repeat('a', 32)],
	]);

	test('refuses a hash whose release is unknown and records both parse errors', function () {
		expect(import_hash_codes_quietly(fn () => parse_xml_hash('hash_059999' . str_repeat('a', 32))))->toBeFalse()
			->and($GLOBALS['import_messages'])->toBe([16, 7]);
	});

	test('silently refuses the two snmp port hashes old templates carried', function (string $hash) {
		expect(import_hash_codes_quietly(fn () => parse_xml_hash($hash)))->toBeFalse()
			->and($GLOBALS['import_messages'])->toBe([]);
	})->with([
		'first'  => ['5240353b8f7f259acaf30e6229bc14e7'],
		'second' => ['d94caa7cc3733bd95ee00a3917fdcbb5'],
	]);
});

describe('xml_character_decode and xml_to_array', function () {
	test('decodes the entities the exporter writes, quotes included', function (string $encoded, string $plain) {
		expect(xml_character_decode($encoded))->toBe($plain);
	})->with([
		'markup'      => ['&lt;path_cacti&gt;', '<path_cacti>'],
		'ampersand'   => ['A &amp; B', 'A & B'],
		'double'      => ['&quot;x&quot;', '"x"'],
		'single'      => ['&#039;x&#039;', "'x'"],
		'plain'       => ['plain', 'plain'],
		'empty'       => ['', ''],
	]);

	test('turns parsed objects into nested arrays', function () {
		$object        = new stdClass();
		$object->name  = 'cdef';
		$object->items = [(object) ['value' => '1'], 'literal'];

		expect(xml_to_array($object))->toBe(['name' => 'cdef', 'items' => [['value' => '1'], 'literal']])
			->and(xml_to_array('text'))->toBe('text');
	});
});

afterEach(function () : void {
	$this->restoreGlobals();
});
