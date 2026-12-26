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

// Runs the whole spikekill.php page. Authentication, the request, the database and the spike remover
// are stand-ins, so the result shows which files the page hands on.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 3) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root  = dirname(__DIR__, 4);
$probe = sys_get_temp_dir() . '/cacti-spikekill-' . getmypid();

mkdir($probe . '/include', 0700, true);
mkdir($probe . '/lib', 0700);
mkdir($probe . '/rra', 0700);

// The page loads its login check from the working directory and its libraries from CACTI_PATH_LIBRARY.
file_put_contents($probe . '/include/auth.php', '<?php');
file_put_contents($probe . '/lib/rrd.php', '<?php require_once ' . var_export($root . '/lib/rrd.php', true) . ';');
file_put_contents($probe . '/lib/spikekill.php', '<?php class spikekill {
	public bool $dryrun = false;
	public bool $html = false;

	public function __construct(private string $rrdfile, mixed ...$args) {
	}

	public function remove_spikes() : bool {
		return true;
	}

	public function get_output() : string {
		return "processed " . basename($this->rrdfile);
	}
}');

define('CACTI_PATH_LIBRARY', $probe . '/lib');
define('CACTI_PATH_RRA', $probe . '/rra');
define('CACTI_SERVER_OS', 'unix');

$probe_log = [];

foreach (['cacti_sizeof', 'rrd_listed_folders', 'rrd_additional_folders', 'data_source_path_is_plain', 'data_source_path_in_additional_folder', 'data_source_path_link_names', 'data_source_path_in_unavailable_folder'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

function read_config_option(string $name) : string {
	return '';
}

function cacti_log(string $message, bool $output = false, string $environ = '') : void {
	$GLOBALS['probe_log'][] = $environ . ' ' . $message;
}

function isrv(string $name) : bool {
	return false;
}

function gfrv(string $name) : int {
	return 5;
}

function csrf_require_post() : void {
}

function is_realm_allowed(int $realm) : bool {
	return $realm === 1043;
}

function is_graph_allowed(int $local_graph_id) : bool {
	return $local_graph_id === 5;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return [['local_data_id' => 1], ['local_data_id' => 2], ['local_data_id' => 0]];
}

function get_data_source_path(int $local_data_id, bool $expand) : string {
	return $local_data_id === 1 ? '/elsewhere/ds_1.rrd' : CACTI_PATH_RRA . '/ds_2.rrd';
}

chdir($probe);
ob_start();
require $root . '/spikekill.php';
$page = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
chdir($root);

foreach (['/include/auth.php', '/lib/rrd.php', '/lib/spikekill.php'] as $file) {
	unlink($probe . $file);
}

foreach (['/include', '/lib', '/rra', ''] as $folder) {
	rmdir($probe . $folder);
}

print json_encode(['page' => $page, 'log' => $probe_log], JSON_THROW_ON_ERROR) . "\n";
