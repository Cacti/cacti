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
 * With $cacti_db_session enabled, the sign-in page's session holds the CSRF
 * token before anyone has signed in. The database session handler must store
 * that session, or the login POST arrives with a token the server no longer
 * has and is refused. include/session.php returns early on the command line,
 * so the fixture loads its handler functions into an isolated process.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('the database session handler stores a sign-in session and skips an empty one', function () : void {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/DbSessionWrite.php', [], true);

	expect($verdict['sessions'])->toBe(['anonymous']);
});
