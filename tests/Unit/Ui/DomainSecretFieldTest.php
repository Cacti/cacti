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
 * The LDAP domain edit page never writes the stored bind password into the
 * page. Saving with the field blank keeps it, a typed value replaces it, and
 * only the field's clear checkbox blanks it. The checks run in a child process
 * (tests/fixtures/Core/DomainSecretFieldProbe.php), so its helper stubs stay
 * out of the rest of the suite.
 */

test('the domain bind password is not drawn into the edit page and a blank save keeps it', function () {
	$output = array();
	$status = 0;

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/fixtures/Core/DomainSecretFieldProbe.php') . ' 2>&1', $output, $status);

	$text = implode("\n", $output);

	expect($status)->toBe(0, $text);
	expect(json_decode($text, true))->toBe(array(
		'marker in page' => false,
		'stored notice'  => true,
		'clear checkbox' => true,
		'saves'          => array(
			'blank'          => 'kept',
			'typed'          => 'typed-value',
			'blank, cleared' => '',
		),
	), $text);
});
