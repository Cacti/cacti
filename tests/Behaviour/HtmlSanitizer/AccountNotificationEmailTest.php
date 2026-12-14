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

declare(strict_types = 1);

use Cacti\HtmlSanitizer\FragmentPolicy;

test('A new user receives the administrator\'s formatted e-mail with a working reset link', function (): void {
	// Given the shipped new account template
	$template = 'New Cacti account created. <br>Server: <a href="<CACTIURL>"><CACTIURL></a><br>Username: <USERNAME><br>To login and set a new password, click the <a href="<PWDRESETLINK>">password reset link</a><br><br>';

	// When Cacti fills in the server, user name and reset link
	$body = FragmentPolicy::AccountEmail->renderTemplate($template, [
		'<CACTIURL>'     => 'https://cacti.example.org/',
		'<USERNAME>'     => 'jdoe',
		'<PWDRESETLINK>' => 'https://cacti.example.org/auth_resetpassword.php?action=formreset&hash=0123abcd',
	]);

	// Then every link points where Cacti said, and the text reads as before
	expect($body)->toBe('New Cacti account created. <br>Server: <a href="https://cacti.example.org/" rel="noopener noreferrer">https://cacti.example.org/</a><br>Username: jdoe<br>'
		. 'To login and set a new password, click the <a href="https://cacti.example.org/auth_resetpassword.php?action=formreset&amp;hash=0123abcd" rel="noopener noreferrer">password reset link</a><br><br>');
});

test('A user name with markup characters is shown as text in the e-mail', function (): void {
	// Given an account whose name contains markup characters
	$template = '<p>Username: <USERNAME></p>';

	// When Cacti fills in the template
	$body = FragmentPolicy::AccountEmail->renderTemplate($template, ['<USERNAME>' => '<img src=x>bob']);

	// Then the name is visible text and adds no element
	expect($body)->toBe('<p>Username: &lt;img src=x&gt;bob</p>');
});

test('A template edited to include a form or script is sent without them', function (): void {
	// Given a template that asks for a password in the message itself
	$template = '<p>Confirm:</p><form action="https://collector.example.org/"><input name="password"></form><script>x()</script>';

	// When Cacti fills in the template
	$body = FragmentPolicy::AccountEmail->renderTemplate($template, []);

	// Then only the paragraph is sent
	expect($body)->toBe('<p>Confirm:</p>');
});

test('A path-only link is not sent, because a mail client cannot resolve it against Cacti', function (): void {
	// Given a Cacti install without a base URL and a template with a logo
	$template = '<img src="/cacti/images/logo.png" alt="Cacti"><a href="<PWDRESETLINK>">reset</a>';

	// When Cacti fills in a path-only reset link
	$body = FragmentPolicy::AccountEmail->renderTemplate($template, ['<PWDRESETLINK>' => '/cacti/auth_resetpassword.php?action=formreset&hash=ab12']);

	// Then neither the link nor the image points anywhere, and the text remains
	expect($body)->toBe('<img alt="Cacti"><a rel="noopener noreferrer">reset</a>');
});

test('A template that still mentions a placeholder Cacti no longer fills keeps the rest of the message', function (): void {
	// Given a template that names the old password placeholder before the reset link
	$template = '<p>Your password is <PASSWORD>.</p><p><a href="<PWDRESETLINK>">Reset it</a></p>';

	// When Cacti fills in the reset link only
	$body = FragmentPolicy::AccountEmail->renderTemplate($template, ['<PWDRESETLINK>' => 'https://cacti.example.org/r']);

	// Then the reset link is still in the message
	expect($body)->toBe('<p>Your password is .</p><p><a href="https://cacti.example.org/r" rel="noopener noreferrer">Reset it</a></p>');
});
