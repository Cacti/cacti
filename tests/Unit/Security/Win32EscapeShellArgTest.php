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
*/

test('cacti_escapeshellarg removes embedded double quotes and doubles trailing backslashes on Windows (#8867)', function () : void {
	$fnFile = var_export(dirname(__DIR__, 3) . '/lib/functions.php', true);
	$runner = sys_get_temp_dir() . '/cacti-win32-esc-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';
	file_put_contents($runner, <<<PHP
<?php
define('CACTI_ESCAPE_CHARACTER', '"');
\$config = array('cacti_server_os' => 'win32');
\$src = file_get_contents($fnFile);
preg_match('/^function cacti_escapeshellarg\\(.*?^\\}\\R/ms', \$src, \$m);
eval(\$m[0]);

echo json_encode(array(
	'two_words' => cacti_escapeshellarg('two words'),
	'embedded'  => cacti_escapeshellarg('a"&b'),
	'percent'   => cacti_escapeshellarg('%8.2lf'),
	'trailing'  => cacti_escapeshellarg('C:\\\\data\\\\'),
	'unquoted'  => cacti_escapeshellarg('plain', false),
));
PHP);

	$output   = array();
	$exitCode = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' 2>&1', $output, $exitCode);
	unlink($runner);

	expect($exitCode)->toBe(0, implode("\n", $output));
	$res = json_decode(implode("\n", $output), true);

	expect($res)->toBe([
		'two_words' => '"two words"',
		'embedded'  => '"a&b"',
		'percent'   => '"%8.2lf"',
		'trailing'  => '"C:\\data\\\\"',
		'unquoted'  => 'plain',
	]);
});
