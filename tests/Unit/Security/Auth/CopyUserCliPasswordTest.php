<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace CopyUserCliPasswordTest;

use FakeMySQLPDO;
use RuntimeException;

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/lib/auth.php';
require_once dirname(__DIR__, 4) . '/lib/html_validate.php';
require_once dirname(__DIR__, 4) . '/lib/plugins.php';

/**
 * Stands in for the end of the script, so a failing branch fails one test in
 * place of ending the whole run.
 */
final class CliExit extends RuntimeException {
}

beforeAll(function () {
	require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
});

beforeEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->connectionKey = "$database_hostname:$database_port:$database_default";
	$this->previous      = $database_sessions[$this->connectionKey] ?? null;
	$this->db            = new FakeMySQLPDO();

	// the column cache is keyed by connection object id, which a freed connection of an earlier test can share
	db_column_type_cache_reset();

	$database_sessions[$this->connectionKey] = $this->db;
	$this->db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, realm INTEGER,
		password TEXT, must_change_password TEXT, enabled TEXT, full_name TEXT, email_address TEXT,
		locked TEXT, tfa_enabled TEXT, tfa_secret TEXT)');
	$this->db->exec("INSERT INTO user_auth VALUES (1, 'template', 0, 'template-marker', '', 'on', '', '', '', '', '')");

	foreach (['user_auth_perms', 'user_auth_realm', 'settings_user', 'settings_tree', 'user_auth_group_members'] as $table) {
		$this->db->exec("CREATE TABLE $table (user_id INTEGER, group_id INTEGER)");
	}
});

afterEach(function () {
	global $database_sessions;

	// leave no column list for the next connection that reuses this one's object id
	db_column_type_cache_reset();

	if ($this->previous === null) {
		unset($database_sessions[$this->connectionKey]);
	} else {
		$database_sessions[$this->connectionKey] = $this->previous;
	}
});

/**
 * Run the unchanged copy section of cli/copy_user.php with parsed options and
 * return what it printed and the stored password hash of the new account.
 */
function copy_with_cli(string $salt, string $new_user = 'new-user', string $template_user = 'template') : array {
	$region = cacti_fixture_source_region(
		dirname(__DIR__, 4) . '/cli/copy_user.php',
		"/^(print 'Template User\\.\\.: '.*?^print PHP_EOL \\. 'User copied successfully' \\. PHP_EOL;\n)/ms",
		__NAMESPACE__
	);

	// die() and exit() would end the test run: throw with the status the script would leave, on the same line
	file_put_contents($region, preg_replace_callback(
		'/\b(?:die|exit)\((?:(\d+)|([^;]*))\);/',
		static fn (array $m) : string => 'print ' . ($m[2] ?? "''") . '; throw new \\' . CliExit::class . '(\'\', ' . (int) $m[1] . ');',
		file_get_contents($region)
	));

	$data = ['tfa_enabled' => '', 'tfa_secret' => ''];

	ob_start();

	try {
		require $region;
	} finally {
		$output = ob_get_clean();
	}

	return [$output, db_fetch_cell_prepared('SELECT password FROM user_auth WHERE username = ?', [$new_user])];
}

it('stores only a hashed placeholder and reports no password when none is given', function () {
	[$output, $hash] = copy_with_cli('');

	expect(password_get_info($hash)['algo'])->toBe(PASSWORD_DEFAULT)
		->and($output)->toContain('User copied successfully')
		->and($output)->toContain('Copying User...: 0 extra option(s)');

	// The copy prints nothing that works as a password for the new account.
	foreach (array_unique(preg_split('/[\s:.,]+/', $output, -1, PREG_SPLIT_NO_EMPTY)) as $word) {
		expect(compat_password_verify($word . '_new-user', $hash))->toBeFalse()
			->and(compat_password_verify($word, $hash))->toBeFalse();
	}

	expect($output)->toContain('set a password before the user signs in');
});

it('sets the initial password from an explicit -p value', function () {
	[$output, $hash] = copy_with_cli('chosen-prefix');

	expect(compat_password_verify('chosen-prefix_new-user', $hash))->toBeTrue()
		->and($output)->toContain('chosen-prefix')
		->and($output)->toContain('Copying User...: 0 extra option(s)');
});

it('leaves with a failure status when the template user does not exist', function () {
	$status = null;

	try {
		copy_with_cli('', 'new-user', 'missing');
	} catch (CliExit $e) {
		$status = $e->getCode();
	}

	expect($status)->toBe(1);
});

it('leaves with a failure status when the user is not copied', function () {
	$this->db->exec("INSERT INTO user_auth VALUES (2, 'taken', 0, 'x', '', 'on', '', '', '', '', '')");

	$status = null;

	try {
		copy_with_cli('', 'taken');
	} catch (CliExit $e) {
		$status = $e->getCode();
	}

	expect($status)->toBe(1);
});

it('describes the -p option and the result without it in the help', function () {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/cli/copy_user.php', 'display_help', __NAMESPACE__);

	ob_start();
	display_help();
	$help = ob_get_clean();

	expect($help)->toContain('-p=<salt>')
		->and($help)->toContain('without -p the user cannot sign in until a password is set');
});

function display_version() : void {
}
