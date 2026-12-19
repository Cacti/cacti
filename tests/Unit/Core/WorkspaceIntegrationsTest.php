<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

declare(strict_types = 1);

use Cacti\Auth\WorkspaceGroupMapper;

require_once dirname(__DIR__, 3) . '/lib/Auth/WorkspaceGroupMapper.php';
require_once dirname(__DIR__, 3) . '/lib/mail_oauth2.php';

test('WorkspaceGroupMapper enforces Entra ID tenant allowlist and maps groups to realms', function () : void {
	$claims = [
		'tid'    => '11111111-2222-3333-4444-555555555555',
		'groups' => ['netops-admins', 'readonly-users', 'unmapped-group', 'netops-admins'],
	];
	$map = [
		'netops-admins'  => [7, 8, 15],
		'readonly-users' => [7, 20],
	];

	$allowed = WorkspaceGroupMapper::mapClaimsToRealms(
		$claims,
		$map,
		['11111111-2222-3333-4444-555555555555']
	);
	expect($allowed['allowed'])->toBeTrue()
		->and($allowed['groups'])->toBe(['netops-admins', 'readonly-users', 'unmapped-group'])
		->and($allowed['realms'])->toBe([7, 8, 15, 20])
		->and($allowed['overage'])->toBeFalse();

	$denied = WorkspaceGroupMapper::mapClaimsToRealms(
		$claims,
		$map,
		['99999999-9999-9999-9999-999999999999']
	);
	expect($denied['allowed'])->toBeFalse()
		->and($denied['realms'])->toBe([]);
});

test('WorkspaceGroupMapper enforces Google Workspace hosted domain and detects Entra group overage', function () : void {
	$gw = WorkspaceGroupMapper::mapClaimsToRealms(
		['hd' => 'example.org', 'groups' => ['noc']],
		['noc' => [7, 25]],
		[],
		['example.org']
	);
	expect($gw['allowed'])->toBeTrue()
		->and($gw['realms'])->toBe([7, 25]);

	$wrongDomain = WorkspaceGroupMapper::mapClaimsToRealms(
		['hd' => 'evil.example', 'groups' => ['noc']],
		['noc' => [7, 25]],
		[],
		['example.org']
	);
	expect($wrongDomain['allowed'])->toBeFalse();

	$overage = WorkspaceGroupMapper::mapClaimsToRealms(
		['_claim_names' => ['groups' => 'src1']],
		['noc' => [7]]
	);
	expect($overage['allowed'])->toBeTrue()
		->and($overage['overage'])->toBeTrue()
		->and($overage['realms'])->toBe([]);
});

test('mail_oauth2 encodes XOAUTH2 strings, token requests, and SMTP DSNs for M365 and Google Workspace', function () : void {
	$xoauth2 = mail_oauth2_xoauth2_string('alerts@example.org', 'tok-123');
	expect(base64_decode($xoauth2, true))->toBe("user=alerts@example.org\001auth=Bearer tok-123\001\001");

	$m365 = mail_oauth2_token_request('microsoft365', 'cid', 'csec', '', 'contoso.onmicrosoft.com');
	expect($m365['url'])->toBe('https://login.microsoftonline.com/contoso.onmicrosoft.com/oauth2/v2.0/token')
		->and($m365['params']['scope'])->toBe('https://outlook.office365.com/.default')
		->and($m365['params']['grant_type'])->toBe('client_credentials');

	$google = mail_oauth2_token_request('google_workspace', 'cid', 'csec', 'rtok');
	expect($google['url'])->toBe('https://oauth2.googleapis.com/token')
		->and($google['params']['grant_type'])->toBe('refresh_token');

	expect(mail_oauth2_smtp_dsn('office365', 'alerts@example.org', 'tok+1'))
		->toBe('smtp://alerts%40example.org:tok%2B1@smtp.office365.com:587?encryption=tls')
		->and(mail_oauth2_smtp_dsn('google', 'alerts@example.org', 'tok+1'))
		->toBe('smtp://alerts%40example.org:tok%2B1@smtp.gmail.com:587?encryption=tls');

	expect(fn () => mail_oauth2_xoauth2_string("bad\n@example.org", 'tok'))->toThrow(InvalidArgumentException::class)
		->and(fn () => mail_oauth2_token_request('office365', 'cid', 'csec', '', 'bad/tenant'))->toThrow(InvalidArgumentException::class)
		->and(fn () => mail_oauth2_token_request('google', 'cid', 'csec', ''))->toThrow(InvalidArgumentException::class)
		->and(fn () => mail_oauth2_smtp_dsn('yahoo', 'a@b.com', 'tok'))->toThrow(InvalidArgumentException::class);
});
