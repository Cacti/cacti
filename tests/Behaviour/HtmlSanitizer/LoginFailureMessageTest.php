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

test('An administrator formats the Basic Auth failure message and users see the formatting', function (): void {
	// Given a stored message with emphasis, a list and a help link
	$stored = '<p>Access needs a <em>Cacti</em> account.</p><ul><li>Ask <strong>IT</strong></li></ul><a href="https://help.example.org/">Help</a>';

	// When the failure page renders it
	$shown = FragmentPolicy::LoginFailureMessage->render($stored);

	// Then the formatting and the link survive, and the link cannot reach back into Cacti
	expect($shown)->toBe('<p>Access needs a <em>Cacti</em> account.</p><ul><li>Ask <strong>IT</strong></li></ul><a href="https://help.example.org/" rel="noopener noreferrer">Help</a>');
});

test('A message that carries script or event handlers renders without them', function (): void {
	// Given a stored message with a script, an event handler and a script URL
	$stored = '<p onmouseover="steal()">Denied<script>steal()</script> <a href="javascript:steal()">retry</a></p>';

	// When the failure page renders it
	$shown = FragmentPolicy::LoginFailureMessage->render($stored);

	// Then only the inert text and the link text remain
	expect($shown)->toBe('<p>Denied <a rel="noopener noreferrer">retry</a></p>')
		->and($shown)->not->toContain('steal');
});

test('A plain-text message is shown as the same text', function (): void {
	// Given a stored message without markup but with HTML special characters
	$stored = 'R&D users: use the VPN if latency < 50ms';

	// When the failure page renders it
	$shown = FragmentPolicy::LoginFailureMessage->render($stored);

	// Then the browser displays exactly the stored text
	expect(html_entity_decode($shown, ENT_QUOTES | ENT_HTML5, 'UTF-8'))->toBe($stored);
});

test('A message can show an image stored in the Cacti install', function (): void {
	// Given a stored message that shows a logo from this Cacti install
	$stored = '<img src="/cacti/images/cacti_logo.svg" alt="Cacti">';

	// When the failure page renders it
	$shown = FragmentPolicy::LoginFailureMessage->render($stored);

	// Then the image keeps its source
	expect($shown)->toBe('<img src="/cacti/images/cacti_logo.svg" alt="Cacti">');
});

test('A message written with legacy formatting tags keeps its text', function (): void {
	// Given a message written for an older browser
	$stored = '<center><font color="red">Login disabled</font> until <b>Monday</b></center>';

	// When the failure page renders it
	$shown = FragmentPolicy::LoginFailureMessage->render($stored);

	// Then the words remain and supported formatting is kept
	expect($shown)->toBe('Login disabled until <b>Monday</b>');
});
