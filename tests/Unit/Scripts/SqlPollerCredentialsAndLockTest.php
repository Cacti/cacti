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

function run_sql_script_probe(string $code) : array {
	$runner = sys_get_temp_dir() . '/cacti-sql-probe-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';
	file_put_contents($runner, "<?php\n" . $code);

	$output   = array();
	$exitCode = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' 2>&1', $output, $exitCode);
	@unlink($runner);

	$raw = implode("\n", $output);
	expect($exitCode)->toBe(0, $raw);

	$decoded = json_decode($raw, true);
	expect($decoded)->toBeArray($raw);

	return $decoded;
}

test('scripts/sql.php and scripts/ss_sql.php read SHOW GLOBAL STATUS without exposing credentials on argv (#7925)', function () : void {
	$root    = dirname(__DIR__, 3);
	$sqlSrc  = file_get_contents($root . '/scripts/sql.php');
	$ssSrc   = file_get_contents($root . '/scripts/ss_sql.php');

	expect($sqlSrc)->not->toContain('cacti_exec_string')
		->and($sqlSrc)->not->toContain('shell_exec')
		->and($sqlSrc)->not->toContain('--password')
		->and($ssSrc)->not->toContain('cacti_exec_string')
		->and($ssSrc)->not->toContain('shell_exec')
		->and($ssSrc)->not->toContain('--password');

	$ssPath  = var_export($root . '/scripts/ss_sql.php', true);
	$sqlPath = var_export($root . '/scripts/sql.php', true);

	$data = run_sql_script_probe(<<<PHP
\$called_by_script_server = true;
\$local_db_cnn_id = false;
\$GLOBALS['mock_rows'] = array();
\$GLOBALS['mock_row']  = array();

function cacti_sizeof(\$v) { return is_array(\$v) ? count(\$v) : 0; }
function db_fetch_assoc(\$sql, \$log = true, \$cnn = false) { return \$GLOBALS['mock_rows']; }
function db_fetch_row(\$sql, \$log = true, \$cnn = false) { return \$GLOBALS['mock_row']; }

require_once $ssPath;

// Extract sql_questions() from scripts/sql.php without executing top-level cli_check.php
\$sqlCode = file_get_contents($sqlPath);
preg_match('/^function sql_questions\\(\\).*?^\\}/ms', \$sqlCode, \$m);
eval(\$m[0]);

// MySQL with Flush_commands
\$GLOBALS['mock_rows'] = array(
	array('Variable_name' => 'Uptime', 'Value' => '1000'),
	array('Variable_name' => 'Threads_connected', 'Value' => '5'),
	array('Variable_name' => 'Questions', 'Value' => '12345'),
	array('Variable_name' => 'Slow_queries', 'Value' => '2'),
	array('Variable_name' => 'Opened_tables', 'Value' => '40'),
	array('Variable_name' => 'Flush_commands', 'Value' => '3'),
	array('Variable_name' => 'Open_tables', 'Value' => '12'),
);
\$mysqlOut = ss_sql();

// MariaDB without Flush_commands and zero uptime
\$GLOBALS['mock_rows'] = array(
	array('Variable_name' => 'Uptime', 'Value' => '0'),
	array('Variable_name' => 'Threads_connected', 'Value' => '1'),
	array('Variable_name' => 'Questions', 'Value' => '99'),
	array('Variable_name' => 'Slow_queries', 'Value' => '0'),
	array('Variable_name' => 'Opened_tables', 'Value' => '10'),
	array('Variable_name' => 'Open_tables', 'Value' => '8'),
);
\$mariaOut = ss_sql();

// Failure returns 'U'
\$GLOBALS['mock_rows'] = array();
\$errSs = ss_sql();

\$GLOBALS['mock_row'] = array('Variable_name' => 'Questions', 'Value' => '4219');
\$sqlOk = sql_questions();

\$GLOBALS['mock_row'] = array();
\$sqlErr = sql_questions();

print json_encode(array(
	'mysql'   => \$mysqlOut,
	'maria'   => \$mariaOut,
	'err_ss'  => \$errSs,
	'sql_ok'  => \$sqlOk,
	'sql_err' => \$sqlErr,
));
PHP);

	expect($data['mysql'])->toBe('Uptime:1000 Threads:5 Questions:12345 SlowQueries:2 Opens:40 FlushTables:3 OpenTables:12 QPS:12.345')
		->and($data['maria'])->toBe('Uptime:0 Threads:1 Questions:99 SlowQueries:0 Opens:10 OpenTables:8 QPS:0.000')
		->and($data['err_ss'])->toBe('U')
		->and($data['sql_ok'])->toBe('4219')
		->and($data['sql_err'])->toBe('U');
});

test('cli/structure_rra_paths.php bounds GET_LOCK retries and rejects NULL/error returns (#6777)', function () : void {
	$src = file_get_contents(dirname(__DIR__, 3) . '/cli/structure_rra_paths.php');

	expect($src)->toContain("db_fetch_cell_prepared('SELECT GET_LOCK(?, 1)'")
		->and($src)->toContain("db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)'")
		->and($src)->toContain('$lock_result === \'1\' || $lock_result === 1')
		->and($src)->toContain('$lock_result === null || $lock_result === false')
		->and($src)->toContain('$max_attempts')
		->and($src)->not->toContain("while (!db_fetch_cell(\"SELECT GET_LOCK");
});
