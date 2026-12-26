<?php
declare(strict_types = 1);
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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/lib/plugins.php';

/**
 * Regression test for GHSA-pjmv-fxjm-29cx.
 *
 * The plugin repository URL was an unvalidated free text setting, and archive
 * entries were written under plugins/<name>/ with no check that the entry name
 * stayed inside that directory.  Together they let an administrator point
 * plugin distribution at attacker infrastructure and have it write a PHP file
 * anywhere the web server can reach.
 *
 * @group regression
 */

$pluginsPath = dirname(__DIR__, 3) . '/lib/plugins.php';

test('the repository URL is validated before it builds a request', function () use ($pluginsPath) {
	$source = file_get_contents($pluginsPath);

	expect($source)->not->toMatch("/\\\$repo = trim\(read_config_option\('github_repository'\)/");
	expect($source)->toMatch("/\\\$repo = plugin_validate_repository_url\(read_config_option\('github_repository'\)\)/");
});

test('archive entries are contained before they are written', function () {
	$source = file_get_contents(dirname(__DIR__, 3) . '/lib/Plugin/PluginInstaller.php');

	expect($source)->toContain('validate_relative_path_within($entry[\'path\'], $staging)');

	$guard = strpos($source, 'validate_relative_path_within($entry[\'path\'], $staging)');
	$write = strpos($source, 'CactiFilesystem::dumpFile($path');

	expect($guard)->toBeLessThan($write);
});

test('the containment helpers accept paths inside the base and reject paths outside it', function () {
	$root = sys_get_temp_dir() . '/cacti_containment_' . bin2hex(random_bytes(4));
	$base = $root . '/staging';

	mkdir($base . '/sub', 0o777, true);
	mkdir($root . '/outside', 0o777, true);
	touch($base . '/sub/inside.php');
	touch($root . '/outside/outside.php');
	symlink($root . '/outside', $base . '/pivot');

	try {
		$real = realpath($base);

		// validate_relative_path_within(): an existing and a not-yet-created entry resolve below the base
		expect(validate_relative_path_within('sub/inside.php', $base))->toBe($real . '/sub/inside.php')
			->and(validate_relative_path_within('sub/new/entry.php', $base))->toBe($real . '/sub/new/entry.php');

		// traversal, absolute, drive-letter, empty, NUL and symlink-pivot entries are refused
		foreach (['../outside/outside.php', 'sub/../../outside/outside.php', '/etc/passwd', 'C:/x.php', 'sub//x.php', './x.php', '', "sub/x\0.php", 'pivot/outside.php'] as $entry) {
			expect(validate_relative_path_within($entry, $base))->toBeFalse($entry);
		}

		expect(validate_relative_path_within(['sub'], $base))->toBeFalse()
			->and(validate_relative_path_within('sub/x.php', $root . '/missing'))->toBeFalse();

		// cacti_path_is_within(): the base itself and entries below it are in, siblings and prefixes are out
		expect(cacti_path_is_within($base . '/sub/inside.php', $base))->toBeTrue()
			->and(cacti_path_is_within($base, $base))->toBeTrue()
			->and(cacti_path_is_within($root . '/outside/outside.php', $base))->toBeFalse()
			->and(cacti_path_is_within($base . '/sub/../../outside/outside.php', $base))->toBeFalse()
			->and(cacti_path_is_within($base . '/pivot/outside.php', $base))->toBeFalse()
			->and(cacti_path_is_within($base . '/sub/missing.php', $base))->toBeFalse();

		// a sibling whose name starts with the base name must not pass a prefix check
		mkdir($base . '-evil');
		touch($base . '-evil/x.php');

		expect(cacti_path_is_within($base . '-evil/x.php', $base))->toBeFalse();
	} finally {
		foreach ([$base . '/pivot', $base . '/sub/inside.php', $root . '/outside/outside.php', $base . '-evil/x.php'] as $file) {
			if (is_link($file) || is_file($file)) {
				unlink($file);
			}
		}

		foreach ([$base . '/sub', $base, $base . '-evil', $root . '/outside', $root] as $dir) {
			if (is_dir($dir)) {
				rmdir($dir);
			}
		}
	}
});

test('repository url requires https unless http is allowed for a lab mirror', function () : void {
	expect(plugin_validate_repository_url('https://api.github.com/', false))->toBe('https://api.github.com');
	expect(plugin_validate_repository_url('http://repo.internal:8080/api', false))->toBe('');
	expect(plugin_validate_repository_url('http://repo.internal:8080/api', true))->toBe('http://repo.internal:8080/api');
});

test('repository url reads the http opt-in setting by default', function () : void {
	$GLOBALS['config'][OPTIONS_CLI]['github_allow_http'] = 'on';

	try {
		expect(plugin_validate_repository_url('http://repo.internal/api'))->toBe('http://repo.internal/api');
	} finally {
		$GLOBALS['config'][OPTIONS_CLI]['github_allow_http'] = '';
	}

	expect(plugin_validate_repository_url('http://repo.internal/api'))->toBe('');
});

test('repository url rejects anything else', function () : void {
	// GHSA-pjmv-fxjm-29cx: an arbitrary URL redirects every plugin fetch
	expect(plugin_validate_repository_url('file:///etc/passwd'))->toBe('');
	expect(plugin_validate_repository_url('javascript:alert(1)'))->toBe('');
	expect(plugin_validate_repository_url('ftp://example.com/'))->toBe('');
	expect(plugin_validate_repository_url('not a url'))->toBe('');
	expect(plugin_validate_repository_url(''))->toBe('');
	expect(plugin_validate_repository_url(null))->toBe('');
	expect(plugin_validate_repository_url('http://'))->toBe('');
});

test('repository url rejects userinfo, query strings and fragments', function () : void {
	// the value is concatenated with a path, so these produce malformed requests
	expect(plugin_validate_repository_url('https://user:pw@api.github.com'))->toBe('');
	expect(plugin_validate_repository_url('https://user@api.github.com'))->toBe('');
	expect(plugin_validate_repository_url('https://api.github.com/?x=1'))->toBe('');
	expect(plugin_validate_repository_url('https://api.github.com/#frag'))->toBe('');
});
