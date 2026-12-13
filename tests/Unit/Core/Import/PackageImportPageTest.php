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
 * The probe runs the unchanged form_save() and validate_request_vars() of
 * package_import.php, with validate_store_request_vars() and the upload check
 * of lib/import.php, and the Package readers answered by the scenario.
 *
 * The preview is loaded into the page by AJAX, so a failed preview reports
 * its error in the page instead of redirecting, which would nest the page in
 * itself.
 */

require_once dirname(__DIR__, 3) . '/Helpers/ImportExportProbe.php';

function package_import_page(array $request, array $options = array()): array {
	$upload = tempnam(sys_get_temp_dir(), 'cacti-package-');

	file_put_contents($upload, $options['contents'] ?? 'package');

	$stored = tempnam(sys_get_temp_dir(), 'cacti-package-');

	$returns = ($options['returns'] ?? array()) + array(
		'package_import_write_session_file' => $stored,
		'package_validate_signature'        => true,
		'import_package_get_name'           => 'ACME <b>',
		'import_package_get_details'        => array(),
		'import_package'                    => array(array(), array()),
		'get_default_profile'               => 1,
	);

	$files = array();

	if (array_key_exists('upload_error', $options)) {
		$files['import_file'] = array(
			'name'     => 'acme.xml.gz',
			'tmp_name' => ($options['upload_error'] == UPLOAD_ERR_OK ? $upload : ''),
			'error'    => $options['upload_error'],
			'size'     => 0,
		);
	}

	try {
		return cacti_import_export_probe(array(
			'slice'        => array(
				array('package_import.php', 'form_save'),
				array('package_import.php', 'validate_request_vars'),
				array('lib/import.php', 'import_upload_error'),
				array('lib/html_utility.php', 'validate_store_request_vars'),
				array('lib/html_utility.php', 'set_request_var'),
				array('lib/html_utility.php', 'isempty_request_var'),
			),
			'server'       => array('REQUEST_METHOD' => 'POST'),
			'session'      => $options['session'] ?? array(),
			'request'      => $request + array('action' => 'save', 'save_component_import' => '1', 'data_source_profile' => '1'),
			'files'        => $files,
			'returns'      => $returns,
			'call'         => 'form_save',
			'read_globals' => array('_SESSION'),
		));
	} finally {
		foreach (array($upload, $stored) as $file) {
			if (is_file($file)) {
				unlink($file);
			}
		}
	}
}

function package_import_page_call(array $verdict, string $name): ?array {
	foreach ($verdict['calls'] as $call) {
		if ($call[0] == $name) {
			return $call[1];
		}
	}

	return null;
}

test('a preview of an upload that failed reports why in the page, not the Package kept from before', function () {
	$verdict = package_import_page(array('preview_only' => 'on'), array('upload_error' => UPLOAD_ERR_INI_SIZE, 'session' => array('sess_import_package' => 'earlier package')));

	$message = package_import_page_call($verdict, 'raise_message_javascript');

	expect($verdict['error'])->toBeNull()
		->and($message)->not->toBeNull()
		->and($message[2])->toContain('larger than the upload limit')
		->and($verdict['headers'])->toBe(array())
		->and(cacti_import_export_called($verdict))->not->toContain('package_validate_signature')
		->and(cacti_import_export_called($verdict))->not->toContain('import_package');
});

test('an import of an empty upload is reported as failed', function () {
	$verdict = package_import_page(array('preview_only' => ''), array('upload_error' => UPLOAD_ERR_OK, 'contents' => ''));

	expect($verdict['error'])->toBeNull()
		->and($verdict['raised'])->toBe(array(array('import_fail', 'The file is empty.', 3))) // MESSAGE_LEVEL_ERROR
		->and(package_import_page_call($verdict, 'cacti_redirect'))->toBe(array('package_import.php'))
		->and(cacti_import_export_called($verdict))->not->toContain('import_package');
});

test('a preview of a Package that is not signed by a trusted author reports it in the page', function () {
	$verdict = package_import_page(array('preview_only' => 'on'), array('upload_error' => UPLOAD_ERR_OK, 'returns' => array('package_validate_signature' => false)));

	$message = package_import_page_call($verdict, 'raise_message_javascript');

	expect($verdict['error'])->toBeNull()
		->and($message[1])->toBe('The package signature could not be verified against a trusted author.')
		->and($verdict['headers'])->toBe(array())
		->and($verdict['globals']['_SESSION'])->not->toHaveKey('sess_import_package')
		->and(cacti_import_export_called($verdict))->not->toContain('import_package');
});

test('a preview of a tampered Package reports it in the page instead of an empty preview', function () {
	$verdict = package_import_page(array('preview_only' => 'on'), array('upload_error' => UPLOAD_ERR_OK, 'returns' => array('import_package' => false)));

	$message = package_import_page_call($verdict, 'raise_message_javascript');

	expect($verdict['error'])->toBeNull()
		->and($message[1])->toBe('The Package "ACME &lt;b&gt;" validation failed')
		->and($message[2])->toContain('tampered with')
		->and($verdict['globals']['_SESSION'])->not->toHaveKey('sess_import_package')
		->and(cacti_import_export_called($verdict))->not->toContain('import_display_package_data');
});
