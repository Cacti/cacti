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

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function install_failure_probe(string $scenario): array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Installer/InstallFailureProbe.php', [$scenario]);
}

test('a template package that fails to import fails the install', function () {
	/* install() records the release only when every step returns no failure */
	expect(install_failure_probe('template')['failure'])->toContain('Tampered.xml.gz')
		->and(install_failure_probe('template-ok')['failure'])->toBe('');
});

test('a CSRF secret that can not be stored fails the install', function () {
	expect(install_failure_probe('csrf-external')['failure'])->toBe('The external CSRF secret must be outside the Cacti document root')
		->and(install_failure_probe('csrf-create')['failure'])->toBe('Unable to create the external CSRF secret')
		->and(install_failure_probe('csrf-database')['failure'])->toBe('Unable to persist the CSRF secret')
		->and(install_failure_probe('csrf-ok')['failure'])->toBe('');
});

test('a failed template import ends a new install at the error step without recording the release', function () {
	$result = install_failure_probe('install-template');

	expect($result['error'])->toContain('Tampered.xml.gz')
		->and($result['errors']['Install']['Failure'])->toContain('Tampered.xml.gz')
		->and($result['step'])->toBe(99)
		->and($result['stamped'])->toBeFalse()
		->and($result['server'])->toBeFalse();
});

test('a CSRF secret that is not stored stops an upgrade before it changes the database', function () {
	$result = install_failure_probe('install-csrf');

	expect($result['error'])->toBe('Unable to persist the CSRF secret')
		->and($result['errors'])->toBe(['Install' => ['Failure' => 'Unable to persist the CSRF secret']])
		->and($result['step'])->toBe(99)
		->and($result['stamped'])->toBeFalse()
		->and($result['upgraded'])->toBeFalse()
		->and($result['imported'])->toBe([]);
});

test('the install page shows the log the installer writes to', function () {
	expect(install_failure_probe('log')['tailed'])->toBe(['/var/log/cacti/cacti.log']);

	$default = install_failure_probe('log-default');

	expect($default['tailed'])->toBe([$default['default']]);
});
