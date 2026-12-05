<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

if (!function_exists('read_config_option')) {
	function read_config_option(string $name, bool $force = false) : mixed {
		return '';
	}
}

if (!function_exists('cacti_sizeof')) {
	function cacti_sizeof(mixed $item) : int {
		return is_array($item) || $item instanceof Countable ? count($item) : 0;
	}
}

if (!function_exists('cacti_log')) {
	function cacti_log(string $string, bool $output = false, string $environ = 'AUTH', int $level = 0) : void {
	}
}

if (!function_exists('__')) {
	function __(string $text) : string {
		return $text;
	}
}

require_once dirname(__DIR__, 2) . '/lib/ldap.php';

test('Ldap::BuildServerUri formats IPv4, IPv6, trimmed, and pre-schemed hosts properly', function (): void {
	Assert::assertSame('ldap://ldap.example.com:389', Ldap::BuildServerUri('ldap.example.com', 389, 636, 0));
	Assert::assertSame('ldaps://ldap.example.com:636', Ldap::BuildServerUri(' ldap.example.com ', 389, 636, 1));
	Assert::assertSame('ldap://[2001:db8::1]:389', Ldap::BuildServerUri('2001:db8::1', 389, 636, 0));
	Assert::assertSame('ldaps://[::1]:636', Ldap::BuildServerUri('[::1]', 389, 636, 1));
	Assert::assertSame('ldaps://dc1.example.com:3269', Ldap::BuildServerUri(' ldaps://dc1.example.com:3269 ', 389, 636, 0));
});
