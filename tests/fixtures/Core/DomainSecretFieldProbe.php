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
 * Draws the LDAP domain bind password field with the unchanged
 * lib/html_form.php and runs the unchanged password line of the
 * user_domains.php save code against a stored value, printing the outcome
 * as JSON. The page helpers that read the request or the database are
 * replaced here.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);

function html_escape($string) {
	return htmlspecialchars((string) $string, ENT_QUOTES, 'UTF-8');
}

function __($text) {
	return $text;
}

function __esc($text) {
	return html_escape($text);
}

function isset_request_var($name) {
	return isset($_REQUEST[$name]);
}

function get_nfilter_request_var($name, $default = '') {
	return $_REQUEST[$name] ?? $default;
}

function form_input_validate($value, $field_name, $regexp_match, $allow_nulls, $custom_message = 3) {
	return $value;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return $GLOBALS['stored'][$params[0]] ?? false;
}

require $root . '/lib/html_form.php';

/* user_domains.php: the field definition and the save line, unchanged */
$page = file_get_contents($root . '/user_domains.php');

if (!preg_match("/'specific_password' => array\\((.*?)\\n\\t\\t\\t\\),/s", $page, $field) ||
	!preg_match("/\\\$save\\['specific_password'\\]\\s*=.*?;\\n/", $page, $save_line)) {
	fwrite(STDERR, "user_domains.php password field not found\n");
	exit(2);
}

/* Only checked-in source is written to the slice, never request data. */
$slice = tempnam(sys_get_temp_dir(), 'cacti-domain-secret-');
file_put_contents($slice, '<?php function domain_password_field() { return array(' . $field[1] . '); }' . "\n" .
	'function domain_save_password($domain_id) { $save = array(); ' . $save_line[0] . ' return $save[\'specific_password\']; }');
require $slice;
unlink($slice);

$field = domain_password_field();
$marker = 'stored-bind-' . bin2hex(random_bytes(6));

/* the edit page for a domain with a stored bind password */
$_SESSION = array();
$field['value'] = $marker;

ob_start();
draw_edit_control('specific_password', $field);
$html = ob_get_clean();

$GLOBALS['stored'] = array(7 => $marker);

$saves = array();

foreach (array(
	'blank'          => array('specific_password' => '', 'specific_password_confirm' => ''),
	'typed'          => array('specific_password' => 'typed-value', 'specific_password_confirm' => 'typed-value'),
	'blank, cleared' => array('specific_password' => '', 'specific_password_confirm' => '', 'specific_password_clear' => 'on'),
) as $label => $request) {
	$_REQUEST      = $request;
	$saves[$label] = domain_save_password(7) === $marker ? 'kept' : domain_save_password(7);
}

print json_encode(array(
	'marker in page'  => strpos($html, $marker) !== false,
	'stored notice'   => strpos($html, 'A value is stored') !== false,
	'clear checkbox'  => strpos($html, "id='specific_password_clear'") !== false,
	'saves'           => $saves,
));
