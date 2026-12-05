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
 * Page script handlers: the generated on_change handlers of edit forms are
 * bound once the controls exist, and Enter in the Graphs list-mode search
 * applies the filter instead of posting the form.
 */

namespace FormHandlerBindingTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function get_current_page() {
	return 'host.php';
}

function form_hidden_box($name, $value, $default, $return = false) {
	print "<input type='hidden' name='$name' value='$value'>";
}

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function kill_session_var($name) {
	unset($_SESSION[$name]);
}

class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return "nonce='n'";
	}
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html_form.php', 'draw_edit_form', __NAMESPACE__);

function render() {
	ob_start();
	draw_edit_form(array('config' => array(), 'fields' => array('id' => array('method' => 'hidden', 'value' => '1'))));

	return ob_get_clean();
}

test('generated form handlers are bound inside a ready callback', function () {
	$_SESSION = array(
		'form_change_actions' => array('snmp_version' => 'setSNMP()'),
		'form_click_actions'  => array('use_ping' => 'togglePing()'),
	);

	$html = render();

	expect($html)->toContain("<script type=\"text/javascript\" nonce='n'>\n\$(function() {\n")
		->and($html)->toContain("\$('#snmp_version').on('change', function() { setSNMP(); });")
		->and($html)->toContain("\$('#use_ping').on('click', function() { togglePing(); });")
		->and($html)->toContain("\n});\n</script>")
		->and(strpos($html, '$(function() {'))->toBeLessThan(strpos($html, ".on('change'"))
		->and(strpos($html, ".on('click'"))->toBeLessThan(strpos($html, "\n});\n</script>"))
		->and($_SESSION)->not->toHaveKey('form_change_actions');
});

test('a form without generated handlers prints no script', function () {
	$_SESSION = array();

	expect(render())->not->toContain('<script');
});

/* graph_view.php is a page script whose list-mode handlers are inline JavaScript, so nothing there is executable from a unit test; the handler text is checked instead */
test('graph list mode applies the filter when the form is submitted', function () {
	$src   = (string) file_get_contents(dirname(__DIR__, 3) . '/graph_view.php');
	$start = strpos($src, "case 'list':");
	$list  = substr($src, $start);

	expect($start)->not->toBeFalse()
		->and($list)->toContain("\$('#chk').off('submit').on('submit', function(event) {\n\t\t\tevent.preventDefault();\n\t\t\tapplyFilter();\n\t\t});");
});
