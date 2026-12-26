<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Symfony\Component\Process\Process;

test('package building', function (string $case): void {
	$process = new Process([PHP_BINARY, '-d', 'memory_limit=512M', dirname(__DIR__, 3) . '/Fixtures/Core/PackageBuildIntegrity.php', $case]);
	$process->setTimeout(60);
	$process->run();

	expect($process->getExitCode())->toBe(0, $process->getOutput() . $process->getErrorOutput())
		->and($process->getOutput())->toContain("PASS: $case\n");
})->with([
	'keeps an unrelated XML file in the workspace'     => ['no-xml-copy'],
	'stops when it cannot create a workspace'          => ['no-workspace'],
	'keeps metadata that contains markup'              => ['metadata'],
	'accepts metadata without an author'               => ['no-author'],
	'keeps empty and one-byte files'                   => ['small-files'],
	'does not package an include directory'            => ['directory'],
	'stops when there is no signing key'               => ['no-key'],
	'reports an incomplete write'                      => ['full-disk'],
	'replaces a workspace it does not own'             => ['workspace'],
	'reports a metadata store that cannot be used'     => ['metadata-store'],
	'keeps author details that contain INI characters' => ['author-info'],
]);
