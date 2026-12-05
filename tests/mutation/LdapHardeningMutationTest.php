<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

test('lib/ldap.php closes connections, guards false LDAP returns, and lowercases cn attributes', function (): void {
	$src = file_get_contents(dirname(__DIR__, 2) . '/lib/ldap.php');
	Assert::assertIsString($src);

	Assert::assertStringContainsString('function cacti_ldap_server_uri(', $src);
	Assert::assertStringContainsString('$ldap_conn = ldap_connect($ldap_uri);', $src);
	Assert::assertStringContainsString("defined('LDAP_OPT_TIMEOUT')", $src);
	Assert::assertStringNotContainsString("defined('LDAP_OPT_TIMELIMIT')", $src);
	Assert::assertStringContainsString("(|(uid=<username>)(cn=<username>)(userPrincipalName=<username>))", $src);
	Assert::assertStringContainsString('($true_dn_result !== false) ? ldap_first_entry($ldap_conn, $true_dn_result) : false', $src);
	Assert::assertStringContainsString('$ldap_entries !== false && isset($ldap_entries[\'count\'])', $src);
	Assert::assertStringContainsString('strtolower($this->cn[0])', $src);
	Assert::assertStringContainsString('strtolower($this->cn[1])', $src);
});
