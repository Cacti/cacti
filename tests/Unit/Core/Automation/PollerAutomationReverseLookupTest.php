<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/*
 * discoverDevices() stores the result of gethostbyaddr() as the hostname
 * without a false check. That is safe because the address is validated
 * first: gethostbyaddr() returns false only for a malformed address and
 * returns the address itself when a valid one does not resolve.
 */
test('the worker validates the address before its reverse lookup', function (string $address, array $lookups, array $done, array $snmp): void {
	// no DNS server is configured, so the worker uses the system reverse lookup
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/discovery_worker_address_probe.php', [$address, 'nodns-probe']);
	expect($result['lookups'])->toBe($lookups)
		->and($result['done'])->toBe($done)
		->and($result['snmp'])->toBe($snmp);
})->with([
	'malformed address is finished without a lookup' => ['192.0.2.300', [], ['192.0.2.300'], []],
	'valid address is looked up and probed' => ['192.0.2.10', ['192.0.2.10'], [], ['192.0.2.10']],
]);

test('a valid address that does not resolve comes back unchanged', function (string $address): void {
	expect(@gethostbyaddr($address))->toBe($address);
})->with(['192.0.2.1', '2001:db8::1']);

test('only a malformed address makes the reverse lookup return false', function (): void {
	$warnings = [];
	set_error_handler(static function (int $errno, string $message) use (&$warnings): bool {
		$warnings[] = $message;
		return true;
	});
	try {
		$result = gethostbyaddr('192.0.2.300');
	} finally {
		restore_error_handler();
	}

	expect($result)->toBeFalse()
		->and($warnings)->toHaveCount(1);
});
