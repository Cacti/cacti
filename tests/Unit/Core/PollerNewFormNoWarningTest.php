<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Issue #9248: poller_edit() read $poller['id'] for the Delete button while
 * $poller was still empty on the new data collector form, which logged
 * "Undefined array key id". poller_edit() is loaded unchanged from
 * pollers.php into a fixture namespace with its page helpers replaced.
 */

namespace CactiPollerNewFormFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function gfrv(string $name) : void {
}

function ierv(string $name) : bool {
	return !isset($GLOBALS['fixture_poller_id']);
}

function grv(string $name) : mixed {
	return $GLOBALS['fixture_poller_id'];
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return ['id' => $params[0], 'name' => 'Remote', 'timezone' => 'UTC'];
}

function __(string $text) : string {
	return $text;
}

function __esc(string $text, mixed ...$args) : string {
	return $args === [] ? $text : vsprintf($text, $args);
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function is_realm_allowed(int $realm) : bool {
	return true;
}

function form_start(...$args) : void {
}

function html_start_box(...$args) : void {
}

function html_end_box(...$args) : void {
}

function draw_edit_form(array $form) : void {
}

function inject_form_variables(array $fields, array $values) : array {
	return $fields;
}

function read_config_option(string $name) : string {
	return '';
}

function display_tooltip(string $text) : string {
	return '';
}

function csrf_get_tokens() : string {
	return '';
}

function form_save_buttons(array $buttons) : void {
	$GLOBALS['fixture_buttons'] = array_column($buttons, 'id');
}

if (!function_exists(__NAMESPACE__ . '\poller_edit')) {
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/pollers.php', 'poller_edit', __NAMESPACE__);
}

function render_poller_form(?int $id) : array {
	global $fields_poller_edit;

	$fields_poller_edit               = ['name' => []];
	$GLOBALS['fixture_poller_id']     = $id;
	$GLOBALS['fixture_buttons']       = [];
	$warnings                         = [];

	set_error_handler(function (int $no, string $str) use (&$warnings) {
		$warnings[] = $str;

		return true;
	});

	try {
		poller_edit();
	} finally {
		restore_error_handler();
	}

	return [$warnings, $GLOBALS['fixture_buttons']];
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('fields_poller_edit', 'fixture_buttons', 'fixture_poller_id');
});

test('the new data collector form raises no PHP warning and has no Delete button (#9248)', function () : void {
	[$warnings, $buttons] = render_poller_form(null);

	expect($warnings)->toBe([])
		->and($buttons)->toBe(['return', 'save']);
});

test('an existing remote data collector keeps its Delete button', function () : void {
	[$warnings, $buttons] = render_poller_form(2);

	expect($warnings)->toBe([])
		->and($buttons)->toBe(['delete', 'return', 'save']);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
