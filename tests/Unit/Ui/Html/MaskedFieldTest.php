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
 * A masked field hides its value on the screen until the button next to it is
 * used. It is for values such as the SNMP community, which the form still needs
 * to show and send back.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function masked_field_html($type, $value) {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/MaskedFieldProbe.php', array($type, $value))['html'];
}

test('a masked field keeps its value and gets a button that shows it', function () {
	$html = masked_field_html('masked', "o'comm");

	expect($html)->toStartWith("<input type='password' autocomplete=\"new-password\"")
		->and($html)->toContain(" id='snmp_community'")
		->and($html)->toContain("value='o&#039;comm'>")
		->and($html)->toContain("<button type='button'")
		->and($html)->toContain("aria-controls='snmp_community' aria-pressed='false' aria-label='Show Nom de l&#039;hôte'")
		->and(substr_count($html, '<input'))->toBe(1);
});

test('any other text box is drawn as before', function ($type) {
	$html = masked_field_html($type, 'public');

	expect($html)->toStartWith("<input type='text' autocomplete=\"off\"")
		->and($html)->not->toContain('<button');
})->with(array('', 'text', 'hidden'));

test('the SNMP community is a masked field on the forms and on the settings page', function ($file, $indent) {
	$source = file_get_contents(dirname(__DIR__, 4) . $file);

	expect(preg_match("/^{$indent}'snmp_community' => array\(\n(.*?)^{$indent}\t?\),/ms", $source, $field))->toBe(1)
		->and($field[1])->toContain("'type' => 'masked'");
})->with(array(
	'forms'    => array('/include/global_form.php', "\t"),
	'settings' => array('/include/global_settings.php', "\t\t"),
));
