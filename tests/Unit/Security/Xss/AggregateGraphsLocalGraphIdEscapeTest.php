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

function read_config_option($config_name, $force = false) {
	return '';
}

function die_html_input_error($variable = '', $value = '') {
	throw new InputRefused($variable);
}

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html_utility.php', 'get_request_var', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html_utility.php', 'get_filter_request_var', __NAMESPACE__);

test('only an integer local_graph_id is written into the hidden input', function ($value, $expected) {
	$request = $_REQUEST;

	if ($value !== null) {
		set_request_var('local_graph_id', $value);
	}

	$output = 'refused';
	ob_start();

	try {
		\cacti_fixture_source_block(
			dirname(__DIR__, 4) . '/aggregate_graphs.php',
			__NAMESPACE__,
			'/(\bprint "\s*<tr>\s*<td class=\'saveRow\'>.*?<\/tr>";)/s',
			array('save_html' => '')
		);

		expect(preg_match("/<input type='hidden' name='local_graph_id' value='([0-9]+)'>/", ob_get_contents(), $matches))->toBe(1);
		$output = $matches[1];
	} catch (InputRefused $refused) {
		// the page ends with an input error here
	} finally {
		ob_end_clean();
		unset_request_var('local_graph_id');

		$_REQUEST = $request;
	}

	expect($output)->toBe($expected);
})->with(array(
	'a number'       => array('12', '12'),
	'not given'      => array(null, '0'),
	'an attribute'   => array("1' onfocus='alert(1)", 'refused'),
	'markup'         => array('"><b>', 'refused'),
));
