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

function basic_logout_probe(array $scenario): array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/BasicAuthLogoutProbe.php', array(json_encode($scenario)));
}

function basic_logout_options(array $override = array()): array {
	return array_merge(array(
		'auth_method'           => '2',
		'basic_auth_logout'     => 'on',
		'basic_auth_logout_url' => 'https://idp.example.com/slo',
	), $override);
}

test('accepts only absolute http and https SLO URLs', function () {
	$res = basic_logout_probe(array('mode' => 'validate', 'urls' => array(
		'https'             => ' https://idp.example.com/slo?ReturnTo=https%3A%2F%2Fcacti%2Flogout.php%3Faction%3Dslo ',
		'http'              => 'HTTP://idp.example.com/logout',
		'empty'             => '   ',
		'javascript'        => 'javascript:alert(1)',
		'data'              => 'data:text/html,hi',
		'ftp'               => 'ftp://idp.example.com/slo',
		'relative'          => '/logout.php',
		'protocol relative' => '//idp.example.com/slo',
		'header injection'  => "https://idp.example.com/slo\r\nSet-Cookie: x=1",
		'not a string'      => array('https://idp.example.com/slo'),
	)));

	expect($res['https'])->toBe('https://idp.example.com/slo?ReturnTo=https%3A%2F%2Fcacti%2Flogout.php%3Faction%3Dslo');
	expect($res['http'])->toBe('HTTP://idp.example.com/logout');
	expect($res['empty'])->toBe('');

	foreach (array('javascript', 'data', 'ftp', 'relative', 'protocol relative', 'header injection', 'not a string') as $case) {
		expect($res[$case])->toBeFalse();
	}
});

test('the SLO settings sit in the Basic Authentication section and reject unsafe URLs on save', function () {
	$res = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/BasicAuthLogoutSettingsProbe.php');

	expect($res['toggle_method'])->toBe('checkbox');
	expect($res['url_method'])->toBe('textbox');
	expect($res['url_callback'])->toBeTrue();
	expect($res['after_mapfile'])->toBe(array('basic_auth_logout', 'basic_auth_logout_url'));
	expect($res['saved'])->toBe(array(
		'https'      => 'https://idp.example.com/slo',
		'empty'      => '',
		'javascript' => false,
		'relative'   => false,
	));
});

test('shows Logout in the user menu for Web Basic only when SLO logout is enabled with a valid URL', function (array $options, bool $logout) {
	expect(basic_logout_probe(array('mode' => 'menu', 'options' => $options))['logout'])->toBe($logout);
})->with(array(
	'enabled'        => array(basic_logout_options(), true),
	'option off'     => array(basic_logout_options(array('basic_auth_logout' => '')), false),
	'no url'         => array(basic_logout_options(array('basic_auth_logout_url' => '')), false),
	'invalid url'    => array(basic_logout_options(array('basic_auth_logout_url' => 'javascript:alert(1)')), false),
	'builtin auth'   => array(basic_logout_options(array('auth_method' => '1', 'basic_auth_logout' => '')), true),
));

test('the Web Basic Logout link carries the request token, other methods keep the plain link', function () {
	expect(basic_logout_probe(array('mode' => 'menu', 'options' => basic_logout_options()))['href'])
		->toBe('/cacti/logout.php?action=logout&__csrf_magic=sid%3Aabc%2C123');
	expect(basic_logout_probe(array('mode' => 'menu', 'options' => array('auth_method' => '1')))['href'])
		->toBe('/cacti/logout.php');
});

test('logout with a valid request token destroys the session and then redirects to the SLO URL', function (array $request) {
	$res = basic_logout_probe(array('options' => basic_logout_options(), 'action' => 'logout') + $request);

	expect($res['destroyed'])->toBe(1);
	expect($res['headers'])->toBe(array('Location: https://idp.example.com/slo'));
	expect($res['page'])->toBe('');
})->with(array(
	'menu link token' => array(array('request' => array('__csrf_magic' => 'sid:abc,123'))),
	'confirmed post'  => array(array('method' => 'POST', 'request' => array('__csrf_magic' => 'sid:abc,123'))),
));

test('logout without a valid request token keeps the session and asks to confirm the SLO', function (array $request) {
	$res = basic_logout_probe(array('options' => basic_logout_options(), 'action' => 'logout') + $request);

	expect($res['destroyed'])->toBe(0);
	expect($res['headers'])->toBe(array());
	expect($res['page'])->toContain('<legend>Logout</legend>')
		->toContain('<p>Logout of Cacti and your identity provider?</p>')
		->toContain("<form method='post' action='logout.php'><input type='hidden' name='action' value='logout'>")
		->not->toContain('idp.example.com');
})->with(array(
	'no token'      => array(array()),
	'forged token'  => array(array('request' => array('__csrf_magic' => 'sid:forged,123'))),
	'token array'   => array(array('request' => array('__csrf_magic' => array('sid:abc,123')))),
	'post no token' => array(array('method' => 'POST')),
));

test('a bare logout.php from a recovery path ends only the Cacti session, even with a request token', function (array $request) {
	$res = basic_logout_probe(array('options' => basic_logout_options(), 'action' => '') + $request);

	expect($res['destroyed'])->toBe(1);
	expect($res['headers'])->toBe(array('Location: index.php'));
})->with(array(
	'no token'   => array(array()),
	'with token' => array(array('request' => array('__csrf_magic' => 'sid:abc,123'))),
));

test('a Web Basic identity signed in as the guest account gets the SLO Logout link', function (array $options, ?string $href) {
	expect(basic_logout_probe(array('mode' => 'menu', 'guest' => 7, 'options' => $options))['href'])->toBe($href);
})->with(array(
	'enabled'    => array(basic_logout_options(), '/cacti/logout.php?action=logout&__csrf_magic=sid%3Aabc%2C123'),
	'option off' => array(basic_logout_options(array('basic_auth_logout' => '')), null),
));

test('logout without SLO enabled keeps returning to index.php', function () {
	$res = basic_logout_probe(array('options' => basic_logout_options(array('basic_auth_logout' => '')), 'action' => ''));

	expect($res['destroyed'])->toBe(1);
	expect($res['headers'])->toBe(array('Location: index.php'));
});

test('the SLO return page reports the logout and asks the user to close the browser', function () {
	$res = basic_logout_probe(array('options' => basic_logout_options(), 'action' => 'slo'));

	expect($res['destroyed'])->toBe(1);
	expect($res['headers'])->toBe(array());
	expect($res['page'])->toContain('<legend>Logout</legend>')
		->toContain('<p>You have been logged out of Cacti.</p>')
		->toContain('<p>Please close your browser window to complete the logout.</p>')
		->not->toContain('Login Again');
});

test('a session timeout does not redirect to the SLO URL', function () {
	$res = basic_logout_probe(array('options' => basic_logout_options(), 'action' => 'timeout'));

	expect($res['headers'])->toBe(array());
	expect($res['page'])->toContain('<legend>Automatic Logout</legend>')
		->toContain('<p>Please close your browser or </p><center>[<a href="index.php">Login Again</a>]</center>');
});

test('the logout after a Remote Data Collector state change explains why the session ended', function () {
	$res = basic_logout_probe(array('options' => array('auth_method' => '1'), 'action' => 'remote'));

	expect($res['page'])->toContain('<legend>Automatic Logout</legend>')
		->toContain('<p>You have been logged out of Cacti due to a Remote Data Collector state change</p>');
});