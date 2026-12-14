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
 * Plugins may store a message as plain text, in the session or in $messages,
 * instead of the level/message/title array raise_message() builds. The text
 * must be displayed as an error, as plain text in place of the whole message
 * list already is, and must not end the request.
 */

require_once dirname(__DIR__, 2) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/functions.php';

beforeEach(function () : void {
	$this->saved         = [$GLOBALS['messages'] ?? null, $_SESSION ?? null];
	$GLOBALS['messages'] = [];
	$_SESSION            = [];
});

afterEach(function () : void {
	[$GLOBALS['messages'], $session] = $this->saved;

	if ($session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $session;
	}
});

test('a plain-text session message counts as an error', function () : void {
	$_SESSION[SESS_MESSAGES] = ['notice' => 'Saved by a plugin'];

	expect(get_message_max_type())->toBe(MESSAGE_LEVEL_ERROR);

	$_SESSION[SESS_MESSAGES]['saved'] = ['message' => 'Saved', 'level' => MESSAGE_LEVEL_INFO];

	expect(get_message_max_type())->toBe(MESSAGE_LEVEL_MIXED);
});

test('a plain-text session message is displayed with its own text', function () : void {
	$_SESSION[SESS_MESSAGES] = ['notice' => 'Saved by a plugin', 'saved' => ['message' => 'Saved', 'level' => MESSAGE_LEVEL_INFO]];

	expect(json_decode(display_output_messages(), true))->toBe([
		['id' => 'notice', 'level' => MESSAGE_LEVEL_ERROR, 'message' => 'Saved by a plugin', 'title' => null],
		['id' => 'saved', 'level' => MESSAGE_LEVEL_INFO, 'message' => 'Saved', 'title' => null],
	])->and($_SESSION)->not->toHaveKey(SESS_MESSAGES);
});

test('a predefined message stored as plain text can be raised', function () : void {
	$GLOBALS['messages']['plugin_saved'] = 'Saved by a plugin';

	expect(raise_message('plugin_saved'))->toBeTrue()
		->and($_SESSION[SESS_MESSAGES]['plugin_saved'])
		->toBe(['message' => 'Saved by a plugin', 'level' => MESSAGE_LEVEL_NONE, 'title' => null]);
});
