<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Child-process fixture for Release12xHardeningTest.php.
 * Executes pollers.php's test_database_connection() against a JSON payload
 * passed via argv[1] and prints a JSON result without using eval().
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require_once $root . '/tests/bootstrap-unit.php';

if (!function_exists('__')) {
	function __($text) {
		return $text;
	}
}

if (!function_exists('db_connect_real')) {
	function db_connect_real(...$args) {
		return (object) array('connected' => true);
	}
}

if (!function_exists('db_close')) {
	function db_close($conn) {}
}

$pollers = file_get_contents($root . '/pollers.php');
$start = strpos($pollers, 'function test_database_connection(');
$end = ($start !== false) ? strpos($pollers, "\n}\n", $start) : false;
if ($start === false || $end === false) {
	fwrite(STDERR, "Unable to locate test_database_connection() in pollers.php\n");
	exit(1);
}
$fnCode = substr($pollers, $start, $end - $start + 2);

$tmpFile = tempnam(sys_get_temp_dir(), 'cacti_dbconn_');
file_put_contents($tmpFile, "<?php\n" . $fnCode . "\n");
require_once $tmpFile;
unlink($tmpFile);

$rawInput = ($argc > 1) ? $argv[1] : '{}';
$input = json_decode($rawInput, true);
if (!is_array($input)) {
	$input = array();
}

ob_start();
$result = test_database_connection($input);
$output = ob_get_clean();

print json_encode(array('result' => $result, 'output' => $output));
