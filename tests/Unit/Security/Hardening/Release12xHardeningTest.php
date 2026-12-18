<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once __DIR__ . '/../../../../lib/html_utility.php';
require_once __DIR__ . '/../../../../lib/html_form.php';
require_once __DIR__ . '/../../../../lib/api_automation.php';

if (!function_exists('__esc')) {
	function __esc(string $text) : string {
		return html_escape($text);
	}
}

$root = dirname(__DIR__, 4);

test('form_text_box() escapes title and masked aria-label attributes', function () {
	ob_start();
	form_text_box('test_field', 'val', '', 255, 30, 'text', 0, '', 'Tip "quote" <tag>');
	$html = ob_get_clean();

	expect($html)->toContain('title="' . html_escape('Tip "quote" <tag>') . '"')
		->and($html)->not->toContain('title="Tip "quote" <tag>"');

	ob_start();
	form_text_box('secret_field', 'val', '', 255, 30, 'masked', 0, '', 'Secret <tag>');
	$maskedHtml = ob_get_clean();

	expect($maskedHtml)->toContain(html_escape('Secret <tag>'))
		->and($maskedHtml)->not->toContain('Secret <tag>');
});

test('form_selectable_cell() HTML-escapes the title attribute', function () {
	ob_start();
	form_selectable_cell('safe', 'row1', '', '', 'Tip "quote" <tag>');
	$cell = ob_get_clean();

	expect($cell)->toContain("title='" . html_escape('Tip "quote" <tag>') . "'")
		->and($cell)->not->toContain('<tag>');
});

test('get_filter_request_var() rejects non-string input for FILTER_VALIDATE_IS_NUMERIC_LIST', function () {
	expect(html_filter_accepts_array(FILTER_VALIDATE_IS_NUMERIC_LIST, array()))->toBeFalse();
});

test('automation_string_replace() escapes unescaped delimiter characters without double-escaping', function () {
	expect(automation_string_replace('eth0/1', 'eth0_1', 'ifDescr eth0/1'))->toBe(array('ifDescr eth0_1'))
		->and(automation_string_replace('eth0\/1', 'eth0_1', 'ifDescr eth0/1'))->toBe(array('ifDescr eth0_1'));
});

test('data_input.php blocks modifying or deleting system data input methods by hash', function () use ($root) {
	$source = file_get_contents($root . '/data_input.php');

	$savePos = strpos($source, 'function form_save()');
	$saveBody = substr($source, $savePos, 2000);
	expect($saveBody)->toContain('in_array($existing_hash, $hash_system_data_inputs, true)');

	$actionsPos = strpos($source, 'function form_actions()');
	$actionsBody = substr($source, $actionsPos, 2200);
	expect($actionsBody)->toContain('AND hash IN (');
});

test('plugins.php, pollers.php, and sites.php escape LIKE wildcards and validate plugin webpage scheme', function () use ($root) {
	$plugins = file_get_contents($root . '/plugins.php');
	expect($plugins)->toContain("str_replace(array('\\\\', '%', '_'), array('\\\\\\\\', '\\\\%', '\\\\_')")
		->and($plugins)->toContain("in_array(\$webpage_scheme, array('http', 'https'), true)");

	$pollers = file_get_contents($root . '/pollers.php');
	expect(substr_count($pollers, "str_replace(array('\\\\', '%', '_'), array('\\\\\\\\', '\\\\%', '\\\\_')"))->toBeGreaterThanOrEqual(2)
		->and($pollers)->toContain("filter_var(\$poller['dbport'], FILTER_VALIDATE_INT");

	$sites = file_get_contents($root . '/sites.php');
	expect(substr_count($sites, "str_replace(array('\\\\', '%', '_'), array('\\\\\\\\', '\\\\%', '\\\\_')"))->toBeGreaterThanOrEqual(2);
});

test('test_database_connection() rejects invalid host, port, retries, and TLS paths at runtime', function () use ($root) {
	$pollers = file_get_contents($root . '/pollers.php');
	$start = strpos($pollers, 'function test_database_connection(');
	$end = strpos($pollers, "\n}\n", $start);
	$fnCode = substr($pollers, $start, $end - $start + 2);

	$ns = 'CactiTestDbConn_' . substr(md5(__FILE__), 0, 8);
	$wrapped = "namespace {$ns};\n"
		. "function __(\$s) { return \$s; }\n"
		. "function db_connect_real(...\$args) { return (object) ['ok' => true]; }\n"
		. "function db_close(\$c) {}\n"
		. $fnCode;
	eval($wrapped);

	$fn = "\\{$ns}\\test_database_connection";
	$base = array(
		'dbtype' => 'mysql', 'dbhost' => '127.0.0.1', 'dbuser' => 'cacti', 'dbpass' => 'pw',
		'dbdefault' => 'cacti', 'dbport' => '3306', 'dbretries' => '2',
		'dbssl' => '', 'dbsslkey' => '', 'dbsslcert' => '', 'dbsslca' => '',
	);

	ob_start();
	expect($fn(array_merge($base, array('dbhost' => array('127.0.0.1')))))->toBeFalse();
	expect($fn(array_merge($base, array('dbhost' => 'bad host'))))->toBeFalse();
	expect($fn(array_merge($base, array('dbport' => '70000'))))->toBeFalse();
	expect($fn(array_merge($base, array('dbretries' => '-1'))))->toBeFalse();
	expect($fn(array_merge($base, array('dbsslca' => "bad\npath"))))->toBeFalse();
	expect($fn(array_merge($base, array('dbssl' => 'on', 'dbsslca' => '/nonexistent/ca.pem'))))->toBeFalse();
	ob_end_clean();

	ob_start();
	$fn($base);
	$okOut = ob_get_clean();
	expect($okOut)->toContain('Connection Successful');
});

test('user_admin.php escapes realm display labels with form_selectable_ecell()', function () use ($root) {
	$source = file_get_contents($root . '/user_admin.php');

	expect($source)->toContain('form_selectable_ecell($realm, $user[\'id\']);')
		->and($source)->not->toContain('form_selectable_cell($realm, $user[\'id\']);');
});

test('utilities.php guards missing closing bracket in utilities_view_logfile()', function () use ($root) {
	$source = file_get_contents($root . '/utilities.php');
	$pos = strpos($source, 'while ($host_start)');
	$block = substr($source, $pos, 800);

	expect($block)->toContain('$host_end === false')
		->and($block)->toContain('$ds_end === false');
});

test('poller_maintenance.php skips symlinks when purging rotated logs', function () use ($root) {
	$source = file_get_contents($root . '/poller_maintenance.php');
	$pos = strpos($source, 'Cacti Log Rotation - Purging all');
	$block = substr($source, $pos, 1200);

	expect($block)->toContain('!is_link($baselogdir . $d)');
});

test('data_source_profiles.php and midwinter/main.js avoid raw HTML injection', function () use ($root) {
	$dsp = file_get_contents($root . '/data_source_profiles.php');
	expect($dsp)->not->toContain(".html('<em>'+data+'</em>')");

	$mw = file_get_contents($root . '/include/themes/midwinter/main.js');
	expect($mw)->toContain('DOMPurify.sanitize(rubric)')
		->and($mw)->toContain('DOMPurify.sanitize(category)')
		->and($mw)->toContain('DOMPurify.sanitize(action)');
});

test('lib/import.php disables network access when parsing package XML', function () use ($root) {
	$import = file_get_contents($root . '/lib/import.php');

	expect($import)->toContain("simplexml_load_string(\$data, 'SimpleXMLElement', LIBXML_NONET)")
		->and($import)->toContain("simplexml_load_string(\$xml, 'SimpleXMLElement', LIBXML_NONET)");
});
