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
 * Directories that only PHP, the poller or an administrator reads are closed to
 * web clients, both by the .htaccess file in the directory and by the sample
 * virtual host. Directories that pages load files from must stay open.
 */

$root = dirname(__DIR__, 4);

$closed = ['bin', 'build', 'cache', 'cli', 'contrib', 'formats', 'lib', 'log', 'mibs', 'misc', 'resource', 'rra', 'scripts', 'service', 'tests'];

/** The DirectoryMatch pattern in docker/apache.conf that closes these directories. */
function web_access_vhost_pattern(string $root) : string {
	preg_match('/<DirectoryMatch "(\^[^"]*\(bin\|[^"]*)">\s*Require all denied/', file_get_contents($root . '/docker/apache.conf'), $match);

	return '#' . ($match[1] ?? '(*FAIL)') . '#';
}

test('a directory browsers never request is closed on Apache 2.2 and 2.4', function (string $directory) use ($root) {
	$rules = file_get_contents($root . '/' . $directory . '/.htaccess');

	expect($rules)->toMatch('/<IfModule mod_authz_core\.c>\s*Require all denied\s*<\/IfModule>/')
		->toMatch('/<IfModule !mod_authz_core\.c>\s*Order Allow,Deny\s*Deny from all\s*<\/IfModule>/i')
		->and(web_access_vhost_pattern($root))->toBeString()
		->and(preg_match(web_access_vhost_pattern($root), '/var/www/html/cacti/' . $directory . '/file'))->toBe(1);
})->with($closed);

test('directories that pages load files from stay open', function (string $path) use ($root) {
	expect(preg_match(web_access_vhost_pattern($root), '/var/www/html/cacti/' . $path))->toBe(0);

	for ($directory = dirname($path); $directory !== '.'; $directory = dirname($directory)) {
		expect(file_exists($root . '/' . $directory . '/.htaccess'))->toBeFalse($directory . '/.htaccess would block ' . $path);
	}
})->with([
	'page scripts'     => ['include/layout.js'],
	'script libraries' => ['include/js/jquery.js'],
	'theme styles'     => ['include/themes/modern/main.css'],
	'country flags'    => ['include/vendor/lipis/flag-icons/css/flag-icons.css'],
	'local help pages' => ['docs/Trees.html'],
	'images'           => ['images/cacti_logo.svg'],
	'installer'        => ['install/install.js'],
	'plugin files'     => ['plugins/example/lib/example.js'],
]);

/* Where AllowOverride permits FileInfo but not AuthConfig, Apache answers 500 for every
 * request below an .htaccess file that holds an access rule. In a closed directory that still
 * keeps the files private. In the base directory it would take down the whole site. */
test('the base directory ships no .htaccess file', function () use ($root) {
	expect(file_exists($root . '/.htaccess'))->toBeFalse();
});
