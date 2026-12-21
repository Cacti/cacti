<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Symfony\Component\Process\Process;

test('template and package import', function (string $case): void {
	$process = new Process([PHP_BINARY, '-d', 'memory_limit=512M', dirname(__DIR__, 3) . '/fixtures/Core/ImportRobustness.php', $case]);
	$process->setTimeout(60);
	$process->run();

	expect($process->getExitCode())->toBe(0, $process->getOutput() . $process->getErrorOutput())
		->and($process->getOutput())->toContain("PASS: $case\n");
})->with([
	'keeps caller transactions open' => ['transaction-owner'],
	'rolls back incomplete CDEFs' => ['rollback-cdef'],
	'rolls back incomplete VDEFs' => ['rollback-vdef'],
	'refuses a damaged file list'                         => ['package-shape'],
	'reads details from a damaged package'                => ['package-details'],
	'reads a package of any size'                         => ['package-size'],
	'refuses objects without content'                     => ['object-shape'],
	'refuses a Data Query with a damaged graph'           => ['data-query-shape'],
	'refuses a file with one bad nested hash'             => ['nested-hash'],
	'refuses a Device Template with a damaged list'       => ['device-template-lists'],
	'refuses an unknown template version'                 => ['hash-version'],
	'forgets that an earlier file was a legacy one'       => ['legacy-reset'],
	'accepts a Graph Template without inputs'             => ['no-inputs'],
	'tells a plain input string from an encoded one'      => ['input-string'],
	'does not store a path outside the install'           => ['xml-path'],
	'links inherited CDEFs'                               => ['cdef-inherit'],
	'refuses a file with a damaged CDEF and says why'     => ['cdef-damaged-file'],
	'says an object could not be saved'                   => ['object-save-failed'],
	'stores the default profile'                          => ['default-profile'],
	'gives a new profile to every Data Template using it' => ['new-profile'],
	'names every type'                                    => ['friendly-names'],
	'keeps ignored dependencies apart'                    => ['ignorable'],
	'imports VDEFs before Graph Templates'                => ['order'],
]);
