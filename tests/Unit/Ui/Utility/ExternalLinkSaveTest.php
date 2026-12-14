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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

beforeAll(function () {
	$GLOBALS['external_link_save'] = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/ExternalLinkSaveProbe.php');
});

test('a Web URL link saves the url and a file link the sanitized file name', function () {
	$res = $GLOBALS['external_link_save'];

	expect($res['new_url']['contentfile'])->toBe('https://example.com/r2a?a=1&b=2')
		->and($res['edit_url']['contentfile'])->toBe('https://example.com/')
		->and($res['edit_file']['contentfile'])->toBe('my_page.php')
		->and($res['new_url']['messages'])->toBe([]);
});

test('an empty or invalid Web URL is refused instead of being saved as page 0', function (string $case) {
	$res = $GLOBALS['external_link_save'][$case];

	expect($res['contentfile'])->toBeNull()
		->and($res['messages'])->toBe(['badurl'])
		->and($res['error_field'])->toBe(['fileurl']);
})->with(['empty_url', 'not_a_url', 'javascript']);

test('a link moves past a gap in the order and a bulk delete closes the gap', function () {
	$res = $GLOBALS['external_link_save']['order'];

	expect($res['gap_down'])->toBe([1, 2, 4, 3])
		->and($res['gap_up'])->toBe([1, 2, 3, 4])
		->and($res['deleted'])->toBe([1, 2, 3]);
});

test('only a new link is placed last, an edited link keeps its sort order', function () {
	$res = $GLOBALS['external_link_save'];

	expect($res['new_url']['sortorder'])->toBe(5)
		->and($res['edit_url']['sortorder'])->toBeNull()
		->and($res['edit_file']['sortorder'])->toBeNull();
});

test('the External Links list sorts by Enabled', function () {
	expect($GLOBALS['external_link_save']['list']['enabled'])->toMatchArray([
		'error'       => '',
		'titles'      => ['Beta', 'Alpha'],
		'sort_errors' => [],
	]);
});

test('the empty External Links list spans the table and the header opens no second form', function () {
	$list = $GLOBALS['external_link_save']['list']['empty'];

	expect($list['empty'])->toBe([$list['columns'], 'No External Links Found'])
		->and($list['include_form'])->toBeFalse();
});
