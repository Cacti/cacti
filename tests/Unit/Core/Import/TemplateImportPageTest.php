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
 * The probe runs the unchanged form_save() and prepare_template_display() of
 * templates_import.php with import_xml_data() answered by the scenario.
 */

require_once dirname(__DIR__, 3) . '/Helpers/ImportExportProbe.php';

function template_import_save($debug_data, string $preview): array {
	$file = tempnam(sys_get_temp_dir(), 'cacti-template-');

	file_put_contents($file, '<cacti/>');

	try {
		return cacti_import_export_probe(array(
			'slice'   => array(array('templates_import.php', 'form_save'), array('lib/import.php', 'import_upload_error')),
			'request' => array('save_component_import' => '1', 'import_data_source_profile' => '1', 'preview_only' => $preview),
			'files'   => array('import_file' => array('tmp_name' => $file, 'name' => 'template.xml', 'error' => UPLOAD_ERR_OK)),
			'returns' => array('import_xml_data' => $debug_data),
			'call'    => 'form_save',
		));
	} finally {
		unlink($file);
	}
}

test('a template import that fails is reported as failed', function () {
	$verdict = template_import_save(false, 'false');

	expect($verdict['error'])->toBeNull()
		->and(array_column($verdict['raised'], 0))->toBe(array('import_fail'))
		->and($verdict['raised'][0][2])->toBe(3) // MESSAGE_LEVEL_ERROR
		->and($verdict['headers'])->toBe(array('Location: templates_import.php'));
});

test('a template import that succeeds is reported as succeeded', function () {
	$verdict = template_import_save(array('graph_template' => array()), 'false');

	expect($verdict['error'])->toBeNull()
		->and(array_column($verdict['raised'], 0))->toBe(array('import_success'))
		->and($verdict['headers'])->toBe(array('Location: templates_import.php'));
});

test('a device template with a class Cacti does not know is imported as unassigned', function (string $class, string $expected) {
	$verdict = cacti_import_export_probe(array(
		'slice'     => array(array('lib/import.php', 'xml_to_host_template'), array('lib/import.php', 'xml_character_decode')),
		'globals'   => array('preview_only' => true, 'fields_host_template_edit' => array('name' => array(), 'class' => array()),
			'device_classes' => array('linux' => 'Linux Related', 'unassigned' => 'Unassigned')),
		'schema'    => array('CREATE TABLE host_template (id INTEGER PRIMARY KEY, hash TEXT, name TEXT, class TEXT)'),
		'call'      => 'xml_to_host_template',
		'arguments' => array(str_repeat('b', 32), array('name' => 'probe', 'class' => $class), array(), array()),
	));

	$compared = array_values(array_filter($verdict['calls'], fn ($call) => $call[0] == 'compare_data'));

	expect($verdict['error'])->toBeNull()
		->and($compared[0][1][0]['class'])->toBe($expected);
})->with(array(
	'unknown' => array('monitoring', 'unassigned'),
	'known'   => array('linux', 'linux'),
));

test('the import previews pre-select new templates whether or not a files box comes first', function (string $file) {
	$source = file_get_contents(dirname(__DIR__, 4) . '/' . $file);

	expect($source)->not->toContain('_save2_child')
		->and($source)->toMatch('/if \(\$\((\'#contents\'\)\.find\()?\'tr\[id\^="line_import_"\]\'\)\.length\) \{\s*applySelectorVisibilityAndActions\(\);/')
		->and($source)->toMatch('/\$\((\'#contents\'\)\.find\()?\'tr\[id\^="line_import_new_"\]\'\)\.each\(function\(event\) \{\s*selectUpdateRow\(event, \$\(this\)\);/');
})->with(array('templates_import.php', 'package_import.php'));

test('a selective import also imports the new objects the selected template references', function () {
	$hash = fn (string $code, string $c) => 'hash_' . $code . '0103' . str_repeat($c, 32);

	$tables = array('graph_templates', 'graph_templates_item', 'graph_template_input', 'data_template', 'data_template_rrd', 'host_template',
		'data_input', 'data_input_fields', 'snmp_query', 'snmp_query_graph', 'snmp_query_graph_sv', 'snmp_query_graph_rrd_sv',
		'graph_templates_gprint', 'cdef', 'cdef_items', 'vdef', 'vdef_items', 'data_source_profiles');

	$schema = array_map(fn ($table) => "CREATE TABLE $table (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '')", $tables);
	$schema[] = "CREATE TABLE data_source_profiles_rra (id INTEGER PRIMARY KEY, name TEXT DEFAULT '')";

	/* the graph template uses new CDEF c, which uses new CDEF d listed before it, and existing CDEF e; new CDEF f is not used */
	$xml = array(
		$hash('00', 'a') => array('name' => 'Traffic', 'items' => array($hash('10', '1') => array('cdef_id' => $hash('05', 'c'))),
			'other' => array($hash('10', '2') => array('cdef_id' => $hash('05', 'e')))),
		$hash('05', 'd') => array('name' => 'd'),
		$hash('05', 'c') => array('name' => 'c', 'items' => array($hash('14', '3') => array('value' => $hash('05', 'd')))),
		$hash('05', 'e') => array('name' => 'e'),
		$hash('05', 'f') => array('name' => 'f'),
	);

	$verdict = cacti_import_export_probe(array(
		'slice'     => array(array('lib/import.php', 'import_xml_data'), array('lib/import.php', 'import_new_dependencies'), array('lib/import.php', 'parse_xml_hash'),
			array('lib/import.php', 'check_hash_type'), array('lib/import.php', 'check_hash_version'), array('lib/import.php', 'import_hash_type_order'),
			array('lib/import.php', 'import_nested_hashes_are_valid')),
		'schema'    => $schema,
		'db'        => array('cdef' => array(array('id' => 4, 'hash' => str_repeat('e', 32)))),
		'globals'   => array('preview_only' => true),
		'returns'   => array('xml2array' => $xml, 'xml_to_graph_template' => array(), 'xml_to_cdef' => array(), 'graph_template_input_xml_preflight' => true),
		'call'      => 'import_xml_data',
		'arguments' => array('<xml/>', false, 1, false, false, array(str_repeat('a', 32))),
	));

	$imported = array();

	foreach ($verdict['calls'] as $call) {
		if (in_array($call[0], array('xml_to_cdef', 'xml_to_graph_template'), true)) {
			$imported[] = $call[0] . ':' . $call[1][0][0];
		}
	}

	expect($verdict['error'])->toBeNull()
		->and($imported)->toBe(array('xml_to_cdef:d', 'xml_to_cdef:c', 'xml_to_graph_template:a'));
});

test('a selective import does not queue a data source profile that already exists', function () {
	$hash = fn (string $code, string $c) => 'hash_' . $code . '0103' . str_repeat($c, 32);

	/* data template a uses existing profile c and new profile b */
	$xml = array(
		$hash('20', 'c') => array('name' => 'existing'),
		$hash('20', 'b') => array('name' => 'new'),
		$hash('01', 'a') => array('name' => 'Traffic', 'ds' => array('data_source_profile_id' => $hash('20', 'c')), 'other' => $hash('20', 'b')),
	);

	$verdict = cacti_import_export_probe(array(
		'slice'     => array(array('lib/import.php', 'import_new_dependencies'), array('lib/import.php', 'parse_xml_hash'),
			array('lib/import.php', 'check_hash_type'), array('lib/import.php', 'check_hash_version')),
		'call'      => 'import_new_dependencies',
		'arguments' => array($xml, array(str_repeat('a', 32)), array('data_source_profiles' => array(str_repeat('c', 32) => 3))),
	));

	expect($verdict['error'])->toBeNull()
		->and(array_column($verdict['result'], 'hash'))->toBe(array(str_repeat('b', 32)));
});

test('the preview keeps the dependencies of each template for the Dependencies column', function () {
	$dep = 'hash_050103' . str_repeat('d', 32);

	$verdict = cacti_import_export_probe(array(
		'slice'     => array(array('templates_import.php', 'prepare_template_display')),
		'globals'   => array('hash_type_names' => array('graph_template' => 'Graph Template')),
		'call'      => 'prepare_template_display',
		'arguments' => array(array('graph_template' => array(array('hash' => str_repeat('a', 32), 'type' => 'new', 'title' => 'Traffic', 'result' => 'preview', 'dep' => array($dep => 'unmet'))))),
	));

	expect($verdict['error'])->toBeNull()
		->and($verdict['result'][str_repeat('a', 32)]['deps'])->toBe(array($dep => 'unmet'));
});

/*
 * The preview is loaded into the page by AJAX, so an upload that can not be
 * read is reported in the page rather than by a redirect, and the uploaded
 * file name is shown as text.
 */
function template_import_upload(string $contents, int $error, string $preview, string $name = 'template.xml', $debug_data = false): array {
	$file = tempnam(sys_get_temp_dir(), 'cacti-template-');

	file_put_contents($file, $contents);

	try {
		return cacti_import_export_probe(array(
			'slice'   => array(array('templates_import.php', 'form_save'), array('lib/import.php', 'import_upload_error')),
			'request' => array('save_component_import' => '1', 'import_data_source_profile' => '1', 'preview_only' => $preview),
			'files'   => array('import_file' => array('tmp_name' => ($error == UPLOAD_ERR_OK ? $file : ''), 'name' => $name, 'error' => $error, 'size' => strlen($contents))),
			'returns' => array('import_xml_data' => $debug_data),
			'call'    => 'form_save',
		));
	} finally {
		unlink($file);
	}
}

function template_import_message(array $verdict): ?array {
	foreach ($verdict['calls'] as $call) {
		if ($call[0] == 'raise_message_javascript') {
			return $call[1];
		}
	}

	return null;
}

test('a preview of an empty file reports it in the page', function () {
	$verdict = template_import_upload('', UPLOAD_ERR_OK, 'true');

	expect($verdict['error'])->toBeNull()
		->and(template_import_message($verdict)[2])->toBe('The file is empty.')
		->and(cacti_import_export_called($verdict))->not->toContain('import_xml_data');
});

test('a preview of a file past the upload limit reports it in the page instead of redirecting', function (int $error) {
	$verdict = template_import_upload('', $error, 'true');

	expect($verdict['error'])->toBeNull()
		->and(template_import_message($verdict)[2])->toStartWith('The file is larger than the upload limit of ')
		->and($verdict['headers'])->toBe(array());
})->with(array('upload_max_filesize' => UPLOAD_ERR_INI_SIZE, 'MAX_FILE_SIZE' => UPLOAD_ERR_FORM_SIZE));

test('an import of an upload that failed is reported as failed', function (int $error, string $reason) {
	$verdict = template_import_upload('<cacti/>', $error, 'false');

	expect($verdict['error'])->toBeNull()
		->and($verdict['raised'])->toBe(array(array('import_fail', $reason, 3))) // MESSAGE_LEVEL_ERROR
		->and(array_column($verdict['calls'], 1, 0)['cacti_redirect'] ?? null)->toBe(array('templates_import.php'))
		->and(cacti_import_export_called($verdict))->not->toContain('import_xml_data');
})->with(array(
	'no file'      => array(UPLOAD_ERR_NO_FILE, 'No file was uploaded.'),
	'partial file' => array(UPLOAD_ERR_PARTIAL, 'The file upload failed with error code 3.'),
));

test('the validation error shows the uploaded file name as text', function () {
	$verdict = template_import_upload('<cacti>', UPLOAD_ERR_OK, 'true', 'x/<img src=x onerror=alert(1)>.xml');

	$message = template_import_message($verdict);

	expect($verdict['error'])->toBeNull()
		->and($message[1])->toBe('The Template XML file "&lt;img src=x onerror=alert(1)&gt;.xml" validation failed')
		->and($message[1])->not->toContain('<img');
});

test('the page checks that the temporary directory can be written', function (bool $writable) {
	$verdict = cacti_import_export_probe(array(
		'slice'     => array(array('templates_import.php', 'is_tmp_writable')),
		'returns'   => array('is_resource_writable' => $writable),
		'strict'    => true,
		'call'      => 'is_tmp_writable',
		'arguments' => array(sys_get_temp_dir()),
	));

	/* sys_get_temp_dir() never ends in a slash, so exactly one is added */
	expect($verdict['error'])->toBeNull()
		->and($verdict['result'])->toBe($writable)
		->and($verdict['calls'])->toBe(array(array('is_resource_writable', array(rtrim(sys_get_temp_dir(), '/') . '/'))));
})->with(array('writable' => array(true), 'not writable' => array(false)));
