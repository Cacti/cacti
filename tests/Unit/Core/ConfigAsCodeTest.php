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
 +-------------------------------------------------------------------------+
 */

declare(strict_types = 1);

require_once dirname(__DIR__, 3) . '/lib/config_as_code.php';

test('config_as_code normalizes keys deterministically across YAML and JSON', function () : void {
	$a = [
		'hash_000101abc' => [
			'z_field' => 'last',
			'a_field' => 'first',
			'nested'  => ['b' => '2', 'a' => '1'],
		],
	];

	$b = [
		'hash_000101abc' => [
			'nested'  => ['a' => '1', 'b' => '2'],
			'a_field' => 'first',
			'z_field' => 'last',
		],
	];

	expect(config_as_code_encode($a, 'yaml'))->toBe(config_as_code_encode($b, 'yaml'))
		->and(config_as_code_encode($a, 'json'))->toBe(config_as_code_encode($b, 'json'));

	$yaml = config_as_code_encode($a, 'yaml');
	$json = config_as_code_encode($a, 'json');

	expect(config_as_code_decode($yaml, 'auto'))->toBe(config_as_code_decode($json, 'auto'));
});

test('config_as_code round-trips Cacti XML through YAML and JSON', function () : void {
	$xml = "<cacti>\n"
		. "\t<hash_050101deadbeef>\n"
		. "\t\t<name>Sample CDEF</name>\n"
		. "\t\t<items>\n"
		. "\t\t\t<hash_140101cafebabe>\n"
		. "\t\t\t\t<sequence>1</sequence>\n"
		. "\t\t\t\t<type>4</type>\n"
		. "\t\t\t\t<value>CURRENT_DATA_SOURCE</value>\n"
		. "\t\t\t</hash_140101cafebabe>\n"
		. "\t\t</items>\n"
		. "\t</hash_050101deadbeef>\n"
		. "</cacti>\n";

	$arr   = config_as_code_xml_to_array($xml);
	$yaml  = config_as_code_encode($arr, 'yaml');
	$json  = config_as_code_encode($arr, 'json');
	$xml2  = config_as_code_array_to_xml(config_as_code_decode($yaml, 'yaml'));
	$xml3  = config_as_code_array_to_xml(config_as_code_decode($json, 'json'));

	expect(config_as_code_xml_to_array($xml2))->toBe($arr)
		->and(config_as_code_xml_to_array($xml3))->toBe($arr);
});

test('config_as_code_diff produces unified diffs for changed configs and empty diff when identical', function () : void {
	$before = config_as_code_encode(['hash_050101deadbeef' => ['name' => 'Old Name']], 'yaml');
	$after  = config_as_code_encode(['hash_050101deadbeef' => ['name' => 'New Name']], 'yaml');

	expect(config_as_code_diff($before, $before))->toBe('')
		->and(config_as_code_diff($before, $after))->toContain('-  name: \'Old Name\'')
		->and(config_as_code_diff($before, $after))->toContain('+  name: \'New Name\'');
});

test('config_as_code rejects invalid inputs and formats', function () : void {
	expect(fn () => config_as_code_xml_to_array(''))->toThrow(InvalidArgumentException::class, 'empty')
		->and(fn () => config_as_code_encode(['a' => '1'], 'toml'))->toThrow(InvalidArgumentException::class, 'Unsupported')
		->and(fn () => config_as_code_decode('   '))->toThrow(InvalidArgumentException::class, 'empty')
		->and(fn () => config_as_code_decode('{bad', 'json'))->toThrow(InvalidArgumentException::class, 'Invalid JSON')
		->and(fn () => config_as_code_decode('a: [1, 2', 'yaml'))->toThrow(InvalidArgumentException::class, 'Invalid YAML')
		->and(fn () => config_as_code_decode('scalar', 'yaml'))->toThrow(InvalidArgumentException::class, 'non-empty')
		->and(fn () => config_as_code_decode('{"a":1}', 'xml'))->toThrow(InvalidArgumentException::class, 'Unsupported')
		->and(fn () => config_as_code_array_to_xml(['bad tag' => '1']))->toThrow(InvalidArgumentException::class, 'Invalid XML');
});

test('cli/config_as_code.php --help exits cleanly', function () : void {
	$cli = dirname(__DIR__, 3) . '/cli/config_as_code.php';
	$out = [];
	$rc  = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cli) . ' --help', $out, $rc);

	expect($rc)->toBe(0)
		->and(implode("\n", $out))->toContain('usage: config_as_code.php');
});
