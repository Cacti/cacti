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

$source = file_get_contents(__DIR__ . '/../../../../lib/Console/Command/ChangeDeviceCommand.php');

test('security level option is parsed and documented', function (): void {
	$spec  = (new \Cacti\Console\Command\ChangeDeviceCommand())->spec();
	$input = \Cacti\Console\Input\ArgumentParser::parse($spec, ['--security-level=authPriv']);

	expect($input->setting('security-level'))->toBe('authPriv')
		->and($spec->parameter('security-level')->summary())->toContain('noAuthNoPriv, authNoPriv, authPriv');
});

test('lower security levels clear protocols and secrets they do not use', function () use ($source): void {
	$noAuth = strpos($source, "\$securityLevel === 'noauthnopriv'");
	$auth   = strpos($source, "\$securityLevel === 'authnopriv'", (int) $noAuth);
	$priv   = strpos($source, "\$securityLevel === 'authpriv'", (int) $auth);

	expect($noAuth)->not->toBeFalse();
	expect($auth)->not->toBeFalse();
	expect($priv)->not->toBeFalse();

	$noAuthBlock = substr($source, (int) $noAuth, (int) $auth - (int) $noAuth);
	$authBlock   = substr($source, (int) $auth, (int) $priv - (int) $auth);

	expect($noAuthBlock)->toContain("\$host['snmp_auth_protocol']   = '[None]';");
	expect($noAuthBlock)->toContain("\$host['snmp_password']        = '';");
	expect($noAuthBlock)->toContain("\$host['snmp_priv_passphrase'] = '';");
	expect($authBlock)->toContain("\$host['snmp_priv_protocol']   = '[None]';");
	expect($authBlock)->toContain("\$host['snmp_priv_passphrase'] = '';");
});

test('SNMPv3 password is only required with an auth protocol', function () use ($source): void {
	expect($source)->toContain("\$host['snmp_auth_protocol'] !== '[None]' && \$host['snmp_password'] === ''");
	expect($source)->not->toContain("\$host['snmp_username'] === '' || \$host['snmp_password'] === ''");
});

test('security level is rejected for SNMP versions below 3', function () use ($source): void {
	expect($source)->toContain('--security-level is only valid with SNMP version 3');
});
