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

test('the message level matches what is displayed', function (mixed $stored) : void {
	$_SESSION[SESS_MESSAGES] = $stored;

	$levels = array_unique(array_column(json_decode(display_output_messages(), true), 'level'));

	// MESSAGE_LEVEL_NONE when nothing is displayed, the level when all agree, else mixed
	$expected = $levels === [] ? MESSAGE_LEVEL_NONE : (count($levels) === 1 ? $levels[0] : MESSAGE_LEVEL_MIXED);

	$_SESSION[SESS_MESSAGES] = $stored;

	expect(get_message_max_type())->toBe($expected);
})->with([
	'text in place of the list'  => ['Saved by a plugin'],
	'empty text for the list'    => [''],
	'empty entry'                => [['notice' => '']],
	'null entry'                 => [['notice' => null]],
	'empty entry beside a shown' => [['notice' => '', 'saved' => ['message' => 'Saved', 'level' => MESSAGE_LEVEL_INFO]]],
	'entry without text'         => [['notice' => ['level' => MESSAGE_LEVEL_ERROR, 'message' => '']]],
	'text beside an entry'       => [['notice' => 'Saved by a plugin', 'saved' => ['message' => 'Saved', 'level' => MESSAGE_LEVEL_INFO]]],
	'two errors'                 => [['one' => 'First', 'two' => ['message' => 'Second', 'level' => MESSAGE_LEVEL_ERROR]]],
]);

test('the level of a list given to get_message_max_type matches what is displayed', function (mixed $list, int $level) : void {
	expect(get_message_max_type($list))->toBe($level);
})->with([
	'text'         => ['Saved by a plugin', MESSAGE_LEVEL_ERROR],
	'empty text'   => ['', MESSAGE_LEVEL_NONE],
	'empty entry'  => [['notice' => ''], MESSAGE_LEVEL_NONE],
	'null entry'   => [['notice' => null], MESSAGE_LEVEL_NONE],
]);
