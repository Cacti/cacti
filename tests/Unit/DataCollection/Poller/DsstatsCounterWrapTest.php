<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Regressions in dsstats_poller_output(): a COUNTER that wraps from last to
 * current has advanced by 2^n - last + current, but the hourly rate added
 * 2^n - 1; and the bulk insert length added the whole buffer after every
 * row, so each poll flushed far more statements than the packet size needs.
 */

namespace DsstatsCounterWrapTest;

use function DsstatsPollerOutputFixture\dsstats_poller_output;

require_once dirname(__DIR__, 3) . '/fixtures/Core/DsstatsPollerOutput.php';

/* The names of one Data Source with their type and step. */
function sources($local_data_id, $lasts = array()) {
	$sources = array();

	foreach (array('ctr32' => array(2, 100), 'ctr64' => array(2, 1), 'gauge' => array(1, 300)) as $name => $properties) {
		$sources[] = array(
			'local_data_id'       => $local_data_id,
			'data_source_name'    => $name,
			'data_source_type_id' => $properties[0],
			'rrd_step'            => $properties[1],
			'rrd_maximum'         => 'U',
			'last_value'          => $lasts[$name] ?? null,
		);
	}

	return $sources;
}

test('a wrapped COUNTER adds 2^32 or 2^64 to the delta', function ($rrd_name, $last, $current, $rate) {
	$GLOBALS['dsstats_output_sources'] = sources(7, array($rrd_name => $last));
	$GLOBALS['dsstats_output_writes']  = array();

	$updates = array(array('local_data_id' => 7, 'times' => array(2000 => array($rrd_name => $current))));

	dsstats_poller_output($updates);

	expect($GLOBALS['dsstats_output_writes'][0])->toContain("'$rrd_name', '" . date('Y-m-d H:i:s', 2000) . "', $rate)");
})->with(array(
	// 2^32 - 4294967000 = 296, plus 704 after the wrap, over 100 seconds
	array('ctr32', '4294967000', '704', '10'),
	// 2^64 - 6144 is exact as a double, and the small delta must stay exact
	array('ctr64', '18446744073709545472', '1000', '7144'),
));

test('one poll of 5000 samples is written in full batches', function () {
	$GLOBALS['dsstats_output_sources'] = array();
	$GLOBALS['dsstats_output_writes']  = array();

	$updates = array();

	for ($local_data_id = 1; $local_data_id <= 5000; $local_data_id++) {
		$updates[] = array('local_data_id' => $local_data_id, 'times' => array(2000 => array('gauge' => '42')));

		array_push($GLOBALS['dsstats_output_sources'], ...sources($local_data_id));
	}

	dsstats_poller_output($updates);

	$cache = array_values(array_filter($GLOBALS['dsstats_output_writes'], function ($sql) {
		return strpos($sql, 'data_source_stats_hourly_cache') !== false;
	}));

	$last = array_values(array_filter($GLOBALS['dsstats_output_writes'], function ($sql) {
		return strpos($sql, 'data_source_stats_hourly_last') !== false;
	}));

	// about 45 bytes a row, so all 5000 rows fit in one 264000 byte statement each
	expect(substr_count(implode('', $cache), "'gauge'"))->toBe(5000)
		->and(substr_count(implode('', $last), "'gauge'"))->toBe(5000)
		->and(count($cache))->toBe(1)
		->and(count($last))->toBe(1);
});
