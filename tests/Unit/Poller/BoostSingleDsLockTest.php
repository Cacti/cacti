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

test('boost_acquire_single_ds_lock handles acquired, retried, NULL/false error, and bounded timeout states (#6777)', function () : void {
	$boostFile = var_export(dirname(__DIR__, 3) . '/poller_boost.php', true);
	$runner    = sys_get_temp_dir() . '/cacti-boost-lock-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';

	file_put_contents($runner, <<<PHP
<?php
\$GLOBALS['responses'] = array();
\$GLOBALS['calls']     = array();
\$GLOBALS['logs']      = array();

function db_fetch_cell_prepared(\$sql, \$params = array()) {
	\$GLOBALS['calls'][] = array(\$sql, \$params);
	return array_shift(\$GLOBALS['responses']);
}
function cacti_log(\$msg, \$out = false, \$fac = '') {
	\$GLOBALS['logs'][] = \$msg;
}

\$src = file_get_contents($boostFile);
preg_match('/^function boost_acquire_single_ds_lock\\(.*?^\\}/ms', \$src, \$m);
eval(\$m[0]);

// 1. Acquired on retry
\$GLOBALS['responses'] = array('0', '1');
\$GLOBALS['calls'] = array();
\$GLOBALS['logs'] = array();
\$ok = boost_acquire_single_ds_lock(42, 3);
\$r1 = array('ok' => \$ok, 'calls' => count(\$GLOBALS['calls']), 'lock_name' => \$GLOBALS['calls'][0][1][0], 'logs' => count(\$GLOBALS['logs']));

// 2. NULL error fails immediately without retrying
\$GLOBALS['responses'] = array(null, '1');
\$GLOBALS['calls'] = array();
\$GLOBALS['logs'] = array();
\$errNull = boost_acquire_single_ds_lock(42, 5);
\$r2 = array('ok' => \$errNull, 'calls' => count(\$GLOBALS['calls']), 'log' => \$GLOBALS['logs'][0] ?? '');

// 3. false error fails immediately without retrying
\$GLOBALS['responses'] = array(false, '1');
\$GLOBALS['calls'] = array();
\$GLOBALS['logs'] = array();
\$errFalse = boost_acquire_single_ds_lock(42, 5);
\$r3 = array('ok' => \$errFalse, 'calls' => count(\$GLOBALS['calls']), 'log' => \$GLOBALS['logs'][0] ?? '');

// 4. Timeout stops at max_attempts
\$GLOBALS['responses'] = array('0', '0', '0');
\$GLOBALS['calls'] = array();
\$GLOBALS['logs'] = array();
\$timeout = boost_acquire_single_ds_lock(99, 3);
\$r4 = array('ok' => \$timeout, 'calls' => count(\$GLOBALS['calls']), 'log' => \$GLOBALS['logs'][0] ?? '');

print json_encode(array('retry' => \$r1, 'null' => \$r2, 'false' => \$r3, 'timeout' => \$r4));
PHP);

	$output   = array();
	$exitCode = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' 2>&1', $output, $exitCode);
	@unlink($runner);

	$raw = implode("\n", $output);
	expect($exitCode)->toBe(0, $raw);

	$data = json_decode($raw, true);
	expect($data['retry']['ok'])->toBeTrue()
		->and($data['retry']['calls'])->toBe(2)
		->and($data['retry']['lock_name'])->toBe('boost.single_ds.42')
		->and($data['retry']['logs'])->toBe(0)
		->and($data['null']['ok'])->toBeFalse()
		->and($data['null']['calls'])->toBe(1)
		->and($data['null']['log'])->toContain('Database error acquiring GET_LOCK')
		->and($data['false']['ok'])->toBeFalse()
		->and($data['false']['calls'])->toBe(1)
		->and($data['timeout']['ok'])->toBeFalse()
		->and($data['timeout']['calls'])->toBe(3)
		->and($data['timeout']['log'])->toContain('Timed out acquiring GET_LOCK');

	$src = file_get_contents(dirname(__DIR__, 3) . '/poller_boost.php');
	expect($src)->not->toContain('while (!db_fetch_cell("SELECT GET_LOCK');
});
