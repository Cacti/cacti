<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The plugin service stages, checks and swaps plugin files. These tests run
 * it against a throwaway plugins directory, an SQLite database and a real
 * database lock.
 */

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/include/global.php';
require_once dirname(__DIR__, 3) . '/lib/plugins.php';
require_once dirname(__DIR__, 2) . '/Helpers/PluginServiceHarness.php';

beforeEach(function () {
	$this->harness = new PluginServiceHarness();
});

afterEach(function () {
	$this->harness->close();
});

test('a repository tarball is staged and swapped into an empty plugins directory', function () {
	$h      = $this->harness;
	$result = $h->installer()->deploy('fixture', PluginServiceHarness::repository([
		'INFO'           => PluginServiceHarness::info('fixture'),
		'setup.php'      => '<?php',
		'.github/ci.yml' => 'hidden',
		'lib/helper.php' => '<?php // helper',
	]), 'test', true);

	expect($result->ok)->toBeTrue($result->message)
		->and($result->toVersion)->toBe('2.0')
		->and(PluginServiceHarness::tree($h->plugins . '/fixture'))->toBe(['.cacti_release_files', 'INFO', 'lib', 'lib/helper.php', 'setup.php'])
		->and(file($h->plugins . '/fixture/.cacti_release_files', FILE_IGNORE_NEW_LINES))->toBe(['INFO', 'setup.php', 'lib/helper.php'])
		->and(glob($h->plugins . '/.staging/fixture-*'))->toBe([])
		->and(file_get_contents($h->plugins . '/.staging/.htaccess'))->toBe("Require all denied\n");
});

test('replacing a plugin archives the current copy first and keeps local files', function () {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php // v1', 'config.php' => '<?php // local']);

	$result = $h->installer()->deploy('fixture', PluginServiceHarness::repository([
		'INFO'      => PluginServiceHarness::info('fixture', '2.0'),
		'setup.php' => '<?php // v2',
	]), 'test', true);

	expect($result->ok)->toBeTrue($result->message)
		->and($result->fromVersion)->toBe('1.0')
		->and(file_get_contents($h->plugins . '/fixture/setup.php'))->toBe('<?php // v2')
		->and(file_get_contents($h->plugins . '/fixture/config.php'))->toBe('<?php // local');

	$archive = $h->db->query('SELECT version, archive_note, archive FROM plugin_archive')->fetch();

	expect($archive['version'])->toBe('1.0')
		->and($archive['archive_note'])->toContain('1.0');

	$paths = array_column(Cacti\Plugin\PluginArchive::entries(base64_decode($archive['archive'], true)), 'path');
	sort($paths);

	expect($paths)->toBe(['INFO', 'config.php', 'setup.php']);
});

test('a rejected archive leaves the current plugin untouched and removes the staging copy', function (array $entries, string $reason, bool $repositoryLayout = false) {
	$h      = $this->harness;
	$before = ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php // v1'];
	$h->installed('fixture', $before);

	$result = $h->installer()->deploy('fixture', PluginServiceHarness::tarball($entries), 'test', $repositoryLayout);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain($reason)
		->and(file_get_contents($h->plugins . '/fixture/setup.php'))->toBe('<?php // v1')
		->and(PluginServiceHarness::tree($h->plugins . '/fixture'))->toBe(['INFO', 'setup.php'])
		->and(glob($h->plugins . '/.staging/fixture-*'))->toBe([])
		->and(file_exists($h->root . '/evil.php'))->toBeFalse()
		->and((int) $h->db->query('SELECT COUNT(*) FROM plugin_archive')->fetchColumn())->toBe(0);
})->with([
	'symbolic link'                     => [[['INFO', PluginServiceHarness::info('fixture')], ['setup.php', '<?php'], ['link', '', '2', '/etc/passwd']], 'link or special file'],
	'hard link'                         => [[['INFO', PluginServiceHarness::info('fixture')], ['setup.php', '<?php'], ['link', '', '1', 'setup.php']], 'link or special file'],
	'traversal'                         => [[['INFO', PluginServiceHarness::info('fixture')], ['setup.php', '<?php'], ['../../evil.php', '<?php']], 'outside the plugin directory'],
	'traversal under the top directory' => [[['top/', '', '5'], ['top/INFO', PluginServiceHarness::info('fixture')], ['top/setup.php', '<?php'], ['top/../../evil.php', '<?php']], 'outside the plugin directory', true],
	'absolute path'                     => [[['INFO', PluginServiceHarness::info('fixture')], ['setup.php', '<?php'], ['/tmp/evil.php', '<?php']], 'outside the plugin directory'],
	'wrong name'                        => [[['INFO', PluginServiceHarness::info('other')], ['setup.php', '<?php']], 'named \'other\''],
	'no setup.php'                      => [[['INFO', PluginServiceHarness::info('fixture')]], 'setup.php'],
	'no INFO'                           => [[['setup.php', '<?php']], 'INFO'],
	'incompatible'                      => [[['INFO', PluginServiceHarness::info('fixture', '2.0', "php = >=99.0\n")], ['setup.php', '<?php']], 'requires PHP >= 99.0'],
]);

test('a failure after the current copy is archived still leaves it in place', function () {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php // v1', 'data/keep.txt' => 'keep']);

	// A directory where the new copy has a file makes carrying local files over fail.
	$result = $h->installer()->deploy('fixture', PluginServiceHarness::repository([
		'INFO'      => PluginServiceHarness::info('fixture', '2.0'),
		'setup.php' => '<?php // v2',
		'data'      => 'not a directory',
	]), 'test', true);

	expect($result->ok)->toBeFalse()
		->and(file_get_contents($h->plugins . '/fixture/setup.php'))->toBe('<?php // v1')
		->and(file_get_contents($h->plugins . '/fixture/data/keep.txt'))->toBe('keep')
		->and(glob($h->plugins . '/.staging/fixture-*'))->toBe([]);
});

test('a plugin directory that is a symbolic link is not replaced', function () {
	$h = $this->harness;
	mkdir($h->root . '/elsewhere');
	file_put_contents($h->root . '/elsewhere/setup.php', '<?php // elsewhere');
	symlink($h->root . '/elsewhere', $h->plugins . '/fixture');

	$result = $h->installer()->deploy('fixture', PluginServiceHarness::repository([
		'INFO'      => PluginServiceHarness::info('fixture'),
		'setup.php' => '<?php // v2',
	]), 'test', true);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('symbolic link')
		->and(file_get_contents($h->root . '/elsewhere/setup.php'))->toBe('<?php // elsewhere');
});

test('the staging directory is refused when it is a symbolic link', function () {
	$h = $this->harness;
	mkdir($h->root . '/elsewhere');
	symlink($h->root . '/elsewhere', $h->plugins . '/' . Cacti\Plugin\PluginInstaller::STAGING);

	$result = $h->installer()->deploy('fixture', PluginServiceHarness::repository([
		'INFO'      => PluginServiceHarness::info('fixture'),
		'setup.php' => '<?php',
	]), 'test', true);

	expect($result->ok)->toBeFalse()
		->and(PluginServiceHarness::tree($h->root . '/elsewhere'))->toBe([]);
});

test('a repository tarball with entries outside its top directory is refused', function (array $entries) {
	$result = $this->harness->installer()->deploy('fixture', PluginServiceHarness::tarball($entries), 'test', true);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('expected layout');
})->with([
	'two top directories' => [[['a/INFO', 'x'], ['b/setup.php', 'x']]],
	'a top-level file'    => [[['INFO', 'x']]],
]);

test('restore checks the recorded checksum and rolls back to the archived files', function () {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php // v1']);

	$archived = $h->installer()->archive('fixture', 'before upgrade');

	expect($archived->ok)->toBeTrue($archived->message);

	file_put_contents($h->plugins . '/fixture/setup.php', '<?php // changed');

	$id     = (int) $h->db->query('SELECT MAX(id) FROM plugin_archive')->fetchColumn();
	$result = $h->installer()->restore('fixture', $id);

	expect($result->ok)->toBeTrue($result->message)
		->and(file_get_contents($h->plugins . '/fixture/setup.php'))->toBe('<?php // v1');

	// The restore archived the changed copy before replacing it.
	expect((int) $h->db->query('SELECT COUNT(*) FROM plugin_archive')->fetchColumn())->toBe(2);
});

test('restore refuses an archive whose checksum does not match', function (string $checksum) {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php // v1']);
	$h->installer()->archive('fixture');
	$h->db->prepare('UPDATE plugin_archive SET dir_md5sum = ?')->execute([$checksum]);
	file_put_contents($h->plugins . '/fixture/setup.php', '<?php // current');

	$result = $h->installer()->restore('fixture', 1);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('checksum')
		->and(file_get_contents($h->plugins . '/fixture/setup.php'))->toBe('<?php // current');
})->with(['a different checksum' => [str_repeat('0', 32)], 'no checksum' => ['']]);

test('restore and load report a missing record', function () {
	$h = $this->harness;

	expect($h->installer()->restore('fixture', 7)->message)->toContain('archive could not be found')
		->and($h->installer()->load('fixture', 'v1.0')->message)->toContain('downloaded archive could not be found');
});

test('load places a downloaded release and records its publish time', function () {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php // v1']);
	$h->db->prepare('INSERT INTO plugin_available VALUES (?, ?, ?, ?, 0)')->execute(['fixture', 'v2.0', '2026-01-02 03:04:05', base64_encode(PluginServiceHarness::repository([
		'INFO'      => PluginServiceHarness::info('fixture', '2.0'),
		'setup.php' => '<?php // v2',
	]))]);

	$result = $h->installer()->load('fixture', 'v2.0');

	expect($result->ok)->toBeTrue($result->message)
		->and(file_get_contents($h->plugins . '/fixture/setup.php'))->toBe('<?php // v2')
		->and($h->db->query("SELECT last_updated FROM plugin_config WHERE directory = 'fixture'")->fetchColumn())->toBe('2026-01-02 03:04:05');
});

test('load enforces Enable Unsafe Plugin Installs on the server for any branch name', function (string $branch, string $setting, bool $allowed) {
	$h                                                     = $this->harness;
	$GLOBALS['config'][OPTIONS_CLI]['github_allow_unsafe'] = $setting;
	$h->db->prepare('INSERT INTO plugin_available VALUES (?, ?, ?, ?, 1)')->execute(['fixture', $branch, '2026-01-02 03:04:05', base64_encode(PluginServiceHarness::repository([
		'INFO'      => PluginServiceHarness::info('fixture', '2.1'),
		'setup.php' => '<?php // branch',
	]))]);

	$result = $h->installer()->load('fixture', $branch);

	expect($result->ok)->toBe($allowed, $result->message)
		->and(is_file($h->plugins . '/fixture/setup.php'))->toBe($allowed);

	if (!$allowed) {
		expect($result->message)->toContain('Unsafe Plugin Installs');
	} else {
		expect($h->db->query("SELECT last_updated FROM plugin_config WHERE directory = 'fixture'")->fetchColumn())->toBeFalse();
	}
})->with([
	'develop, disabled' => ['develop', '', false],
	'main, disabled'    => ['main', '', false],
	'master, disabled'  => ['master', '', false],
	'develop, enabled'  => ['develop', 'on', true],
]);

test('load matches the stored tag exactly, so a case variant cannot bypass the branch check', function (string $requested) {
	$h                                                     = $this->harness;
	$GLOBALS['config'][OPTIONS_CLI]['github_allow_unsafe'] = '';
	$h->db->prepare('INSERT INTO plugin_available VALUES (?, ?, ?, ?, 1)')->execute(['fixture', 'develop', '2026-01-02 03:04:05', base64_encode(PluginServiceHarness::repository([
		'INFO'      => PluginServiceHarness::info('fixture', '2.1'),
		'setup.php' => '<?php',
	]))]);

	$result = $h->installer()->load(strtolower($requested) === 'fixture' ? $requested : 'fixture', strtolower($requested) === 'fixture' ? 'develop' : $requested);

	expect($result->ok)->toBeFalse()
		->and(is_dir($h->plugins . '/fixture'))->toBeFalse();
})->with(['DEVELOP', 'Develop', 'FIXTURE']);

test('a plugin operation is refused while another holds the plugin lock', function () {
	$h    = $this->harness;
	$held = $h->lock('fixture');

	expect($held->acquire())->toBeTrue();

	try {
		$result = $h->installer()->deploy('fixture', PluginServiceHarness::repository([
			'INFO'      => PluginServiceHarness::info('fixture'),
			'setup.php' => '<?php',
		]), 'test', true);

		expect($result->ok)->toBeFalse()
			->and($result->message)->toContain('in progress')
			->and(is_dir($h->plugins . '/fixture'))->toBeFalse()
			->and($h->installer()->archive('fixture')->message)->toContain('in progress')
			->and($h->installer()->install('fixture')->message)->toContain('in progress');
	} finally {
		$held->release();
	}

	// Another plugin is not blocked, and the lock is free again afterwards.
	expect($h->installer()->deploy('fixture', PluginServiceHarness::repository([
		'INFO'      => PluginServiceHarness::info('fixture'),
		'setup.php' => '<?php',
	]), 'test', true)->ok)->toBeTrue();
});

test('a lock that cannot be created refuses the operation', function () {
	$h         = $this->harness;
	$installer = new Cacti\Plugin\PluginInstaller($h->plugins, static fn () => false, $h->logger);

	expect($installer->archive('fixture')->message)->toContain('in progress');
});

test('an invalid plugin name is refused before any lock or file access', function (string $name) {
	$result = $this->harness->installer()->deploy($name, '', 'test', false);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('not valid');
})->with(['../etc', 'a b', '', '.staging']);

test('install runs the pre-flight checks before the plugin setup', function () {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0', "requires = absent:>=1.0\n"), 'setup.php' => '<?php throw new RuntimeException("setup must not load");']);

	$result = $h->installer()->install('fixture');

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('\'absent\'');
});

test('archive reports a missing plugin directory', function () {
	$result = $this->harness->installer()->archive('fixture');

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('directory being missing');
});

test('a swap that cannot move the current copy aside leaves it in place', function () {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php // v1']);

	// Moving a directory to another parent needs write permission on it, so a
	// read-only plugin directory makes the first rename of the swap fail.
	chmod($h->plugins . '/fixture', 0555);

	try {
		$result = $h->installer()->deploy('fixture', PluginServiceHarness::repository([
			'INFO'      => PluginServiceHarness::info('fixture', '2.0'),
			'setup.php' => '<?php // v2',
		]), 'test', true);
	} finally {
		chmod($h->plugins . '/fixture', 0755);
	}

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('moved aside')
		->and(file_get_contents($h->plugins . '/fixture/setup.php'))->toBe('<?php // v1')
		->and(glob($h->plugins . '/.staging/fixture-*'))->toBe([]);
})->skip(fn () => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root ignores directory permissions');

test('each operation writes one audit line with the user, plugin, versions, source, hash and result', function () {
	$h       = $this->harness;
	$archive = PluginServiceHarness::repository(['INFO' => PluginServiceHarness::info('fixture', '2.0'), 'setup.php' => '<?php']);

	$h->installer()->deploy('fixture', $archive, 'available:v2.0', true);
	$h->installer()->deploy('fixture', PluginServiceHarness::tarball([['setup.php', '<?php']]), 'available:bad', false);

	[$level, $line] = $h->logger->lines[0];

	expect($level)->toBe('notice')
		->and($line)->toContain('Plugin deploy user=')
		->and($line)->toContain('plugin=fixture from=- to=2.0 source=available:v2.0 sha256=' . hash('sha256', $archive) . ' result=success');

	[$level, $line] = $h->logger->lines[1];

	expect($level)->toBe('warning')
		->and($line)->toContain('plugin=fixture from=- to=- source=available:bad')
		->and($line)->toContain('result=failure reason=');
});

test('the legacy api_plugin_* wrappers run through the service and report to the administrator', function () {
	$h    = $this->harness;
	$name = 'wrapper_' . bin2hex(random_bytes(4));

	expect(api_plugin_archive_restore($name, '5'))->toBeFalse()
		->and($_SESSION[SESS_MESSAGES]['plugin_archive_restore']['message'])->toContain('archive could not be found')
		->and($_SESSION[SESS_MESSAGES]['plugin_archive_restore']['level'])->toBe(MESSAGE_LEVEL_ERROR)
		->and(api_plugin_archive_restore($name, 'v1.0', 'available'))->toBeFalse()
		->and($_SESSION[SESS_MESSAGES]['plugin_archive_restore']['message'])->toContain('downloaded archive could not be found');

	mkdir(CACTI_PATH_PLUGINS . '/' . $name);
	file_put_contents(CACTI_PATH_PLUGINS . '/' . $name . '/INFO', PluginServiceHarness::info($name, '1.0'));
	file_put_contents(CACTI_PATH_PLUGINS . '/' . $name . '/setup.php', '<?php');

	try {
		api_plugin_archive($name, 'kept');

		expect($_SESSION[SESS_MESSAGES]['plugin_archive']['level'])->toBe(MESSAGE_LEVEL_INFO)
			->and($h->db->query('SELECT archive_note FROM plugin_archive')->fetchColumn())->toBe('kept')
			->and(plugin_installer())->toBeInstanceOf(Cacti\Plugin\PluginInstaller::class);
	} finally {
		PluginServiceHarness::removeTree(CACTI_PATH_PLUGINS . '/' . $name);
	}
});

test('the audit log names the web user, or the system account on the command line', function () {
	$h = $this->harness;
	$h->db->exec("INSERT INTO user_auth VALUES (7, 'plugin-admin')");

	expect(plugin_operation_actor())->toStartWith('cli:');

	$_SESSION[SESS_USER_ID] = 7;

	expect(plugin_operation_actor())->toBe('plugin-admin');
});

test('plugin names and symbolic link writes are classified', function () {
	$link = $this->harness->root . '/link';
	symlink('/etc/hostname', $link);

	expect(plugin_valid_directory_name('thold'))->toBeTrue()
		->and(plugin_valid_directory_name('plugin_x2'))->toBeTrue()
		->and(plugin_valid_directory_name('a/b'))->toBeFalse()
		->and(plugin_valid_directory_name(str_repeat('a', 65)))->toBeFalse()
		->and(plugin_write_blocked_by_symlink($link, 'link'))->toBeTrue()
		->and(plugin_write_blocked_by_symlink($this->harness->root . '/absent', 'absent'))->toBeFalse();
});

test('carried-over and replaced files keep their permissions, and the plugin root keeps its mode', function () {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php // v1', 'config.php' => '<?php // secret', 'data/state.txt' => 'state', 'ro/inner.txt' => 'inner']);
	$root = $h->plugins . '/fixture';
	chmod($root . '/config.php', 0600);
	chmod($root . '/setup.php', 0640);
	chmod($root . '/data', 0700);
	chmod($root . '/ro', 0555);
	chmod($root, 0750);

	try {
		$result = $h->installer()->deploy('fixture', PluginServiceHarness::repository([
			'INFO'      => PluginServiceHarness::info('fixture', '2.0'),
			'setup.php' => '<?php // v2',
		]), 'test', true);

		clearstatcache();

		expect($result->ok)->toBeTrue($result->message)
			->and(fileperms($root) & 0777)->toBe(0750)
			->and(fileperms($root . '/config.php') & 0777)->toBe(0600)
			->and(fileperms($root . '/setup.php') & 0777)->toBe(0640)
			->and(fileperms($root . '/data') & 0777)->toBe(0700)
			->and(fileperms($root . '/ro') & 0777)->toBe(0555)
			->and(file_get_contents($root . '/ro/inner.txt'))->toBe('inner');
	} finally {
		@chmod($root . '/ro', 0755);
	}
});

test('a new plugin directory gets a readable default mode', function () {
	$h = $this->harness;

	$h->installer()->deploy('fixture', PluginServiceHarness::repository([
		'INFO'      => PluginServiceHarness::info('fixture'),
		'setup.php' => '<?php',
	]), 'test', true);

	expect(fileperms($h->plugins . '/fixture') & 0777)->toBe(0755);
});

test('a retired copy with read-only directories is still removed', function () {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php // v1', 'locked/file.txt' => 'x']);
	chmod($h->plugins . '/fixture/locked', 0555);

	try {
		$result = $h->installer()->deploy('fixture', PluginServiceHarness::repository([
			'INFO'      => PluginServiceHarness::info('fixture', '2.0'),
			'setup.php' => '<?php // v2',
		]), 'test', true);
	} finally {
		@chmod($h->plugins . '/fixture/locked', 0755);
	}

	expect($result->ok)->toBeTrue($result->message)
		->and(glob($h->plugins . '/.staging/fixture-*'))->toBe([])
		->and(implode("\n", array_column($h->logger->lines, 1)))->not->toContain('could not be removed');
});

test('load refuses a stored row whose archive is empty or not base64', function (string $archive) {
	$h = $this->harness;
	$h->db->prepare('INSERT INTO plugin_available VALUES (?, ?, ?, ?, 0)')->execute(['fixture', 'v1.0', '2026-01-02 03:04:05', $archive]);

	expect($h->installer()->load('fixture', 'v1.0')->message)->toContain('downloaded archive could not be found');
})->with(['empty' => [''], 'not base64' => ['***']]);

test('install runs the plugin setup after the pre-flight checks pass', function (string $hook, bool $expected) {
	$h    = $this->harness;
	$name = 'svcinst_' . bin2hex(random_bytes(4));
	$dir  = CACTI_PATH_PLUGINS . '/' . $name;
	mkdir($dir);
	file_put_contents($dir . '/INFO', PluginServiceHarness::info($name, '1.0'));
	file_put_contents($dir . '/setup.php', '<?php function plugin_' . $name . '_version() { return ["longname" => "Fixture", "author" => "Cacti tests", "version" => "1.0"]; } function plugin_' . $name . '_install() { ' . $hook . ' } function plugin_' . $name . '_check_config() { return true; }');

	try {
		$result = (new Cacti\Plugin\PluginInstaller(CACTI_PATH_PLUGINS, fn (string $plugin) => $h->lock($plugin), $h->logger))->install($name);

		expect($result->ok)->toBe($expected, $result->message . implode(' ', array_column($h->logger->lines, 1)))
			->and($result->message)->toContain($expected ? 'has been installed' : 'installation failed');
	} finally {
		PluginServiceHarness::removeTree($dir);
	}
})->with(['succeeds' => ['return true;', true], 'fails' => ['return false;', false]]);

test('deploy refuses before staging when the plugins directory is not writable', function () {
	$h = $this->harness;
	chmod($h->plugins, 0555);

	try {
		$result = $h->installer()->deploy('fixture', PluginServiceHarness::repository(['INFO' => PluginServiceHarness::info('fixture'), 'setup.php' => '<?php']), 'test', true);
	} finally {
		chmod($h->plugins, 0755);
	}

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('not writable');
})->skip(fn () => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root ignores directory permissions');

test('an unexpected error is reported generically and logged by class', function () {
	$h = $this->harness;

	// A file entry where a directory entry already sits cannot be written.
	$result = $h->installer()->deploy('fixture', PluginServiceHarness::tarball([['INFO', PluginServiceHarness::info('fixture')], ['setup.php', '<?php'], ['lib/', '', '5'], ['lib', 'clash']]), 'test', false);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('current files were left in place')
		->and(implode("\n", array_column($h->logger->lines, 1)))->toContain('Plugin deploy of fixture raised');
});

test('directory entries are created and local symbolic links are carried over', function () {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php', 'target.txt' => 't']);
	symlink('target.txt', $h->plugins . '/fixture/alias.txt');

	$result = $h->installer()->deploy('fixture', PluginServiceHarness::tarball([['INFO', PluginServiceHarness::info('fixture', '2.0')], ['setup.php', '<?php'], ['empty/', '', '5']]), 'test', false);

	expect($result->ok)->toBeTrue($result->message)
		->and(is_dir($h->plugins . '/fixture/empty'))->toBeTrue()
		->and(readlink($h->plugins . '/fixture/alias.txt'))->toBe('target.txt');
});

test('archive refuses a plugin directory that restore could not load', function (array $files) {
	$h = $this->harness;
	$h->installed('fixture', $files);

	if (!is_dir($h->plugins . '/fixture')) {
		mkdir($h->plugins . '/fixture');
	}

	$result = $h->installer()->archive('fixture');

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('cannot be archived')
		->and((int) $h->db->query('SELECT COUNT(*) FROM plugin_archive')->fetchColumn())->toBe(0);
})->with([
	'empty directory'      => [[]],
	'no setup.php'         => [['INFO' => PluginServiceHarness::info('fixture', '1.0')]],
	'no INFO'              => [['setup.php' => '<?php']],
	'INFO names another'   => [['INFO' => PluginServiceHarness::info('other', '1.0'), 'setup.php' => '<?php']],
]);

test('a valid plugin directory is archived and the archive restores', function () {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php']);

	$archived = $h->installer()->archive('fixture');

	expect($archived->ok)->toBeTrue($archived->message)
		->and($h->installer()->restore('fixture', (int) $h->db->query('SELECT MAX(id) FROM plugin_archive')->fetchColumn())->ok)->toBeTrue();
});

test('replacing a broken plugin directory still archives it first so it can be repaired', function () {
	$h = $this->harness;
	$h->installed('fixture', ['payload.txt' => 'left behind']);
	$release = PluginServiceHarness::repository(['INFO' => PluginServiceHarness::info('fixture', '2.0'), 'setup.php' => '<?php']);

	$result = $h->installer()->deploy('fixture', $release, 'available:v2.0', true);

	expect($result->ok)->toBeTrue($result->message)
		->and((int) $h->db->query('SELECT COUNT(*) FROM plugin_archive')->fetchColumn())->toBe(1);
});

test('archive reports a database failure', function () {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php']);
	// A constraint that fails when the row is written makes the insert return false.
	$h->db->exec('DROP TABLE plugin_archive');
	$h->db->exec('CREATE TABLE plugin_archive (id INTEGER PRIMARY KEY AUTOINCREMENT, plugin TEXT, description TEXT, author TEXT, webpage TEXT, version TEXT, requires TEXT, compat TEXT, user_id INTEGER, dir_md5sum TEXT, last_updated TEXT, archive_note TEXT, archive TEXT CHECK (length(archive) < 0))');

	$result = $h->installer()->archive('fixture');

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('archiving process has failed');
});

test('a failed swap puts the current copy back', function (bool $existing) {
	$h = $this->harness;

	if ($existing) {
		$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php // v1']);
	}

	$calls     = 0;
	$rename    = static function (string $from, string $to) use (&$calls) : bool {
		return ++$calls !== 2 && rename($from, $to);
	};
	$installer = new Cacti\Plugin\PluginInstaller($h->plugins, fn (string $plugin) => $h->lock($plugin), $h->logger, $existing ? $rename : static fn () : bool => false);

	$result = $installer->deploy('fixture', PluginServiceHarness::repository(['INFO' => PluginServiceHarness::info('fixture', '2.0'), 'setup.php' => '<?php // v2']), 'test', true);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('could not be moved into place')
		->and(glob($h->plugins . '/.staging/fixture-*'))->toBe([]);

	if ($existing) {
		expect(file_get_contents($h->plugins . '/fixture/setup.php'))->toBe('<?php // v1');
	} else {
		expect(file_exists($h->plugins . '/fixture'))->toBeFalse();
	}
})->with(['replacing a plugin' => [true], 'a new plugin' => [false]]);

test('a release must contain the version its tag names', function (string $tag, string $version, bool $allowed) {
	$h = $this->harness;
	$h->db->prepare('INSERT INTO plugin_available VALUES (?, ?, ?, ?, 0)')->execute(['fixture', $tag, '2026-01-02 03:04:05', base64_encode(PluginServiceHarness::repository([
		'INFO'      => PluginServiceHarness::info('fixture', $version),
		'setup.php' => '<?php',
	]))]);

	$result = $h->installer()->load('fixture', $tag);

	expect($result->ok)->toBe($allowed, $result->message);

	if (!$allowed) {
		expect($result->message)->toContain('not release ' . $tag)
			->and(is_dir($h->plugins . '/fixture'))->toBeFalse();
	}
})->with([
	'v-prefixed match' => ['v2.0', '2.0', true],
	'bare match'       => ['2.0.1', '2.0.1', true],
	'mismatch'         => ['v2.0', '1.9', false],
	'not a version'    => ['main', '2.0', false],
]);

test('plugin_release_matches_version compares tags and INFO versions', function () {
	expect(plugin_release_matches_version('v1.8.2', '1.8.2'))->toBeTrue()
		->and(plugin_release_matches_version('V1.0', '1.0'))->toBeTrue()
		->and(plugin_release_matches_version('1.0', ''))->toBeFalse()
		->and(plugin_release_matches_version('v1.0', '1.1'))->toBeFalse()
		->and(plugin_release_matches_version('release-1', '1'))->toBeFalse();
});

test('INFO is read from its [info] section exactly as Cacti reads it', function () {
	$h = $this->harness;

	$result = $h->installer()->deploy('fixture', PluginServiceHarness::repository([
		'INFO'      => "name = other\n[info]\nname = \"fixture\"\nversion = 2.0\ncompat = 1.0.0\n[extra]\nname = other\nversion = 9.9\n",
		'setup.php' => '<?php',
	]), 'test', true);

	expect($result->ok)->toBeTrue($result->message)
		->and($result->toVersion)->toBe('2.0');

	$result = $h->installer()->deploy('fixture', PluginServiceHarness::repository([
		'INFO'      => "[general]\nname = fixture\n",
		'setup.php' => '<?php',
	]), 'test', true);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('named \'\'');
});

test('a swap whose rollback also fails names where the previous files are', function () {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php // v1']);

	$calls     = 0;
	$rename    = static function (string $from, string $to) use (&$calls) : bool {
		return ++$calls === 1 && rename($from, $to);
	};
	$installer = new Cacti\Plugin\PluginInstaller($h->plugins, fn (string $plugin) => $h->lock($plugin), $h->logger, $rename);

	$result  = $installer->deploy('fixture', PluginServiceHarness::repository(['INFO' => PluginServiceHarness::info('fixture', '2.0'), 'setup.php' => '<?php // v2']), 'test', true);
	$retired = glob($h->plugins . '/.staging/fixture-*.old');

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('by hand')
		->and($retired)->toHaveCount(1)
		->and($result->message)->toContain($retired[0])
		->and(file_get_contents($retired[0] . '/setup.php'))->toBe('<?php // v1')
		->and(array_column($h->logger->lines, 0))->toContain('critical');

	// A later operation's sweep keeps the only copy, however old it looks.
	touch($retired[0], time() - PLUGIN_OPERATION_LOCK_TTL - 10);
	$h->installer()->deploy('other', PluginServiceHarness::repository(['INFO' => PluginServiceHarness::info('other'), 'setup.php' => '<?php']), 'test', true);

	expect(file_get_contents($retired[0] . '/setup.php'))->toBe('<?php // v1');
});

test('the plugin lock lasts long enough for a large plugin', function () {
	$h    = $this->harness;
	$lock = plugin_operation_lock('fixture');

	expect($lock)->toBeInstanceOf(CactiProcessLock::class)
		->and($lock->acquire())->toBeTrue();

	$expires = (int) $h->db->query('SELECT MAX(key_expiration) FROM process_locks')->fetchColumn();
	$lock->release();

	expect($expires - time())->toBeGreaterThan(PLUGIN_OPERATION_LOCK_TTL - 60);
});

test('a plugin with a symbolic link restores from its archive', function () {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php // v1', 'target.txt' => 't']);
	symlink('target.txt', $h->plugins . '/fixture/alias.txt');

	expect($h->installer()->archive('fixture')->ok)->toBeTrue();

	$result = $h->installer()->restore('fixture', 1);

	expect($result->ok)->toBeTrue($result->message)
		->and(readlink($h->plugins . '/fixture/alias.txt'))->toBe('target.txt');
});

test('a plugin too large to archive is not replaced', function (int $maxPlugin, int $maxArchive) {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php // v1', 'data.bin' => random_bytes(4096)]);

	$installer = new Cacti\Plugin\PluginInstaller($h->plugins, fn (string $plugin) => $h->lock($plugin), $h->logger, null, $maxPlugin, $maxArchive);
	$result    = $installer->deploy('fixture', PluginServiceHarness::repository(['INFO' => PluginServiceHarness::info('fixture', '2.0'), 'setup.php' => '<?php // v2']), 'test', true);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('too large to archive')
		->and(file_get_contents($h->plugins . '/fixture/setup.php'))->toBe('<?php // v1');
})->with(['expanded size' => [1024, 1 << 20], 'archive size' => [1 << 20, 1024]]);

test('only stale staging copies whose plugin is not locked are swept, never retired copies', function () {
	$h      = $this->harness;
	$root   = $h->plugins . '/.staging';
	$old    = time() - PLUGIN_OPERATION_LOCK_TTL - 10;
	$copies = [
		'own'     => $root . '/fixture-' . str_repeat('a', 32),
		'free'    => $root . '/other-' . str_repeat('b', 32),
		'locked'  => $root . '/busy-' . str_repeat('c', 32),
		'fresh'   => $root . '/other-' . str_repeat('d', 32),
		'retired' => $root . '/other-' . str_repeat('e', 32) . '.old',
		'unknown' => $root . '/notes',
	];

	foreach ($copies as $label => $copy) {
		mkdir($copy . '/sub', 0700, true);
		file_put_contents($copy . '/sub/setup.php', $label);

		if ($label !== 'fresh') {
			touch($copy, $old);
		}
	}

	$busy = $h->lock('busy');
	$busy->acquire();

	try {
		$h->installer()->deploy('fixture', PluginServiceHarness::repository(['INFO' => PluginServiceHarness::info('fixture'), 'setup.php' => '<?php']), 'test', true);
	} finally {
		$busy->release();
	}

	expect(file_exists($copies['own']))->toBeFalse()
		->and(file_exists($copies['free']))->toBeFalse()
		->and(is_dir($copies['locked']))->toBeTrue()
		->and(is_dir($copies['fresh']))->toBeTrue()
		->and(file_get_contents($copies['retired'] . '/sub/setup.php'))->toBe('retired')
		->and(is_dir($copies['unknown']))->toBeTrue();
});

test('a lock that cannot be created leaves another plugin\'s staging copy in place', function () {
	$h     = $this->harness;
	$stale = $h->plugins . '/.staging/other-' . str_repeat('b', 32);
	mkdir($stale, 0700, true);
	touch($stale, time() - PLUGIN_OPERATION_LOCK_TTL - 10);

	$installer = new Cacti\Plugin\PluginInstaller($h->plugins, fn (string $plugin) => $plugin === 'other' ? throw new RuntimeException('no database') : $h->lock($plugin), $h->logger);
	$installer->deploy('fixture', PluginServiceHarness::repository(['INFO' => PluginServiceHarness::info('fixture'), 'setup.php' => '<?php']), 'test', true);

	expect(is_dir($stale))->toBeTrue()
		->and(implode("\n", array_column($h->logger->lines, 1)))->toContain('was not swept');
});

test('a planted .htaccess link in the staging root is refused', function () {
	$h = $this->harness;
	mkdir($h->plugins . '/.staging', 0700);
	symlink($h->root . '/elsewhere', $h->plugins . '/.staging/.htaccess');

	$result = $h->installer()->deploy('fixture', PluginServiceHarness::repository(['INFO' => PluginServiceHarness::info('fixture'), 'setup.php' => '<?php']), 'test', true);

	expect($result->ok)->toBeFalse()
		->and(file_exists($h->root . '/elsewhere'))->toBeFalse();
});

test('uninstall runs under the plugin lock', function () {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php']);
	$h->db->exec('CREATE TABLE plugin_realms (id INTEGER PRIMARY KEY, plugin TEXT, file TEXT, display TEXT)');
	$h->db->exec('CREATE TABLE plugin_db_changes (id INTEGER PRIMARY KEY, plugin TEXT, `table` TEXT, `column` TEXT, method TEXT)');
	$held = $h->lock('fixture');
	$held->acquire();

	try {
		expect($h->installer()->uninstall('fixture')->message)->toContain('in progress');
	} finally {
		$held->release();
	}

	$result = $h->installer()->uninstall('fixture');

	expect($result->ok)->toBeTrue($result->message)
		->and((int) $h->db->query("SELECT COUNT(*) FROM plugin_config WHERE directory = 'fixture'")->fetchColumn())->toBe(0);
});

test('uninstall reports a plugin that is still installed afterwards, and accepts any name the Plugins page does', function () {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php']);
	$h->db->prepare('INSERT INTO plugin_config (directory, name, author, webpage, version, status) VALUES (?, ?, ?, ?, ?, 1)')->execute(['old plugin', 'Old', '', '', '1.0']);

	foreach (['CREATE TABLE plugin_realms (id INTEGER PRIMARY KEY, plugin TEXT, file TEXT, display TEXT)', 'CREATE TABLE plugin_db_changes (id INTEGER PRIMARY KEY, plugin TEXT, `table` TEXT, `column` TEXT, method TEXT)'] as $sql) {
		$h->db->exec($sql);
	}

	expect($h->installer()->uninstall('old plugin')->ok)->toBeTrue()
		->and($h->installer()->uninstall('../x')->message)->toContain('not valid');

	$h->db->exec("CREATE TRIGGER keep_fixture BEFORE DELETE ON plugin_config WHEN OLD.directory = 'fixture' BEGIN SELECT RAISE(IGNORE); END");

	$result = $h->installer()->uninstall('fixture');

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('could not be uninstalled');
});

test('a plugin with more files than an archive may hold is not replaced', function () {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php // v1']);
	mkdir($h->plugins . '/fixture/many');

	for ($i = 0; $i <= Cacti\Plugin\PluginArchive::MAX_ENTRIES; $i++) {
		touch($h->plugins . '/fixture/many/' . $i);
	}

	$result = $h->installer()->deploy('fixture', PluginServiceHarness::repository(['INFO' => PluginServiceHarness::info('fixture', '2.0'), 'setup.php' => '<?php // v2']), 'test', true);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('too large to archive');
});

test('an archive records a checksum that does not depend on the order of its files', function () {
	$h     = $this->harness;
	$files = ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php', 'lib/b.php' => '<?php // b', 'a.php' => '<?php // a'];
	$h->installed('fixture', $files);

	expect($h->installer()->archive('fixture')->ok)->toBeTrue();

	$lines = [];

	foreach ($files as $path => $contents) {
		$lines[] = '/' . $path . "\0" . hash('sha256', $contents);
	}

	sort($lines, SORT_STRING);

	expect($h->db->query('SELECT dir_md5sum FROM plugin_archive')->fetchColumn())->toBe(substr(hash('sha256', implode("\n", $lines)), 0, 32))
		// The plugin list compares an archive with the live directory.
		->and(\Cacti\Plugin\PluginInstaller::directoryChecksum($h->plugins . '/fixture'))->toBe($h->db->query('SELECT dir_md5sum FROM plugin_archive')->fetchColumn());

	file_put_contents($h->plugins . '/fixture/a.php', '<?php // changed');

	expect(\Cacti\Plugin\PluginInstaller::directoryChecksum($h->plugins . '/fixture'))->not->toBe($h->db->query('SELECT dir_md5sum FROM plugin_archive')->fetchColumn())
		->and(\Cacti\Plugin\PluginInstaller::directoryChecksum($h->plugins . '/missing'))->toBe('');
});

test('an archive that recorded the earlier kind of checksum still restores', function () {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php']);

	expect($h->installer()->archive('fixture')->ok)->toBeTrue();

	$h->db->prepare('UPDATE plugin_archive SET dir_md5sum = ?')->execute([md5sum_path($h->plugins . '/fixture')]);

	expect($h->installer()->restore('fixture', 1)->ok)->toBeTrue();

	$h->db->exec("UPDATE plugin_archive SET dir_md5sum = '' WHERE id = 1");

	expect($h->installer()->restore('fixture', 1)->ok)->toBeFalse();
});

test('root does not replace the files of a plugin another user owns', function (string $operation) {
	$h = $this->harness;
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php // 1.0']);

	if (posix_geteuid() === 0) {
		chown($h->plugins . '/fixture', 33);
	}

	$owner     = posix_getpwuid((int) fileowner($h->plugins . '/fixture'));
	$installer = new \Cacti\Plugin\PluginInstaller($h->plugins, fn (string $plugin) => $h->lock($plugin), $h->logger, effectiveUser: static fn () : int => 0);
	$release   = PluginServiceHarness::repository(['INFO' => PluginServiceHarness::info('fixture', '2.0'), 'setup.php' => '<?php // 2.0']);

	$result = $operation === 'upgrade' ? $installer->upgrade('fixture') : $installer->deploy('fixture', $release, 'test', true);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('belong to user ' . ($owner['name'] ?? fileowner($h->plugins . '/fixture')) . '.')
		->and(file_get_contents($h->plugins . '/fixture/setup.php'))->toBe('<?php // 1.0')
		->and((int) $h->db->query('SELECT status FROM plugin_config')->fetchColumn())->toBe(1);
})->with(['deploy', 'upgrade']);
