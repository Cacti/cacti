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
 * Issue #9386: the stock "Test Network" row ships enabled, daily, with a zero
 * start_at. strtotime() turns that into a large negative timestamp, so
 * api_automation_is_time_to_start() treated it as overdue and launched
 * discovery on the first poller run.
 */

$repoRoot = dirname(__DIR__, 4);

describe('automation network start time', function () use ($repoRoot) {
	it('does not start a network whose start_at was never set (#9386)', function () use ($repoRoot) {
		$constants = var_export($repoRoot . '/include/global_constants.php', true);
		$path      = var_export($repoRoot . '/lib/api_automation.php', true);

		$code = <<<PHP
			<?php
			require_once {$constants};
			\$GLOBALS['updates'] = 0;
			\$GLOBALS['net']     = [];
			function cacti_sizeof(\$v) { return is_array(\$v) ? count(\$v) : 0; }
			function db_fetch_row_prepared(\$sql, \$params = []) { return \$GLOBALS['net']; }
			function db_execute_prepared(\$sql, \$params = []) { \$GLOBALS['updates']++; return true; }
			require_once {$path};

			\$zero = '0000-00-00 00:00:00';
			\$past = date('Y-m-d H:i:s', time() - 86400 * 10);
			\$run  = function (\$type, \$start, \$next) {
				\$GLOBALS['net'] = ['id' => 1, 'sched_type' => \$type, 'recur_every' => 1, 'day_of_week' => '2', 'start_at' => \$start, 'next_start' => \$next];

				return api_automation_is_time_to_start(1);
			};

			print json_encode([
				'stock_daily'  => \$run('2', \$zero, \$zero),
				'stock_weekly' => \$run('3', \$zero, \$zero),
				'date_only'    => \$run('2', '0000-00-00', \$zero),
				'empty'        => \$run('2', '', \$zero),
				'writes'       => \$GLOBALS['updates'],
				'real_start'   => \$run('2', \$past, \$zero),
			]);
			PHP;

		$proc = proc_open([PHP_BINARY], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		expect($proc)->not->toBeFalse();

		fwrite($pipes[0], $code);
		fclose($pipes[0]);

		$stdout = stream_get_contents($pipes[1]);
		$stderr = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exit = proc_close($proc);

		expect($exit)->toBe(0, "Isolated PHP failed: $stderr $stdout");
		expect(json_decode((string) $stdout, true))->toBe([
			'stock_daily'  => false,
			'stock_weekly' => false,
			'date_only'    => false,
			'empty'        => false,
			'writes'       => 0,
			'real_start'   => true,
		]);
	});
});
