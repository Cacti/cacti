<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 |                                                                         |
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 |                                                                         |
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/lib/TemplateImportApi.php';

test('TemplateImportApi::preview classifies create/update objects and resolves internal dependencies', function () {
	$gprint = 'hash_060104' . str_repeat('a', 32);
	$graph  = 'hash_000104' . str_repeat('b', 32);
	$xml    = "<cacti><{$graph}><name>CPU</name><items><item><gprint_id>{$gprint}</gprint_id></item></items></{$graph}><{$gprint}><name>Normal</name></{$gprint}></cacti>";

	$preview = TemplateImportApi::preview($xml, static fn (string $h) : bool => $h === $gprint);

	expect($preview['ok'])->toBeTrue()
		->and($preview['create'])->toBe([$graph])
		->and($preview['update'])->toBe([$gprint])
		->and($preview['missing_dependencies'])->toBe([])
		->and($preview['objects'][$graph]['type'])->toBe('graph_template')
		->and($preview['objects'][$graph]['name'])->toBe('CPU');
});

test('TemplateImportApi::preview rejects empty, malformed, duplicate, or dependency-missing XML', function () {
	expect(TemplateImportApi::preview('   ')['ok'])->toBeFalse();
	expect(TemplateImportApi::preview('<not_cacti/>')['ok'])->toBeFalse();
	expect(TemplateImportApi::preview('<cacti/>')['ok'])->toBeFalse();

	$h1 = 'hash_000104' . str_repeat('1', 32);
	$h2 = 'hash_060104' . str_repeat('2', 32);

	$badTag = TemplateImportApi::preview('<cacti><bad_tag/></cacti>');
	expect($badTag['ok'])->toBeFalse();

	$dup = TemplateImportApi::preview("<cacti><{$h1}><name>A</name></{$h1}><{$h1}><name>B</name></{$h1}></cacti>");
	expect($dup['ok'])->toBeFalse();

	$missingDep = TemplateImportApi::preview("<cacti><{$h1}><gprint_id>{$h2}</gprint_id></{$h1}></cacti>");
	expect($missingDep['ok'])->toBeFalse()
		->and($missingDep['missing_dependencies'])->toBe([$h2]);
});

test('TemplateImportApi::apply commits on success and rolls back on failure or exception', function () {
	$h1  = 'hash_000104' . str_repeat('c', 32);
	$xml = "<cacti><{$h1}><name>Disk</name></{$h1}></cacti>";

	$events = [];
	$begin  = static function () use (&$events) : bool {
		$events[] = 'begin';

		return true;
	};
	$commit = static function () use (&$events) : bool {
		$events[] = 'commit';

		return true;
	};
	$rollback = static function () use (&$events) : void {
		$events[] = 'rollback';
	};

	$ok = TemplateImportApi::apply($xml, static fn () : array => ['imported' => 1], null, $begin, $commit, $rollback);
	expect($ok['ok'])->toBeTrue()
		->and($ok['committed'])->toBeTrue()
		->and($ok['rolled_back'])->toBeFalse()
		->and($events)->toBe(['begin', 'commit']);

	$events = [];
	$fail   = TemplateImportApi::apply($xml, static fn () : bool => false, null, $begin, $commit, $rollback);
	expect($fail['ok'])->toBeFalse()
		->and($fail['rolled_back'])->toBeTrue()
		->and($events)->toBe(['begin', 'rollback']);

	$events = [];
	$throws = TemplateImportApi::apply($xml, static function () : never {
		throw new RuntimeException('db error');
	}, null, $begin, $commit, $rollback);
	expect($throws['ok'])->toBeFalse()
		->and($throws['rolled_back'])->toBeTrue()
		->and($throws['errors'])->toBe(['db error'])
		->and($events)->toBe(['begin', 'rollback']);

	$badBegin = TemplateImportApi::apply($xml, static fn () : bool => true, null, static fn () : bool => false, $commit, $rollback);
	expect($badBegin['ok'])->toBeFalse();

	$badCommit = TemplateImportApi::apply($xml, static fn () : bool => true, null, $begin, static fn () : bool => false, $rollback);
	expect($badCommit['ok'])->toBeFalse()
		->and($badCommit['rolled_back'])->toBeTrue();

	$invalid = TemplateImportApi::apply('<broken', static fn () : bool => true);
	expect($invalid['ok'])->toBeFalse();
});

test('TemplateImportApi::apply leaves transactions to the importer unless the caller passes callbacks', function () {
	$h1  = 'hash_000104' . str_repeat('d', 32);
	$xml = "<cacti><{$h1}><name>Disk</name></{$h1}></cacti>";
	$pdo = new PDO('sqlite::memory:');

	// import_xml_data() starts a transaction for each Graph Template, which PDO
	// refuses inside another one.
	$importer = static function () use ($pdo) : bool {
		return $pdo->beginTransaction() && $pdo->commit();
	};

	$saved = array_intersect_key($GLOBALS, array_flip(['database_sessions', 'database_hostname', 'database_port', 'database_default']));

	[$GLOBALS['database_sessions'], $GLOBALS['database_hostname'], $GLOBALS['database_port'], $GLOBALS['database_default']] = [['h:1:d' => $pdo], 'h', '1', 'd'];

	try {
		$ok   = TemplateImportApi::apply($xml, $importer);
		$fail = TemplateImportApi::apply($xml, static fn () : bool => false);
	} finally {
		foreach (['database_sessions', 'database_hostname', 'database_port', 'database_default'] as $name) {
			unset($GLOBALS[$name]);
		}

		foreach ($saved as $name => $value) {
			$GLOBALS[$name] = $value;
		}
	}

	expect($ok['errors'])->toBe([])
		->and($ok['ok'])->toBeTrue()
		->and($fail['ok'])->toBeFalse()
		->and($fail['rolled_back'])->toBeFalse()
		->and($pdo->inTransaction())->toBeFalse();

	expect(fn () => TemplateImportApi::apply($xml, $importer, null, static fn () : bool => true))->toThrow(InvalidArgumentException::class);
});
