<?php
declare(strict_types=1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Reads a data query whose XML file exists but cannot be read. It is a separate
 * process so that request coverage can attribute the executed lines to
 * lib/data_query.php.
 */

namespace Cacti\Test\DataQueryUnreadableXml;

use RuntimeException;

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require dirname(__DIR__, 2) . '/bootstrap-unit.php';

if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
	echo "Data query unreadable XML skipped as root\n";
	exit(0);
}

$root = dirname(__DIR__, 3);
$base = sys_get_temp_dir() . '/cacti-dq-xml-' . bin2hex(random_bytes(6));
$file = $base . '/resource/script_queries/unreadable.xml';

$GLOBALS['config']['library_path'] = $root . '/lib';
$GLOBALS['config']['base_path']    = $base;

function cacti_log(...$arguments) {
}
function read_config_option($name, $force = false) {
	return '';
}
function query_debug_timer_offset($section, $message) {
}
function __esc(...$args) {
	return vsprintf(array_shift($args), $args);
}
function db_fetch_cell_prepared($sql, $parameters = array()) {
	return '<path_cacti>/resource/script_queries/unreadable.xml';
}

\cacti_fixture_source_function($root . '/lib/data_query.php', 'get_data_query_array', __NAMESPACE__);

mkdir($base . '/resource/script_queries', 0700, true);
file_put_contents($file, '<query><index_order>a</index_order></query>');
chmod($file, 0000);

/* PHP warns that the file cannot be opened, as Cacti's handler logs */
set_error_handler(static fn () => true, E_WARNING);

try {
	if (get_data_query_array(1) !== array()) {
		throw new RuntimeException('An unreadable data query XML file must read as an empty query');
	}
} finally {
	restore_error_handler();
	chmod($file, 0600);
	unlink($file);
	rmdir($base . '/resource/script_queries');
	rmdir($base . '/resource');
	rmdir($base);
}

echo "Data query unreadable XML passed\n";
