<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';
test('plain and encoded data-input imports validate stored command syntax (#7472)', function () {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/DataInputCommand.php');
	expect($result['import_cases'])->toBe(42);
});
test('data-input form rejects shell syntax and control characters and keeps quoted placeholders (#7472)', function (string $command, bool $allowed) {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/DataInputCommand.php', ['form', base64_encode($command)]);
	expect($result['writes'])->toBe($allowed ? 1 : 0)->and($result['blocked'])->toBe(!$allowed);
})->with([
	['<path_php_binary> <path_cacti>/scripts/query.php <hostname>', true],
	['"<path_php_binary>" <path_cacti>/scripts/query.php "<hostname>"', true],
	["<path_php_binary>\t<path_cacti>/scripts/query.php <hostname>", true],
	['echo alpha; label', false],
	["echo alpha\nlabel", false],
	["echo alpha\0label", false],
	["echo alpha\x1blabel", false],
	["echo alpha\x7flabel", false],
	['echo "$HOME"', false],
	['echo (label)', false],
]);

test('saving an input string that cannot be run still saves it and warns the administrator', function (string $command, int $type, bool $warned) {
	$result  = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/DataInputCommand.php', ['form', base64_encode($command), (string) $type]);
	$warning = 'The input string uses shell syntax that is not supported together with input fields, such as backticks, $((...)) with variables or a variable as the command name.  Use $(...) for backticks.  Put double quotes around $(...) and variables in [ ] and test.  For anything else, put the command in a wrapper script and call that script from the input string.';

	expect($result['writes'])->toBe(1)
		->and($result['blocked'])->toBeFalse()
		->and($result['warnings'])->toBe($warned ? [$warning] : []);
})->with([
	'script'                => ['name[<field>]=1', 1, true],
	'script server'         => ['[[ <field> -eq 1 ]]', 5, true],
	'method without script' => ['name[<field>]=1', 2, false],
	'supported'             => ['<path_php_binary> -q <path_cacti>/scripts/query.php --x[0]=<field>', 1, false],
	'empty'                 => ['', 1, false],
]);
