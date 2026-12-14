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

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

/*
 * - user_setting_exists() answers for the user and setting it is asked about;
 * - a user setting saved for another account does not change what the
 *   session user reads;
 * - raise_message() adds to a message list that a plugin stored as plain text;
 * - sanitize_uri() takes no action from a list in the request.
 *
 * The probe runs the checked-in functions of lib/functions.php with a stub
 * database, session and request.
 */

function user_setting_and_message_scope() {
	static $verdict = null;

	if ($verdict === null) {
		$verdict = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/UserSettingAndMessageScope.php');
	}

	return $verdict;
}

test('a user setting is looked up for the user and name asked about', function () {
	// language exists for user 7 only, theme is added for user 7 and language for user 8 later
	expect(user_setting_and_message_scope()['exists'])->toBe(array(true, false, false, true, true));
});

test('no user has a setting while the settings table does not exist', function () {
	expect(user_setting_and_message_scope()['no table'])->toBeFalse();
});

test('saving a setting for another account leaves the session user setting alone', function () {
	// own value, after another account was saved, that account read directly, and the own value saved
	expect(user_setting_and_message_scope()['session'])->toBe(array('mine', 'mine', 'theirs', 'mine', 'changed'));
});

test('a message raised while plain text is stored for the whole list keeps that text', function () {
	$whole = user_setting_and_message_scope()['messages']['whole list'];

	expect($whole)->toBeArray()
		->and($whole['stored'])->toBe(array(
			'custom_error' => array('level' => MESSAGE_LEVEL_ERROR, 'message' => 'Stored by a plugin'),
			'saved'        => array('message' => 'Saved', 'level' => MESSAGE_LEVEL_INFO),
		))
		->and($whole['level'])->toBe(MESSAGE_LEVEL_MIXED)
		->and($whole['shown']['message'])->toBe('<span class="deviceDown">Stored by a plugin</span><br><span class="deviceUp">Saved</span>');
});

test('a message raised while empty text is stored for the whole list is the only message', function () {
	$empty = user_setting_and_message_scope()['messages']['empty text'];

	expect($empty)->toBeArray()
		->and($empty['stored'])->toBe(array('saved' => array('message' => 'Saved', 'level' => MESSAGE_LEVEL_INFO)))
		->and($empty['level'])->toBe(MESSAGE_LEVEL_INFO);
});

test('a message raised next to stored messages keeps them', function () {
	$list = user_setting_and_message_scope()['messages']['list'];

	expect(array_keys($list['stored']))->toBe(array('first', 'saved'))
		->and($list['level'])->toBe(MESSAGE_LEVEL_MIXED);
});

test('a message predefined as plain text is raised as an ordinary notice', function () {
	$predefined = user_setting_and_message_scope()['messages']['predefined text'];

	expect($predefined['stored'])->toBe(array('plugin_saved' => array('message' => 'Saved by a plugin', 'level' => MESSAGE_LEVEL_NONE)))
		->and($predefined['level'])->toBe(MESSAGE_LEVEL_NONE);
});

test('sanitize_uri leaves an address as it was', function ($name, $expected) {
	expect(user_setting_and_message_scope()['uri'][$name])->toBe($expected);
})->with(array(
	'tree'  => array('plain', '/cacti/graph_view.php?action=tree&id=2'),
	'other' => array('text', 'host.php?action=edit&id=5'),
	'bare'  => array('bare', '/cacti/graph_view.php?id=2&action=preview'),
));

test('sanitize_uri takes no action from a list', function ($name, $expected) {
	expect(user_setting_and_message_scope()['uri'][$name])->toBe($expected);
})->with(array(
	'list'       => array('action list', '/cacti/graph_view.php?action='),
	'empty list' => array('action empty list', '/cacti/graph_view.php?action='),
	'text'       => array('action text', '/cacti/graph_view.php?action=tree'),
));
