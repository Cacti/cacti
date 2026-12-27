<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace DnsPtrResponseParseTest;

require_once dirname(__DIR__, 3) . '/lib/functions.php';

// The query get_dns_from_ip() sends for 192.168.1.10.
const QUERY = "12\1\0\0\1\0\0\0\0\0\0\00210\0011\003168\003192\7in-addr\4arpa\0\0\x0C\0\1";

/**
 * Builds a reply that echoes the query and carries one PTR answer, declaring
 * $rdlength bytes of RDATA (the actual RDATA size unless overridden).
 */
function ptr_reply(string $rdata, ?int $rdlength = null) : string {
	return QUERY . "\xC0\x0C\0\x0C\0\1\0\0\x0E\x10" . pack('n', $rdlength ?? strlen($rdata)) . $rdata;
}

beforeEach(function (): void {
	set_error_handler(function (int $level, string $message) : bool {
		throw new \ErrorException($message, 0, $level);
	});
});

afterEach(function (): void {
	restore_error_handler();
});

test('a PTR answer yields the upper cased hostname', function (): void {
	$reply = ptr_reply("\4host\7example\3com\0");

	expect(get_dns_parse_ptr_response($reply, strlen(QUERY)))->toBe('HOST.EXAMPLE.COM');
});

test('an error reply shorter than the query is rejected without a warning', function (): void {
	// A REFUSED header with no question or answer section.
	$reply = "12\x81\x05\0\0\0\0\0\0\0\0";

	expect(get_dns_parse_ptr_response($reply, strlen(QUERY)))->toBe('');
});

test('a reply truncated inside the hostname is rejected without a warning', function (): void {
	$reply = substr(ptr_reply("\4host\7example\3com\0"), 0, -6);

	expect(get_dns_parse_ptr_response($reply, strlen(QUERY)))->toBe('');
});

test('a compression pointer in the hostname leads to the rest of the name', function (): void {
	// "in-addr.arpa" starts at byte 25 of the query.
	expect(strpos(QUERY, "\7in-addr"))->toBe(25)
		->and(get_dns_parse_ptr_response(ptr_reply("\4host\xC0\x19"), strlen(QUERY)))->toBe('HOST.IN-ADDR.ARPA');
});

test('a compression pointer that does not lead back is rejected', function (string $rdata): void {
	expect(get_dns_parse_ptr_response(ptr_reply($rdata), strlen(QUERY)))->toBe('');
})->with([
	'to itself'     => ["\xC0" . chr(strlen(QUERY) + 12)],
	'to its start'  => ["\4host\xC0" . chr(strlen(QUERY) + 12)],
	'past the end'  => ["\4host\xFF\xFF"],
	'cut in half'   => ["\4host\xC0"],
]);

test('a hostname terminator beyond the declared RDLENGTH is rejected', function (): void {
	// RDLENGTH covers only "\4host"; the zero byte belongs to whatever follows.
	$reply = ptr_reply("\4host\0", 5);

	expect(get_dns_parse_ptr_response($reply, strlen(QUERY)))->toBe('');
});

test('RDATA declared longer than the reply is rejected', function (): void {
	$reply = ptr_reply("\4host\0", 40);

	expect(get_dns_parse_ptr_response($reply, strlen(QUERY)))->toBe('');
});

test('get_dns_from_ip resolves a PTR answer and falls back to the IP on a short REFUSED reply', function (): void {
	$responder = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/fixtures/DnsResponder.php', 'ptr', 'refused'], [1 => ['pipe', 'w']], $pipes);
	$server    = trim((string) fgets($pipes[1]));

	try {
		// The error handler throws even for @-suppressed warnings, as the 1.2.x handler logged them on PHP 8.
		expect(get_dns_from_ip('192.168.1.10', $server, 2000))->toBe('HOST.EXAMPLE.COM')
			->and(get_dns_from_ip('192.168.1.10', $server, 2000))->toBe('192.168.1.10');
	} finally {
		fclose($pipes[1]);
		proc_close($responder);
	}
});
