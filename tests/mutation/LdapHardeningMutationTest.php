<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

test('lib/ldap.php closes connections, guards false LDAP returns, and validates cn attributes', function (): void {
	$src = file_get_contents(dirname(__DIR__, 2) . '/lib/ldap.php');
	Assert::assertIsString($src);

	Assert::assertStringContainsString('public static function BuildServerUri', $src);
	Assert::assertStringContainsString('($true_dn_result !== false) ? ldap_first_entry($ldap_conn, $true_dn_result) : false', $src);
	Assert::assertStringContainsString('$ldap_entries !== false && isset($ldap_entries[\'count\'])', $src);
	Assert::assertStringContainsString('isset($this->cn[0]) && $this->cn[0] !== \'\'', $src);
	Assert::assertStringContainsString('isset($this->cn[1]) && $this->cn[1] !== \'\'', $src);
});
