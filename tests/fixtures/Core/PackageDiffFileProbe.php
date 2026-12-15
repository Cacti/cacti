<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Loads the unchanged package_diff_file() of package_import.php into a namespace
 * with an imported package of four files, and prints what it shows for the file
 * name in the argument, with the paths it checked or read on disk.
 *
 *   php PackageDiffFileProbe.php 'scripts/diskfree.sh'
 */

namespace CactiPackageDiffFile;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

$GLOBALS['diff_probe'] = array(
	'request' => array('package_location' => 0, 'package_file' => 'package.xml.gz', 'filename' => $argv[1] ?? ''),
	'disk'    => array(),
	'package' => array('scripts/diskfree.sh', 'scripts/new_script.php', 'scripts/../include/config.php', 'include/config.php'),
);

$_SESSION['sess_import_package'] = 'package';

function get_filter_request_var($name, $filter = 0, $options = array()) {
	return $GLOBALS['diff_probe']['request'][$name] ?? '';
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['diff_probe']['request'][$name] ?? $default;
}

function __($text, ...$args) {
	return count($args) ? vsprintf($text, $args) : $text;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function package_import_write_session_file() {
	return 'package.xml';
}

function import_read_package_data($xmlfile, &$binary_signature) {
	$files = array();

	foreach ($GLOBALS['diff_probe']['package'] as $name) {
		$files[] = array('name' => $name, 'data' => base64_encode("new\ncontent\n"), 'filesignature' => base64_encode('signature'));
	}

	return array('files' => array('file' => $files));
}

function get_public_key() {
	return 'key';
}

function openssl_verify($data, $signature, $key, $algorithm) {
	return 1;
}

function unlink($file) {
	return true;
}

/* the file system calls package_diff_file() makes on the name, recorded before they run */
function is_file($path) {
	$GLOBALS['diff_probe']['disk'][] = array('is_file', $path);

	return \is_file($path);
}

function file_get_contents($path) {
	$GLOBALS['diff_probe']['disk'][] = array('file_get_contents', $path);

	return \file_get_contents($path);
}

class Differ {
	public $old;
	public $new;

	public function __construct($old, $new, $options = array()) {
		$this->old = $old;
		$this->new = $new;
	}
}

class RendererFactory {
	public static function make($name) {
		return new class {
			public function render($differ) {
				return 'diff of ' . count($differ->old) . ' and ' . count($differ->new) . ' lines';
			}
		};
	}
}

\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_path_is_within', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'validate_relative_path_within', __NAMESPACE__);
\cacti_fixture_source_function($root . '/package_import.php', 'package_file_get_contents', __NAMESPACE__);
\cacti_fixture_source_function($root . '/package_import.php', 'package_diff_file', __NAMESPACE__);

$config = array('base_path' => $root);

ob_start();
package_diff_file();
$output = ob_get_clean();

$disk = array_map(function ($call) use ($root) {
	return array($call[0], str_replace($root . '/', '', $call[1]));
}, $GLOBALS['diff_probe']['disk']);

print json_encode(array('output' => $output, 'disk' => $disk));
