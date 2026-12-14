<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The Data Collector duplicate checks in pollers.php run unchanged against a
 * recording database layer and fixed DNS answers.  Every name and address the
 * hostname check looks up is a bound value, whatever is_ipaddress() accepts,
 * and the database host check matches the host as text, not as a pattern.
 */

namespace CactiCollectorDuplicateCheckBindingTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$pollers = dirname(__DIR__, 4) . '/pollers.php';
cacti_fixture_source_function($pollers, 'poller_check_duplicate_poller_id', __NAMESPACE__);
cacti_fixture_source_function($pollers, 'poller_host_duplicate', __NAMESPACE__);
cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/database.php', 'db_like_escape', __NAMESPACE__);

const MARK = 'DUPLICATE_CHECK_MARK';

function is_ipaddress($value) {
	return $GLOBALS['dup_is_ip'];
}

function gethostbyaddr($value) {
	return $GLOBALS['dup_reverse'];
}

function gethostbyname($value) {
	return $GLOBALS['dup_forward'][$value] ?? $value;
}

function dns_get_record($value) {
	return $GLOBALS['dup_records'];
}

function cacti_sizeof($value) {
	return is_array($value) || $value instanceof \Countable ? count($value) : 0;
}

function db_qstr($value) {
	return "'" . addslashes($value) . "'";
}

function db_fetch_cell_prepared($sql, $params = array()) {
	$GLOBALS['dup_queries'][] = array($sql, $params);

	return $GLOBALS['dup_answer'];
}

function duplicate_check(string $value, string $column = 'hostname', bool $is_ip = false) : array {
	$GLOBALS['dup_is_ip']   = $is_ip;
	$GLOBALS['dup_queries'] = array();

	$found = poller_check_duplicate_poller_id(7, $value, $column);

	expect($GLOBALS['dup_queries'])->toHaveCount(1);

	return array($found, $GLOBALS['dup_queries'][0][0], $GLOBALS['dup_queries'][0][1]);
}

beforeEach(function () {
	$GLOBALS['dup_reverse'] = false;
	$GLOBALS['dup_forward'] = array();
	$GLOBALS['dup_records'] = false;
	$GLOBALS['dup_answer']  = false;
});

test('a value the address check accepts reaches the query only as a bound value', function () {
	$value = "192.0.2.77%z'" . MARK;

	foreach (array('hostname', 'dbhost') as $column) {
		[, $sql, $params] = duplicate_check($value, $column, true);

		expect($sql)->not->toContain(MARK)
			->and($sql)->toContain("$column IN (?)")
			->and($params)->toBe(array(7, $value));
	}
});

test('names and addresses found in DNS are bound values', function () {
	$GLOBALS['dup_forward'] = array('remote.example.test' => '192.0.2.20');
	$GLOBALS['dup_records'] = array(
		array('host' => 'remote.example.test', 'ip' => '192.0.2.21'),
		array('host' => "alias'" . MARK . '.example.test', 'target' => 'remote.example.test'),
	);

	[, $sql, $params] = duplicate_check('remote.example.test');

	expect($sql)->not->toContain(MARK)
		->and($sql)->not->toContain('example')
		->and($sql)->not->toContain('192.0.2')
		->and($params)->toContain('192.0.2.20', '192.0.2.21', 'remote', 'remote.example.test', "alias'" . MARK . '.example.test')
		->and(substr_count($sql, '?'))->toBe(count($params));
});

test('a short hostname is compared with the other collectors', function () {
	[$found, $sql, $params] = duplicate_check('collector-f');

	expect($found)->toBeFalse()
		->and($sql)->toContain('hostname = ?')
		->and($params)->toBe(array(7, 'collector-f', 'collector-f'));

	$GLOBALS['dup_answer'] = 3;
	expect(duplicate_check('collector-d')[0])->toBeTrue();
});

test('a failed reverse lookup does not match collectors with an empty host', function () {
	[, , $params] = duplicate_check('fe80::9%eth1', 'dbhost', true);

	expect($params)->toBe(array(7, 'fe80::9%eth1'));
});

test('the database host is matched as text, not as a pattern', function () {
	$GLOBALS['dup_queries'] = array();
	poller_host_duplicate(7, 'db_1%.example\\test');

	expect($GLOBALS['dup_queries'][0][1])->toBe(array('db\\_1\\%.example\\\\test%', 7));
});
