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
*/declare(strict_types = 1);

/*
 * get_sso_login_providers() builds the "sign in with" buttons on the login
 * page, and is_2fa_enabled() decides whether a second factor is asked for.
 * Both run here against doubles for the settings and the database.
 */

namespace Cacti\Tests\SsoProvidersAndSecondFactorStatus;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

foreach (['AUTH_METHOD_PROVIDERS' => 4, 'PROVIDER_TYPE_SAML2' => 3, 'PROVIDER_TYPE_OPENID' => 4] as $name => $value) {
	if (!defined($name)) {
		define($name, $value);
	}
}

function read_config_option(string $name, bool $force = false) : mixed {
	return $GLOBALS['ssf_settings'][$name] ?? '';
}

function db_fetch_assoc(string $sql, bool $log = true) : array {
	$GLOBALS['ssf_sql'][] = $sql;

	return $GLOBALS['ssf_providers'];
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	$GLOBALS['ssf_row_params'][] = $params;

	return $GLOBALS['ssf_users'][$params[0]] ?? [];
}

foreach (['get_sso_login_providers', 'is_2fa_enabled'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $function, __NAMESPACE__);
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('ssf_providers', 'ssf_row_params', 'ssf_settings', 'ssf_sql', 'ssf_users');
});

beforeEach(function () : void {
	$GLOBALS['ssf_settings']   = [];
	$GLOBALS['ssf_sql']        = [];
	$GLOBALS['ssf_providers']  = [];
	$GLOBALS['ssf_users']      = [];
	$GLOBALS['ssf_row_params'] = [];
});

afterEach(function () : void {
	foreach (['settings', 'sql', 'providers', 'users', 'row_params'] as $name) {
		unset($GLOBALS['ssf_' . $name]);
	}
});

describe('get_sso_login_providers', function () : void {
	test('no buttons are offered unless providers are the sign-in method', function (mixed $method) : void {
		$GLOBALS['ssf_settings']  = ['auth_method' => $method];
		$GLOBALS['ssf_providers'] = [['id' => 1, 'name' => 'Corp', 'button_label' => 'Corp login']];

		expect(get_sso_login_providers())->toBe([])
			->and($GLOBALS['ssf_sql'])->toBe([]);
	})->with([
		'built-in'   => [1],
		'web basic'  => [2],
		'ldap'       => [3],
		'not set'    => [''],
	]);

	test('a button gets the provider realm, which is 1000 plus its id', function () : void {
		$GLOBALS['ssf_settings']  = ['auth_method' => 4];
		$GLOBALS['ssf_providers'] = [['id' => 3, 'name' => 'Corp', 'button_label' => 'Sign in with Corp']];

		expect(get_sso_login_providers())->toBe([['realm' => 1003, 'label' => 'Sign in with Corp']]);
	});

	test('a provider without a button label shows its name', function () : void {
		$GLOBALS['ssf_settings']  = ['auth_method' => 4];
		$GLOBALS['ssf_providers'] = [['id' => 2, 'name' => 'Okta', 'button_label' => '']];

		expect(get_sso_login_providers())->toBe([['realm' => 1002, 'label' => 'Okta']]);
	});

	test('the buttons keep the order the database returned', function () : void {
		$GLOBALS['ssf_settings']  = ['auth_method' => 4];
		$GLOBALS['ssf_providers'] = [
			['id' => 9, 'name' => 'Azure', 'button_label' => ''],
			['id' => 1, 'name' => 'Okta', 'button_label' => 'Okta SSO'],
		];

		expect(array_column(get_sso_login_providers(), 'realm'))->toBe([1009, 1001]);
	});

	test('only enabled SAML and OpenID providers are asked for', function () : void {
		$GLOBALS['ssf_settings'] = ['auth_method' => 4];

		get_sso_login_providers();

		expect($GLOBALS['ssf_sql'][0])->toContain('enabled = "on"')
			->and($GLOBALS['ssf_sql'][0])->toContain('type IN (3, 4)');
	});
});

describe('is_2fa_enabled', function () : void {
	test('a user with a stored second factor is enabled when the setting is on', function () : void {
		$GLOBALS['ssf_settings'] = ['secpass_2fa_enabled' => 'on'];
		$GLOBALS['ssf_users']    = [5 => ['id' => 5, 'tfa_enabled' => 'on']];

		expect(is_2fa_enabled(5))->toBeTrue()
			->and($GLOBALS['ssf_row_params'])->toBe([[5]]);
	});

	test('the site setting being off wins over a user flag, with no lookup', function (string $setting) : void {
		$GLOBALS['ssf_settings'] = ['secpass_2fa_enabled' => $setting];
		$GLOBALS['ssf_users']    = [5 => ['id' => 5, 'tfa_enabled' => 'on']];

		expect(is_2fa_enabled(5))->toBeFalse()
			->and($GLOBALS['ssf_row_params'])->toBe([]);
	})->with([
		'empty' => [''],
		'off'   => ['off'],
	]);

	test('a user who never enrolled, or does not exist, is not enabled', function (array $users) : void {
		$GLOBALS['ssf_settings'] = ['secpass_2fa_enabled' => 'on'];
		$GLOBALS['ssf_users']    = $users;

		expect(is_2fa_enabled(5))->toBeFalse();
	})->with([
		'empty flag'      => [[5 => ['id' => 5, 'tfa_enabled' => '']]],
		'no flag column'  => [[5 => ['id' => 5]]],
		'unknown user'    => [[]],
	]);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
