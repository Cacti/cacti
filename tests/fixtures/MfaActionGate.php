<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Run the action gate at the top of auth_profile.php in a fresh process, with
// the real request helpers and input validation logging switched on. The gate
// exits, so the decision is reported from a shutdown function.

namespace {
	$root = dirname(__DIR__, 2);
	require $root . '/include/vendor/autoload.php';
	require $root . '/tests/Helpers/SourceSlice.php';
	require $root . '/include/global_constants.php';

	function read_config_option(string $name) : string {
		return $name === 'log_validation' ? 'on' : '';
	}

	function cacti_debug_backtrace(string $entry) : void {
		$GLOBALS['mfa_gate_log'][] = $entry;
	}

	function cacti_log(string $entry) : void {
		$GLOBALS['mfa_gate_log'][] = $entry;
	}

	require $root . '/lib/html_validate.php';
	require $root . '/lib/html_utility.php';
}

namespace Cacti\Auth {
	function auth_profile_require_post() : void {
	}

	function auth_profile_deny_guest_write() : void {
	}

	function auth_profile_confirm_mfa_identity() : void {
		$GLOBALS['mfa_gate_confirmed'] = true;
	}

	function __(string $message) : string {
		return $message;
	}

	$GLOBALS['mfa_gate_log']       = [];
	$GLOBALS['mfa_gate_confirmed'] = false;
	$GLOBALS['mfa_gate_passed']    = false;
	$_SERVER['SCRIPT_NAME']        = '/auth_profile.php';
	$_SERVER['SCRIPT_FILENAME']    = dirname(__DIR__, 2) . '/auth_profile.php';
	$_SESSION[SESS_USER_ID]        = 21;
	$_REQUEST                      = match ($argv[1]) {
		'scalar'  => ['action' => 'disable_2fa'],
		'array'   => ['action' => ['disable_2fa']],
		'confirm' => ['action' => 'confirm_mfa_identity'],
		'fresh'   => ['action' => 'disable_2fa'],
		default   => [],
	};

	if ($argv[1] === 'fresh') {
		FreshAuthentication::record(21, time());
	}

	ob_start();
	register_shutdown_function(static function () : void {
		ob_end_clean();
		print json_encode([
			'status'    => http_response_code(),
			'passed'    => $GLOBALS['mfa_gate_passed'],
			'confirmed' => $GLOBALS['mfa_gate_confirmed'],
			'action'    => $GLOBALS['_CACTI_REQUEST']['action'] ?? null,
			'log'       => $GLOBALS['mfa_gate_log'],
		], JSON_THROW_ON_ERROR) . "\n";
	});

	cacti_fixture_source_block($root . '/auth_profile.php', __NAMESPACE__,
		'/^use Cacti\\\\Auth\\\\SamlLoginProvider;\n(.*?)^switch \(grv\(\'action\'\)\) \{/ms');

	$GLOBALS['mfa_gate_passed'] = true;
}
