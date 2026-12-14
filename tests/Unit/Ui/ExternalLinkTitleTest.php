<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The page title of an External Link follows the path of the page and then
 * names the link.  It used to start with the link title, joined to the page
 * name without a space.  The link title stays unescaped, as the page header
 * escapes the whole title once.
 */

namespace CactiExternalLinkTitleTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', 'draw_navigation_text', __NAMESPACE__);

function api_plugin_hook_function($name, $data) {
	return $data;
}

function get_current_page() {
	return 'link.php';
}

function isempty_request_var($name) {
	return true;
}

function isset_request_var($name) {
	return false;
}

function get_nfilter_request_var($name) {
	return '';
}

function get_selected_theme() {
	return 'modern';
}

function resolve_navigation_variables($text) {
	return $text;
}

function html_escape($text) {
	return htmlspecialchars($text, ENT_QUOTES);
}

function __($text, ...$args) {
	return vsprintf($text, $args);
}

function db_fetch_row_prepared($sql, $params) {
	return array('title' => 'Wiki & Docs', 'style' => $GLOBALS['elt_style']);
}

function link_navigation(string $style, string $type) : string {
	$GLOBALS['config']      = array('url_path' => '/cacti/');
	$GLOBALS['elt_style']   = $style;
	$GLOBALS['navigation']  = array(
		'index.php:' => array('title' => 'Console', 'mapping' => '', 'url' => 'index.php', 'level' => '0'),
		'link.php:'  => array('title' => 'External Link', 'mapping' => 'index.php:', 'url' => 'link.php', 'level' => '1'),
	);
	$_SERVER['REQUEST_URI'] = '/cacti/link.php?id=3';

	return draw_navigation_text($type);
}

test('the page title names the External Link after the page path', function () {
	expect(link_navigation('TAB', 'title'))->toBe('Console > External Link Wiki &amp; Docs');
	expect(link_navigation('CONSOLE', 'title'))->toBe('Console > External Link Wiki &amp; Docs');
});

test('the breadcrumbs still name the link once', function () {
	expect(link_navigation('TAB', 'url'))->toBe("<ul id='breadcrumbs'><li><a id='nav_0'>Wiki &amp; Docs</a></li></ul>");
	expect(link_navigation('CONSOLE', 'url'))->toContain("<li><a id='nav_1' href='#'>Link Wiki &amp; Docs</a></li>");
});
