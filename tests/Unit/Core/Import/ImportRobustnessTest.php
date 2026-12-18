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
 * Template files and Packages that are incomplete, old or unusual. The probe
 * runs the unchanged functions of lib/import.php against SQLite.
 */

require_once dirname(__DIR__, 3) . '/Helpers/ImportExportProbe.php';
require_once dirname(__DIR__, 3) . '/Helpers/SignedPackage.php';

function import_robust_hash(string $code, string $digit): string {
	return 'hash_' . $code . '0103' . str_repeat($digit, 32);
}

function import_robust_probe(array $functions, array $scenario): array {
	$slices = array_map(fn ($function) => array('lib/import.php', $function), array_merge($functions, array('parse_xml_hash', 'check_hash_type', 'check_hash_version', 'xml_character_decode')));

	$verdict = cacti_import_export_probe(array('slice' => array_merge($slices, $scenario['slice'] ?? array())) + $scenario);

	expect($verdict['error'])->toBeNull();

	return $verdict;
}

function import_robust_package(array $files, array $returns = array(), ?int $size = null): array {
	$package = cacti_test_signed_package($files);

	if ($size !== null) {
		/* one more character in the name of the file is one more byte */
		unlink($package['file']);
		$length  = strlen(gzdecode(file_get_contents(($first = cacti_test_signed_package($files))['file'])));
		$package = cacti_test_signed_package(array(array_key_first($files) . str_repeat('x', $size - $length) => reset($files)));
		unlink($first['file']);

		expect(strlen(gzdecode(file_get_contents($package['file']))))->toBe($size);
	}

	try {
		return cacti_import_export_probe(array(
			'slice'      => cacti_test_package_reader_slices(),
			'public_key' => $package['public_key'],
			'returns'    => $returns,
			'call'       => 'import_package',
			'arguments'  => array($package['file'], 1, false, false, true, false, false),
		));
	} finally {
		unlink($package['file']);
	}
}

test('a Package is read whatever its size', function (int $size) {
	$verdict = import_robust_package(array('scripts/demo_' => 'x'), array(), $size);

	expect($verdict['error'])->toBeNull()
		->and($verdict['result'][1])->toHaveCount(1);
})->with(array(8191, 8192, 8193, 16384));

test('a Package that holds only scripts reports no templates', function () {
	$verdict = import_robust_package(array('scripts/demo.sh' => ''));

	expect($verdict['error'])->toBeNull()
		->and($verdict['result'][0])->toBe(array())
		->and($verdict['result'][1])->toHaveCount(1);
});

test('a Package reports every template file it holds', function () {
	$verdict = import_robust_package(array('one.xml' => '<a/>', 'two.xml' => '<b/>'), array('import_xml_data' => array('each' => array(
		array('cdef' => array(array('title' => 'One'))),
		array('cdef' => array(array('title' => 'Two'))),
	))));

	expect($verdict['error'])->toBeNull()
		->and(array_column($verdict['result'][0]['cdef'], 'title'))->toBe(array('One', 'Two'));
});

test('a Package with an incomplete file list is refused', function ($data) {
	$verdict = import_robust_probe(array('import_package_check_contents'), array('call' => 'import_package_check_contents', 'arguments' => array($data)));

	expect($verdict['result'])->toBeFalse();
})->with(function () {
	$info = array('name' => 'Demo');
	$good = array('name' => 'scripts/a', 'data' => 'eA==', 'filesignature' => 'eA==');

	yield 'empty document' => array(array());
	yield 'text' => array('text');
	yield 'no files' => array(array('info' => $info));
	yield 'empty files' => array(array('info' => $info, 'files' => array()));
	yield 'no information' => array(array('files' => array('file' => $good)));
	yield 'file without data' => array(array('info' => $info, 'files' => array('file' => array('name' => 'a', 'filesignature' => 'eA=='))));
	yield 'nested data' => array(array('info' => $info, 'files' => array('file' => array($good, array('data' => array('x' => '1')) + $good))));
	yield 'empty signature' => array(array('info' => $info, 'files' => array('file' => array($good, array('filesignature' => array()) + $good))));
});

test('an object without content is refused', function ($content) {
	$verdict = import_robust_probe(array('import_xml_data', 'import_nested_hashes_are_valid'), array(
		'returns'   => array('xml2array' => array(import_robust_hash('00', 'a') => $content)),
		'call'      => 'import_xml_data',
		'arguments' => array('<xml/>', false, 1),
	));

	expect($verdict['result'])->toBeFalse();
})->with(array('empty' => '', 'text' => 'text'));

test('a hash of an unknown Cacti version is refused', function () {
	$verdict = import_robust_probe(array(), array('call' => 'parse_xml_hash', 'arguments' => array('hash_05ffff' . str_repeat('a', 32))));

	expect($verdict['result'])->toBeFalse();
});

test('a Graph Template exported without inputs passes the first check', function ($inputs, bool $accepted) {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/graph_template_input.php');

	expect($source)->toContain('function graph_template_input_xml_preflight');

	require_once dirname(__DIR__, 4) . '/lib/graph_template_input.php';

	expect(graph_template_input_xml_preflight(array('name' => 'Demo', 'items' => '', 'inputs' => $inputs)))->toBe($accepted);
})->with(array('empty' => array('', true), 'text' => array('text', false)));

test('a Graph Template exported without inputs is imported', function () {
	$verdict = import_robust_probe(array('xml_to_graph_template'), array(
		'schema'    => array(
			"CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, hash TEXT, name TEXT)",
			"CREATE TABLE graph_templates_graph (id INTEGER PRIMARY KEY, graph_template_id INTEGER, local_graph_id INTEGER DEFAULT 0)",
		),
		'globals'   => array('preview_only' => true, 'struct_graph' => array(), 'struct_graph_item' => array(), 'fields_graph_template_input_edit' => array()),
		'call'      => 'xml_to_graph_template',
		'arguments' => array(str_repeat('a', 32), array('name' => 'Demo', 'graph' => array(), 'items' => '', 'inputs' => ''), array(), '1.2.32'),
	));

	expect($verdict['result'])->toBeArray();
});

test('an input string is decoded only when it was encoded', function (string $text, bool $encoded) {
	$verdict = import_robust_probe(array('import_is_base64_encoded'), array('call' => 'import_is_base64_encoded', 'arguments' => array($text)));

	expect($verdict['result'])->toBe($encoded);
})->with(function () {
	yield 'path' => array('/usr/bin/myscript', false);
	yield 'word' => array('uptime', false);
	yield 'empty' => array('', false);
	yield 'script' => array(base64_encode('<path_cacti>/scripts/a.pl <host>'), true);
	yield 'accented' => array(base64_encode('Überwachung <x>'), true);
	/* still decoded, so that the command check sees and refuses it */
	yield 'control character' => array(base64_encode("run\0<x>"), true);
});

test('input fields take their order from the decoded input string', function () {
	$verdict = import_robust_probe(array('xml_to_data_input_method', 'import_is_base64_encoded'), array(
		'schema'    => array(
			"CREATE TABLE data_input (id INTEGER PRIMARY KEY, hash TEXT, name TEXT, input_string TEXT)",
			"CREATE TABLE data_input_fields (id INTEGER PRIMARY KEY, hash TEXT, data_input_id INTEGER, data_name TEXT)",
		),
		'returns'   => array('cacti_input_string_is_safe' => true),
		'globals'   => array('preview_only' => false, 'fields_data_input_edit' => array('name' => array(), 'input_string' => array()), 'fields_data_input_field_edit' => array('data_name' => array()), 'fields_data_input_field_edit_1' => array()),
		'call'      => 'xml_to_data_input_method',
		'arguments' => array(str_repeat('a', 32), array('name' => 'Demo', 'input_string' => base64_encode('run <b> <a>'), 'fields' => array(import_robust_hash('07', 'b') => array('data_name' => 'a'))), array()),
		'dump'      => array('data_input_fields'),
	));

	$ordered = array_values(array_filter($verdict['calls'], fn ($call) => $call[0] === 'generate_data_input_field_sequences'));

	expect($ordered)->toHaveCount(1)
		->and($ordered[0][1])->toEqual(array('run <b> <a>', 1))
		->and($verdict['tables']['data_input_fields'])->toHaveCount(1);
});

test('a Data Query keeps only a definition path inside the installation', function (string $path, ?string $stored) {
	$verdict = import_robust_probe(array('xml_to_data_query'), array(
		'slice'     => array(array('lib/functions.php', 'cacti_path_is_within')),
		'schema'    => array("CREATE TABLE snmp_query (id INTEGER PRIMARY KEY, hash TEXT, name TEXT, xml_path TEXT)"),
		'globals'   => array('preview_only' => false, 'fields_data_query_edit' => array('name' => array(), 'xml_path' => array())),
		'call'      => 'xml_to_data_query',
		'arguments' => array(str_repeat('a', 32), array('name' => 'Demo', 'xml_path' => $path, 'graphs' => ''), array(), array()),
		'dump'      => array('snmp_query'),
	));

	expect($verdict['tables']['snmp_query'][0]['xml_path'])->toBe($stored);
})->with(array(
	'elsewhere'     => array('/outside/query.xml', null),
	'above'         => array('<path_cacti>/resource/../../query.xml', null),
	'not yet there' => array('<path_cacti>/resource/not_installed_yet.xml', '<path_cacti>/resource/not_installed_yet.xml'),
));

test('a Data Query keeps its path when the installation uses symbolic links', function (bool $linked_base) {
	$root = sys_get_temp_dir() . '/cacti-import-' . bin2hex(random_bytes(6));
	$base = $root . '/cacti';

	mkdir($root . '/real/resource', 0700, true);
	mkdir($root . '/data/resource', 0700, true);
	file_put_contents($root . '/real/resource/query.xml', '<q/>');
	file_put_contents($root . '/data/resource/query.xml', '<q/>');

	if ($linked_base) {
		symlink($root . '/real', $base);
	} else {
		mkdir($base);
		symlink($root . '/data/resource', $base . '/resource');
	}

	try {
		$verdict = import_robust_probe(array('xml_to_data_query'), array(
			'slice'     => array(array('lib/functions.php', 'cacti_path_is_within')),
			'base_path' => $base,
			'schema'    => array("CREATE TABLE snmp_query (id INTEGER PRIMARY KEY, hash TEXT, name TEXT, xml_path TEXT)"),
			'globals'   => array('preview_only' => false, 'fields_data_query_edit' => array('name' => array(), 'xml_path' => array())),
			'call'      => 'xml_to_data_query',
			'arguments' => array(str_repeat('a', 32), array('name' => 'Demo', 'xml_path' => '<path_cacti>/resource/query.xml', 'graphs' => ''), array(), array()),
			'dump'      => array('snmp_query'),
		));
	} finally {
		foreach (array('/real/resource/query.xml', '/data/resource/query.xml') as $file) {
			unlink($root . $file);
		}

		if ($linked_base) {
			unlink($base);
		} else {
			unlink($base . '/resource');
			rmdir($base);
		}

		foreach (array('/real/resource', '/real', '/data/resource', '/data', '') as $directory) {
			rmdir($root . $directory);
		}
	}

	expect($verdict['tables']['snmp_query'][0]['xml_path'])->toBe('<path_cacti>/resource/query.xml');
})->with(array('linked base' => true, 'linked resource directory' => false));

test('a file with one bad nested hash is refused before anything is imported', function () {
	$verdict = import_robust_probe(array('import_xml_data', 'import_hash_type_order', 'import_nested_hashes_are_valid'), array(
		'returns'   => array('xml2array' => array(import_robust_hash('05', 'a') => array('name' => 'Demo', 'items' => array('hash_14ffff' . str_repeat('b', 32) => array('type' => '4'))))),
		'call'      => 'import_xml_data',
		'arguments' => array('<xml/>', false, 1),
	));

	expect($verdict['result'])->toBeFalse()
		->and(cacti_import_export_called($verdict))->not->toContain('xml_to_cdef');
});

test('a Data Query is checked before anything is imported', function ($graphs, bool $accepted) {
	$verdict = import_robust_probe(array('import_data_query_is_valid'), array('call' => 'import_data_query_is_valid', 'arguments' => array(array('name' => 'Demo', 'graphs' => $graphs))));

	expect($verdict['result'])->toBe($accepted);
})->with(array(
	'no graphs'         => array('', true),
	'empty lists'       => array(array('g' => array('rrd' => '', 'sv_graph' => '', 'sv_data_source' => '')), true),
	'empty graph'       => array(array('g' => ''), false),
	'text for a list'   => array(array('g' => array('rrd' => 'text')), false),
	'empty list entry'  => array(array('g' => array('rrd' => array('item_000' => ''))), false),
	'empty value entry' => array(array('g' => array('rrd' => '', 'sv_graph' => array('s' => ''))), false),
));

test('a CDEF whose inherited CDEF is unknown is reported and keeps its stored item', function () {
	$verdict = import_robust_probe(array('xml_to_cdef'), array(
		'schema'       => array(
			"CREATE TABLE cdef (id INTEGER PRIMARY KEY, hash TEXT, name TEXT)",
			"CREATE TABLE cdef_items (id INTEGER PRIMARY KEY, hash TEXT, cdef_id INTEGER, sequence INTEGER, type INTEGER, value TEXT)",
		),
		'db'           => array(
			'cdef'       => array(array('id' => 3, 'hash' => str_repeat('c', 32), 'name' => 'Outer')),
			'cdef_items' => array(array('id' => 4, 'hash' => str_repeat('e', 32), 'cdef_id' => 3, 'sequence' => 1, 'type' => 5, 'value' => '7')),
		),
		'globals'      => array('preview_only' => false, 'fields_cdef_edit' => array('name' => array())),
		'call'         => 'xml_to_cdef',
		'arguments'    => array(str_repeat('c', 32), array('name' => 'Outer', 'items' => array(import_robust_hash('14', 'e') => array('sequence' => '1', 'type' => '5', 'value' => import_robust_hash('05', 'f')))), array()),
		'dump'         => array('cdef_items'),
		'read_globals' => array('import_debug_info'),
	));

	expect($verdict['tables']['cdef_items'][0]['value'])->toBe('7')
		->and($verdict['globals']['import_debug_info']['type'])->toBe('damaged')
		->and($verdict['globals']['import_debug_info']['result'])->toBe('fail');
});

test('a Data Template stores the default profile when none is chosen', function () {
	$verdict = import_robust_probe(array('xml_to_data_template'), array(
		'schema'    => array(
			"CREATE TABLE data_template (id INTEGER PRIMARY KEY, hash TEXT, name TEXT)",
			"CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, data_template_id INTEGER, local_data_id INTEGER DEFAULT 0, data_source_profile_id INTEGER, rrd_step INTEGER)",
			"CREATE TABLE data_source_profiles (id INTEGER PRIMARY KEY, step INTEGER, `default` TEXT DEFAULT '')",
			"CREATE TABLE poller_data_template_field_mappings (data_template_id INTEGER, data_name TEXT, data_source_names TEXT, last_updated TEXT)",
		),
		'db'        => array('data_source_profiles' => array(array('id' => 3, 'step' => 300), array('id' => 4, 'step' => 60, 'default' => 'on'))),
		'globals'   => array('preview_only' => true, 'ignorable_hashes' => array(), 'struct_data_source' => array('data_source_profile_id' => array()), 'struct_data_source_item' => array()),
		'call'      => 'xml_to_data_template',
		'arguments' => array(str_repeat('a', 32), array('name' => 'Demo', 'ds' => array('data_source_profile_id' => 'x'), 'items' => '', 'data' => ''), array(), false, 0),
	));

	$compared = array_values(array_filter($verdict['calls'], fn ($call) => $call[0] === 'compare_data' && $call[1][2] === 'data_template_data'));

	expect((int) $compared[0][1][0]['data_source_profile_id'])->toBe(4)
		->and((int) $compared[0][1][0]['rrd_step'])->toBe(60);
});

test('a Data Template keeps only the fields of its own Data Input Method', function () {
	$verdict = cacti_import_export_probe(array(
		'slice'     => array_map(fn ($function) => array('lib/import.php', $function), array('xml_to_data_template', 'parse_xml_hash', 'check_hash_type', 'check_hash_version', 'xml_character_decode')),
		'schema'    => array(
			"CREATE TABLE data_template (id INTEGER PRIMARY KEY, hash TEXT, name TEXT)",
			"CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, data_template_id INTEGER, local_data_id INTEGER DEFAULT 0, data_source_profile_id INTEGER, rrd_step INTEGER, data_input_id INTEGER)",
			"CREATE TABLE data_source_profiles (id INTEGER PRIMARY KEY, step INTEGER, `default` TEXT DEFAULT '')",
			"CREATE TABLE data_input_fields (id INTEGER PRIMARY KEY, data_input_id INTEGER, type_code TEXT)",
			"CREATE TABLE data_input_data (data_template_data_id INTEGER, data_input_field_id INTEGER, t_value TEXT, value TEXT, PRIMARY KEY (data_template_data_id, data_input_field_id))",
		),
		'db'        => array(
			'data_template'      => array(array('id' => 4, 'hash' => str_repeat('a', 32), 'name' => 'Demo')),
			'data_template_data' => array(array('id' => 5, 'data_template_id' => 4, 'data_source_profile_id' => 1, 'rrd_step' => 300, 'data_input_id' => 1)),
			'data_input_fields'  => array(array('id' => 11, 'data_input_id' => 2, 'type_code' => 'hostname'), array('id' => 21, 'data_input_id' => 1, 'type_code' => 'hostname'), array('id' => 22, 'data_input_id' => 1, 'type_code' => 'snmp_community')),
			'data_input_data'    => array(array('data_template_data_id' => 5, 'data_input_field_id' => 21, 't_value' => '', 'value' => '')),
		),
		'returns'   => array('resolve_hash_to_id' => array('each' => array(2, 11, 22))),
		'globals'   => array('preview_only' => false, 'ignorable_hashes' => array(), 'struct_data_source' => array('data_input_id' => array()), 'struct_data_source_item' => array()),
		'call'      => 'xml_to_data_template',
		'arguments' => array(str_repeat('a', 32), array('name' => 'Demo', 'ds' => array('data_input_id' => import_robust_hash('03', 'b')), 'items' => '', 'data' => array(
			'item_000' => array('data_input_field_id' => import_robust_hash('07', 'c'), 't_value' => '', 'value' => ''),
			'item_001' => array('data_input_field_id' => import_robust_hash('07', 'd'), 't_value' => '', 'value' => 'public'),
		)), array(), false, 1),
		'dump'      => array('data_input_data'),
	));

	expect(array_map(fn ($row) => array((int) $row['data_template_data_id'], (int) $row['data_input_field_id']), $verdict['tables']['data_input_data']))
		->toBe(array(array(5, 11)));
});

test('a new profile is given to every Data Template that refers to it', function () {
	$verdict = import_robust_probe(array('xml_to_data_source_profile'), array(
		'slice'     => array(),
		'schema'    => array(
			"CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, data_source_profile_id INTEGER, rrd_step INTEGER)",
			"CREATE TABLE data_source_profiles (id INTEGER PRIMARY KEY, hash TEXT, name TEXT, step INTEGER)",
			"CREATE TABLE data_source_profiles_cf (data_source_profile_id INTEGER, consolidation_function_id INTEGER)",
		),
		'db'        => array('data_template_data' => array(
			array('id' => 1, 'data_source_profile_id' => 9, 'rrd_step' => 300),
			array('id' => 2, 'data_source_profile_id' => 9, 'rrd_step' => 300),
			array('id' => 3, 'data_source_profile_id' => 9, 'rrd_step' => 300),
		)),
		'returns'   => array('get_hash_data_source_profile' => str_repeat('d', 32)),
		'globals'   => array(
			'preview_only'             => false,
			'fields_profile_edit'      => array('name' => array(), 'step' => array()),
			'fields_profile_rra_edit'  => array(),
			'import_template_id'       => 2,
			'import_template_profiles' => array(1 => import_robust_hash('20', 'a'), 2 => import_robust_hash('20', 'a'), 3 => import_robust_hash('20', 'b')),
		),
		'call'      => 'xml_to_data_source_profile',
		'arguments' => array(str_repeat('a', 32), array('name' => 'Fast', 'step' => '60', 'cf_items' => '1', 'items' => ''), array(), true, 0),
		'dump'      => array('data_template_data'),
	));

	expect(array_map(fn ($row) => array((int) $row['data_source_profile_id'], (int) $row['rrd_step']), $verdict['tables']['data_template_data']))
		->toBe(array(array(1, 60), array(1, 60), array(9, 300)));
});

test('the details of a Package are read only from the path given', function () {
	$package = cacti_test_signed_package(array('scripts/a' => 'x'));

	try {
		/* the name is found on the include path only */
		$verdict = cacti_import_export_probe(array(
			'slice'        => cacti_test_package_reader_slices(),
			'include_path' => dirname($package['file']),
			'strict'       => true,
			'call'         => 'import_package_get_details',
			'arguments'    => array(basename($package['file'])),
		));

		$found = cacti_import_export_probe(array(
			'slice'     => cacti_test_package_reader_slices(),
			'strict'    => true,
			'call'      => 'import_package_get_details',
			'arguments' => array($package['file']),
		));
	} finally {
		unlink($package['file']);
	}

	expect($verdict['error'])->toBeNull()
		->and($verdict['result'])->toBe(array('public_key' => ''))
		->and($found['error'])->toBeNull()
		->and($found['result']['name'])->toBe('Demo')
		->and($found['result']['public_key'])->toBe($package['public_key']);
});
