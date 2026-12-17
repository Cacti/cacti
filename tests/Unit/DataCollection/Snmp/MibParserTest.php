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
 * lib/mib_parser.php turns the text of an SNMP MIB file into the OID tree that
 * the SNMP agent cache stores. The tests feed it small MIB text and check the
 * tokens, the parsed records and the OID, kind and syntax of each object.
 */

require_once dirname(__DIR__, 4) . '/lib/mib_cache.php';
require_once dirname(__DIR__, 4) . '/lib/mib_parser.php';

/**
 * A parser without its constructor, which lifts the time and memory limits of
 * the whole process.
 */
function mib_parser_instance() : MibParser {
	return (new ReflectionClass(MibParser::class))->newInstanceWithoutConstructor();
}

/** MIB text with a table, a column and a scalar below enterprises. */
function mib_parser_sample() : string {
	return <<<'MIB'
		ACME-MIB DEFINITIONS ::= BEGIN
		-- a comment that must not become a token
		acme OBJECT-IDENTITY
			STATUS current
			DESCRIPTION "the root"
			::= { enterprises 99 }
		acmeTable OBJECT-TYPE
			SYNTAX SEQUENCE OF AcmeEntry
			MAX-ACCESS not-accessible
			STATUS current
			DESCRIPTION "the table"
			::= { acme 1 }
		acmeEntry OBJECT-TYPE
			SYNTAX AcmeEntry
			MAX-ACCESS not-accessible
			STATUS current
			DESCRIPTION "one row"
			INDEX { acmeIndex }
			::= { acmeTable 1 }
		acmeName OBJECT-TYPE
			SYNTAX OCTET STRING (SIZE (0..64))
			MAX-ACCESS read-only
			STATUS current
			DESCRIPTION "  a name
				second line  "
			::= { acmeEntry 2 }
		acmeCount OBJECT-TYPE
			SYNTAX Counter32
			MAX-ACCESS read-only
			STATUS current
			DESCRIPTION "a scalar"
			::= { acme 5 }
		acmeTrap NOTIFICATION-TYPE
			OBJECTS { acmeName, acmeCount }
			STATUS current
			DESCRIPTION "a trap"
			::= { acme 9 }
		acmeGroup OBJECT-GROUP
			OBJECTS { acmeName, acmeCount }
			STATUS current
			DESCRIPTION "a group"
			::= { acme 10 }
		END
		MIB;
}

describe('get_tokens', function () : void {
	it('splits on whitespace and keeps punctuation as tokens', function (string $text, array $expected) : void {
		expect(mib_parser_instance()->get_tokens($text))->toBe($expected);
	})->with([
		'words'             => ['a  b' . "\t" . 'c' . "\n" . 'd', ['a', 'b', 'c', 'd']],
		'assignment'        => ['x ::= y', ['x', '::=', 'y']],
		'braces and commas' => ['{ a, b }', ['{', 'a', ',', 'b', '}']],
		'range'             => ['(0..64)', ['(', '0', '..', '64', ')']],
		'alternatives'      => ['a|b', ['a', '|', 'b']],
		'single dot'        => ['1.3.6', ['1.3.6']],
		'single hyphen'     => ['MAX-ACCESS x', ['MAX-ACCESS', 'x']],
		'single colon'      => ['a:b c', ['a:b', 'c']],
	]);

	it('drops a comment up to the end of the line', function () : void {
		expect(mib_parser_instance()->get_tokens("a -- ignored words\nb"))->toBe(['a', 'b']);
	});

	it('keeps a quoted string as one token with trimmed lines', function () : void {
		$tokens = mib_parser_instance()->get_tokens("d \"  first \n   second  \" e");

		expect($tokens)->toBe(['d', "first\r\nsecond\r\n", 'e']);
	});

	it('does not treat comment markers or punctuation inside quotes specially', function () : void {
		$tokens = mib_parser_instance()->get_tokens('"a -- b { c }" z');

		expect($tokens)->toBe(["a -- b { c }\r\n", 'z']);
	});
});

describe('parse_bracket_token', function () : void {
	it('returns what lies between the brackets and leaves the index on the closing one', function () : void {
		$tokens = ['x', '{', 'a', ',', 'b', '}', 'y'];
		$index  = 1;

		$inner = mib_parser_instance()->parse_bracket_token($tokens, $index, '{', '}');

		expect($inner)->toBe(['a', ',', 'b'])
			->and($index)->toBe(5);
	});
});

describe('parse_SYNTAX_token', function () : void {
	it('reads each kind of syntax clause', function (array $tokens, mixed $expected) : void {
		$index = 0;

		expect(mib_parser_instance()->parse_SYNTAX_token($tokens, $index))->toBe($expected);
	})->with([
		'plain type'       => [['SYNTAX', 'Counter32', 'STATUS'], 'Counter32'],
		'sized octets'     => [['SYNTAX', 'OCTET', 'STRING', '(', 'SIZE', '(', '4', ')', ')', 'X'], ['OCTET STRING' => ['SIZE', '(', '4', ')']]],
		'bare octets'      => [['SYNTAX', 'OCTET', 'STRING', 'STATUS'], 'OCTET STRING'],
		'object id'        => [['SYNTAX', 'OBJECT', 'IDENTIFIER', 'STATUS'], 'OBJECT IDENTIFIER'],
		'table of rows'    => [['SYNTAX', 'SEQUENCE', 'OF', 'AcmeEntry', 'MAX-ACCESS'], ['SEQUENCE OF' => 'AcmeEntry']],
		'named numbers'    => [['SYNTAX', 'INTEGER', '{', 'up(1)', ',', 'down(2)', '}', 'X'], ['INTEGER' => ['up(1)', ',', 'down(2)']]],
		'range of integer' => [['SYNTAX', 'Integer32', '(', '0', '..', '9', ')', 'X'], ['Integer32' => ['0', '..', '9']]],
	]);
});

describe('parse_mib and generate', function () : void {
	beforeEach(function () : void {
		$this->parser = mib_parser_instance();
		$this->parser->parse_mib(mib_parser_sample(), 'ignored', true);
		$this->parser->generate();
	});

	it('records the module name from the DEFINITIONS line', function () : void {
		expect($this->parser->mib)->toBe('ACME-MIB')
			->and($this->parser->oids['acmeTable']['mib'])->toBe('ACME-MIB');
	});

	it('resolves every object to an absolute OID below enterprises', function () : void {
		$oids = array_map(static fn (array $entry) : string => $entry['oid'], $this->parser->oids);

		expect($oids)->toBe([
			'acme'      => '.1.3.6.1.4.1.99',
			'acmeTable' => '.1.3.6.1.4.1.99.1',
			'acmeEntry' => '.1.3.6.1.4.1.99.1.1',
			'acmeName'  => '.1.3.6.1.4.1.99.1.1.2',
			'acmeCount' => '.1.3.6.1.4.1.99.5.0',
			'acmeTrap'  => '.1.3.6.1.4.1.99.9',
			'acmeGroup' => '.1.3.6.1.4.1.99.10',
		]);
	});

	it('classifies each object', function () : void {
		$kinds = array_map(static fn (array $entry) : string => $entry['kind'], $this->parser->oids);

		expect($kinds)->toBe([
			'acme'      => 'Node',
			'acmeTable' => 'Table',
			'acmeEntry' => 'Row',
			'acmeName'  => 'Column',
			'acmeCount' => 'Scalar',
			'acmeTrap'  => 'Notification',
			'acmeGroup' => 'Group',
		]);
	});

	it('keeps access, syntax and the description of each object', function () : void {
		$oids = $this->parser->oids;

		expect($oids['acmeName']['max-access'])->toBe('read-only')
			->and($oids['acmeName']['syntax'])->toBe('OCTET STRING')
			->and($oids['acmeName']['description'])->toBe("a name\r\nsecond line\r\n")
			->and($oids['acmeTable']['syntax'])->toBe('SEQUENCE OF')
			->and($oids['acmeTable']['max-access'])->toBe('not-accessible')
			->and($oids['acmeCount']['syntax'])->toBe('Counter32');
	});

	it('lists the members of a notification and a group without the commas', function () : void {
		expect(array_values($this->parser->oids['acmeTrap']['objects']))->toBe(['acmeName', 'acmeCount'])
			->and(array_values($this->parser->oids['acmeGroup']['objects']))->toBe(['acmeName', 'acmeCount']);
	});

	it('does not leave the enterprises root among the results', function () : void {
		expect($this->parser->oids)->not->toHaveKey('enterprises');
	});
});

it('stores a textual convention without an OID', function () : void {
	$parser = mib_parser_instance();
	$parser->parse_mib(<<<'MIB'
		T-MIB DEFINITIONS ::= BEGIN
		AcmeState ::= TEXTUAL-CONVENTION
			STATUS current
			DESCRIPTION "a state"
			SYNTAX INTEGER { up(1), down(2) }
		END
		MIB, 'ignored', true);
	$parser->generate();

	expect($parser->oids['AcmeState']['kind'])->toBe('Textual-Convention')
		->and($parser->oids['AcmeState']['oid'])->toBe('')
		->and($parser->oids['AcmeState']['syntax'])->toBe('INTEGER');
});

it('add_mib reads a MIB file and parses it', function () : void {
	$file = tempnam(sys_get_temp_dir(), 'mibparser');
	file_put_contents($file, mib_parser_sample());

	try {
		$parser = mib_parser_instance();
		$parser->add_mib($file, 'ignored');
		$parser->generate();

		expect($parser->oids['acmeCount']['oid'])->toBe('.1.3.6.1.4.1.99.5.0');
	} finally {
		unlink($file);
	}
});
