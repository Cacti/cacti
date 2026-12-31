<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

$called_by_script_server = true;
require_once dirname(__DIR__, 4) . '/scripts/ss_cisco_cpu.php';

test('Cisco CPU automatic eligibility requires a unique positive physical identity', function () {
	$reader = static fn (string $oid): array => ['7' => '100', '8' => '100', '9' => '0', '10' => '200'];
	ob_start();
	ss_cisco_cpu(1, 'query', 'eligible', '', $reader);
	expect(ob_get_clean())->toBe("7!0\n8!0\n9!0\n10!1\n");
});

test('Cisco CPU sampling preserves idle zero and rejects unavailable or invalid percentages', function () {
	foreach (['0' => '0', '100' => '100', '101' => 'U', '-1' => 'U', 'U' => 'U'] as $value => $expected) {
		$reader = static fn (): array => ['7' => (string) $value];
		expect(ss_cisco_cpu(1, 'get', 'oneMinute', '7', $reader))->toBe($expected);
	}
	expect(ss_cisco_cpu(1, 'get', 'oneMinute', '7', static fn (): array => []))->toBe('U');
});
