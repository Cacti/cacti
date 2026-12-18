<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

/*
 * discoverDevices() stores the result of gethostbyaddr() as the hostname
 * without a false check. That is safe because the address is validated
 * first: gethostbyaddr() returns false only for a malformed address and
 * returns the address itself when a valid one does not resolve.
 */
test('the worker validates the address before its reverse lookup', function (): void {
	$source = file_get_contents(dirname(__DIR__, 4) . '/poller_automation.php');
	$validate = strpos($source, "if (!filter_var(\$device['ip_address'], FILTER_VALIDATE_IP)) {");
	$lookup = strpos($source, "\$dnsname = @gethostbyaddr(\$device['ip_address']);");

	expect($validate)->toBeInt()
		->and($lookup)->toBeInt()
		->and($validate)->toBeLessThan($lookup);
});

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
