<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 3) . '/Helpers/ImportExportProbe.php';

test('only the packaged Unix Ping script needs the configured PHP binary', function ($hash, $type, $command, $expected) {
	$verdict = cacti_import_export_probe(array(
		'slice' => array(
			array('lib/import.php', 'xml_to_data_input_method'),
			array('lib/import.php', 'import_is_base64_encoded'),
			array('lib/import.php', 'xml_character_decode'),
			array('lib/functions.php', 'cacti_input_string_is_safe'),
		),
		'schema' => array('CREATE TABLE data_input (id INTEGER PRIMARY KEY, hash TEXT, type_id INTEGER, input_string TEXT)'),
		'globals' => array(
			'preview_only'                   => false,
			'fields_data_input_edit'         => array('input_string' => array(), 'type_id' => array()),
			'fields_data_input_field_edit'   => array(),
			'fields_data_input_field_edit_1' => array(),
		),
		'call'      => 'xml_to_data_input_method',
		'arguments' => array($hash, array('name' => 'Unix - Ping Host', 'type_id' => $type, 'input_string' => $command, 'fields' => array()), array()),
		'dump'      => array('data_input'),
	));

	expect($verdict['tables']['data_input'][0]['input_string'])->toBe($expected);
})->with(function () {
	$hash   = '8bd153aeb06e3ff89efc73f35849a7a0';
	$script = '<path_cacti>/scripts/ss_ping.php <ip>';
	$php    = '<path_php_binary> -q ' . $script;

	yield 'package' => [$hash, '1', base64_encode($script), $php];
	yield 'plain XML' => [$hash, '1', htmlspecialchars($script), $php];
	yield 'already configured' => [$hash, '1', $php, $php];
	yield 'custom method' => [str_repeat('a', 32), '1', $script, $script];
	yield 'custom command' => [$hash, '1', 'wrapper ' . $script, 'wrapper ' . $script];
	yield 'script server' => [$hash, '5', $script, $script];
});

test('the interface query retained by the installer exposes speed for indexing and graph output', function () {
	$query = simplexml_load_file(dirname(__DIR__, 4) . '/resource/snmp_queries/interface.xml');

	expect((string) $query->fields->ifSpeed->direction)->toBe('input-output')
		->and((string) $query->fields->ifHighSpeed->direction)->toBe('input-output');
});
