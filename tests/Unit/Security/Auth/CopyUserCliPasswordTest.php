<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace CopyUserCliPasswordTest;

use Cacti\Console\Command\CopyUserCommand;
use Cacti\Console\Testing\ConsoleTester;
use FakeMySQLPDO;

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/lib/auth.php';
require_once dirname(__DIR__, 4) . '/lib/html_validate.php';
require_once dirname(__DIR__, 4) . '/lib/plugins.php';

beforeAll(function () {
	require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
});

beforeEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->connectionKey = "$database_hostname:$database_port:$database_default";
	$this->previous      = $database_sessions[$this->connectionKey] ?? null;
	$this->db            = new FakeMySQLPDO();

	// The column cache uses object IDs, which PHP can reuse between fixtures.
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

	db_column_type_cache_reset();

	if ($this->previous === null) {
		unset($database_sessions[$this->connectionKey]);
	} else {
		$database_sessions[$this->connectionKey] = $this->previous;
	}
});

function copy_with_cli(string $salt, string $new_user = 'new-user') : array {
	$args = ['user:copy', 'template', $new_user];

	if ($salt !== '') {
		$args[] = '-p=' . $salt;
	}

	$run = ConsoleTester::of(new CopyUserCommand())->run($args);
	expect($run->status)->toBe(0, $run->errors);

	return [$run->output, db_fetch_cell_prepared('SELECT password FROM user_auth WHERE username = ?', [$new_user])];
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
	[$output, $hash] = copy_with_cli('chosen-prefix', 'explicit-user');

	expect(compat_password_verify('chosen-prefix_explicit-user', $hash))->toBeTrue()
		->and($output)->not->toContain('chosen-prefix')
		->and($output)->toContain('Initial password: set')
		->and($output)->toContain('Copying User...: 0 extra option(s)');
});

it('leaves with a failure status when the template user does not exist', function () {
	$run = ConsoleTester::of(new CopyUserCommand())->run(['user:copy', 'missing', 'new-user']);

	expect($run->status)->toBe(1);
});

it('leaves with a failure status when the user is not copied', function () {
	$this->db->exec("INSERT INTO user_auth VALUES (2, 'taken', 0, 'x', '', 'on', '', '', '', '', '')");
	$run = ConsoleTester::of(new CopyUserCommand())->run(['user:copy', 'template', 'taken']);

	expect($run->status)->toBe(1);
});

it('describes the -p option and the result without it in the help', function () {
	$run = ConsoleTester::of(new CopyUserCommand())->run(['user:copy', '--help']);

	expect($run->status)->toBe(0)
		->and($run->output)->toContain('-p, -P, --salt=SALT')
		->and($run->output)->toContain('Without -p the user cannot sign in until a password is set');
});

it('reads an empty -p as no prefix and keeps both user names', function () {
	$run = ConsoleTester::of(new CopyUserCommand())->run(['user:copy', '-p=', 'template', 'empty-prefix']);

	expect($run->status)->toBe(0, $run->errors)
		->and($run->output)->toContain('Template User..: template')
		->and($run->output)->toContain('New User.......: empty-prefix')
		->and($run->output)->toContain('set a password before the user signs in');
});

it('refuses an empty value for the other options before it writes anything', function (string $option, string $message) {
	$run = ConsoleTester::of(new CopyUserCommand())->run(['user:copy', $option, 'template', 'refused-user']);

	expect($run->status)->toBe(1)
		->and($run->errors)->toContain($message)
		->and((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM user_auth WHERE username = ?', ['refused-user']))->toBe(0);
})->with([
	['-f=', "Value for 'Full Name' cannot be blank"],
	['-e=', "Value for 'Email' cannot be blank"],
	['-t=', "Value for 'Two-Factor Secret' cannot be blank"],
	['-l=', "Value for 'Locked' must be yes/no or on/off"],
	['-r=', "Value for 'Require Change' must be yes/no or on/off"],
]);
