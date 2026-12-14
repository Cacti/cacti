<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Regression: the aggregate_graphs action confirmation writes local_graph_id
 * into a hidden input, so only an integer may get there.
 */

namespace AggregateGraphsLocalGraphIdEscapeTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/include/global_constants.php';
require_once dirname(__DIR__, 4) . '/lib/html_utility.php';

class InputRefused extends \Exception {
}

function die_html_input_error($variable = '', $value = '') {
	throw new InputRefused($variable);
}

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html_utility.php', 'get_filter_request_var', __NAMESPACE__);

test('only an integer local_graph_id is written into the hidden input', function ($value, $expected) {
	$source = file_get_contents(dirname(__DIR__, 4) . '/aggregate_graphs.php');

	expect(preg_match('/<input type=\'hidden\' name=\'local_graph_id\' value=\'" \. (\(isset_request_var.*?\)) \. "\'>/', $source, $code))->toBe(1);

	$request = $_REQUEST;

	if ($value !== null) {
		set_request_var('local_graph_id', $value);
	}

	$output = 'refused';

	try {
		$output = eval('namespace ' . __NAMESPACE__ . '; return ' . $code[1] . ';');
	} catch (InputRefused $refused) {
		// the page ends with an input error here
	} finally {
		unset_request_var('local_graph_id');

		$_REQUEST = $request;
	}

	expect($output)->toBe($expected);
})->with(array(
	'a number'       => array('12', 12),
	'not given'      => array(null, 0),
	'an attribute'   => array("1' onfocus='alert(1)", 'refused'),
	'markup'         => array('"><b>', 'refused'),
));
