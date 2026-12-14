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

/*
 * Web Basic Single Logout (SLO): when enabled, the user menu offers Logout,
 * logout.php destroys the session and redirects to the configured SLO URL,
 * and logout.php?action=slo tells the user to close the browser window. The
 * URL is sent to the browser, so only absolute http(s) URLs are accepted. An
 * SLO also ends the identity provider session, so it needs action=logout and
 * a request token; without the token logout.php keeps the session and asks
 * for a POST confirmation. A bare logout.php, used by recovery paths, never
 * redirects to the SLO URL.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

const BASIC_LOGOUT_TOKEN_LINK = '/cacti/logout.php?action=logout&__csrf_magic=probe-token%2Fabc%2B123';

function basic_logout_probe(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/BasicAuthLogoutProbe.php', [json_encode($scenario)]);
}

function basic_logout_options(array $override = []) : array {
	return array_merge([
		'auth_method'           => '2',
		'basic_auth_logout'     => 'on',
		'basic_auth_logout_url' => 'https://idp.example.com/slo',
	], $override);
}

test('accepts only absolute http and https SLO URLs', function () {
	$res = basic_logout_probe(['mode' => 'validate', 'urls' => [
		'https'             => ' https://idp.example.com/slo?ReturnTo=https%3A%2F%2Fcacti%2Flogout.php%3Faction%3Dslo ',
		'http'              => 'HTTP://idp.example.com/logout',
		'empty'             => '   ',
		'javascript'        => 'javascript:alert(1)',
		'data'              => 'data:text/html,hi',
		'ftp'               => 'ftp://idp.example.com/slo',
		'relative'          => '/logout.php',
		'protocol relative' => '//idp.example.com/slo',
		'header injection'  => "https://idp.example.com/slo\r\nSet-Cookie: x=1",
		'not a string'      => ['https://idp.example.com/slo'],
	]]);

	expect($res['https'])->toBe('https://idp.example.com/slo?ReturnTo=https%3A%2F%2Fcacti%2Flogout.php%3Faction%3Dslo');
	expect($res['http'])->toBe('HTTP://idp.example.com/logout');
	expect($res['empty'])->toBe('');

	foreach (['javascript', 'data', 'ftp', 'relative', 'protocol relative', 'header injection', 'not a string'] as $case) {
		expect($res[$case])->toBeFalse();
	}
});

test('the SLO settings sit in the Basic Authentication section and reject unsafe URLs on save', function () {
	global $settings, $settings_user, $themes, $graph_views, $dateformats, $datechar, $graphs_per_page, $graph_timespans, $graph_timeshifts, $graph_weekdays;

	require CACTI_PATH_INCLUDE . '/global_arrays.php';
	require CACTI_PATH_INCLUDE . '/global_settings.php';

	$names = array_keys($settings['authentication']);
	$field = $settings['authentication']['basic_auth_logout_url'];

	expect($settings['authentication']['basic_auth_logout']['method'])->toBe('checkbox');
	expect($field['method'])->toBe('textbox');
	expect($field['filter'])->toBe(FILTER_CALLBACK);
	expect(array_slice($names, array_search('path_basic_mapfile', $names, true) + 1, 2))->toBe(['basic_auth_logout', 'basic_auth_logout_url']);

	// Applied the way settings.php filters a textbox on save
	expect(filter_var('https://idp.example.com/slo', $field['filter'], $field['options']))->toBe('https://idp.example.com/slo');
	expect(filter_var('', $field['filter'], $field['options']))->toBe('');
	expect(filter_var('javascript:alert(1)', $field['filter'], $field['options']))->toBeFalse();
	expect(filter_var('/logout.php', $field['filter'], $field['options']))->toBeFalse();
});

test('shows Logout in the user menu for Web Basic only when SLO logout is enabled with a valid URL', function (array $options, bool $logout) {
	expect(basic_logout_probe(['mode' => 'menu', 'options' => $options])['logout'])->toBe($logout);
})->with([
	'enabled'      => [basic_logout_options(), true],
	'option off'   => [basic_logout_options(['basic_auth_logout' => '']), false],
	'no url'       => [basic_logout_options(['basic_auth_logout_url' => '']), false],
	'invalid url'  => [basic_logout_options(['basic_auth_logout_url' => 'javascript:alert(1)']), false],
	'builtin auth' => [basic_logout_options(['auth_method' => '1', 'basic_auth_logout' => '']), true],
]);

test('the Web Basic Logout link carries the request token, other methods keep the plain link', function () {
	expect(basic_logout_probe(['mode' => 'menu', 'options' => basic_logout_options()])['href'])->toBe(BASIC_LOGOUT_TOKEN_LINK);
	expect(basic_logout_probe(['mode' => 'menu', 'options' => ['auth_method' => '1']])['href'])->toBe('/cacti/logout.php');
});

test('a Web Basic identity signed in as the guest account gets the SLO Logout link', function (array $options, ?string $href) {
	expect(basic_logout_probe(['mode' => 'menu', 'guest' => 7, 'options' => $options])['href'])->toBe($href);
})->with([
	'enabled'    => [basic_logout_options(), BASIC_LOGOUT_TOKEN_LINK],
	'option off' => [basic_logout_options(['basic_auth_logout' => '']), null],
]);

test('logout with a valid request token destroys the session and then redirects to the SLO URL', function (array $request) {
	$res = basic_logout_probe(['options' => basic_logout_options(), 'action' => 'logout'] + $request);

	expect($res['destroyed'])->toBe(1);
	expect($res['headers'])->toBe(['Location: https://idp.example.com/slo']);
	expect($res['auth_page'])->toBeNull();
	expect($res['page'])->toBe('');
})->with([
	'menu link token' => [['request' => ['__csrf_magic' => 'probe-token/abc+123']]],
	'confirmed post'  => [['method' => 'POST', 'request' => ['__csrf_magic' => 'probe-token/abc+123']]],
]);

test('logout without a valid request token keeps the session and asks to confirm the SLO', function (array $request) {
	$res = basic_logout_probe(['options' => basic_logout_options(), 'action' => 'logout'] + $request);

	expect($res['destroyed'])->toBe(0);
	expect($res['headers'])->toBe([]);
	expect($res['auth_page'])->toBe(['section' => 'logout', 'legend' => 'Logout', 'title' => 'Logout of Cacti and your identity provider?']);
	expect($res['page'])->toContain("<button type='submit'")
		->toContain("formaction='logout.php?action=logout'")
		->toContain('<a href="index.php">Cancel</a>')
		->not->toContain('idp.example.com');
})->with([
	'no token'      => [[]],
	'forged token'  => [['request' => ['__csrf_magic' => 'probe-token/forged']]],
	'token array'   => [['request' => ['__csrf_magic' => ['probe-token/abc+123']]]],
	'post no token' => [['method' => 'POST']],
]);

test('a bare logout.php from a recovery path ends only the Cacti session, even with a request token', function (array $request) {
	$res = basic_logout_probe(['options' => basic_logout_options(), 'action' => ''] + $request);

	expect($res['destroyed'])->toBe(1);
	expect($res['headers'])->toBe(['Location: index.php']);
})->with([
	'no token'   => [[]],
	'with token' => [['request' => ['__csrf_magic' => 'probe-token/abc+123']]],
]);

test('the admin lockout is released by the SLO logout but kept while asking to confirm', function () {
	$probe = dirname(__DIR__, 3) . '/fixtures/Core/BasicAuthLogoutProbe.php';

	$logout = cacti_test_isolated_probe($probe, ['logout-link']);
	expect($logout['unlocked'])->toBeTrue();
	expect($logout['headers'])->toBe(['Location: https://idp.example.com/slo']);

	$confirm = cacti_test_isolated_probe($probe, ['logout-confirm']);
	expect($confirm['unlocked'])->toBeFalse();
	expect($confirm['destroyed'])->toBe(0);
});

test('logout without SLO enabled keeps returning to index.php', function () {
	$res = basic_logout_probe(['options' => basic_logout_options(['basic_auth_logout' => '']), 'action' => 'logout', 'request' => ['__csrf_magic' => 'probe-token/abc+123']]);

	expect($res['destroyed'])->toBe(1);
	expect($res['headers'])->toBe(['Location: index.php']);
});

test('the SLO return page reports the logout and asks the user to close the browser', function () {
	$res = basic_logout_probe(['options' => basic_logout_options(), 'action' => 'slo']);

	expect($res['destroyed'])->toBe(1);
	expect($res['headers'])->toBe([]);
	expect($res['auth_page'])->toBe(['section' => 'logout', 'legend' => 'Logout', 'title' => 'You have been logged out of Cacti.']);
	expect($res['page'])->toContain('Please close your browser window to complete the logout.')
		->not->toContain('Login Again');
});

test('a session timeout does not redirect to the SLO URL', function () {
	$res = basic_logout_probe(['options' => basic_logout_options(), 'action' => 'timeout']);

	expect($res['destroyed'])->toBe(1);
	expect($res['headers'])->toBe([]);
	expect($res['auth_page']['legend'])->toBe('Automatic Logout');
	expect($res['page'])->toContain('Login Again');
});
