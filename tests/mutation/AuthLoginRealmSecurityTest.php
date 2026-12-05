<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

test('auth_login.php binds effective realm strictly to resolved auth_method', function (): void {
	$src = file_get_contents(dirname(__DIR__, 2) . '/auth_login.php');
	Assert::assertIsString($src);

	Assert::assertStringContainsString("if (\$auth_method == 1) {\n\t\t\$realm = 0;", $src);
	Assert::assertStringContainsString("} elseif (\$auth_method == 3) {\n\t\t\$realm = 3;", $src);
	Assert::assertStringContainsString('auth_login_is_valid_domain_realm($frv_realm)', $src);
});
