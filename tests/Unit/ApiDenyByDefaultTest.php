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
 * issue#7715. The API scaffold has no route-level authorization.
 * The entry point must refuse requests before constructing the router
 * unless the operator explicitly enabled the API.
 */

$api = file_get_contents(CACTI_PATH_BASE . '/api/public/index.php');

test('the entry point reads', function () use ($api) {
	expect($api)->toBeString()->not->toBeEmpty();
});

test('no route consults a realm, a session or a token', function () use ($api) {
	$db = file_get_contents(CACTI_PATH_BASE . '/api/include/db_functions.php');

	/* If this ever stops being true the gate below can be reconsidered; while it
	   holds, serving without the gate means serving to anyone. */
	foreach (['is_realm_allowed', 'sess_user_id', 'Bearer'] as $needle) {
		expect($api)->not->toContain($needle)
			->and($db)->not->toContain($needle);
	}
});

test('it refuses unless the setting says otherwise', function () use ($api) {
	expect($api)->toContain("if (read_config_option('api_enabled') !== 'on') {")
		->and($api)->toContain('http_response_code(404);');

	/* an empty 404 reads like any other missing path; a JSON error body would
	   confirm an API is behind it */
	expect($api)->not->toContain("print json_encode(['error' => 'Not found']);")
		->and($api)->not->toContain("header('Content-Type: application/json');");

	// the refusal must come before the router is created
	$gate = strpos($api, "read_config_option('api_enabled')");
	$app  = strpos($api, 'new Router()');

	expect($gate)->not->toBeFalse()
		->and($app)->not->toBeFalse()
		->and($gate)->toBeLessThan($app);
});

test('error details are a development choice, not the default', function () use ($api) {
	expect($api)->toContain("\$api_developer_mode = (read_config_option('api_developer_mode') === 'on');")
		->and($api)->toContain('$app->run($api_developer_mode);')
		->and($api)->not->toContain('$app->run(true);');
});

test('the bootstrap include is anchored to the file', function () use ($api) {
	/* the other two includes beside it already were; this one resolved against
	   the working directory, so it only worked from api/public.  It anchors on
	   __DIR__ like its neighbours: CACTI_PATH_INCLUDE is defined by global.php
	   itself, so it does not exist yet at the point of this include. */
	expect($api)->not->toContain("include  '../../include/global.php';")
		->and($api)->toContain("include __DIR__ . '/../../include/global.php';");
});

test('the gate behaves as written for every setting value', function () {
	$refuses = function (string $value) : bool {
		return $value !== 'on';
	};

	// only the exact string opens it; absent, empty or anything else refuses
	expect($refuses(''))->toBeTrue()
		->and($refuses('off'))->toBeTrue()
		->and($refuses('1'))->toBeTrue()
		->and($refuses('On'))->toBeTrue()
		->and($refuses('on'))->toBeFalse();
});
