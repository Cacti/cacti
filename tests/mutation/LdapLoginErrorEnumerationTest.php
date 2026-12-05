<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

test('ldap_login_process returns generic login failure message without LDAP error enumeration', function (): void {
	$src = file_get_contents(dirname(__DIR__, 2) . '/lib/auth.php');
	Assert::assertIsString($src);

	$start = strpos($src, 'function ldap_login_process(');
	$end   = strpos($src, 'function domains_login_process(');
	Assert::assertIsInt($start);
	Assert::assertIsInt($end);

	$fnBody = substr($src, $start, $end - $start);
	Assert::assertStringNotContainsString('LDAP Search Error:', $fnBody);
	Assert::assertStringNotContainsString('LDAP Error: %s', $fnBody);
	Assert::assertStringContainsString("\$error_msg = __('Access Denied!  Login Failed.');", $fnBody);
});
