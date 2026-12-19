<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * After Boost, dsstats_launch_children('bmaster') starts one bchild process
 * per configured thread, and each bchild collects its own slice.  The parent
 * ran dsstats_get_and_store_ds_avgpeak_values() for thread 0 as well, which
 * with one thread read every file a second time.
 */

test('dsstats_boost_bottom leaves the collection to the children it launched', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/dsstats.php');

	expect(preg_match('/^function dsstats_boost_bottom\(.*?^}\R/ms', $source, $matches))->toBe(1)
		->and($matches[0])->toContain("dsstats_launch_children('bmaster');")
		->and($matches[0])->not->toContain('dsstats_get_and_store_ds_avgpeak_values(');
});


require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('DSStats and RRDcheck log their child launches and kills under their own category', function () {
	/* they were logged as BOOST, so a Log Viewer filtered on BOOST showed them and one on DSSTATS or RRDCHECK did not */
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/CollectorLogCategoryProbe.php');

	expect($result)->toBe([
		'dsstats' => [
			['DSSTATS', 'NOTE: Launching DSStats Process Number N for Type bmaster'],
			['DSSTATS', 'WARNING: Killing DSStats Bchild PID N due to signal or overrun.'],
			['DSSTATS', 'kill'],
		],
		'rrdcheck' => [
			['RRDCHECK', 'NOTE: Launching rrdcheck Process Number N for Type bmaster'],
			['RRDCHECK', 'WARNING: Killing rrdcheck Bchild PID N due to signal or overrun.'],
			['RRDCHECK', 'kill'],
		],
	]);
});