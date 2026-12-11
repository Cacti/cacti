<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
$root = dirname(__DIR__, 4);
require $root . '/include/global_constants.php';
require $root . '/lib/rrd.php';

/** No settings change how a TICK item is built. */
function read_config_option($name, $force = false) {
	return '';
}

/** The RRDtool version under test, which decides whether TICK legends are indented. */
function get_rrdtool_version($force = false) {
	return getenv('CACTI_TICK_RRDTOOL_VERSION') ?: '1.7.2';
}

/** Escape a legend for HTML the way lib/html.php does. */
function html_escape($string) {
	return htmlspecialchars((string) $string, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
}

/** Quote one shell argument the way lib/functions.php does on Unix. */
function cacti_escapeshellarg($string, $quote = true) {
	return escapeshellarg((string) $string);
}

// Compile the TICK case at its original line numbers so coverage maps back to lib/rrd.php.
$file   = $root . '/lib/rrd.php';
$source = file_get_contents($file);

if (!preg_match('/case GRAPH_ITEM_TYPE_TIC:\n(\s*\$_fraction .*?)\n\s*break;/s', $source, $match, PREG_OFFSET_CAPTURE)) {
	throw new RuntimeException('Cannot locate the TICK graph item case');
}

$path = tempnam(sys_get_temp_dir(), 'cacti-tick-contract-');
file_put_contents($path, '<?php ' . str_repeat("\n", substr_count(substr($source, 0, $match[1][1]), "\n")) . $match[1][0]);
$GLOBALS['cacti_fixture_source_map'][$path] = $file;

$graph_item_types      = array(GRAPH_ITEM_TYPE_TIC => 'TICK');
$data_source_name      = 'a';
$graph_item_color_code = '#FF0000';
$graph_item_id         = 0;
$graph_variables       = array('text_format' => array($graph_item_id => 'Ticks'));
$hardreturn            = array($graph_item_id => '');
$results               = array();

try {
	foreach (array('blank' => '', 'half' => '0.5', 'zero' => '0', 'negative' => '-0.25', 'command' => '0.5:DEF:x=/etc/passwd:a:AVERAGE') as $name => $value) {
		$graph_item      = array('graph_type_id' => GRAPH_ITEM_TYPE_TIC, 'value' => $value);
		$txt_graph_items = '';
		require $path;
		$results[$name] = $txt_graph_items;
	}
} finally {
	unlink($path);
}

print json_encode($results, JSON_THROW_ON_ERROR) . PHP_EOL;
