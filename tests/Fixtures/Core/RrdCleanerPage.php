<?php
declare(strict_types = 1);

// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

/*
 * Runs the whole rrdcleaner.php page for a request that deletes two checked
 * rows. A Data Source took the file of the second row after the page was drawn.
 * Only the database and the page layout are replaced.
 */
$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';

$files = [
	7 => ['id' => 7, 'name' => 'unused.rrd', 'local_data_id' => 0, 'in_cacti' => 0],
	8 => ['id' => 8, 'name' => 'used.rrd', 'local_data_id' => 3, 'in_cacti' => 1],
];
$queue    = [];
$request  = ['action' => 'actions', 'drp_action' => '1', 'rows' => '-1', 'page' => '1', 'age' => '604800', 'filter' => '', 'sort_column' => 'name', 'sort_direction' => 'ASC'];
$_POST    = ['action' => 'actions', 'drp_action' => '1', 'chk_7' => 'on', 'chk_8' => 'on'];

function __(string $text, mixed ...$arguments) : string {
	return $arguments ? vsprintf($text, $arguments) : $text;
}

function __x(string $context, string $text) : string {
	return $text;
}

function set_default_action() : void {
}

function grv(string $name) : string {
	return $GLOBALS['request'][$name];
}

function gnrv(string $name) : string {
	return $GLOBALS['request'][$name];
}

function read_config_option(string $name) : string {
	return $name === 'num_rows_table' ? '30' : '';
}

function cacti_sizeof(mixed $array) : int {
	return is_array($array) ? count($array) : 0;
}

function get_order_string() : string {
	return 'ORDER BY name';
}

function db_fetch_row(string $sql) : array {
	return ['Update_time' => '2026-01-01 00:00:00'];
}

function db_fetch_row_prepared(string $sql, array $params) : array {
	$row = $GLOBALS['files'][(int) $params[0]] ?? [];

	return $row && str_contains($sql, 'in_cacti = 0') && $row['in_cacti'] !== 0 ? [] : $row;
}

function db_fetch_cell_prepared(string $sql, array $params) : int {
	return 0;
}

function db_fetch_assoc_prepared(string $sql, array $params) : array {
	return [];
}

function db_execute_prepared(string $sql, array $params) : bool {
	if (str_starts_with($sql, 'INSERT INTO data_source_purge_action')) {
		$GLOBALS['queue'][] = $params;
	} else {
		unset($GLOBALS['files'][(int) $params[0]]);
	}

	return true;
}

class CactiTableFilter {
	public string $rows_label = '';

	public function set_filter_array(array $filter) : void {
	}

	public function render() : void {
	}
}

function html_nav_bar(mixed ...$arguments) : string {
	return '';
}

foreach (['top_header', 'bottom_footer', 'form_start', 'form_end', 'html_start_box', 'html_end_box', 'html_header_sort_checkbox', 'draw_actions_dropdown'] as $name) {
	eval("function $name(mixed ...\$arguments) : void {}");
}

$directory = realpath(sys_get_temp_dir()) . '/cacti-page-' . bin2hex(random_bytes(8));
mkdir($directory . '/include', 0700, true);
mkdir($directory . '/lib', 0700);
$parts = ['/include/auth.php' => '', '/lib/functions.php' => '', '/lib/rrd.php' => '',
	'/lib/rrdcleaner.php'        => '<?php require ' . var_export($root . '/lib/rrdcleaner.php', true) . ';'];

foreach ($parts as $name => $source) {
	file_put_contents($directory . $name, $source);
}
define('CACTI_PATH_LIBRARY', $directory . '/lib');
define('CACTI_PATH_RRA', $directory . '/rra');
define('CACTI_PATH_URL', '/');
define('MAX_DISPLAY_PAGES', 21);
$item_rows = [];
chdir($directory);
ob_start();

try {
	require $root . '/rrdcleaner.php';
} finally {
	$page = ob_get_clean();
	chdir($root);

	foreach (array_keys($parts) as $name) {
		unlink($directory . $name);
	}
	rmdir($directory . '/include');
	rmdir($directory . '/lib');
	rmdir($directory);
}
print json_encode(['queue' => $queue, 'left' => array_keys($files), 'complete' => str_contains($page, 'No Unused RRDfiles')], JSON_THROW_ON_ERROR) . "\n";
