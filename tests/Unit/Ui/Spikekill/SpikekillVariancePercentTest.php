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
 * The Variance line in lib/spikekill.php passes a value to __esc(), so its
 * text goes through sprintf(). Written with %%% it threw "Unknown format
 * specifier" under PHP 8; with %% it prints one percent sign.
 */

$root = dirname(__DIR__, 4);

/**
 * Return the Variance text passed to __esc() in lib/spikekill.php.
 */
function spikekill_variance_format(string $root): string {
	$tokens = token_get_all((string) file_get_contents($root . '/lib/spikekill.php'));

	foreach ($tokens as $i => $token) {
		if (!is_array($token) || $token[0] !== T_STRING || $token[1] !== '__esc') {
			continue;
		}

		$next = $tokens[$i + 2] ?? null;

		if (is_array($next) && $next[0] === T_CONSTANT_ENCAPSED_STRING && str_starts_with($next[1], "'Variance ")) {
			return stripcslashes(substr($next[1], 1, -1));
		}
	}

	return '';
}

test('spikekill Variance text shows one percent sign through __esc()', function () use ($root) {
	$format = spikekill_variance_format($root);

	expect($format)->toStartWith('Variance ');

	$code = <<<'PHP'
$root = $argv[1];
$config = array(
	'base_path' => $root,
	'include_path' => $root . '/include',
	'config_options_array' => array('i18n_language_support' => '0'),
);
function read_config_option($name, $force = false) {
	return $name === 'i18n_language_support' ? '0' : '';
}
function cacti_log($msg, $out = false, $env = 'CMDPHP', $lvl = 0) {}
function cacti_sizeof($a) { return is_array($a) ? count($a) : 0; }
function isempty_request_var($n) { return true; }
function set_request_var($n, $v) {}
function get_request_var($n, $d = '') { return $d; }
require_once $root . '/include/global_constants.php';
require_once $root . '/include/global_languages.php';

try {
	print __esc($argv[2], '12.34');
} catch (Throwable $e) {
	print get_class($e) . ': ' . $e->getMessage();
}
PHP;

	$cmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' ' . escapeshellarg($root) . ' ' . escapeshellarg($format);

	expect(shell_exec($cmd))->toBe('Variance %:    12.34 %');
});
