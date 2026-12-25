<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * GHSA-2fhv-c794-v433: data_sources.php's single-item ds_enable()/ds_disable()
 * and the bulk drp_action enable/disable loops in form_actions() passed a
 * user-controlled local_data_id straight into api_data_source_enable()/
 * api_data_source_disable() with no object-level authorization check, letting
 * a Sites/Devices/Data (realm 3) user toggle the state of a data source
 * belonging to a device outside their assigned Device Permissions. The fix
 * adds a data_source_authorized() helper (allow when the data source's
 * data_local.host_id is 0/host-independent, otherwise require
 * permission for the device) and calls it before every enable/disable path.
 */

$source = file_get_contents(__DIR__ . '/../../../../data_sources.php');

test('GHSA-2fhv: data_source_authorized() exists and defers to get_manageable_data_sources() for the device check', function () use ($source) {
	$start = strpos($source, 'function data_source_authorized(');
	expect($start)->not->toBeFalse();

	$end  = strpos($source, "\n}\n", $start);
	$body = substr($source, $start, $end - $start);

	/* ManagementAccessTest runs that function for each kind of data source */
	expect($body)->toContain('get_manageable_data_sources([$local_data_id])');
});

test('GHSA-2fhv: ds_disable() checks authorization before calling api_data_source_disable()', function () use ($source) {
	$start = strpos($source, 'function ds_disable(');
	$end   = strpos($source, "\n}\n", $start);
	$body  = substr($source, $start, $end - $start);

	$checkPos  = strpos($body, 'data_source_authorized((int) grv(\'id\'))');
	$callPos   = strpos($body, 'api_data_source_disable(');

	expect($checkPos)->not->toBeFalse();
	expect($callPos)->not->toBeFalse();
	expect($checkPos)->toBeLessThan($callPos);
});

test('GHSA-2fhv: ds_enable() checks authorization before calling api_data_source_enable()', function () use ($source) {
	$start = strpos($source, 'function ds_enable(');
	$end   = strpos($source, "\n}\n", $start);
	$body  = substr($source, $start, $end - $start);

	$checkPos = strpos($body, 'data_source_authorized((int) grv(\'id\'))');
	$callPos  = strpos($body, 'api_data_source_enable(');

	expect($checkPos)->not->toBeFalse();
	expect($callPos)->not->toBeFalse();
	expect($checkPos)->toBeLessThan($callPos);
});

/*
 * The bulk Change Data Source Profile action updated data_template_data,
 * data_template_rrd and poller_item without this check. ManagementAccessTest runs
 * the check for the bulk actions.
 */
test('the bulk actions change only data sources that get_manageable_data_sources() returns', function () use ($source) {
	$start = strpos($source, 'function form_actions(');
	$body  = substr($source, $start, strpos($source, "\n}\n", $start) - $start);

	$filterPos = strpos($body, '$allowed_items = get_manageable_data_sources($selected_items);');
	$assignPos = strpos($body, '$selected_items = $allowed_items;');

	expect($filterPos)->not->toBeFalse();
	expect($assignPos)->toBeGreaterThan($filterPos);

	foreach (['api_data_source_disable($local_data_id)', 'api_data_source_enable($local_data_id)', 'UPDATE data_template_data'] as $change) {
		expect(strpos($body, $change))->toBeGreaterThan($assignPos);
	}
});
