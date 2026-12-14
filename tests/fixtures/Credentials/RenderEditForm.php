<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\CredentialEditMarkup;

/*
 * Prints the edit form of credentials.php or credential_providers.php as a
 * full page load renders it: the page's edit function is loaded unchanged
 * and runs with the real form and markup helpers against an in-memory store.
 * The browser spec credentials-full-page.spec.js loads this markup with the
 * real include/layout.js.
 *
 *   php RenderEditForm.php credentials|providers ID
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

[, $page, $id] = $argv + [null, '', ''];

if (!in_array($page, ['credentials', 'providers'], true)) {
	fwrite(STDERR, "Usage: RenderEditForm.php credentials|providers ID\n");

	exit(2);
}

$root = dirname(__DIR__, 3);

putenv('CACTI_TEST_BOOTSTRAP=1');
chdir($root);
require_once $root . '/tests/bootstrap-unit.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/tests/Helpers/CredentialsTestStore.php';

$store = \credentials_test_open_store();

// The markup helpers read settings; every one keeps its default.
$store->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
$store->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT, PRIMARY KEY (user_id, name))');

\credentials_test_insert($store, 'credential_providers', [
	'id'         => 2, 'name' => 'Vault', 'type' => 'vault', 'enabled' => 'on',
	'properties' => json_encode(['address' => 'https://vault.example', 'token' => \credentials_encrypt('s.token')]),
]);
\credentials_test_insert($store, 'credentials', [
	'id'         => 1, 'name' => 'Router', 'type' => 'userpass', 'provider_id' => 0,
	'properties' => json_encode(['username' => 'bob', 'password' => \credentials_encrypt('hunter2')]),
]);

$_REQUEST = $_GET = ['action' => 'edit', 'id' => $id];

// The document a full page load serves: the common header, with every script
// the console loads, then the edit form.
print "<!DOCTYPE html>\n<html>\n<head>\n";
\html_common_header($page === 'credentials' ? 'Credentials' : 'Secret Providers');
print "</head>\n<body>\n";

if ($page === 'credentials') {
	\cacti_fixture_source_function($root . '/credentials.php', 'credentials_edit', __NAMESPACE__);
	credentials_edit();
} else {
	\cacti_fixture_source_function($root . '/credential_providers.php', 'provider_edit', __NAMESPACE__);
	provider_edit();
}

print "</body>\n</html>\n";

\credentials_test_close_store();
