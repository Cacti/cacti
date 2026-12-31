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
 * Edge cases in small data helpers: RRA matching on padded XML values, byte
 * size scaling, error type names, unknown-data column counting, empty id
 * lists, installer log levels and MIB parsing of truncated input.
 */

namespace DataHelperFixesTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';
require_once CACTI_PATH_LIBRARY . '/boost.php';
require_once CACTI_PATH_LIBRARY . '/mib_cache.php';
require_once CACTI_PATH_LIBRARY . '/mib_parser.php';

if (!defined('RRD_NL')) {
	define('RRD_NL', " \\\n");
}

function read_config_option(string $name, bool $force = false) : mixed {
	return $GLOBALS['data_helper_config'][$name] ?? '';
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP', int $level = 0) : void {
	$GLOBALS['data_helper_log'][] = $message;
}

function get_color(int $id) : string {
	return 'AABBCC';
}

function gnrv(string $name) : string {
	return $GLOBALS['data_helper_config'][$name] ?? '';
}

function db_fetch_assoc(string $sql) : array {
	$GLOBALS['data_helper_sql'][] = $sql;

	return [['poller_id' => 2]];
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$GLOBALS['data_helper_sql'][] = [$sql, $params];

	return [['poller_id' => 2]];
}

foreach (['rrd_delete_rra', 'rrd_copy_rra', 'add_unknown_data', 'add_business_hours'] as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/rrd.php', $function, __NAMESPACE__);
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/rrdcheck.php', 'rrdcheck_error_handler', __NAMESPACE__);

foreach (['get_remote_poller_ids_from_graphs', 'get_remote_poller_ids_from_data_sources', 'get_remote_poller_ids_from_devices'] as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/poller.php', $function, __NAMESPACE__);
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/install/functions.php', 'log_install_level_sanitize', __NAMESPACE__);

beforeEach(function () {
	$GLOBALS['data_helper_config'] = [];
	$GLOBALS['data_helper_log']    = [];
	$GLOBALS['data_helper_sql']    = [];
	$GLOBALS['cacti_locale']       = 'en_US';
	$GLOBALS['cacti_country']      = 'US';
});

function rra_document(string $cf, string $pdp, string $xff) : \DOMDocument {
	$dom = new \DOMDocument();
	$dom->loadXML("<rrd><rra><cf>$cf</cf><pdp_per_row>$pdp</pdp_per_row><params><xff>$xff</xff></params><database><row><v> 1 </v></row></database></rra></rrd>");

	return $dom;
}

$rraValues = [
	'padded' => [' AVERAGE ', ' 1 ', ' 5.0000000000e-01 '],
	'plain'  => ['AVERAGE', '1', '0.5'],
];

$rraParm = ['cf' => 'AVERAGE', 'pdp_per_row' => 1, 'xff' => 0.5, 'rows' => 1];

test('rrd_delete_rra matches an RRA whose dumped values are padded', function (string $cf, string $pdp, string $xff) use ($rraParm) {
	$dom = rra_document($cf, $pdp, $xff);

	ob_start();
	rrd_delete_rra($dom, $rraParm);
	ob_end_clean();

	expect($dom->getElementsByTagName('rra')->length)->toBe(0);
})->with($rraValues);

test('rrd_delete_rra keeps an RRA whose padded values do not match', function (string $cf, string $pdp, string $xff) use ($rraParm) {
	$dom = rra_document($cf, $pdp, $xff);

	ob_start();
	rrd_delete_rra($dom, $rraParm);
	ob_end_clean();

	expect($dom->getElementsByTagName('rra')->length)->toBe(1);
})->with([
	'other function'      => [' MAX ', ' 1 ', ' 5.0000000000e-01 '],
	'other steps per row' => [' AVERAGE ', ' 2 ', ' 5.0000000000e-01 '],
	'other xff'           => [' AVERAGE ', ' 1 ', ' 1.0000000000e-01 '],
]);

test('rrd_copy_rra matches an RRA whose dumped values are padded', function (string $cf, string $pdp, string $xff) use ($rraParm) {
	$dom = rra_document($cf, $pdp, $xff);

	ob_start();
	rrd_copy_rra($dom, 'MAX', $rraParm);
	ob_end_clean();

	expect($dom->getElementsByTagName('rra')->length)->toBe(2);
})->with($rraValues);

test('boost_file_size_display scales at exact unit boundaries', function (float|int $bytes, string $label) {
	expect(\boost_file_size_display($bytes))->toBe($label);
})->with([
	'below a kilobyte'  => [1023, '1,023 Bytes'],
	'exact kilobyte'    => [1024, '1 KBytes'],
	'above a kilobyte'  => [1536, '1.5 KBytes'],
	'exact megabyte'    => [1024 ** 2, '1 MBytes'],
	'exact gigabyte'    => [1024 ** 3, '1 GBytes'],
	'two gigabytes'     => [2 * 1024 ** 3, '2 GBytes'],
	'exact terabyte'    => [1024 ** 4, '1 TBytes'],
	'two terabytes'     => [2 * 1024 ** 4, '2 TBytes'],
]);

test('rrdcheck_error_handler names the error type, and logs a number it does not list as Unknown', function (int $code, string $type) {
	$GLOBALS['data_helper_config']['log_verbosity'] = POLLER_VERBOSITY_DEBUG;

	set_error_handler(static function (int $number, string $message) : bool {
		$GLOBALS['data_helper_log'][] = 'PHP ' . $message;

		return true;
	});

	try {
		$handled = rrdcheck_error_handler($code, 'something happened', '/f.php', 3);
	} finally {
		restore_error_handler();
	}

	expect($handled)->toBeTrue()
		->and($GLOBALS['data_helper_log'])->toHaveCount(1)
		->and($GLOBALS['data_helper_log'][0])->toStartWith('PROGERR: ERRNO:\'' . $code . '\' TYPE:\'' . $type . '\' MESSAGE:\'something happened\'');
})->with([
	'recoverable'     => [E_RECOVERABLE_ERROR, 'Catchable Fatal Error'],
	'deprecated'      => [E_DEPRECATED, 'Deprecated'],
	'user deprecated' => [E_USER_DEPRECATED, 'User Deprecated'],
	'not listed'      => [12345, 'Unknown'],
]);

test('add_unknown_data counts the extra column only when the CDEF is added', function () {
	$GLOBALS['data_helper_config']['graph_unknown_data'] = 'on';

	$meta  = [];
	$empty = add_unknown_data(['graph_defs' => '', 'defs' => []], $meta);

	expect($meta)->toBe([])
		->and($empty['graph_defs'])->toBe('');

	$meta  = [];
	$added = add_unknown_data(['graph_defs' => '', 'defs' => ['a']], $meta);

	expect($meta)->toBe(['ignoreItems' => 1])
		->and($added['graph_defs'])->toContain('CDEF:unknowndata');

	$added = add_unknown_data(['graph_defs' => '', 'defs' => ['a', 'b']], $meta);

	expect($meta['ignoreItems'])->toBe(2);
});

test('the Windows rrdtool_trim_output removes only the trailing OK status', function () {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/RrdtoolTrimOutputWindowsProbe.php', [], true);

	foreach ($verdict as [$data, $status, $output]) {
		expect($output)->toBe($data, 'status ' . json_encode($status) . ' after ' . $data);
	}
});

test('remote poller lookups return an empty list for empty input without querying', function (string $function) {
	expect($function([]))->toBe([])
		->and($function(''))->toBe([])
		->and($GLOBALS['data_helper_sql'])->toBe([])
		->and($GLOBALS['data_helper_log'])->toBe([]);
})->with([
	'graphs'       => [__NAMESPACE__ . '\\get_remote_poller_ids_from_graphs'],
	'data sources' => [__NAMESPACE__ . '\\get_remote_poller_ids_from_data_sources'],
	'devices'      => [__NAMESPACE__ . '\\get_remote_poller_ids_from_devices'],
]);

test('remote poller lookups accept an array or an imploded string', function (string $function) {
	expect($function([1, 2]))->toBe([2 => 2])
		->and($function('1, 2'))->toBe([2 => 2])
		->and($GLOBALS['data_helper_sql'])->toHaveCount(2)
		->and($GLOBALS['data_helper_sql'][0][0])->toContain('(?, ?)')
		->and($GLOBALS['data_helper_sql'][0][1])->toBe([1, 2])
		->and($GLOBALS['data_helper_sql'][1][1])->toBe([1, 2]);
})->with([
	'graphs'       => [__NAMESPACE__ . '\\get_remote_poller_ids_from_graphs'],
	'data sources' => [__NAMESPACE__ . '\\get_remote_poller_ids_from_data_sources'],
	'devices'      => [__NAMESPACE__ . '\\get_remote_poller_ids_from_devices'],
]);

test('log_install_level_sanitize treats an empty level like an unset one', function (mixed $level, int $expected) {
	ob_start();
	$result = log_install_level_sanitize($level, POLLER_VERBOSITY_HIGH);
	$output = ob_get_clean();

	expect($result)->toBe($expected)
		->and($output)->toBe('');
})->with([
	'empty string' => ['', POLLER_VERBOSITY_HIGH],
	'null'         => [null, POLLER_VERBOSITY_HIGH],
	'zero string'  => ['0', POLLER_VERBOSITY_HIGH],
	'valid'        => [3, 3],
]);

test('MibParser get_tokens stops cleanly at a trailing delimiter', function (string $text, array $tokens) {
	$parser = new \MibParser();

	// Reading past the end is only a warning, so turn warnings into failures.
	set_error_handler(static function (int $number, string $message) : never {
		throw new ErrorException($message, 0, $number);
	});

	try {
		expect($parser->get_tokens($text))->toBe($tokens);
	} finally {
		restore_error_handler();
	}
})->with([
	'colon'  => ['a:', ['a:']],
	'dot'    => ['a.', ['a.']],
	'hyphen' => ['a-', ['a-']],
	'assign' => ['x ::=', ['x', '::=']],
]);

test('MibParser generate accepts an OBJECT IDENTIFIER without a description', function () {
	$parser = new \MibParser();

	$parser->parse_mib("TEST-MIB DEFINITIONS ::= BEGIN\nfoo OBJECT IDENTIFIER ::= { enterprises 99 }\nEND\n", 'TEST-MIB', true);
	$parser->generate();

	expect($parser->oids['foo']['oid'])->toBe('.1.3.6.1.4.1.99')
		->and($parser->oids['foo']['description'])->toBe('');
});

test('add_business_hours counts one column per business-hours area it adds', function (string $hide, int $days, int $areas) {
	$previous = date_default_timezone_get();

	date_default_timezone_set('UTC');

	$GLOBALS['data_helper_config'] = [
		'business_hours_enable'        => 'on',
		'business_hours_start'         => '08:00',
		'business_hours_end'           => '17:00',
		'business_hours_max_days'      => 30,
		'business_hours_hide_weekends' => $hide,
		'business_hours'               => 'true',
	];

	// 2026-01-05 is a Monday; 2026-01-10 and 2026-01-11 are the weekend
	$start = gmmktime(0, 0, 0, 1, 5, 2026);
	$meta  = [];

	try {
		$result = add_business_hours(['start' => $start, 'end' => $start + ($days - 1) * 86400 + 3600, 'graph_defs' => ''], $meta);
	} finally {
		date_default_timezone_set($previous);
	}

	expect(substr_count($result['graph_defs'], 'AREA:dslimit'))->toBe($areas)
		->and($meta['ignoreItems'] ?? 0)->toBe($areas);
})->with([
	'week, weekends shown'     => ['', 7, 7],
	'week, weekends hidden'    => ['on', 7, 5],
	'weekday, weekends hidden' => ['on', 1, 1],
]);

test('MibParser get_tokens reads an unterminated quote without running past the end', function () {
	$parser = new \MibParser();

	expect($parser->get_tokens('a "open'))->toBe(['a', 'open']);
});
