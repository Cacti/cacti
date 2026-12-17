<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once __DIR__ . '/../../../lib/functions.php';
require_once __DIR__ . '/../../../lib/utility.php';
require_once __DIR__ . '/../../../lib/plugins.php';

if (!function_exists('core_fix_ticket_link')) {
	function core_fix_ticket_link(array $matches, mixed $link = false) : string {
		return '#' . $matches[2];
	}
}

// split_emaildetail

test('split_emaildetail validates and lowercases the bracketed address like the bare form', function (): void {
	expect(split_emaildetail('John Doe <John.Doe@Example.COM>'))
		->toBe(['name' => 'John Doe', 'email' => 'john.doe@example.com']);
	expect(split_emaildetail('plain.Case@X.com'))
		->toBe(['name' => '', 'email' => 'plain.case@x.com']);
});

test('split_emaildetail trims the name and removes quotes', function (): void {
	expect(split_emaildetail('Jane <j@x.com>  '))->toBe(['name' => 'Jane', 'email' => 'j@x.com']);
	expect(split_emaildetail('"Doe, Jane" <j@x.com>'))->toBe(['name' => 'Doe, Jane', 'email' => 'j@x.com']);
	expect(split_emaildetail('<J@X.com>'))->toBe(['name' => '', 'email' => 'j@x.com']);
});

test('split_emaildetail drops line breaks and rejects an invalid bracketed address', function (): void {
	foreach (["Evil <a@x.com>\r\nBcc: v@evil.test", "Evil <a@x.com\r\nBcc: v@evil.test>", "Evil\r\nBcc: v@evil.test <a@x.com>"] as $input) {
		$parsed = split_emaildetail($input);

		expect($parsed['name'])->not->toMatch('/[\r\n]/');
		expect($parsed['email'])->not->toMatch('/[\r\n]/');
		expect($parsed['email'] === '' || $parsed['email'] === 'a@x.com')->toBeTrue();
	}

	expect(split_emaildetail('Name <bad address@x.com>'))->toBe(['name' => 'Name', 'email' => '']);
});

// parse_email_details

test('parse_email_details keeps a quoted comma inside the display name', function (): void {
	$parsed = parse_email_details('"Doe, Jane" <j@x.com>, b@y.com');

	expect(array_keys($parsed))->toBe(['j@x.com', 'b@y.com']);
	expect($parsed['j@x.com']['name'])->toBe('Doe, Jane');
	expect($parsed['b@y.com']['name'])->toBe('');
});

test('parse_email_details still splits plain comma separated lists', function (): void {
	expect(array_keys(parse_email_details('a@x.com,b@y.com, Bob <c@z.com>')))
		->toBe(['a@x.com', 'b@y.com', 'c@z.com']);
});

// add_email_details

test('add_email_details turns an address the mail library rejects into an error string', function (): void {
	$valid = true;
	$label = add_email_details(
		[['name' => '', 'email' => "a@x.com\r\nBcc: v@evil.test"]],
		$valid,
		static function (string $address, string $name) : bool {
			return (new Symfony\Component\Mime\Address($address, $name)) !== null;
		}
	);

	expect($valid)->toBeFalse();
	expect($label)->toStartWith('Bad email format');
});

// version_to_bits / cacti_version_compare

test('a large major version compares greater than a small one', function (): void {
	expect(cacti_version_compare('1.3.0', '99.0.0', '>='))->toBeFalse();
	expect(cacti_version_compare('99.0.0', '1.3.0', '>'))->toBeTrue();
	expect(cacti_version_compare('100.0.0', '99.0.0', '>'))->toBeTrue();
	expect(plugin_valid_version_range('99.0.0', '1.3.0'))->toBeFalse();
	expect(plugin_valid_version_range('>=1.2.0', '99.0.0'))->toBeTrue();
	expect(version_to_bits('99.0.0'))->toBeGreaterThan(version_to_bits('1.3.0'));
});

test('ordinary versions keep their comparison and packed values', function (): void {
	expect(cacti_version_compare('1.2.31', '1.3.0', '<'))->toBeTrue();
	expect(cacti_version_compare('1.3.0', '1.3.0', '=='))->toBeTrue();
	expect(cacti_version_compare('1.10.0', '1.9.0', '>'))->toBeTrue();
	expect(cacti_version_compare('7.9.9', '8.0.0', '<'))->toBeTrue();
	expect(plugin_valid_version_range('>=1.2.0 <2.0.0', '1.3.0'))->toBeTrue();
	expect(version_to_bits('1.3.0'))->toBe(171179731218171551);
	expect(version_to_bits('1.2.31'))->toBe(166535394102445727);
	expect(version_to_bits('7.9.9'))->toBe(1091180692596950687);
	expect(version_to_bits('Unknown'))->toBe(0);
	expect(version_to_bits('1.3.0', true))->toBe(dechex(version_to_bits('1.3.0')));
});

// text_substitute

test('text_substitute uses the custom handler when standard matches are excluded', function (): void {
	$custom = ['name' => 'Ticket', 'regex' => '(Ticket\[)(\d+)(\])', 'func' => 'core_fix_ticket_link'];

	expect(text_substitute('See Ticket[7] now', false, false, null, [$custom]))->toBe('See #7 now');
});

test('text_substitute applies each custom handler to its own match', function (): void {
	$ticket = ['name' => 'Ticket', 'regex' => '(Ticket\[)(\d+)(\])', 'func' => 'core_fix_ticket_link'];
	$case   = ['name' => 'Case', 'regex' => '(Case\[)(\d+)(\])', 'func' => 'core_fix_ticket_link'];

	expect(text_substitute('Ticket[7] and Case[9]', false, false, null, [$ticket, $case]))->toBe('#7 and #9');
});

test('text_substitute accepts custom handlers given with keys', function (): void {
	$ticket = ['name' => 'Ticket', 'regex' => '(Ticket\[)(\d+)(\])', 'func' => 'core_fix_ticket_link'];
	$case   = ['name' => 'Case', 'regex' => '(Case\[)(\d+)(\])', 'func' => 'core_fix_ticket_link'];

	expect(text_substitute('Ticket[7] and Case[9]', false, false, null, ['ticket' => $ticket, 'case' => $case]))->toBe('#7 and #9');
});

// memory_bytes

test('memory_bytes returns zero for an empty value without a warning', function (): void {
	$warnings = [];

	set_error_handler(static function (int $no, string $message) use (&$warnings) : bool {
		$warnings[] = $message;

		return true;
	});

	try {
		expect(memory_bytes(''))->toBe(0);
		expect(memory_bytes('  '))->toBe(0);
	} finally {
		restore_error_handler();
	}

	expect($warnings)->toBe([]);
});

test('memory_bytes still converts suffixed values', function (): void {
	expect(memory_bytes('128M'))->toBe(134217728.0);
	expect(memory_bytes('2k'))->toBe(2048.0);
});
