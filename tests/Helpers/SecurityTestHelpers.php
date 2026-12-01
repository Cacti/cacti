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
 * Shared helpers for security unit tests.
 */

if (!function_exists('cacti_test_extract_php_function')) {
	/**
	 * Extract a named PHP function definition from a source file without using eval().
	 */
	function cacti_test_extract_php_function(string $filePath, string $functionName) : string {
		$src   = (string) file_get_contents($filePath);
		$start = strpos($src, 'function ' . $functionName . '(');

		if ($start === false) {
			return '';
		}

		$bracePos = strpos($src, '{', $start);

		if ($bracePos === false) {
			return '';
		}

		$depth = 0;
		$len   = strlen($src);

		for ($i = $bracePos; $i < $len; $i++) {
			if ($src[$i] === '{') {
				$depth++;
			} elseif ($src[$i] === '}') {
				$depth--;

				if ($depth === 0) {
					return substr($src, $start, $i - $start + 1);
				}
			}
		}

		return '';
	}
}

if (!function_exists('cacti_test_run_isolated_php_json')) {
	/**
	 * Execute a self-contained PHP snippet in an isolated child process and decode JSON output.
	 *
	 * @return array<string, mixed>
	 */
	function cacti_test_run_isolated_php_json(string $code) : array {
		$process = proc_open([PHP_BINARY], [
			0 => ['pipe', 'r'],
			1 => ['pipe', 'w'],
			2 => ['pipe', 'w'],
		], $pipes);

		expect(is_resource($process))->toBeTrue();

		fwrite($pipes[0], "<?php\nerror_reporting(E_ALL);\nini_set('display_errors', '0');\n" . $code);
		fclose($pipes[0]);

		$stdout = (string) stream_get_contents($pipes[1]);
		$stderr = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);

		$exitCode = proc_close($process);
		expect($exitCode)->toBe(0, "Child PHP exited with {$exitCode}. STDERR: {$stderr}\nSTDOUT: {$stdout}");

		$decoded = json_decode($stdout, true);
		expect(is_array($decoded))->toBeTrue("Expected JSON object, got: {$stdout}\nSTDERR: {$stderr}");

		return $decoded;
	}
}
