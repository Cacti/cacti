<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}
require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 3) . '/lib/functions.php';

// Replay well-formed and malformed reverse DNS replies through the PTR parser
// and fail on any PHP warning, which is what the poller used to log.
set_error_handler(static function (int $level, string $message) : bool {
	throw new ErrorException($message, 0, $level);
});

$query = "12\1\0\0\1\0\0\0\0\0\0\00210\0011\003168\003192\7in-addr\4arpa\0\0\x0C\0\1";
$reply = static function (string $rdata, ?int $rdlength = null, string $type = "\0\x0C") use ($query) : string {
	return $query . "\xC0\x0C" . $type . "\0\1\0\0\x0E\x10" . pack('n', $rdlength ?? strlen($rdata)) . $rdata;
};

$cases = [
	'ptr'          => [$reply("\4host\7example\3com\0"), 'HOST.EXAMPLE.COM'],
	'refused'      => ["12\x81\x05\0\0\0\0\0\0\0\0", ''],
	'not-ptr'      => [$reply("\4host\0", null, "\0\1"), ''],
	'truncated'    => [substr($reply("\4host\7example\3com\0"), 0, -6), ''],
	'pointer'      => [$reply("\4host\xC0\x0C"), 'HOST.10.1.168.192.IN-ADDR.ARPA'],
	'pointer-loop' => [$reply("\4host\xC0" . chr(strlen($query) + 12)), ''],
	'rdlength'     => [$reply("\4host\0", 5), ''],
	'rdlength-big' => [$reply("\4host\0", 40), ''],
];

foreach ($cases as $name => [$response, $expected]) {
	if (get_dns_parse_ptr_response($response, strlen($query)) !== $expected) {
		throw new RuntimeException("PTR parse mismatch for $name");
	}
}

// Drive get_dns_from_ip() itself against a loopback responder.
$responder = proc_open([PHP_BINARY, dirname(__DIR__) . '/DnsResponder.php', 'ptr', 'refused'], [1 => ['pipe', 'w']], $pipes);
$server    = trim((string) fgets($pipes[1]));

try {
	foreach (['HOST.EXAMPLE.COM', '192.168.1.10'] as $expected) {
		if (get_dns_from_ip('192.168.1.10', $server, 2000) !== $expected) {
			throw new RuntimeException("Lookup mismatch, expected $expected");
		}
		$cases[] = $expected;
	}
} finally {
	fclose($pipes[1]);
	proc_close($responder);
}

print json_encode(['passed' => count($cases)], JSON_THROW_ON_ERROR) . "\n";
