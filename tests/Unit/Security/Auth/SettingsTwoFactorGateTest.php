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
 * settings_2fa() is the 2FA tab of the profile page. Before it shows the
 * enrolment form it needs a recent sign-in, and it remembers where the user
 * came from so Return goes somewhere safe. The production function runs here
 * with doubles for the provider lookup and the form helpers.
 */

namespace Cacti\Tests\SettingsTwoFactorGate;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

foreach (['AUTH_METHOD_NONE' => 0, 'SESS_USER_ID' => 'sess_user_id'] as $name => $value) {
	if (!defined($name)) {
		define($name, $value);
	}
}

interface CredentialLoginProviderInterface {
}

final class CredentialProvider implements CredentialLoginProviderInterface {
}

final class OpenIdLoginProvider {
}

final class SamlLoginProvider {
}

final class BasicAuthLoginProvider {
	public function __construct(private bool $enabled) {
	}

	public function isEnabled() : bool {
		return $this->enabled;
	}
}

final class FreshAuthentication {
	public static function isFresh(int $user_id) : bool {
		return $GLOBALS['stg_fresh'];
	}
}

function read_config_option(string $name, bool $force = false) : mixed {
	return $name === 'auth_method' ? $GLOBALS['stg_auth_method'] : '';
}

function raise_message(int|string $id, string $text = '', int $level = 0) : void {
	$GLOBALS['stg_messages'][] = $id;
}

function validate_redirect_url(string $url, string $default = '') : string {
	$GLOBALS['stg_validated'][] = $url;

	return $GLOBALS['stg_validated_result'] ?? $default;
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return str_contains($sql, 'tfa_enabled') ? $GLOBALS['stg_tfa'] : $GLOBALS['stg_realm'];
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return [];
}

function auth_profile_login_provider(int $realm) : ?object {
	return $GLOBALS['stg_provider'];
}

function form_start(string $action, string $name = '') : void {
	print '[form ' . $action . ']';
}

function form_hidden_box(string $name, string $value, string $default) : void {
	print '[hidden ' . $name . '=' . $value . ']';
}

function form_end(bool $buttons = true) : void {
	print '[/form]';
}

function __esc(string $text) : string {
	return $text;
}

cacti_fixture_source_function(dirname(__DIR__, 4) . '/auth_profile.php', 'settings_2fa', __NAMESPACE__);

function stg_run() : array {
	ob_start();

	try {
		$result = settings_2fa();
	} finally {
		$output = (string) ob_get_clean();
	}

	return [$result, $output];
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('stg_auth_method', 'stg_fresh', 'stg_messages', 'stg_provider', 'stg_realm', 'stg_tfa', 'stg_validated', 'stg_validated_result');
});

beforeEach(function () : void {
	$GLOBALS['stg_auth_method']      = 1;
	$GLOBALS['stg_fresh']            = false;
	$GLOBALS['stg_messages']         = [];
	$GLOBALS['stg_validated']        = [];
	$GLOBALS['stg_provider']         = null;
	$GLOBALS['stg_realm']            = 0;
	$GLOBALS['stg_tfa']              = '';
	unset($GLOBALS['stg_validated_result'], $_SERVER['HTTP_REFERER']);

	$_SESSION = [SESS_USER_ID => 12];
});

afterEach(function () : void {
	foreach (['auth_method', 'fresh', 'messages', 'validated', 'validated_result', 'provider', 'realm', 'tfa'] as $name) {
		unset($GLOBALS['stg_' . $name]);
	}
});

describe('without a recent sign-in', function () : void {
	test('the tab is refused when the site has no user management', function () : void {
		$GLOBALS['stg_auth_method'] = AUTH_METHOD_NONE;

		[$result, $output] = stg_run();

		expect($result)->toBeFalse()
			->and($output)->toBe('')
			->and($GLOBALS['stg_messages'])->toBe([6]);
	});

	test('a provider that cannot confirm a sign-in gets a notice and no form', function (?object $provider) : void {
		$GLOBALS['stg_provider'] = $provider;

		[$result, $output] = stg_run();

		expect($result)->toBeFalse()
			->and($output)->toContain('cannot confirm a recent authentication')
			->and($output)->not->toContain('[form');
	})->with([
		'no provider'            => [null],
		'unknown provider kind'  => [new \stdClass()],
		'basic auth turned off'  => [new BasicAuthLoginProvider(false)],
	]);

	test('a password provider asks for the password', function () : void {
		$GLOBALS['stg_provider'] = new CredentialProvider();

		[$result, $output] = stg_run();

		expect($result)->toBeTrue()
			->and($output)->toContain('[hidden action=confirm_mfa_identity]')
			->and($output)->toContain('name="confirmation_password"')
			->and($output)->not->toContain('confirmation_code')
			->and($output)->toContain('name="cancel_confirmation"');
	});

	test('a web server sign-in is confirmed with an authenticator code only when 2FA is on', function (string $tfa, bool $asked) : void {
		$GLOBALS['stg_provider'] = new BasicAuthLoginProvider(true);
		$GLOBALS['stg_tfa']      = $tfa;

		[$result, $output] = stg_run();

		expect($result)->toBeTrue()
			->and(str_contains($output, 'name="confirmation_code"'))->toBe($asked)
			->and($output)->not->toContain('confirmation_password');
	})->with([
		'2FA on'  => ['on', true],
		'2FA off' => ['', false],
	]);

	test('a single sign-on provider gets the form without a password field', function (object $provider) : void {
		$GLOBALS['stg_provider'] = $provider;

		[$result, $output] = stg_run();

		expect($result)->toBeTrue()
			->and($output)->toContain('name="cancel_confirmation"')
			->and($output)->not->toContain('confirmation_password')
			->and($output)->not->toContain('confirmation_code');
	})->with([
		'OpenID' => [new OpenIdLoginProvider()],
		'SAML'   => [new SamlLoginProvider()],
	]);
});

describe('with a recent sign-in', function () : void {
	test('an account that cannot be read gets no enrolment fields', function () : void {
		$GLOBALS['stg_fresh'] = true;

		[$result, $output] = stg_run();

		expect($result)->toBeFalse()
			->and($output)->not->toContain('tfa_enabled');
	});
});

describe('the page to return to', function () : void {
	test('a referer outside the profile page is checked before it is kept', function () : void {
		$_SERVER['HTTP_REFERER']             = 'https://example.com/cacti/graph_view.php?x=1';
		$GLOBALS['stg_validated_result']     = 'graph_view.php?x=1';

		stg_run();

		expect($GLOBALS['stg_validated'])->toBe(['https://example.com/cacti/graph_view.php?x=1'])
			->and($_SESSION['profile_referer'])->toBe('graph_view.php?x=1');
	});

	test('the timespan picker is cut from the referer', function () : void {
		$_SERVER['HTTP_REFERER'] = 'https://example.com/cacti/graph.php?local_graph_id=3&predefined_timespan=7&x=1';

		stg_run();

		expect($GLOBALS['stg_validated'])->toBe(['https://example.com/cacti/graph.php?local_graph_id=3']);
	});

	test('a referer that fails the check falls back to the graph view', function () : void {
		$_SERVER['HTTP_REFERER'] = 'https://evil.example/phish';

		stg_run();

		expect($_SESSION['profile_referer'])->toBe('graph_view.php');
	});

	test('moving between profile tabs keeps the page chosen earlier', function () : void {
		$_SESSION['profile_referer'] = 'graph.php?local_graph_id=3';
		$_SERVER['HTTP_REFERER']     = 'https://example.com/cacti/auth_profile.php?tab=general';

		stg_run();

		expect($_SESSION['profile_referer'])->toBe('graph.php?local_graph_id=3')
			->and($GLOBALS['stg_validated'])->toBe([]);
	});

	test('without a referer the graph view is the default and an earlier choice stays', function (array $session, string $expected) : void {
		$_SESSION += $session;

		stg_run();

		expect($_SESSION['profile_referer'])->toBe($expected);
	})->with([
		'first visit'   => [[], 'graph_view.php'],
		'earlier visit' => [['profile_referer' => 'graph.php'], 'graph.php'],
	]);

	test('the first profile page visit with a profile referer falls back to the graph view', function () : void {
		$_SERVER['HTTP_REFERER'] = 'https://example.com/cacti/auth_profile.php';

		stg_run();

		expect($_SESSION['profile_referer'])->toBe('graph_view.php');
	});
});

afterEach(function () : void {
	$this->restoreGlobals();
});
