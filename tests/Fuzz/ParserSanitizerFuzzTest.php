<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

require_once dirname(__DIR__, 2) . '/lib/xml.php';

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Generate a deterministic corpus of adversarial and mutated strings.
 *
 * @return array<int, string>
 */
function cacti_fuzz_corpus(int $seed = 20261219, int $iterations = 250) : array {
	$rng = new Randomizer(new Mt19937($seed));

	$seeds = [
		'',
		' ',
		"\0",
		"\r\n\t",
		'normal_name-123.rrd',
		'192.168.1.1',
		'fe80::1%eth0',
		'00:11:22:33:44:55',
		"test' OR '1'='1",
		'$(id); `whoami` | cat /etc/passwd',
		'<script>alert(1)</script>',
		"foo\nbar\r\nbaz",
		'https://example.com/path?a=1&b=2',
		'&nbsp;&lt;&gt;',
		str_repeat('A', 512),
		'../../../../etc/passwd',
		'C:\\Windows\\System32\\cmd.exe',
		"\xC3\xA9\xE2\x98\x83\xF0\x9F\x9A\x80",
	];

	$alphabet = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789 \t\r\n\0'\"`\\/|;&$<>()[]{}#*?!=+-_.:,%~@^";
	$maxIndex = strlen($alphabet) - 1;
	$corpus   = $seeds;

	for ($i = 0; $i < $iterations; $i++) {
		$base = $seeds[$rng->getInt(0, count($seeds) - 1)];
		$mode = $rng->getInt(0, 3);

		if ($mode === 0) {
			$len = $rng->getInt(0, 96);
			$out = '';

			for ($j = 0; $j < $len; $j++) {
				$out .= $alphabet[$rng->getInt(0, $maxIndex)];
			}

			$corpus[] = $out;
		} elseif ($mode === 1) {
			$len      = strlen($base);
			$pos      = $len > 0 ? $rng->getInt(0, $len - 1) : 0;
			$ch       = $alphabet[$rng->getInt(0, $maxIndex)];
			$corpus[] = substr($base, 0, $pos) . $ch . substr($base, $pos);
		} elseif ($mode === 2 && strlen($base) > 1) {
			$pos      = $rng->getInt(0, strlen($base) - 1);
			$corpus[] = substr($base, 0, $pos) . substr($base, $pos + 1);
		} else {
			$corpus[] = $rng->getBytes($rng->getInt(1, 64));
		}
	}

	return $corpus;
}

test('fuzz sanitize_search_string strips disallowed characters without failing', function () : void {
	$forbidden = ['(', ')', '^', '$', '<', '>', '`', '\'', '"', '|', ',', '?', '+', '[', ']', '{', '}', '#', ';', '!', '=', '*', "\n", "\r"];

	foreach (cacti_fuzz_corpus(20261219, 300) as $input) {
		$result = sanitize_search_string($input);
		expect($result)->toBeString();

		foreach ($forbidden as $char) {
			expect(str_contains($result, $char))->toBeFalse();
		}
	}
});

test('fuzz clean_up_name and clean_up_file_name emit safe identifiers', function () : void {
	foreach (cacti_fuzz_corpus(20261220, 300) as $input) {
		$name = clean_up_name($input);
		expect($name)->toBeString();
		expect(preg_match('/^[a-zA-Z0-9_]*$/', $name))->toBe(1);
		expect(str_contains($name, '__'))->toBeFalse();

		$file = clean_up_file_name($input);
		expect($file)->toBeString();
		expect(preg_match('/^[a-zA-Z0-9_-]*$/', $file))->toBe(1);
		expect(str_contains($file, '__'))->toBeFalse();
	}
});

test('fuzz cacti_escapeshellarg strips line breaks and quotes arguments safely', function () : void {
	foreach (cacti_fuzz_corpus(20261221, 300) as $input) {
		$sanitized = str_replace("\0", '', $input);
		$quoted    = cacti_escapeshellarg($sanitized, true);
		expect($quoted)->toBeString();
		expect(str_contains($quoted, "\n"))->toBeFalse();
		expect(str_contains($quoted, "\r"))->toBeFalse();

		if (CACTI_SERVER_OS === 'unix') {
			expect(str_starts_with($quoted, "'"))->toBeTrue();
			expect(str_ends_with($quoted, "'"))->toBeTrue();
		}

		$unquoted = cacti_escapeshellarg($sanitized, false);
		expect($unquoted)->toBeString();
		expect(str_contains($unquoted, "\n"))->toBeFalse();
		expect(str_contains($unquoted, "\r"))->toBeFalse();
	}

	if (CACTI_SERVER_OS === 'unix') {
		expect(static fn () : string => cacti_escapeshellarg("bad\0arg", true))->toThrow(ValueError::class);
	}
});

test('fuzz is_ipaddress handles arbitrary strings and validates generated IPv4 and IPv6 addresses', function () : void {
	$rng = new Randomizer(new Mt19937(20261222));

	foreach (cacti_fuzz_corpus(20261222, 250) as $input) {
		expect(is_ipaddress($input))->toBeBool();
	}

	for ($i = 0; $i < 100; $i++) {
		$ipv4 = sprintf(
			'%d.%d.%d.%d',
			$rng->getInt(0, 255),
			$rng->getInt(0, 255),
			$rng->getInt(0, 255),
			$rng->getInt(0, 255)
		);
		expect(is_ipaddress($ipv4))->toBeTrue();

		$ipv6 = inet_ntop($rng->getBytes(16));
		expect($ipv6)->toBeString();
		expect(is_ipaddress((string) $ipv6))->toBeTrue();
	}

	expect(is_ipaddress('fe80::1%eth0'))->toBeTrue();
	expect(is_ipaddress('fe80::1%eth0;id'))->toBeFalse();
	expect(is_ipaddress('192.168.1.1%eth0'))->toBeFalse();
});

test('fuzz is_mac_address handles arbitrary strings and validates generated MACs', function () : void {
	$rng = new Randomizer(new Mt19937(20261223));

	foreach (cacti_fuzz_corpus(20261223, 250) as $input) {
		$res = is_mac_address($input);
		expect($res === false || is_string($res) || $res === true)->toBeTrue();
	}

	for ($i = 0; $i < 100; $i++) {
		$sep = $rng->getInt(0, 1) === 0 ? ':' : '-';
		$mac = implode($sep, array_map(
			static fn () : string => sprintf('%02x', $rng->getInt(0, 255)),
			range(1, 6)
		));
		expect(is_mac_address($mac))->not->toBeFalse();
	}
});

test('fuzz cacti_escapeshellarg_cmd strips line breaks and handles env/quote flags', function () : void {
	foreach (cacti_fuzz_corpus(20261224, 200) as $input) {
		$sanitized = str_replace("\0", '', $input);
		$quoted    = cacti_escapeshellarg_cmd($sanitized, true, true);
		expect($quoted)->toBeString();
		expect(str_contains($quoted, "\n"))->toBeFalse();
		expect(str_contains($quoted, "\r"))->toBeFalse();

		$unquoted = cacti_escapeshellarg_cmd($sanitized, false, false);
		expect($unquoted)->toBeString();
		expect(str_contains($unquoted, "\n"))->toBeFalse();
		expect(str_contains($unquoted, "\r"))->toBeFalse();
	}
});

test('fuzz xml2array and rrdxport2array handle malformed and mutated XML without crashing', function () : void {
	$xmlSeeds = [
		'',
		'<root/>',
		'<cacti><hash_001>value</hash_001></cacti>',
		'<xport><meta><start>1</start></meta><data><row><t>1</t><v>NaN</v></row></data></xport>',
		"<?xml version=\"1.0\" encoding=\"ISO-8859-1\"?>\n<xport><meta/></xport>",
		'<unclosed><nested>',
		'<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><root>&xxe;</root>',
	];

	$rng      = new Randomizer(new Mt19937(20261225));
	$corpus   = array_merge($xmlSeeds, cacti_fuzz_corpus(20261225, 200));
	$elements = ['<cacti>', '</cacti>', '<item id="1">', '</item>', '<v>1.5</v>', '&amp;', '<![CDATA[x]]>', "\n"];

	for ($i = 0; $i < 100; $i++) {
		$doc   = '';
		$parts = $rng->getInt(1, 8);

		for ($j = 0; $j < $parts; $j++) {
			$doc .= $elements[$rng->getInt(0, count($elements) - 1)];
		}

		$corpus[] = $doc;
	}

	foreach ($corpus as $xml) {
		expect(xml2array($xml))->toBeArray();
		expect(rrdxport2array($xml))->toBeArray();
	}

	$parsed = xml2array('<cacti><item><name>test</name></item></cacti>');
	expect($parsed)->toBeArray()->toHaveKey('item');
});
