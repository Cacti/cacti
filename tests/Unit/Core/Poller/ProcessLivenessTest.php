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

$pollerPath = dirname(__DIR__, 4) . '/lib/poller.php';
$pollerSrc  = (string) file_get_contents($pollerPath);

// Load only the process-liveness helpers into an isolated namespace so tests
// exercise the real functions without requiring a live database connection.
$startPos = strpos($pollerSrc, 'function cacti_process_pid_is_valid(');
$endPos   = strpos($pollerSrc, 'function cacti_process_registry_table_state(');
expect($startPos)->not->toBeFalse();
expect($endPos)->not->toBeFalse();

$helpersCode = substr($pollerSrc, $startPos, $endPos - $startPos);
eval("namespace ProcessLivenessUnitTest;\n" . $helpersCode);

function liveness_temp_dir(string $prefix) : string {
	$dir = sys_get_temp_dir() . '/' . $prefix . '-' . uniqid('', true);
	mkdir($dir, 0700, true);

	return $dir;
}

function liveness_cleanup(string $dir) : void {
	if (!is_dir($dir)) {
		return;
	}

	$items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ($items as $item) {
		if ($item->isLink() || $item->isFile()) {
			@unlink($item->getPathname());
		} elseif ($item->isDir()) {
			@rmdir($item->getPathname());
		}
	}

	@rmdir($dir);
}

test('Scenario: relative PHP script path resolves against /proc/<pid>/cwd when caller CWD differs', function () {
	$baseDir  = liveness_temp_dir('cacti-liveness-base');
	$otherDir = liveness_temp_dir('cacti-liveness-other');
	$procRoot = liveness_temp_dir('cacti-liveness-proc');
	$pid      = 42424;

	try {
		file_put_contents($baseDir . '/poller_boost.php', "<?php\n");
		mkdir($procRoot . '/' . $pid, 0700, true);
		symlink($baseDir, $procRoot . '/' . $pid . '/cwd');

		$prevCwd = getcwd();
		chdir($otherDir);

		try {
			$cmdline  = "/usr/bin/php\0-q\0poller_boost.php\0--force\0";
			$resolved = \ProcessLivenessUnitTest\cacti_process_extract_php_script($cmdline, $pid, $procRoot);

			expect($resolved)->toBe(realpath($baseDir . '/poller_boost.php'));
		} finally {
			if ($prevCwd !== false) {
				chdir($prevCwd);
			}
		}
	} finally {
		liveness_cleanup($baseDir);
		liveness_cleanup($otherDir);
		liveness_cleanup($procRoot);
	}
});

test('Scenario: cross-script timeout reaper recognizes another Cacti PHP task and Cacti binary, but rejects unrelated daemons', function () {
	global $config;

	$prevConfig = $config ?? null;
	$baseDir    = liveness_temp_dir('cacti-task-base');
	$procRoot   = liveness_temp_dir('cacti-task-proc');

	try {
		file_put_contents($baseDir . '/poller_boost.php', "<?php\n");
		$config = ['base_path' => $baseDir];

		// 1. Cross-script Cacti PHP task (poller_boost.php)
		$boostPid = 51001;
		mkdir($procRoot . '/' . $boostPid, 0700, true);
		file_put_contents($procRoot . '/' . $boostPid . '/cmdline', "/usr/bin/php\0-q\0" . $baseDir . "/poller_boost.php\0");
		expect(\ProcessLivenessUnitTest\cacti_process_is_cacti_task($boostPid, $procRoot))->toBeTrue();

		// 2. Non-PHP Cacti binary (spine)
		$spinePid = 51002;
		mkdir($procRoot . '/' . $spinePid, 0700, true);
		file_put_contents($procRoot . '/' . $spinePid . '/cmdline', "/usr/local/spine/bin/spine\0-R\0");
		expect(\ProcessLivenessUnitTest\cacti_process_is_cacti_task($spinePid, $procRoot))->toBeTrue();

		// 3. Unrelated recycled system daemon (/usr/sbin/sshd)
		$sshdPid = 51003;
		mkdir($procRoot . '/' . $sshdPid, 0700, true);
		file_put_contents($procRoot . '/' . $sshdPid . '/cmdline', "/usr/sbin/sshd\0-D\0");
		expect(\ProcessLivenessUnitTest\cacti_process_is_cacti_task($sshdPid, $procRoot))->toBeFalse();
	} finally {
		$config = $prevConfig;
		liveness_cleanup($baseDir);
		liveness_cleanup($procRoot);
	}
});

test('timeout_kill_registered_processes checks cross-script liveness via cacti_process_still_running(..., false)', function () use ($pollerSrc) {
	expect($pollerSrc)->toContain('cacti_process_still_running($proc_pid, false)');
});
