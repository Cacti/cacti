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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

// Boundaries for the namespaced, Composer-mapped parts of core. Path-based
// rules for the procedural code are in deptrac.yaml at the repository root.
// This file also covers what Deptrac cannot see: a global function called
// without a leading backslash from inside a namespace.

dataset('mapped namespaces', [
	'Cacti\Auth',
	'Cacti\Clock',
	'Cacti\Console',
	'Cacti\HtmlSanitizer',
	'Cacti\Logging',
	'Cacti\RateLimiter',
]);

dataset('library namespaces', [
	'Cacti\Auth',
	'Cacti\Clock',
	'Cacti\HtmlSanitizer',
	'Cacti\Logging',
	'Cacti\RateLimiter',
]);

// Page-building helpers.
const ARCH_PAGE_OUTPUT_FUNCTIONS = [
	'top_header',
	'bottom_footer',
	'html_start_box',
	'html_end_box',
	'html_header',
	'html_header_sort',
	'html_header_checkbox',
	'form_alternate_row',
	'form_end_row',
	'form_selectable_cell',
	'draw_edit_form',
];

// An expectation on a namespace Pest cannot resolve passes without checking
// anything, so a renamed or unmapped namespace must fail here first.
test('checked namespaces are mapped by Composer', function (string $namespace) : void {
	$prefixes = [];

	foreach (Composer\Autoload\ClassLoader::getRegisteredLoaders() as $loader) {
		$prefixes += $loader->getPrefixesPsr4();
	}

	expect($prefixes)->toHaveKey($namespace . '\\');
})->with('mapped namespaces');

test('library namespaces do not depend on the console', function (string $namespace) : void {
	expect($namespace)->not->toUse('Cacti\Console');
})->with('library namespaces');

test('library namespaces do not build pages', function (string $namespace) : void {
	expect($namespace)->not->toUse(ARCH_PAGE_OUTPUT_FUNCTIONS);
})->with('library namespaces');

test('the console does not build pages', function () : void {
	expect('Cacti\Console')->not->toUse(ARCH_PAGE_OUTPUT_FUNCTIONS);
});

// Only classes: tests that declare stub functions inside these namespaces would
// otherwise be checked too, depending on which files loaded first. The
// ignored classes do not declare strict types yet.
arch('namespaced classes declare strict types', function (string $namespace) : void {
	expect($namespace)->classes()->toUseStrictTypes()->ignoring([
		Cacti\Auth\PasswordChangePolicy::class,
		Cacti\Auth\PasswordResetPolicy::class,
		Cacti\Auth\RememberMePolicy::class,
		Cacti\Auth\SecondFactorPolicy::class,
	]);
})->with('mapped namespaces');

// eval() is a language construct, so toUse() cannot see it.
arch('library namespaces do not run commands or unserialize', function (string $namespace) : void {
	expect($namespace)->not->toUse(['exec', 'passthru', 'popen', 'proc_open', 'shell_exec', 'system', 'unserialize']);
})->with('library namespaces');

arch('namespaced code leaves no debug output', function (string $namespace) : void {
	expect($namespace)->not->toUse(['debug_zval_refcount', 'phpinfo', 'print_r', 'var_dump']);
})->with('mapped namespaces');

arch('namespaced code does not use predictable values', function (string $namespace) : void {
	expect($namespace)->not->toUse(['lcg_value', 'mt_rand', 'rand', 'uniqid']);
})->with('mapped namespaces');

// The login provider classes are extension points; these namespaces are not.
arch('library classes are final', function (string $namespace) : void {
	expect($namespace)->classes()->toBeFinal();
})->with(['Cacti\Clock', 'Cacti\Console', 'Cacti\HtmlSanitizer', 'Cacti\Logging', 'Cacti\RateLimiter']);

arch('every login provider implements the provider contract', function () : void {
	expect([
		Cacti\Auth\ActiveDirectoryLoginProvider::class,
		Cacti\Auth\BasicAuthLoginProvider::class,
		Cacti\Auth\LdapLoginProvider::class,
		Cacti\Auth\LocalAuthLoginProvider::class,
		Cacti\Auth\OpenIdLoginProvider::class,
		Cacti\Auth\SamlLoginProvider::class,
	])->toImplement(Cacti\Auth\LoginProviderInterface::class);
});

arch('rate limiter exceptions share one interface', function () : void {
	expect('Cacti\RateLimiter\Exception')->classes()->toImplement(Cacti\RateLimiter\Exception\LimiterException::class);
});
