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
 * The header box buttons and the report tabs write strings that a caller
 * supplies. Each is encoded for the HTML context it lands in, and text that
 * is already encoded is not encoded twice. The functions are loaded into this
 * namespace with the request helpers replaced.
 */

namespace CactiRenderOutputContextTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

const MARKUP = "x'><b id=injected>";

function __(string $text, ...$args) : string {
	return $text;
}

function get_current_page(bool $basename = true) : string {
	return 'graph_view.php';
}

function html_help_page(string $page) : bool {
	return false;
}

function isempty_request_var(string $name) : bool {
	return empty($GLOBALS['render_request'][$name]);
}

function isset_request_var(string $name) : bool {
	return isset($GLOBALS['render_request'][$name]);
}

function get_nfilter_request_var(string $name) : string {
	return (string) $GLOBALS['render_request'][$name];
}

function get_request_var(string $name) : string {
	return (string) $GLOBALS['render_request'][$name];
}

function set_request_var(string $name, string $value) : void {
	$GLOBALS['render_request'][$name] = $value;
}

function get_reports_page() : string {
	return 'reports_user.php';
}

function render(callable $draw) : string {
	ob_start();
	$draw();

	return (string) ob_get_clean();
}

foreach ([
	dirname(__DIR__, 4) . '/lib/html.php'         => ['html_start_box'],
	dirname(__DIR__, 4) . '/lib/html_reports.php' => ['reports_tabs'],
] as $file => $functions) {
	foreach ($functions as $function) {
		\cacti_fixture_source_function($file, $function, __NAMESPACE__);
	}
}

beforeEach(function () {
	$GLOBALS['config']         = ['poller_id' => 1, 'connection' => 'online', 'url_path' => '/'];
	$GLOBALS['render_request'] = [];
});

test('the header box add button writes its label as text', function () {
	$html = render(fn () => html_start_box('Title', '100%', true, 3, 'center', 'page.php', MARKUP));

	expect($html)->not->toContain('<b id=injected>')
		->and($html)->toContain("title='x&apos;&gt;&lt;b id=injected&gt;'");
});

test('the header box icon buttons write their title, id and classes as text', function () {
	$icons = [['title' => MARKUP, 'id' => MARKUP, 'class' => MARKUP]];
	$html  = render(fn () => html_start_box('Title', '100%', true, 3, 'center', $icons));

	expect($html)->not->toContain('<b id=injected>')
		->and(substr_count($html, 'x&apos;&gt;&lt;b id=injected&gt;'))->toBeGreaterThanOrEqual(3);
});

test('a label that is already encoded is not encoded twice', function () {
	$html = render(fn () => html_start_box('Title', '100%', true, 3, 'center', 'page.php', 'Tom &amp; Jerry'));

	expect($html)->toContain("title='Tom &amp; Jerry'");
});

test('the report tabs print the report id as a number and encode the tab', function () {
	$GLOBALS['render_request'] = ['id' => '7', 'tab' => "details'&x=<b>"];
	$html                      = render(fn () => reports_tabs(7));

	expect($html)->toContain('action=send&amp;id=7&amp;tab=details%27%26x%3D%3Cb%3E')
		->and($html)->not->toContain('<b>');
});
