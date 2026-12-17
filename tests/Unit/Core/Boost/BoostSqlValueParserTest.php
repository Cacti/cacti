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

declare(strict_types = 1);

/*
 * Boost re-reads the VALUES tuples of a staged INSERT. The tokenizer must
 * return each string, number or function call exactly as the server would
 * have stored it, move the offset past the token, and reject anything cut off.
 */

namespace BoostSqlValueFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

beforeAll(function () : void {
	foreach (['boost_parse_sql_value', 'boost_clip_log_fragment'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/boost.php', $function, __NAMESPACE__);
	}
});

/** Parse one token from the start of $sql and report the value and the offset reached. */
function token(string $sql, int $offset = 0) : array {
	$value = boost_parse_sql_value($sql, $offset);

	return [$value, $offset];
}

describe('boost_parse_sql_value', function () : void {
	it('reads a quoted string and moves past the closing quote', function (string $sql, ?string $value, int $offset) : void {
		expect(token($sql))->toBe([$value, $offset]);
	})->with([
		'plain'             => ["'abc', 1", 'abc', 5],
		'empty'             => ["''", '', 2],
		'doubled quote'     => ["'it''s'", "it's", 7],
		'escaped quote'     => ["'it\\'s'", "it's", 7],
		'escaped backslash' => ["'a\\\\b'", 'a\\b', 6],
		'comma inside'      => ["'a,b'", 'a,b', 5],
		'parenthesis'       => ["'a)'", 'a)', 4],
		'leading space'     => ["  \t'x'", 'x', 6],
	]);

	it('reads a bare number', function (string $sql, string $value, int $offset) : void {
		expect(token($sql))->toBe([$value, $offset]);
	})->with([
		'integer'  => ['42, x', '42', 2],
		'negative' => ['-7)', '-7', 2],
		'decimal'  => ['3.25,', '3.25', 4],
		'zero'     => ['0', '0', 1],
	]);

	it('reads a function call without arguments and drops its whitespace', function (string $sql, string $value, int $offset) : void {
		expect(token($sql))->toBe([$value, $offset]);
	})->with([
		'timestamp'    => ['CURRENT_TIMESTAMP(), 1', 'CURRENT_TIMESTAMP()', 19],
		'inner space'  => ['NOW( )', 'NOW()', 6],
		'before paren' => ['NOW ()', 'NOW()', 6],
	]);

	it('rejects a token it cannot read', function (string $sql) : void {
		expect(token($sql)[0])->toBeNull();
	})->with([
		'empty'               => [''],
		'only space'          => ["  \n"],
		'unterminated string' => ["'abc"],
		'dangling escape'     => ["'abc\\"],
		'unquoted word'       => ['abc'],
		'function arguments'  => ['NOW(1)'],
		'bare sign'           => ['-'],
		'closing parenthesis' => [')'],
	]);

	it('starts at the offset it is given', function () : void {
		expect(token("(5, 'a b', 1)", 4))->toBe(['a b', 9]);
	});

	it('keeps multibyte text and NUL bytes in a string', function () : void {
		expect(token("'h\xC3\xA9llo\0x'"))->toBe(["h\xC3\xA9llo\0x", 10]);
	});
});

describe('boost_clip_log_fragment', function () : void {
	it('returns a short value as it is', function () : void {
		expect(boost_clip_log_fragment('traffic_in'))->toBe('traffic_in');
	});

	it('keeps a value of exactly the limit', function () : void {
		expect(boost_clip_log_fragment(str_repeat('a', 64)))->toBe(str_repeat('a', 64));
	});

	it('clips a longer value to the limit with an ellipsis', function () : void {
		$clipped = boost_clip_log_fragment(str_repeat('a', 65));

		expect($clipped)->toHaveLength(64)->toEndWith('...')
			->and($clipped)->toBe(str_repeat('a', 61) . '...');
	});

	it('honours a custom limit', function () : void {
		expect(boost_clip_log_fragment('abcdefghij', 8))->toBe('abcde...');
	});

	it('turns line breaks and NUL bytes into spaces so a value cannot forge a log line', function () : void {
		expect(boost_clip_log_fragment("a\r\nb\0c"))->toBe('a  b c');
	});
});
