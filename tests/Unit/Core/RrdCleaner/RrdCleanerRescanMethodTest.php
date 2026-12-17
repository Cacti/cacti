<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A rescan replaces the file list and the queue, so like the queue-all actions
 * it must refuse a request that is not a POST before it does anything.
 */

namespace RrdCleanerRescanFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function get_request_var($name) {
	return $GLOBALS['rrdcleaner_rescan']['action'];
}

function csrf_require_post() {
	$GLOBALS['rrdcleaner_rescan']['calls'][] = 'csrf_require_post';

	if ($GLOBALS['rrdcleaner_rescan']['method'] !== 'POST') {
		throw new \RuntimeException('refused');
	}
}

function top_header() {
}

function bottom_footer() {
}

function do_rrd() {
	$GLOBALS['rrdcleaner_rescan']['calls'][] = 'do_rrd';
}

function remove_all_rrds() {
	$GLOBALS['rrdcleaner_rescan']['calls'][] = 'remove_all_rrds';
}

function rrdclean_fill_table() {
	$GLOBALS['rrdcleaner_rescan']['calls'][] = 'rrdclean_fill_table';
}

function list_rrd() {
}

function rrdcleaner_dispatch($action, $method) {
	$GLOBALS['rrdcleaner_rescan'] = array('action' => $action, 'method' => $method, 'calls' => array());

	try {
		\cacti_fixture_source_block(dirname(__DIR__, 4) . '/rrdcleaner.php', __NAMESPACE__, '/^(switch\(get_request_var\(\'action\'\)\) \{.*?^\})/ms');
	} catch (\RuntimeException $e) {
		$GLOBALS['rrdcleaner_rescan']['calls'][] = 'refused';
	}

	return $GLOBALS['rrdcleaner_rescan']['calls'];
}

test('a rescan sent as a GET is refused before the file list is rebuilt', function () {
	expect(rrdcleaner_dispatch('restart', 'GET'))->toBe(array('csrf_require_post', 'refused'));
});

test('a rescan sent as a POST rebuilds the file list', function () {
	expect(rrdcleaner_dispatch('restart', 'POST'))->toBe(array('csrf_require_post', 'rrdclean_fill_table'));
});

test('the queue actions and the plain list keep their methods', function () {
	expect(rrdcleaner_dispatch('remall', 'GET'))->toBe(array('csrf_require_post', 'refused'))
		->and(rrdcleaner_dispatch('', 'GET'))->toBe(array());
});

test('the Rescan button sends its request as a POST with the CSRF token', function () {
	$page = file_get_contents(dirname(__DIR__, 4) . '/rrdcleaner.php');

	expect($page)->toContain("var request = cactiPreparePostRequestFromUrl('rrdcleaner.php?header=false&rescan=1&clear=1');\n\n\t\t\t\t\t\$.post(request.url, request.data)")
		->not->toContain("\$.get('rrdcleaner.php?header=false&rescan=1");
});

test('the List unused Files breadcrumb opens the list instead of sending a rescan', function () {
	$arrays = file_get_contents(dirname(__DIR__, 4) . '/include/global_arrays.php');

	expect(preg_match("/'rrdcleaner\\.php:restart' => array\\(.*?'url' => '([^']*)'/s", $arrays, $match))->toBe(1)
		->and($match[1])->toBe('rrdcleaner.php');
});
