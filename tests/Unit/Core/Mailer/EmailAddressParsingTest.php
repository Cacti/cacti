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
*/declare(strict_types = 1);

/*
 * The mail functions turn whatever an administrator typed into a recipient
 * list: "Name <address>", a bare address, a list, or a pair. The production
 * functions run here with a recording double for the log.
 */

namespace Cacti\Tests\EmailAddressParsing;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function cacti_log(string $string, bool $output = false, string $environ = 'CMDPHP', int $level = 0) : void {
	$GLOBALS['eap_log'][] = [$string, $environ];
}

function cacti_debug_backtrace(string $entry = '', bool $html = false, bool $record = true, int $limit = 0, int $skip = 0) : void {
	$GLOBALS['eap_backtrace'][] = $entry;
}

foreach (['split_emaildetail', 'parse_email_details', 'create_emailtext', 'record_mailer_error'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', $function, __NAMESPACE__);
}

beforeEach(function () : void {
	$GLOBALS['eap_log']       = [];
	$GLOBALS['eap_backtrace'] = [];
});

afterEach(function () : void {
	unset($GLOBALS['eap_log'], $GLOBALS['eap_backtrace']);
});

describe('split_emaildetail', function () : void {
	test('a plain address has no name and is lower-cased', function (string $input, string $email) : void {
		expect(split_emaildetail($input))->toBe(['name' => '', 'email' => $email]);
	})->with([
		'lower case'          => ['jane@example.com', 'jane@example.com'],
		'upper case'          => ['JANE@EXAMPLE.COM', 'jane@example.com'],
		'surrounding blanks'  => ["  jane@example.com \t", 'jane@example.com'],
		'plus tag'            => ['jane+cacti@example.com', 'jane+cacti@example.com'],
		'sub domain'          => ['ops@mail.eu.example.com', 'ops@mail.eu.example.com'],
		'internationalised'   => ['jüne@exämple.de', 'jüne@exämple.de'],
		'domain without dot'  => ['jane@localhost', 'jane@localhost'],
	]);

	test('a name without a domain is kept for sendmail, which adds the local host', function () : void {
		expect(split_emaildetail('root'))->toBe(['name' => '', 'email' => 'root'])
			->and(split_emaildetail('  root '))->toBe(['name' => '', 'email' => 'root']);
	});

	test('text that is not an address gives an empty address', function (string $input) : void {
		expect(split_emaildetail($input))->toBe(['name' => '', 'email' => '']);
	})->with([
		'two at signs'    => ['jane@@example.com'],
		'embedded blank'  => ['ja ne@example.com'],
		'no local part'   => ['@example.com'],
		'no domain'       => ['jane@'],
		'comma list'      => ['a@example.com, b@example.com'],
		'line break'      => ["jane@example.com\nBcc: other@example.com"],
		'empty'           => [''],
	]);

	test('an address and a name in angle brackets are split', function (string $input, string $name, string $email) : void {
		$result = split_emaildetail($input);

		expect(trim($result['name']))->toBe($name)
			->and(trim($result['email']))->toBe($email);
	})->with([
		'plain name'       => ['Jane Doe <jane@example.com>', 'Jane Doe', 'jane@example.com'],
		'double quotes'    => ['"Jane Doe" <jane@example.com>', 'Jane Doe', 'jane@example.com'],
		'single quotes'    => ["'Jane' <jane@example.com>", 'Jane', 'jane@example.com'],
		'no name'          => ['<jane@example.com>', '', 'jane@example.com'],
	]);

	test('an array is read as address then name, with the address lower-cased', function () : void {
		expect(split_emaildetail(['Jane@Example.com', 'Jane']))->toBe(['name' => 'Jane', 'email' => 'jane@example.com']);
	});
});

describe('create_emailtext', function () : void {
	test('an address and a name are written in the mail header form', function (array $detail, string $text) : void {
		expect(create_emailtext($detail))->toBe($text);
	})->with([
		'name and address' => [['name' => 'Jane', 'email' => 'jane@example.com'], 'Jane <jane@example.com>'],
		'address only'     => [['name' => '', 'email' => 'jane@example.com'], 'jane@example.com'],
		'no name key'      => [['email' => 'jane@example.com'], 'jane@example.com'],
		'name only'        => [['name' => 'Jane', 'email' => ''], ''],
		'nothing'          => [[], ''],
	]);
});

describe('parse_email_details', function () : void {
	test('a list in one string gives one entry per address, keyed by address', function () : void {
		expect(parse_email_details('a@example.com,b@example.com'))->toBe([
			'a@example.com' => ['name' => '', 'email' => 'a@example.com'],
			'b@example.com' => ['name' => '', 'email' => 'b@example.com'],
		]);
	});

	test('the same address in other letter case is listed once', function () : void {
		expect(array_keys(parse_email_details('A@Example.com, a@example.com')))->toBe(['a@example.com']);
	});

	test('nothing usable gives an empty list', function (mixed $input) : void {
		expect(parse_email_details($input))->toBe([]);
	})->with([
		'empty string' => [''],
		'null'         => [null],
		'empty array'  => [[]],
	]);

	test('a limit keeps the first addresses only', function (int $limit, array $expected) : void {
		$result = parse_email_details('a@example.com,b@example.com,c@example.com', $limit);

		expect(array_column($result, 'email'))->toBe($expected);
	})->with([
		'two'                 => [2, ['a@example.com', 'b@example.com']],
		'more than there are' => [10, ['a@example.com', 'b@example.com', 'c@example.com']],
		'no limit'            => [0, ['a@example.com', 'b@example.com', 'c@example.com']],
	]);

	test('a limit of one returns the entry itself, not a list', function () : void {
		expect(parse_email_details('a@example.com,b@example.com', 1))->toBe(['name' => '', 'email' => 'a@example.com'])
			->and(parse_email_details('', 1))->toBe([]);
	});

	test('pairs given as name and email keys or as positions are both read', function () : void {
		$result = parse_email_details([
			['name' => 'Ann', 'email' => 'Ann@Example.com'],
			['bob@example.com', 'Bob'],
		]);

		expect($result)->toBe([
			'ann@example.com' => ['name' => 'Ann', 'email' => 'ann@example.com'],
			'bob@example.com' => ['name' => 'Bob', 'email' => 'bob@example.com'],
		]);
	});
});

describe('record_mailer_error', function () : void {
	test('the mailer text is logged and returned when there is no other error', function () : void {
		expect(record_mailer_error('', 'Connection refused'))->toBe('Connection refused')
			->and($GLOBALS['eap_log'])->toBe([['ERROR: Connection refused', 'CMDPHP MAILER']])
			->and($GLOBALS['eap_backtrace'])->toBe(['MAILER ERROR']);
	});

	test('an error from the caller takes precedence over the mailer text', function () : void {
		expect(record_mailer_error('Bad email format: x', 'Connection refused'))->toBe('Bad email format: x')
			->and($GLOBALS['eap_log'][0][0])->toBe('ERROR: Bad email format: x');
	});
});
