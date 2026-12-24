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

declare(strict_types = 1);

use function CactiHandOff\request;

require_once dirname(__DIR__) . '/fixtures/handoff_request.php';

it('preserves local return paths and falls back for external URLs', function (string $url, string $expected) {
	request('login.php');
	$_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'] = 'monitor.example.test';

	expect(validate_redirect_url($url))->toBe($expected);
})->with([
	'other host' => ['https://other.example.test/graphs', 'index.php'],
	'local path' => ['/cacti/graph_view.php?id=50', '/cacti/graph_view.php?id=50'],
]);
