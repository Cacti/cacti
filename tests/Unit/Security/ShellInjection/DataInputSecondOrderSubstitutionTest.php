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
 * GHSA-fq9x-x3vf-3vf2: the data-input <field> substitution must be single-pass
 * so a value that happens to contain another field's <token> cannot re-inject
 * that later field's already-escaped payload into the first field's quoted
 * region (second-order placeholder re-substitution breakout). The vulnerable
 * 1.2.31 code iterated str_replace('<field>', $escaped, $full_path) over the
 * progressively-mutated buffer; substitute_script_path() replaces each token in
 * the ORIGINAL template at most once and never re-scans substituted output, and
 * both get_full_script_path()/get_full_test_script_path() now build a pre-escaped
 * value map and route through it.
 */

$functionsSource = file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php');

if (!function_exists('substitute_script_path')) {
	require_once dirname(__DIR__, 4) . '/lib/functions.php';
}

test('GHSA-fq9x: substitute_script_path replaces tokens in a single pass over the original template', function () use ($functionsSource) {
	expect($functionsSource)->toContain('function substitute_script_path(');
	// a single-pass quote-state scanner over the ORIGINAL template, not an
	// iterative str_replace loop that re-scans substituted output.
	expect($functionsSource)->toContain("preg_match('/\\G<([A-Za-z0-9_]+)>/'");
	expect($functionsSource)->toContain('array_key_exists($m[1], $escaped_values)');
});

test('GHSA-fq9x: both path builders no longer re-scan the mutated buffer with str_replace', function () use ($functionsSource) {
	// the vulnerable per-field, progressively-mutating substitution is gone...
	expect($functionsSource)->not->toContain("\$full_path = str_replace('<' . \$item['data_name'] . '>', \$value, \$full_path);");
	// ...and both callers now route through the single-pass helper.
	expect(substr_count($functionsSource, '$full_path = substitute_script_path($full_path, $escaped_values);'))->toBe(2);
});

test('GHSA-fq9x: path tokens are merged after the field map so field names keep precedence', function () use ($functionsSource) {
	// the field loop populates $escaped_values first, then the trusted path
	// tokens are added with += (which does NOT overwrite existing field keys),
	// preserving the historical field-first substitution order.
	expect($functionsSource)->toContain("\$escaped_values += array(");
	expect($functionsSource)->toContain("'path_cacti'      =>");
});

test('GHSA-fq9x: a field whose value is another field token is not re-substituted', function () {
	expect(function_exists('substitute_script_path'))->toBeTrue();

	// field1's escaped value literally contains <arg2>; arg2 carries a payload.
	// A single pass must emit the literal "<arg2>" for field1 and must NOT
	// splice arg2's PAYLOAD in its place.
	$result = substitute_script_path('<field1>', array(
		'field1' => '<arg2>',
		'arg2'   => 'PAYLOAD',
	));

	expect($result)->toBe('<arg2>');
	expect($result)->not->toContain('PAYLOAD');
});

test('GHSA-fq9x: unknown tokens are left intact and known tokens are replaced once', function () {
	expect(substitute_script_path('<unknown>', array()))->toBe('<unknown>');
	expect(substitute_script_path('<f>-<f>', array('f' => "'v'")))->toBe("'v'-'v'");
	expect(substitute_script_path('<a><b>', array('a' => 'X', 'b' => 'Y')))->toBe('XY');
});
