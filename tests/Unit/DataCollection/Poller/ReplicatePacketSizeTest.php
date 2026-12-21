<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Replication writes several rows with one statement. No statement may be
 * larger than max_allowed_packet of the data collector.
 */

namespace ReplicatePacketSizeFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

defined('POLLER_VERBOSITY_MEDIUM') || define('POLLER_VERBOSITY_MEDIUM', 3);

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_log($message, $output = false, $environ = '', $level = 0) {
}

function db_fetch_row($sql, $log = true, $conn = false) {
	return ['Value' => 20000];
}

function db_fetch_cell($sql, $column = '', $log = true, $conn = false) {
	return 1;
}

function db_column_exists($table, $column, $log = true, $conn = false) {
	return true;
}

function db_qstr($value) {
	return "'" . $value . "'";
}

function db_affected_rows($conn = false) {
	return 0;
}

function db_execute($sql, $log = true, $conn = false) {
	$GLOBALS['packet_statements'][] = $sql;

	return true;
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('packet_statements');
});

test('each statement fits into the packet and every row is written once', function ($rows) {
	if (!function_exists(__NAMESPACE__ . '\\replicate_table_to_poller')) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', 'replicate_table_to_poller', __NAMESPACE__);

		foreach (['db_is_safe_identifier', 'db_schema_identifiers_valid'] as $function) {
			\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/database.php', $function, __NAMESPACE__);
		}
	}

	$GLOBALS['packet_statements'] = [];

	$data = [];

	foreach ($rows as $index => $length) {
		$data[] = ['name' => "row$index.", 'value' => str_repeat('x', $length)];
	}

	replicate_table_to_poller('remote', $data, 'settings');

	expect(max(array_map('strlen', $GLOBALS['packet_statements'])))->toBeLessThanOrEqual(20000);

	preg_match_all("/\('(row\d+)\.'/", implode('', $GLOBALS['packet_statements']), $written);

	expect($written[1])->toBe(array_map(function ($index) {
		return "row$index";
	}, array_keys($rows)));
})->with([
	'large rows'     => [[9000, 9000, 9000, 100]],
	'one large row'  => [[18000, 5000, 18000]],
	'many tiny rows' => [array_fill(0, 5000, 1)],
]);

afterEach(function () : void {
	$this->restoreGlobals();
});
