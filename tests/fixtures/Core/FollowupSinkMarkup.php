<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\FollowupSinkMarkup;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Changed-line coverage probe for the graph list wrapper: the title font size
 * is free text in the settings and must stay inside its attribute.  The
 * production functions are loaded unchanged; only their I/O boundaries are
 * stubbed.
 */

class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}

$GLOBALS['fsm_title'] = '';

function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}
function read_config_option($name) {
	return '';
}
function read_user_setting($name, $default = '') {
	return ['custom_fonts' => 'on', 'title_size' => $GLOBALS['fsm_title'], 'num_columns' => 2, 'page_refresh' => 30][$name] ?? $default;
}
function get_current_graph_start() {
	return -86400;
}
function get_current_graph_end() {
	return 0;
}
function is_realm_allowed($realm) {
	return false;
}

$root = dirname(__DIR__, 3);

\cacti_fixture_source_function($root . '/lib/html.php', 'html_graph_area', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/html.php', 'html_escape', __NAMESPACE__);

$GLOBALS['fsm_title'] = "10' data-injected='1";
$graphs               = [['local_graph_id' => 5, 'width' => 500, 'height' => 100, 'title_cache' => 't', 'host_id' => 1, 'disabled' => '']];
ob_start();
html_graph_area($graphs);
$html     = ob_get_clean();
$document = new \DOMDocument();
$previous = libxml_use_internal_errors(true);
$document->loadHTML('<!DOCTYPE html><html><body>' . $html . '</body></html>');
libxml_use_internal_errors($previous);
$wrapper = (new \DOMXPath($document))->query("//div[@class='graphWrapper']")->item(0);

if ($wrapper === null || $wrapper->getAttribute('title_font_size') !== $GLOBALS['fsm_title'] || $wrapper->hasAttribute('data-injected')) {
	throw new \RuntimeException('the title font size was not escaped');
}

print json_encode(['passed' => 1], JSON_THROW_ON_ERROR) . "\n";
