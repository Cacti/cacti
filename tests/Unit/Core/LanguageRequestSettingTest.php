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

// Sign-in reads user_language, so a language request has to be stored under that name.
test('a requested language is stored as the setting that sign-in reads', function (string $forced, string $user, string $guest, array $stored) {
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/fixtures/Core/LanguageRequestProbe.php', $forced, $user, $guest], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output  = (string) stream_get_contents($pipes[1]);
	$errors  = (string) stream_get_contents($pipes[2]);

	expect(proc_close($process))->toBe(0, $output . $errors)
		->and(json_decode(substr($output, strrpos($output, "\n") ?: 0), true))->toBe($stored);
})->with([
	'the language a user picks'                   => ['', '5', '', ['user_language' => 'de-DE']],
	'a user beside a guest account'               => ['', '5', '3', ['user_language' => 'de-DE']],
	'the language the configuration forces'       => ['fr-FR', '5', '', []],
	'a guest session, account named by id'        => ['', '3', '3', []],
	'a guest session, account named by user name' => ['', '3', 'guest', []],
	'a request before anyone is signed in'        => ['', '0', '3', []],
]);
