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
 * The installer's vendor refresh runs composer as the web server user.  It
 * installs production packages from dist archives with Composer plugins and
 * package scripts disabled, and when the environment names no home directory
 * it gives Composer a private one under the Cacti cache path.
 */

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/include/global.php';
require_once dirname(__DIR__, 3) . '/install/functions.php';
require_once dirname(__DIR__, 3) . '/lib/installer.php';

/**
 * Invoke a private static Installer helper.
 *
 * @param string $method    The helper name
 * @param mixed  ...$params The helper arguments
 *
 * @return mixed The helper result
 */
function composerRefreshHelper(string $method, mixed ...$params): mixed {
	return (new ReflectionMethod(Installer::class, $method))->invoke(null, ...$params);
}

/**
 * Write a composer stand-in that records each call and answers the dry run.
 *
 * @param string $dir    Directory for the script and its call log
 * @param string $dryRun The dry-run output to print
 *
 * @return string The script path
 */
function composerRefreshFakeBinary(string $dir, string $dryRun): string {
	$script = $dir . '/composer';

	file_put_contents($script, '#!' . PHP_BINARY . PHP_EOL . '<?php' . PHP_EOL
		. 'file_put_contents(' . var_export($dir . '/calls.jsonl', true) . ', json_encode(['
		. '"argv" => array_slice($argv, 1), "home" => getenv("COMPOSER_HOME")]) . PHP_EOL, FILE_APPEND);' . PHP_EOL
		. 'if (in_array("--dry-run", $argv, true)) { echo ' . var_export($dryRun, true) . ', PHP_EOL; }' . PHP_EOL);
	chmod($script, 0700);

	return $script;
}

/**
 * Run refreshVendorDependencies() against a composer stand-in with no HOME or
 * COMPOSER_HOME in the environment, then restore the environment, database
 * session and Composer home.
 *
 * @param string $dryRun    The dry-run output the stand-in prints
 * @param bool   $blockHome Put a file where the Composer home belongs
 *
 * @return array The recorded calls and the Composer home mode
 */
function composerRefreshRun(string $dryRun, bool $blockHome = false): array {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$dir      = sys_get_temp_dir() . '/cacti-composer-refresh-' . bin2hex(random_bytes(6));
	$home     = CACTI_PATH_CACHE . '/composer';
	$database = [$database_hostname, $database_port, $database_default, $database_sessions];
	$env      = ['HOME' => getenv('HOME'), 'COMPOSER_HOME' => getenv('COMPOSER_HOME')];
	$existed  = is_dir($home);

	mkdir($dir, 0700);

	if ($blockHome) {
		file_put_contents($home, '');
	}

	$conn = new FakeMySQLPDO();
	$conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
	$conn->prepare('INSERT INTO settings (name, value) VALUES (?, ?)')
		->execute(['path_composer', composerRefreshFakeBinary($dir, $dryRun)]);

	$database_hostname = 'composer-refresh';
	$database_port     = 0;
	$database_default  = 'cacti';

	$database_sessions["$database_hostname:$database_port:$database_default"] = $conn;
	putenv('HOME');
	putenv('COMPOSER_HOME');

	try {
		$installer = (new ReflectionClass(Installer::class))->newInstanceWithoutConstructor();
		(new ReflectionMethod(Installer::class, 'refreshVendorDependencies'))->invoke($installer);

		clearstatcache();

		$log   = $dir . '/calls.jsonl';
		$calls = is_file($log) ? array_map(fn ($line) => json_decode($line, true), file($log, FILE_IGNORE_NEW_LINES)) : [];

		return ['calls' => $calls, 'mode' => is_dir($home) ? fileperms($home) & 0777 : null];
	} finally {
		foreach ($env as $name => $value) {
			putenv($value === false ? $name : "$name=$value");
		}

		[$database_hostname, $database_port, $database_default, $database_sessions] = $database;

		unset($config[OPTIONS_CLI]['path_composer']);

		if ($blockHome) {
			unlink($home);
		} elseif (!$existed && is_dir($home)) {
			rmdir($home);
		}

		array_map('unlink', glob($dir . '/*'));
		rmdir($dir);
	}
}

test('the composer install command excludes dev packages, plugins and scripts', function () {
	expect(composerRefreshHelper('composerInstallCommand', '/usr/local/bin/composer'))->toBe([
		'/usr/local/bin/composer',
		'install',
		'--no-interaction',
		'--no-dev',
		'--no-plugins',
		'--no-scripts',
		'--prefer-dist',
		'--working-dir=' . CACTI_PATH_BASE,
	]);
});

test('the composer home is created under the cache path with mode 0700', function () {
	$cache = sys_get_temp_dir() . '/cacti-composer-home-' . bin2hex(random_bytes(6));
	mkdir($cache, 0755);

	try {
		$home = composerRefreshHelper('composerHome', $cache . '/');

		clearstatcache();

		expect($home)->toBe($cache . '/composer')
			->and(is_dir($home))->toBeTrue()
			->and(fileperms($home) & 0777)->toBe(0700);
	} finally {
		@rmdir($cache . '/composer');
		rmdir($cache);
	}
});

test('an existing composer home open to other users is restricted to its owner', function () {
	$cache = sys_get_temp_dir() . '/cacti-composer-home-' . bin2hex(random_bytes(6));
	mkdir($cache, 0755);
	mkdir($cache . '/composer', 0700);
	chmod($cache . '/composer', 0777);

	try {
		expect(composerRefreshHelper('composerHome', $cache))->toBe($cache . '/composer');

		clearstatcache();

		expect(fileperms($cache . '/composer') & 0777)->toBe(0700);
	} finally {
		rmdir($cache . '/composer');
		rmdir($cache);
	}
});

test('a composer home that is a link or a file is refused', function () {
	$cache  = sys_get_temp_dir() . '/cacti-composer-home-' . bin2hex(random_bytes(6));
	$target = $cache . '-target';
	mkdir($cache, 0755);
	mkdir($target, 0700);

	try {
		symlink($target, $cache . '/composer');

		expect(composerRefreshHelper('composerHome', $cache))->toBeFalse();

		unlink($cache . '/composer');
		file_put_contents($cache . '/composer', '');

		expect(composerRefreshHelper('composerHome', $cache))->toBeFalse();
	} finally {
		@unlink($cache . '/composer');
		rmdir($target);
		rmdir($cache);
	}
});

test('a composer home that cannot be created is refused', function () {
	expect(composerRefreshHelper('composerHome', sys_get_temp_dir() . '/cacti-composer-missing-' . bin2hex(random_bytes(6))))->toBeFalse();
});

test('the refresh dry run uses the restricted command and a private composer home', function () {
	$run = composerRefreshRun('Nothing to install, update or remove');

	expect($run['calls'])->toHaveCount(1)
		->and($run['calls'][0]['argv'])->toBe([
			'install', '--no-interaction', '--no-dev', '--no-plugins', '--no-scripts', '--prefer-dist',
			'--working-dir=' . CACTI_PATH_BASE, '--dry-run',
		])
		->and($run['calls'][0]['home'])->toBe(CACTI_PATH_CACHE . '/composer')
		->and($run['mode'])->toBe(0700);
})->skip(fn () => file_exists(CACTI_PATH_CACHE . '/composer'), 'a composer home already exists in the cache path');

test('the refresh does not run composer when the private home is unusable', function () {
	expect(composerRefreshRun('Nothing to install, update or remove', true)['calls'])->toBe([]);
})->skip(fn () => file_exists(CACTI_PATH_CACHE . '/composer'), 'a composer home already exists in the cache path');

test('the refresh installs with the same restrictions after a dry run that lists only installs', function () {
	$run = composerRefreshRun('Package operations: 1 install, 0 updates, 0 removals');

	expect($run['calls'])->toHaveCount(2)
		->and($run['calls'][1]['argv'])->toBe([
			'install', '--no-interaction', '--no-dev', '--no-plugins', '--no-scripts', '--prefer-dist',
			'--working-dir=' . CACTI_PATH_BASE, '--no-progress',
		])
		->and($run['calls'][1]['home'])->toBe(CACTI_PATH_CACHE . '/composer');
})->skip(fn () => file_exists(CACTI_PATH_CACHE . '/composer') || !is_resource_writable(CACTI_PATH_INCLUDE . '/vendor/'), 'a composer home already exists in the cache path, or include/vendor is not writable');
