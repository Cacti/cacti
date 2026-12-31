<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Auth;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	exit(1);
}

$root = dirname(__DIR__, 4);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/bootstrap-unit.php';
require $root . '/tests/Helpers/SourceSlice.php';

// Run the entry point's dispatch without opening a session or contacting an identity provider.
function grv(string $name, mixed $default = '') : mixed {
	return $GLOBALS['request'][$name] ?? $default;
}

$file             = $root . '/login_sso.php';
[$start, $switch] = cacti_fixture_source_range($file, '/^\s*\$action = grv\(/', '/^\s*switch \(\$action\)/');
$dispatch         = cacti_fixture_source_lines($file, [[$start, $switch - 1]], __NAMESPACE__);
register_shutdown_function(static function () use ($dispatch) : void {
	unlink($dispatch);
});

$provider = new class(['id' => 1, 'enabled' => 'on']) extends SamlLoginProvider {
	public function initiate(): never {
		throw new \LogicException('redirect');
	}

	public function processLogout(): never {
		throw new \LogicException('logout');
	}
};

foreach (['login' => 'redirect', 'sls' => 'logout', 'acs' => 'callback'] as $requestAction => $expected) {
	$request = ['action' => $requestAction];
	$result  = 'callback';

	try {
		require $dispatch;
	} catch (\LogicException $signal) {
		$result = $signal->getMessage();
	}

	if ($result !== $expected) {
		throw new RuntimeException("Unexpected SSO dispatch for $requestAction");
	}
}

// The non-SAML case terminates the request, so check its response at shutdown.
$provider = new OpenIdLoginProvider(['id' => 2, 'enabled' => 'on']);
$request  = ['action' => 'sls'];
register_shutdown_function(static function () : void {
	if (http_response_code() !== 404) {
		throw new RuntimeException('Expected a 404 for SAML logout on an OpenID provider');
	}
});
require $dispatch;

throw new RuntimeException('Logout fell through to callback dispatch');
