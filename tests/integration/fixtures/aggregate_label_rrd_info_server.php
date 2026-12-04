<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Stand-alone HTTP fixture served by `php -S` for AggregateLabelRrdInfoE2eTest.
 * Executes the real production renderers in lib/api_aggregate.php, lib/html.php,
 * lib/html_utility.php, and lib/rrd.php over HTTP without requiring a database.
 */

if (PHP_SAPI !== 'cli-server') {
	http_response_code(404);
	exit;
}

$cacti_base = realpath(__DIR__ . '/../../..');

if ($cacti_base === false) {
	http_response_code(500);
	print 'Cannot resolve Cacti base path';
	exit(1);
}

define('POLLER_ID', 1);
define('POLLER_VERBOSITY_DEVDBG', 5);
define('POLLER_VERBOSITY_MEDIUM', 3);
define('CACTI_PATH_LIBRARY', $cacti_base . '/lib');
define('CACTI_PATH_URL', '/cacti/');
define('CACTI_DATE_TIME_FORMAT', 'Y-m-d H:i:s');

// draw_graph_items_list() includes global_arrays.php directly; point CACTI_PATH_INCLUDE
// at a per-request directory holding only the lookup tables used by the renderers.
$include_dir = sys_get_temp_dir() . '/cacti-agg-rrd-e2e-' . getmypid() . '-' . bin2hex(random_bytes(4));
mkdir($include_dir, 0700, true);
file_put_contents(
	$include_dir . '/global_arrays.php',
	"<?php\n\$graph_item_types = [1 => 'GPRINT', 4 => 'LINE1'];\n\$consolidation_functions = [1 => 'AVERAGE'];\n"
);
register_shutdown_function(static function () use ($include_dir) : void {
	@unlink($include_dir . '/global_arrays.php');
	@rmdir($include_dir);
});
define('CACTI_PATH_INCLUDE', $include_dir);

$graph_item_types        = [1 => 'GPRINT', 4 => 'LINE1'];
$consolidation_functions = [1 => 'AVERAGE'];
$tableCount              = [];
$current_route           = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

$aggregate_payloads = [
	'gprint_xss'  => 'GPRINT <script>alert("agg-gp")</script> & <img src=x onerror=alert(1)>',
	'cdef_xss'    => 'CDEF <script>alert("agg-cd")</script> & <img src=x onerror=alert(2)>',
	'vdef_xss'    => 'VDEF <script>alert("agg-vd")</script> & <img src=x onerror=alert(3)>',
	'gprint_attr' => 'Quoted "GPRINT" & \'single\' <em>tag</em>',
	'cdef_attr'   => 'Quoted "CDEF" & \'single\' <svg onload=alert(4)>',
	'vdef_attr'   => 'Quoted "VDEF" & \'single\' <iframe src=javascript:alert(5)>',
];

function read_config_option(string $config_name, bool $force = false) : mixed {
	return '';
}

function read_user_setting(string $config_name, mixed $default_value = '', bool $force = false) : string {
	return '{}';
}

function set_user_setting(string $config_name, mixed $value) : void {
}

function cacti_log(...$args) : void {
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_count(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_strtolower(mixed $value) : string {
	return strtolower((string) $value);
}

function number_format_i18n(mixed $number, int $decimals = 0) : string {
	return (string) $number;
}

function __(string $value, ...$args) : string {
	return $args ? sprintf($value, ...$args) : $value;
}

function __esc(string $value, ...$args) : string {
	return htmle($args ? sprintf($value, ...$args) : $value);
}

function is_cacti_release() : bool {
	return true;
}

function is_realm_allowed(int $realm) : bool {
	return false;
}

function get_current_page() : string {
	global $current_route;

	switch ($current_route) {
		case '/graph-items':
			return 'graph_templates.php';
		case '/rrd-info':
			return 'data_debug.php';
		default:
			return 'aggregate_graphs.php';
	}
}

function clean_up_name(string $string) : string {
	return $string;
}

function api_plugin_hook_function(string $name, mixed $value = null) : mixed {
	return $value;
}

function form_hidden_box(string $name, mixed $value, mixed $default = '', bool $in_form = false) : void {
	print "<input type='hidden' id='" . htmle($name) . "' name='" . htmle($name) . "' value='" . htmle((string) $value) . "'>";
}

function db_fetch_assoc(string $sql) : array {
	global $aggregate_payloads;

	if (str_contains($sql, 'FROM color_templates')) {
		return [];
	}

	return [
		[
			'id'                        => 1,
			'text_format'               => 'Inbound Traffic',
			'value'                     => '',
			'hard_return'               => '',
			'graph_type_id'             => 1,
			'consolidation_function_id' => 1,
			'gprint_name'               => $aggregate_payloads['gprint_xss'],
			'cdef_name'                 => $aggregate_payloads['cdef_xss'],
			'vdef_name'                 => $aggregate_payloads['vdef_xss'],
			'hex'                       => '',
		],
		[
			'id'                        => 2,
			'text_format'               => 'Empty Definitions',
			'value'                     => '',
			'hard_return'               => '',
			'graph_type_id'             => 1,
			'consolidation_function_id' => 1,
			'gprint_name'               => null,
			'cdef_name'                 => null,
			'vdef_name'                 => null,
			'hex'                       => '',
		],
		[
			'id'                        => 3,
			'text_format'               => 'Outbound Line',
			'value'                     => '',
			'hard_return'               => '',
			'graph_type_id'             => 4,
			'consolidation_function_id' => 1,
			'gprint_name'               => $aggregate_payloads['gprint_attr'],
			'cdef_name'                 => $aggregate_payloads['cdef_attr'],
			'vdef_name'                 => $aggregate_payloads['vdef_attr'],
			'hex'                       => 'FF0000',
		],
	];
}

require_once $cacti_base . '/lib/html.php';
require_once $cacti_base . '/lib/html_utility.php';
require_once $cacti_base . '/lib/api_aggregate.php';
require_once $cacti_base . '/lib/rrd.php';

header('Content-Type: text/html; charset=UTF-8');

if ($current_route === '/aggregate') {
	print "<!doctype html>\n<html><head><meta http-equiv=\"Content-Type\" content=\"text/html; charset=utf-8\"></head><body>\n";
	draw_aggregate_graph_items_list(1);
	print "\n</body></html>\n";

	return;
}

if ($current_route === '/graph-items') {
	$items = [
		[
			'id'                        => 10,
			'sequence'                  => 1,
			'graph_type_id'             => 1,
			'data_source_name'          => 'traffic_in',
			'text_format'               => 'Inbound',
			'value'                     => '',
			'hard_return'               => '',
			'consolidation_function_id' => 1,
			'legend'                    => '',
			'gprint_name'               => 'GPRINT <script>alert("gr-gp")</script> & <img src=x onerror=alert(1)>',
			'cdef_name'                 => 'CDEF <script>alert("gr-cd")</script> & <img src=x onerror=alert(2)>',
			'vdef_name'                 => 'VDEF <script>alert("gr-vd")</script> & <img src=x onerror=alert(3)>',
			'hex'                       => '',
			'alpha'                     => '',
			'hex2'                      => '',
			'alpha2'                    => '',
		],
		[
			'id'                        => 11,
			'sequence'                  => 2,
			'graph_type_id'             => 4,
			'data_source_name'          => 'traffic_out',
			'text_format'               => 'Outbound Empty',
			'value'                     => '',
			'hard_return'               => '',
			'consolidation_function_id' => 1,
			'legend'                    => '',
			'gprint_name'               => '',
			'cdef_name'                 => '',
			'vdef_name'                 => '',
			'hex'                       => '00FF00',
			'alpha'                     => 'FF',
			'hex2'                      => '',
			'alpha2'                    => '',
		],
		[
			'id'                        => 12,
			'sequence'                  => 3,
			'graph_type_id'             => 4,
			'data_source_name'          => 'traffic_err',
			'text_format'               => 'Errors',
			'value'                     => '',
			'hard_return'               => '',
			'consolidation_function_id' => 1,
			'legend'                    => '',
			'gprint_name'               => 'ignored-for-line',
			'cdef_name'                 => 'LINE CDEF <img src=x onerror=alert(4)> & "quotes"',
			'vdef_name'                 => 'LINE VDEF <script>alert("line-vd")</script> & \'single\'',
			'hex'                       => '0000FF',
			'alpha'                     => 'FF',
			'hex2'                      => '',
			'alpha2'                    => '',
		],
	];

	print "<!doctype html>\n<html><head><meta http-equiv=\"Content-Type\" content=\"text/html; charset=utf-8\"></head><body>\n";
	html_start_box(__('Graph Template Items'), '100%', false, 3, 'center', '');
	draw_graph_items_list($items, 'graph_templates_items.php', 'graph_template_id=1', false);
	html_end_box();
	print "\n</body></html>\n";

	return;
}

if ($current_route === '/rrd-info') {
	$script_xss = '<script>alert("rrd")</script>';
	$img_xss    = '<img src=x onerror=alert(1)>';

	$info_array = [
		'filename'    => "host_$script_xss.rrd",
		'rrd_version' => "0003$img_xss",
		'step'        => "300$script_xss",
		'last_update' => 1700000000,
		'ds'          => [
			'ds_xss' => [
				'type'              => "GAUGE$img_xss",
				'minimal_heartbeat' => "600$script_xss",
				'min'               => "min$img_xss",
				'max'               => 'U',
				'last_ds'           => "last$script_xss",
				'value'             => "val$img_xss",
				'unknown_sec'       => "unk$script_xss",
			],
			'ds_numeric' => [
				'type'              => 'COUNTER',
				'minimal_heartbeat' => '600',
				'min'               => 'U',
				'max'               => '100',
				'last_ds'           => '42',
				'value'             => '12.5',
				'unknown_sec'       => '0',
			],
			'ds_max_xss' => [
				'type'              => 'COUNTER',
				'minimal_heartbeat' => '600',
				'min'               => '5',
				'max'               => "max$script_xss",
				'last_ds'           => 'U',
				'value'             => 'NaN',
				'unknown_sec'       => '0',
			],
			'ds_unknown' => [
				'type' => 'GAUGE',
			],
		],
		'rra' => [
			'0' => [
				'cf'          => "AVERAGE$script_xss",
				'rows'        => "600$img_xss",
				'cur_row'     => "12$script_xss",
				'pdp_per_row' => "1$img_xss",
				'xff'         => '0.5',
				'cdp_prep'    => [
					[
						'value'              => 'NaN',
						'unknown_datapoints' => "0$script_xss",
					],
				],
			],
			'1' => [
				'cf'          => 'MAX',
				'rows'        => '700',
				'cur_row'     => '5',
				'pdp_per_row' => '6',
				'xff'         => '0.5',
				'cdp_prep'    => [
					[
						'value'              => '3.25',
						'unknown_datapoints' => "2$img_xss",
					],
				],
			],
		],
	];

	$diff = [
		'filename' => true,
		'ds'       => [
			'ds_xss' => [
				'error'             => true,
				'type'              => true,
				'minimal_heartbeat' => true,
			],
		],
		'rra'      => [
			'0' => [
				'error' => true,
				'rows'  => true,
				'xff'   => true,
			],
		],
	];

	print "<!doctype html>\n<html><head><meta http-equiv=\"Content-Type\" content=\"text/html; charset=utf-8\"></head><body>\n";
	rrdtool_info2html($info_array, $diff);
	print "\n</body></html>\n";

	return;
}

http_response_code(404);
print 'Not Found';
