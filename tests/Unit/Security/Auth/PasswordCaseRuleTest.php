<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('the mixed case rule needs a lower case and an upper case letter', function (string $password, bool $accepted) {
	[$answer] = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/PasswordCaseProbe.php', [json_encode([$password])]);

	expect($answer)->toBe($accepted ? 'ok' : 'Your password must contain a mix of lower case and upper case characters!');
})->with([
	'mixed'                        => ['Passw0rd!', true],
	'lower case only'              => ['passw0rd!', false],
	'upper case only'              => ['PASSW0RD!', false],
	'accented mixed'               => ['ÉCOLE-éTÉ1', true],
	'accented lower case only'     => ['écolière1', false],
	'accented upper case only'     => ['ÉCOLIÈRE1', false],
	'upper case with accented low' => ['PASSWöRD1', true],
	'no letters'                   => ['12345678!', false],
]);
