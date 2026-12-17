<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

/*
 * RRDtool copies an XPORT legend verbatim into its XML reply, so the export
 * names each series with a positional column and restores the legend after the
 * reply is parsed.  This runs the unchanged statements of rrdtool_function_graph()
 * that build the XPORT arguments and restore the legends.
 */

require dirname(__DIR__, 3) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 4);
require_once $root . '/include/global_constants.php';

function cacti_sizeof(mixed $data) : int {
	return is_countable($data) ? count($data) : 0;
}

function cacti_count(mixed $data) : int {
	return cacti_sizeof($data);
}

function cacti_escapeshellarg(string $string, bool $quote = true) : string {
	return escapeshellarg($string);
}

require_once $root . '/lib/xml.php';

function xport_region(string $pattern, array $locals) : array {
	$path = cacti_fixture_source_region($GLOBALS['root'] . '/lib/rrd.php', $pattern, '');

	return (static function (string $__path, array $__locals) : array {
		extract($__locals, EXTR_SKIP);
		require $__path;
		unset($__path, $__locals);

		return get_defined_vars();
	})($path, $locals);
}

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

$legends = ['Ops & QA <37>', 'Ops &amp; QA'];

$state = xport_region('/^\t(\$xport_legends\s*= \[\];)$/m', []);
check($state['xport_legends'] === [], 'The export legends must start empty');

$xport_legends   = [];
$txt_graph_items = '';

foreach ($legends as $index => $legend_name) {
	$state           = xport_region('/^\t+(\/\/ RRDtool embeds this field verbatim.*?\$txt_graph_items \.= \'XPORT:\'[^\n]*;)/ms',
		['xport_legends' => $xport_legends, 'txt_graph_items' => $txt_graph_items, 'legend_name' => $legend_name, 'data_source_name' => 'ds' . $index]);
	$xport_legends   = $state['xport_legends'];
	$txt_graph_items = $state['txt_graph_items'];
}

check($xport_legends === ['col1' => $legends[0], 'col2' => $legends[1]], 'Columns do not map back to their legends');
check(str_contains($txt_graph_items, ':col1') && str_contains($txt_graph_items, ':col2'), 'XPORT must use the positional column names');

foreach ($legends as $legend_name) {
	check(!str_contains($txt_graph_items, $legend_name) && !str_contains($txt_graph_items, escapeshellarg($legend_name)), 'A legend reached the XPORT arguments');
}

// RRDtool names only the columns it was given, in a reply that is valid XML.
$reply = '<?xml version="1.0" encoding="ISO-8859-1"?><xport><meta><start>1</start><end>2</end><step>300</step><rows>1</rows><columns>2</columns>'
	. '<legend><entry>col1</entry><entry>col2</entry></legend></meta><data><row><t>1</t><v>1</v><v>2</v></row></data></xport>';
$xport_array = rrdxport2array($reply);
check(isset($xport_array['meta']['legend']), 'The reply has no legend');

$state = xport_region('/(if \(isset\(\$xport_array\[\'meta\'\]\[\'legend\'\]\)\) \{.*?\n\t\t\})/s', ['xport_array' => $xport_array, 'xport_legends' => $xport_legends]);
check(array_values($state['xport_array']['meta']['legend']) === $legends, 'The parsed reply did not get its legends back');

print json_encode(['ok' => true, 'columns' => array_keys($state['xport_array']['meta']['legend'])], JSON_THROW_ON_ERROR) . "\n";
