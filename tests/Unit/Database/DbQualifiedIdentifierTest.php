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

/*
 * db_is_safe_identifier() and db_format_qualified_identifier() came from
 * 1.2.x (issue#9106) so plugins can call them on both branches.  These cases
 * match the 1.2.x tests.
 */

require_once dirname(__DIR__, 2) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/database.php';

test('identifiers of letters, digits and underscores are safe', function () {
	expect(db_is_safe_identifier('syslog_logs'))->toBeTrue()
		->and(db_is_safe_identifier('Table_2'))->toBeTrue();
});

test('identifiers that could leave the backticks are not safe', function () {
	foreach (['', 'a b', 'a`b', 'a.b', 'a;b', "a'b", 'a-b', 'a)'] as $identifier) {
		expect(db_is_safe_identifier($identifier))->toBeFalse();
	}

	expect(db_is_safe_identifier(5))->toBeFalse()
		->and(db_is_safe_identifier(null))->toBeFalse()
		->and(db_is_safe_identifier(['a']))->toBeFalse();
});

test('qualified table identifiers are validated and quoted per component', function () {
	expect(db_format_qualified_identifier('syslog_logs'))->toBe('`syslog_logs`')
		->and(db_format_qualified_identifier('syslog_prod.syslog_logs'))->toBe('`syslog_prod`.`syslog_logs`')
		->and(db_format_qualified_identifier('`syslog_prod`.`syslog_logs`'))->toBe('`syslog_prod`.`syslog_logs`');
});

test('unsafe qualified table identifiers are rejected', function () {
	foreach ([
		'',
		'syslog_prod.',
		'.syslog_logs',
		'syslog_prod..syslog_logs',
		'a.b.c',
		'`syslog_prod`.syslog_logs`',
		'syslog_prod.syslog_logs; DROP TABLE users',
	] as $identifier) {
		expect(db_format_qualified_identifier($identifier))->toBeFalse();
	}

	expect(db_format_qualified_identifier(null))->toBeFalse();
});
