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
 * start_at. strtotime() turns that into a large negative timestamp, so the
 * scheduler used to treat it as overdue and launched discovery on the first
 * poller run.
 */

$repoRoot = dirname(__DIR__, 4);

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('updates');
});

describe('scheduler start time', function () use ($repoRoot) {
	it('does not start a schedule whose start_at was never set (#9386)', function () use ($repoRoot) {
		$constants = var_export($repoRoot . '/include/global_constants.php', true);
		$path      = var_export($repoRoot . '/lib/api_scheduler.php', true);

		$code = <<<PHP
			<?php
			require_once {$constants};
			\$GLOBALS['updates'] = 0;
			function cacti_sizeof(\$v) { return is_array(\$v) ? count(\$v) : 0; }
			function db_execute_prepared(\$sql, \$params) { \$GLOBALS['updates']++; return true; }
			require_once {$path};

			\$zero = '0000-00-00 00:00:00';
			\$past = date('Y-m-d H:i:s', time() - 86400 * 10);

			print json_encode([
				'stock_daily'  => api_scheduler_is_time_to_start(['id' => 1, 'sched_type' => SCHEDULE_DAILY, 'recur_every' => 1, 'start_at' => \$zero, 'next_start' => \$zero]),
				'stock_hourly' => api_scheduler_is_time_to_start(['id' => 1, 'sched_type' => SCHEDULE_HOURLY, 'recur_every' => 1, 'start_at' => \$zero, 'next_start' => \$zero]),
				'date_only'    => api_scheduler_is_time_to_start(['id' => 1, 'sched_type' => SCHEDULE_DAILY, 'recur_every' => 1, 'start_at' => '0000-00-00', 'next_start' => \$zero]),
				'writes'       => \$GLOBALS['updates'],
				'real_start'   => api_scheduler_is_time_to_start(['id' => 2, 'sched_type' => SCHEDULE_DAILY, 'recur_every' => 1, 'start_at' => \$past, 'next_start' => \$past]),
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
			'stock_hourly' => false,
			'date_only'    => false,
			'writes'       => 0,
			'real_start'   => true,
		]);
	});
});

afterEach(function () : void {
	$this->restoreGlobals();
});
