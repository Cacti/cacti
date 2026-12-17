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
 * Changed-line coverage probe for output escaping in the login provider edit
 * form (stored base_url setting), the confirmation form's action id default
 * and the graph list wrapper (title font size).  The production functions are
 * loaded unchanged; only their I/O boundaries are stubbed.
 */

foreach (['PROVIDER_TYPE_LDAP' => 1, 'PROVIDER_TYPE_AD' => 2, 'PROVIDER_TYPE_SAML2' => 3, 'PROVIDER_TYPE_OPENID' => 4] as $name => $value) {
	define($name, $value);
}

class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}

$GLOBALS['fsm_drawn'] = [];
$GLOBALS['fsm_base']  = '';

function __($text, ...$args) {
	return $args === [] ? $text : vsprintf($text, $args);
}
function __esc($text, ...$args) {
	return htmlspecialchars(__($text, ...$args), ENT_QUOTES, 'UTF-8');
}
function htmle($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}
function gfrv($name) {
}
function ierv($name) {
	return true;
}
function grv($name) {
	return '';
}
function gnrv($name) {
	return $name === 'drp_action' ? '1' : '';
}
function read_config_option($name) {
	return $name === 'base_url' ? $GLOBALS['fsm_base'] : '';
}
function read_user_setting($name, $default = '') {
	return ['custom_fonts' => 'on', 'title_size' => $GLOBALS['fsm_title'] ?? '', 'num_columns' => 2, 'page_refresh' => 30][$name] ?? $default;
}
function inject_form_variables($fields, $values = []) {
	return $fields;
}
function form_start(...$args) {
}
function form_end(...$args) {
}
function html_start_box(...$args) {
}
function html_end_box(...$args) {
}
function form_save_button(...$args) {
}
function top_header() {
}
function bottom_footer() {
}
function draw_edit_form($array) {
	$GLOBALS['fsm_drawn'] = $array;
}
function get_current_page() {
	return 'graph_view.php';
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

/**
 * Stands in for the provider class provider_edit() asks for the automatic
 * linking window; this fixture only checks the escaping of the form.
 */
final class OpenIdLoginProvider {
	/**
	 * Report no automatic linking window.
	 *
	 * @param array $parameters The provider's stored parameters.
	 *
	 * @return string Always ''.
	 */
	public static function legacyLinkStatus(array $parameters) : string {
		return '';
	}
}

$root = dirname(__DIR__, 3);

\cacti_fixture_source_function($root . '/login_providers.php', 'provider_edit', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/html_form.php', 'form_continue_confirmation', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/html.php', 'html_graph_area', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/html.php', 'html_escape_attr', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_js_encode', __NAMESPACE__);

function fsm_assert(bool $ok, string $message) : void {
	if (!$ok) {
		throw new \RuntimeException($message);
	}
}

$passed = 0;

// base_url is stored free text; both descriptions that embed it must stay inert.
$GLOBALS['fsm_base'] = 'https://cacti.example/"><b id="x">/';
ob_start();
provider_edit();
ob_end_clean();
$fields = $GLOBALS['fsm_drawn']['fields'];

foreach (['sp_entity_id', 'oidc_redirect_uri'] as $name) {
	fsm_assert(!str_contains($fields[$name]['description'], '<b id="x">'), "$name description is not escaped");
	fsm_assert(str_contains($fields[$name]['description'], 'https://cacti.example/&quot;&gt;&lt;b id=&quot;x&quot;&gt;'), "$name description lost the base URL");
	$passed++;
}

// A missing action id falls back to 1 under the key the form later reads.
$form_data = [
	'general' => ['page' => 'x.php', 'actions' => ['1' => 'Go'], 'optvar' => 'drp_action', 'item_array' => [3], 'item_list' => '', 'eaction' => 'save_me'],
	'options' => ['1' => ['message' => 'Go', 'cont' => 'Go']],
];
ob_start();
form_continue_confirmation($form_data);
$html = ob_get_clean();
fsm_assert(str_contains($html, "name='save_me' value='1' form='action_confirm'"), 'the action id default was not rendered');
$passed++;

// The title font size is free text in the settings; it stays inside its attribute.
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
fsm_assert($wrapper !== null && $wrapper->getAttribute('title_font_size') === $GLOBALS['fsm_title'] && !$wrapper->hasAttribute('data-injected'), 'the title font size was not escaped');
$passed++;

print json_encode(['passed' => $passed], JSON_THROW_ON_ERROR) . "\n";
