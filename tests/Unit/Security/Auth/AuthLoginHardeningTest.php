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

namespace AuthLoginHardeningTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}

function __($text) {
	return $text;
}

function read_config_option($name) {
	return $GLOBALS['auth_login_options'][$name] ?? '';
}

function cacti_cookie_logout() {
	$GLOBALS['auth_login_logout'] = true;
}

function get_locale_direction() {
	return 'ltr';
}

function html_common_header($title) {
}

if (!defined('CACTI_LOCALE')) {
	define('CACTI_LOCALE', 'en-US');
}

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'auth_display_custom_error_message', __NAMESPACE__);

/**
 * Return the page that is shown for a refused sign-in.
 *
 * @param string $message The message of the caller
 * @param array  $options The settings
 *
 * @return string The page
 */
function auth_login_error_page($message, array $options) {
	$GLOBALS['auth_login_options'] = $options;
	$GLOBALS['auth_login_logout']  = false;

	ob_start();
	auth_display_custom_error_message($message);

	return ob_get_clean();
}

$authSource = file_get_contents(dirname(__DIR__, 4) . '/lib/auth.php');
$authLoginSource = file_get_contents(dirname(__DIR__, 4) . '/auth_login.php');

test('auth_process_lockout uses atomic SQL increment for failed_attempts', function () use ($authSource) {
	// The fix replaces SELECT-then-UPDATE with a single atomic UPDATE
	expect(str_contains($authSource, 'failed_attempts = failed_attempts + 1'))
		->toBeTrue();
});

test('auth_process_lockout atomic increment is inside auth_process_lockout function', function () use ($authSource) {
	// Extract the function body and verify the pattern is there
	$start = strpos($authSource, 'function auth_process_lockout(');
	expect($start)->not->toBeFalse();

	$body = substr($authSource, $start, 2000);
	expect(str_contains($body, 'failed_attempts = failed_attempts + 1'))
		->toBeTrue();
});

test('set_auth_cookie does not use mt_rand', function () use ($authSource) {
	// Extract set_auth_cookie function body
	$start = strpos($authSource, 'function set_auth_cookie(');
	expect($start)->not->toBeFalse();

	$body = substr($authSource, $start, 1000);
	expect(str_contains($body, 'mt_rand'))
		->toBeFalse();
});

test('set_auth_cookie does not use md5 with REQUEST_TIME', function () use ($authSource) {
	$start = strpos($authSource, 'function set_auth_cookie(');
	expect($start)->not->toBeFalse();

	$body = substr($authSource, $start, 1000);
	expect(str_contains($body, "md5(\$_SERVER['REQUEST_TIME']"))
		->toBeFalse();
});

test('set_auth_cookie uses random_bytes for CSPRNG', function () use ($authSource) {
	$start = strpos($authSource, 'function set_auth_cookie(');
	expect($start)->not->toBeFalse();

	$body = substr($authSource, $start, 1000);
	expect(str_contains($body, 'random_bytes('))
		->toBeTrue();
});

test('set_auth_cookie fails closed on CSPRNG failure', function () use ($authSource) {
	$start = strpos($authSource, 'function set_auth_cookie(');
	expect($start)->not->toBeFalse();

	$body = substr($authSource, $start, 1000);
	// Must catch Exception from random_bytes and return false
	expect(str_contains($body, 'catch (Exception'))
		->toBeTrue();
	expect(str_contains($body, 'return false'))
		->toBeTrue();
});

test('auth_display_custom_error_message escapes message', function ($method) {
	$page = auth_login_error_page('<b title="x">\'name\'</b>', array('auth_method' => $method));

	expect($page)->toContain('<p>&lt;b title=&quot;x&quot;&gt;&apos;name&apos;&lt;/b&gt;</p>')
		->and($page)->not->toContain('<b ')
		->and($GLOBALS['auth_login_logout'])->toBeTrue();
})->with(array('local' => 1, 'basic' => 2));

test('auth_display_custom_error_message escapes custom_message', function () {
	$page = auth_login_error_page('Denied', array('auth_method' => 2, 'basic_auth_fail_message' => '<i title="y">contact</i>'));

	expect($page)->toContain('<p>&lt;i title=&quot;y&quot;&gt;contact&lt;/i&gt;</p>')
		->and($page)->not->toContain('<i ');
});

test('auth_login_redirect blocks protocol-relative open redirect', function () use ($authSource) {
	$start = strpos($authSource, 'function auth_login_redirect(');
	expect($start)->not->toBeFalse();

	$body = substr($authSource, $start, 3000);
	// validate_redirect_url() refuses //evil.com and absolute addresses of other hosts
	expect($body)->toContain('$referer = validate_redirect_url($redirect_url);');
});

test('auth_login_redirect validates referer starts with slash', function () use ($authSource) {
	$start = strpos($authSource, 'function auth_login_redirect(');
	expect($start)->not->toBeFalse();

	$body = substr($authSource, $start, 3000);
	// The HTTP referer passes the same check as the redirect address
	expect($body)->toContain("\$referer = validate_redirect_url(\$_SERVER['HTTP_REFERER']);");
});

test('auth_login performs auth transition hardening on successful login', function () use ($authLoginSource) {
	expect(str_contains($authLoginSource, "cacti_auth_transition((int)\$user['id'], 'login')"))
		->toBeTrue();
});
