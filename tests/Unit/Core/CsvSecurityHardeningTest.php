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

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);
cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_csv_safe', 'CsvSecurityHardening1231Test');
cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_csv_write_row', 'CsvSecurityHardening1231Test');

test('Scenario: cacti_csv_safe() neutralizes leading tab and CR triggers without corrupting plain signed numbers', function () {
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe('=CMD()'))->toBe("'=CMD()");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe(" =1"))->toBe("' =1");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\n=1"))->toBe("'\n=1");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\tfoo"))->toBe("'\tfoo");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\rfoo"))->toBe("'\rfoo");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe('-1.234'))->toBe('-1.234');
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe('+5'))->toBe('+5');
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe('plain'))->toBe('plain');
});

test('Scenario: cacti_csv_safe() still sees a formula behind leading NUL or vertical-tab characters', function () {
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\0=1+1"))->toBe("'\0=1+1");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\x0B=1+1"))->toBe("'\x0B=1+1");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\0\x0B @SUM(1)"))->toBe("'\0\x0B @SUM(1)");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\t"))->toBe("'\t");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\0-1.5"))->toBe("\0-1.5");
});

test('Scenario: cacti_csv_safe() still sees a formula behind a leading form feed, no-break space or byte-order mark', function () {
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\f=1+1"))->toBe("'\f=1+1");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\u{00A0}=1+1"))->toBe("'\u{00A0}=1+1");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\u{FEFF}=1+1"))->toBe("'\u{FEFF}=1+1");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\u{FEFF}\u{00A0}\f @SUM(1)"))->toBe("'\u{FEFF}\u{00A0}\f @SUM(1)");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\u{00A0}-1.5"))->toBe("\u{00A0}-1.5");
	// Whole characters are skipped, not single bytes: U+00BB is C2 BB, two bytes
	// that also occur in the no-break space and the byte-order mark.
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\u{00BB}=1"))->toBe("\u{00BB}=1");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\u{00A0}plain"))->toBe("\u{00A0}plain");
});

/**
 * Write the given rows with cacti_csv_write_row() and return the raw bytes.
 */
function csv_security_hardening_rows(array $rows) : string {
	$stream = fopen('php://temp', 'r+');

	foreach ($rows as $row) {
		\CsvSecurityHardening1231Test\cacti_csv_write_row($stream, $row);
	}

	rewind($stream);
	$csv = stream_get_contents($stream);
	fclose($stream);

	return $csv;
}

test('Scenario: graph export rows are RFC 4180 quoted, formula protected, and keep the "" separator row', function () {
	$csv = csv_security_hardening_rows(array(
		array('Title', '=HYPERLINK("http://example.invalid")'),
		array('Nth Percentile', '-12.5', '@SUM(1)'),
		array(''),
		array('Date', 'in, octets', 'say "hi"', 'line1 line2'),
		array('2026-01-01 00:00:00', '-1.5', '1.2e+03', null),
	));

	expect($csv)->toBe(
		'Title,"\'=HYPERLINK(""http://example.invalid"")"' . "\n" .
		'"Nth Percentile",-12.5,\'@SUM(1)' . "\n" .
		'""' . "\n" .
		'Date,"in, octets","say ""hi""","line1 line2"' . "\n" .
		'"2026-01-01 00:00:00",-1.5,1.2e+03,' . "\n"
	);

	$stream = fopen('php://temp', 'r+');
	fwrite($stream, $csv);
	rewind($stream);
	$rows = array();

	while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
		$rows[] = $row;
	}

	fclose($stream);

	expect($rows)->toBe(array(
		array('Title', '\'=HYPERLINK("http://example.invalid")'),
		array('Nth Percentile', '-12.5', '\'@SUM(1)'),
		array(''),
		array('Date', 'in, octets', 'say "hi"', 'line1 line2'),
		array('2026-01-01 00:00:00', '-1.5', '1.2e+03', ''),
	));
});

test('Scenario: discovery export rows keep commas, quotes and newlines inside one cell and prefix formulas', function () {
	$csv = csv_security_hardening_rows(array(
		array('core,sw01', '192.0.2.1', "Cisco \"IOS\"\nRelease 15", '+cmd', '0 days 5 hours'),
	));

	expect($csv)->toBe('"core,sw01",192.0.2.1,"Cisco ""IOS""' . "\n" . 'Release 15",\'+cmd,"0 days 5 hours"' . "\n");
	expect(str_getcsv(rtrim($csv, "\n"), ',', '"', ''))->toBe(array('core,sw01', '192.0.2.1', "Cisco \"IOS\"\nRelease 15", "'+cmd", '0 days 5 hours'));
});

test('Scenario: lib/auth.php, color.php, and install/functions.php pass explicit empty escape to str_getcsv() and skip blank lines', function () use ($root) {
	$authSrc    = (string) file_get_contents($root . '/lib/auth.php');
	$colorSrc   = (string) file_get_contents($root . '/color.php');
	$installSrc = (string) file_get_contents($root . '/install/functions.php');

	expect($authSrc)->not->toMatch('/str_getcsv\(\s*\$r\s*\)/');
	expect($authSrc)->toContain("str_getcsv(\$r, ',', '\"', '')");
	expect($colorSrc)->not->toContain("str_getcsv(\$color_line, ',', '\"', '\\\\')");
	expect($colorSrc)->toContain("str_getcsv(\$color_line, ',', '\"', '')");
	expect($installSrc)->toContain("str_getcsv(\$line, ',', '\"', '')");
});
