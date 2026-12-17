<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

test('removespikes.php keeps the backup --backup asks for and reports a folder it cannot use', function () {
	$fixture = dirname(__DIR__, 3) . '/Fixtures/Core/RemoveSpikesBackup.php';
	$process = proc_open([PHP_BINARY, $fixture], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect(is_resource($process))->toBeTrue();
	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	expect(proc_close($process))->toBe(0, $output . $errors)->and($errors)->toBe('');
	expect(json_decode($output, true, 512, JSON_THROW_ON_ERROR)['passed'])->toContain('backup-repaired', 'backup-nothing-found',
		'no-backup-repaired', 'no-backup-nothing-found', 'backup-dryrun', 'backup-failed-restore', 'backup-missing-folder', 'backup-html', 'no-backup-html', 'failed-restore-html');
});
