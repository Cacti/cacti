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
 * Source-scan tests for the scripts-return-U fix.
 *
 * Before the fix, ss_webseer.php and ss_gexport.php initialised $value
 * to '0' and returned '0' when a DB column came back empty.  RRDtool
 * treats '0' as a valid sample, which corrupts graphs when the plugin
 * table is missing or the row doesn't exist.  query_host_cpu.php had
 * no fallback at all for a missing index.
 *
 * The fix changes all three scripts to return 'U' (RRDtool unknown)
 * on any error or missing-data path.
 */

// --- helpers ---

function getScriptSource(string $filename): string {
	$path = __DIR__ . '/../../../scripts/' . $filename;
	$src  = file_get_contents($path);
	expect($src)->not->toBeFalse("Failed to read scripts/{$filename}");

	return $src;
}

// --- ss_webseer.php ---

test('ss_webseer initialises $value to U', function () {
	$src = getScriptSource('ss_webseer.php');

	// The get branch must set $value = 'U', not '0'
	expect($src)->toContain("\$value = 'U'")
		->not->toContain("\$value = '0'");
});

test('ss_webseer get branch returns U for empty/false/null', function () {
	$src = getScriptSource('ss_webseer.php');

	// The return statement must coalesce empty/false/null to 'U'
	$pattern = '/return\s*\(\s*\$value\s*===\s*\'\'\s*\|\|\s*\$value\s*===\s*false\s*\|\|\s*\$value\s*===\s*null\s*\?\s*\'U\'/';
	expect($src)->toMatch($pattern);
});

test('ss_webseer has trailing return U for unhandled commands', function () {
	$src = getScriptSource('ss_webseer.php');

	// After the closing brace of the last elseif, there should be a return 'U'
	$pattern = '/\}\s+return\s+\'U\';\s*\}\s*$/s';
	expect($src)->toMatch($pattern);
});

// --- ss_gexport.php ---

test('ss_gexport initialises $value to U', function () {
	$src = getScriptSource('ss_gexport.php');

	expect($src)->toContain("\$value = 'U'")
		->not->toContain("\$value = '0'");
});

test('ss_gexport get branch returns U for empty/false/null', function () {
	$src = getScriptSource('ss_gexport.php');

	$pattern = '/return\s*\(\s*\$value\s*===\s*\'\'\s*\|\|\s*\$value\s*===\s*false\s*\|\|\s*\$value\s*===\s*null\s*\?\s*\'U\'/';
	expect($src)->toMatch($pattern);
});

test('ss_gexport has trailing return U for unhandled commands', function () {
	$src = getScriptSource('ss_gexport.php');

	$pattern = '/\}\s+return\s+\'U\';\s*\}\s*$/s';
	expect($src)->toMatch($pattern);
});

// --- query_host_cpu.php ---

test('query_host_cpu prints U when index is absent', function () {
	$src = getScriptSource('query_host_cpu.php');

	// The else branch for missing index must print 'U'
	expect($src)->toContain("print 'U'");
});

test('query_host_cpu does not silently skip missing index', function () {
	$src = getScriptSource('query_host_cpu.php');

	// The get command block must have both the isset check and the else with 'U'
	$pattern = '/if\s*\(isset\(\$arr_index\[\$index\]\)\)\s*\{.*?print\s+\$arr\[\$index\].*?\}\s*else\s*\{.*?print\s+\'U\'/s';
	expect($src)->toMatch($pattern);
});

// --- negative: no script returns '0' as fallback ---

test('none of the scripts use 0 as error fallback', function (string $file) {
	$src = getScriptSource($file);

	// Old pattern: return (empty($value) ? '0' : $value)
	// or:          return ($value == '' ? '0' : $value)
	$pattern = '/return\s*\(.*\?\s*\'0\'\s*:/';
	expect($src)->not->toMatch($pattern);
})->with(['ss_webseer.php', 'ss_gexport.php']);

// --- query_host_partitions.php ---

test('query_host_partitions prints U instead of multiplying a failed get', function () {
	$src = getScriptSource('query_host_partitions.php');

	// 'U' * $sau throws a TypeError on PHP 8, so the product needs numeric operands
	expect($src)->toContain("print (is_numeric(\$value) && is_numeric(\$sau) ? \$value * \$sau : 'U');")
		->not->toMatch('/cacti_snmp_get\([^;]*\)\s*\*\s*\$sau/');
});
