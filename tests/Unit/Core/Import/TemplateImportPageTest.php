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
