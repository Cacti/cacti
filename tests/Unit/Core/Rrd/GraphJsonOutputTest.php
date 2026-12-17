<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * graph_json.php wraps the RRDtool answer, or a remote Data Collector's answer,
 * in JSON. An odd answer must give an error image, not a PHP error or a
 * corrupted header, and a Remote Data Collector request carries the user.
 */

namespace GraphJsonOutputFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function __($text) {
	return $text;
}

function header($line) {
}

function get_request_var($name) {
	return $GLOBALS['graph_json']['request'][$name] ?? '';
}

function get_nfilter_request_var($name) {
	return get_request_var($name);
}

function get_filter_request_var($name) {
	return get_request_var($name);
}

function isset_request_var($name) {
	return isset($GLOBALS['graph_json']['request'][$name]);
}

function get_selected_theme() {
	return 'classic';
}

function cacti_validate_theme($theme) {
	return $theme;
}

function read_config_option($name) {
	if ($name == 'stats_poller') {
		return 'yes';
	}

	return $name == 'storage_location' ? 0 : 100;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return $GLOBALS['graph_json']['db_cell'];
}

function call_remote_data_collector($poller_id, $url) {
	$GLOBALS['graph_json']['urls'][] = $url;
	print $GLOBALS['graph_json']['stray'];

	return $GLOBALS['graph_json']['remote'];
}

function rrdtool_function_graph($local_graph_id, $rra_id, &$graph_data_array, $rrdtool_pipe, &$xport_meta, $user) {
	return $GLOBALS['graph_json']['local'];
}

function rrdtool_create_error_image($error, $width = 100, $height = 50) {
	return 'ERRORIMAGE';
}

/* Run the output section of graph_json.php and return the JSON it printed. */
function graph_json_run($remote, $graph = array(), $local = '', $db_cell = '300', $stray = '') {
	$GLOBALS['graph_json'] = array('stray' => $stray, 'request' => array('local_graph_id' => 5), 'remote' => $remote, 'local' => $local, 'db_cell' => $db_cell, 'urls' => array());
	$_SESSION['sess_user_id'] = 7;

	set_error_handler(function ($no, $message, $file, $line) {
		throw new \ErrorException($message, 0, $no, $file, $line);
	});

	$level = ob_get_level();
	ob_start();
	ob_start();

	try {
		\cacti_fixture_source_block(
			dirname(__DIR__, 4) . '/graph_json.php',
			__NAMESPACE__,
			'/^(if \(\$config\[\'poller_id\'\] == 1.*?^print \$json;)/ms',
			array('config' => array('poller_id' => 2, 'url_path' => '/cacti/'), 'rra_id' => null, 'graph_data_array' => $graph, 'gtype' => 'png')
		);
	} finally {
		restore_error_handler();
		unset($_SESSION['sess_user_id']);

		$printed = '';

		while (ob_get_level() > $level) {
			$printed = ob_get_clean() . $printed;
		}
	}

	return array(json_decode($printed, true), $GLOBALS['graph_json']);
}

test('a Remote Data Collector request carries the effective user so the main server checks the graph', function () {
	[$json, $state] = graph_json_run("image_width = 100\nimage_height = 50\nimage = png\nDATA");

	expect($state['urls'][0])->toBeString()->and(str_contains($state['urls'][0], 'effective_user=7'))->toBeTrue()
		->and($json['image'])->toBe(base64_encode('DATA'))
		->and($json['image_width'])->toBe('100');
});

test('stray output while asking a Remote Data Collector does not reach the JSON', function () {
	[$json] = graph_json_run("image_width = 100\nimage = png\nDATA", array(), '', '300', 'STRAY OUTPUT');

	expect($json)->toBeArray()->and($json['image'])->toBe(base64_encode('DATA'));
});

test('an answer that starts with the image row has no header to parse', function () {
	[$json] = graph_json_run("image = png\nDATA");

	expect(array_keys($json))->toBe(array('type', 'local_graph_id', 'rra_id', 'image'))
		->and($json['image'])->toBe(base64_encode('DATA'));
});

test('a header line without a value is skipped', function () {
	[$json] = graph_json_run("junk\nimage_width = 100\nimage = png\nDATA");

	expect($json['image_width'])->toBe('100')->and($json['image'])->toBe(base64_encode('DATA'));
});

test('an image row without data gives the error image', function (string $answer) {
	[$json] = graph_json_run($answer);

	expect($json['type'])->toBe('png')->and($json['image'])->toBe(base64_encode('ERRORIMAGE'));
})->with(array('no newline' => 'image = png', 'empty' => '', 'text' => 'ERROR: nothing'));

test('a graph with a width but no height still gets an error image size', function () {
	[$json] = graph_json_run('', array('graph_width' => 400));

	expect($json['image_width'])->toBeNumeric()->and($json['image_height'])->toBeNumeric();
});

test('a graph that is not in the database still gets an error image size', function () {
	[$json] = graph_json_run('', array(), '', false);

	expect($json['image_width'])->toBeNumeric()->and($json['image_height'])->toBeNumeric();
});

test('an answer that is not text gives the error image', function () {
	[$json] = graph_json_run(null);

	expect($json['type'])->toBe('png')->and($json['image'])->toBe(base64_encode('ERRORIMAGE'));
});

test('a complete answer is encoded exactly as before', function () {
	$data = "\x89PNG\r\n\x1a\nline = two\nimage = again";

	[$json] = graph_json_run("graph_left = 66\ngraph_top = 15\ngraph_width = 500\ngraph_height = 120\nimage_width = 597\nimage_height = 249\ngraph_start = 1700000000\ngraph_end = 1700086400\nvalue_min = 0.0000000000e+00\nvalue_max = 1.0000000000e+02\nimage = BLOB_SIZE:1234\n" . $data . "\n");

	expect(json_encode($json))->toBe(json_encode(array(
		'type'           => 'png',
		'local_graph_id' => 5,
		'rra_id'         => null,
		'image'          => base64_encode(rtrim($data)),
		'graph_left'     => '66',
		'graph_top'      => '15',
		'graph_width'    => '500',
		'graph_height'   => '120',
		'image_width'    => '597',
		'image_height'   => '249',
		'graph_start'    => '1700000000',
		'graph_end'      => '1700086400',
		'value_min'      => '0.0000000000e+00',
		'value_max'      => '1.0000000000e+02'
	)));
});
