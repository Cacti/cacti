<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

require dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 3) . '/bootstrap-unit.php';
require_once CACTI_PATH_LIBRARY . '/rrd.php';

// Compile the TICK case at its original line numbers so coverage maps back to lib/rrd.php.
$file   = CACTI_PATH_LIBRARY . '/rrd.php';
$source = file_get_contents($file);

if (!preg_match('/case GRAPH_ITEM_TYPE_TIC:\n(\s*\$_fraction .*?)\n\s*break;/s', $source, $match, PREG_OFFSET_CAPTURE)) {
	throw new RuntimeException('Cannot locate the TICK graph item case');
}

$path = tempnam(sys_get_temp_dir(), 'cacti-tick-contract-');
file_put_contents($path, '<?php ' . str_repeat("\n", substr_count(substr($source, 0, $match[1][1]), "\n")) . $match[1][0]);
$GLOBALS['cacti_fixture_source_map'][$path] = $file;

$graph_item_types      = [GRAPH_ITEM_TYPE_TIC => 'TICK'];
$data_source_name      = 'a';
$graph_item_color_code = '#FF0000';
$graph_item_id         = 0;
$graph_variables       = ['text_format' => [$graph_item_id => 'Ticks']];
$hardreturn            = [$graph_item_id => ''];
$results               = [];

try {
	foreach (['blank' => '', 'half' => '0.5', 'zero' => '0', 'negative' => '-0.25', 'command' => '0.5:DEF:x=/etc/passwd:a:AVERAGE'] as $name => $value) {
		$graph_item      = ['graph_type_id' => GRAPH_ITEM_TYPE_TIC, 'value' => $value];
		$txt_graph_items = '';
		require $path;
		$results[$name] = $txt_graph_items;
	}
} finally {
	unlink($path);
}

print json_encode($results, JSON_THROW_ON_ERROR) . PHP_EOL;
