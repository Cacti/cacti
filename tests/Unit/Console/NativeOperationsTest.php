<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Console\Command\MaintenanceFixture as DB;
use Cacti\Console\NativeApplication;
use Cacti\Console\Testing\ConsoleTester;
use Cacti\Console\Testing\TestRun;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/fixtures/Console/IsolatedBootstrap.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NativeOperationsTest extends TestCase {
	private ConsoleTester $tester;

	protected function setUp(): void {
		parent::setUp();
		require_once dirname(__DIR__, 2) . '/fixtures/Console/NativeOperationsFixture.php';
		$this->tester = new ConsoleTester(NativeApplication::create(dirname(__DIR__, 3)));
	}

	private function command(int $status, string ...$words): TestRun {
		$run = $this->tester->run(array_values($words));
		self::assertSame($status, $run->status, implode(' ', $words) . "\n" . $run->errors . $run->output);

		return $run;
	}

	private function poller(int $id): void {
		define('Cacti\Console\Command\POLLER_ID', $id);
	}

	public function testAnalyze(): void {
		$this->poller(2);
		// a dotted name is one table, not a database and a table, so it is skipped too
		DB::$rows = ['SHOW TABLES' => [['table' => 'host'], ['table' => 'invalid name'], ['table' => 'cacti.host']]];
		$run      = $this->command(0, 'database:analyze', '--local');
		self::assertStringContainsString('without writing to the binlog Successful', $run->output);
		self::assertSame(2, substr_count($run->output, 'WARNING: Skipping a table whose name is not a plain identifier'));
		self::assertSame([], DB::$actions);
		DB::$success = false;
		DB::$binlog  = false;
		self::assertStringContainsString("'host' Failed", $this->command(0, 'database:analyze')->output);
		self::assertSame(['switch'], DB::$actions);
		self::assertSame([['ANALYZE NO_WRITE_TO_BINLOG TABLE `host`', []], ['ANALYZE TABLE `host`', []]], DB::$writes);
	}

	public function testConversionPrerequisites(): void {
		$this->poller(2);
		$cmd = 'database:convert-tables';
		self::assertStringContainsString('Must select', $this->command(1, $cmd)->output);
		self::assertStringContainsString('same time', $this->command(1, $cmd, '--skip-innodb=host', '--table=poller')->output);
		self::assertStringContainsString('same time', $this->command(1, $cmd, '-n=host', '--table=poller')->output);
		self::assertStringContainsString('does not Exist', $this->command(1, $cmd, '--innodb', '--skip-innodb=absent')->output);
		DB::$rows = ['SHOW ENGINES' => [['Engine' => 'InnoDB', 'Support' => 'OFF']]];
		self::assertStringContainsString('Engine is not enabled', $this->command(1, $cmd, '--innodb')->output);
		DB::$rows = ['SHOW ENGINES' => [], 'innodb_file_per_table' => ['Value' => 'OFF']];
		self::assertStringContainsString('file_per_table not enabled', $this->command(1, $cmd, '--innodb')->output);
		self::assertSame([], DB::$writes);
	}

	public function testTableConversions(): void {
		$this->poller(2);
		$cmd      = 'database:convert-tables';
		$table    = ['ENGINE' => 'MyISAM', 'TABLE_COLLATION' => 'latin1', 'TABLE_ROWS' => 50, 'ROW_FORMAT' => 'Compact'];
		DB::$rows = ['SHOW ENGINES' => [], 'innodb_file_per_table' => ['Value' => 'ON'], 'information_schema.TABLES' => $table];
		$this->command(0, $cmd, '--local', '--innodb', '--skip-innodb=poller', '--utf8', '--dynamic', '--force');
		self::assertStringContainsString('ROW_FORMAT=Dynamic, CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci, ENGINE=InnoDB', DB::$writes[0][0]);
		self::assertStringNotContainsString('ENGINE=', DB::$writes[1][0]);
		self::assertStringContainsString('too many rows', $this->command(0, $cmd, '--utf8', '--size=10')->output);
		$this->command(0, $cmd, '--latin1');
		DB::$rows['information_schema.TABLES'] = ['ROW_FORMAT' => 'Page'] + $table;
		$this->command(0, $cmd, '--dynamic', '--utf8');
		self::assertCount(2, DB::$writes);
		DB::$success = false;
		self::assertStringContainsString('Failed', $this->command(1, $cmd, '--rebuild', '--latin1', '--table=host', '--force')->output);
		self::assertStringContainsString('CHARACTER SET latin1', DB::$writes[2][0]);
		DB::$rows['information_schema.TABLES'] = [];
		$this->command(1, $cmd, '--installer', '--utf8', '--table=missing');
		self::assertStringContainsString("Table 'missing' does not exist", end(DB::$logs));
	}

	public function testConversionSkipsTableNamesThatAreNotPlainIdentifiers(): void {
		$this->poller(1);
		$table    = ['ENGINE' => 'InnoDB', 'TABLE_COLLATION' => 'latin1', 'TABLE_ROWS' => 5, 'ROW_FORMAT' => 'Dynamic'];
		DB::$rows = ['information_schema.TABLES' => $table];
		$run      = $this->command(0, 'database:convert-tables', '--utf8', '--table=host`; DROP TABLE user_auth; --');
		self::assertStringContainsString('WARNING: Skipping a table whose name is not a plain identifier', $run->output);
		self::assertSame([], DB::$writes);
	}

	public function testColumnMigration(): void {
		$this->poller(2);
		$medium   = ['Type' => 'mediumint(8) unsigned', 'Extra' => ''];
		DB::$rows = ['SHOW TABLES'    => [['name' => 'graph_local'], ['name' => 'plugin_stats'], ['name' => 'invalid name']],
			'FROM `graph_templates_item' => [
				['Field' => 'id', 'Extra' => 'auto_increment'] + $medium,
				['Field' => 'local_graph_id', 'Default' => '0'] + $medium,
				['Field' => 'task_item_id', 'Null' => 'NO'] + $medium,
				['Field' => 'local_graph_template_item_id', 'Type' => 'int(10) unsigned']
			// another table may keep its own wider or signed id column, so only its mediumint is widened
			], 'FROM `plugin_stats' => [['Field' => 'local_graph_id', 'Null' => 'YES'] + $medium, ['Field' => 'graph_id', 'Type' => 'bigint(20)', 'Null' => 'NO', 'Default' => '0', 'Extra' => '']],
			'SHOW COLUMNS' => false];
		$run = $this->command(0, 'database:fix-mediumint', '--debug');
		self::assertStringContainsString('already converted', $run->output);
		self::assertStringContainsString('adjusted on 2 Tables', $run->output);
		self::assertStringContainsString('AUTO_INCREMENT', DB::$writes[0][0]);
		self::assertSame(['0'], DB::$writes[0][1]);
		self::assertStringEndsWith('NOT NULL', DB::$writes[0][0]);
		self::assertStringEndsWith('DEFAULT NULL', DB::$writes[1][0]);
		self::assertStringNotContainsString('graph_id`', str_replace('local_graph_id`', '', DB::$writes[1][0]));
		self::assertStringContainsString('Column graph_id in Table plugin_stats is not a mediumint.', $run->output);
		DB::$rows = ['SHOW TABLES' => false, 'SHOW COLUMNS' => []];
		self::assertStringContainsString('adjusted on 0 Tables', $this->command(0, 'database:fix-mediumint', '--local')->output);
	}

	public function testRemoteReplicationIsRefused(): void {
		$this->poller(2);
		self::assertStringContainsString('main Data Collector', $this->command(1, 'poller:replicate')->errors);
	}

	public function testReplicationLockAndSync(): void {
		$this->poller(1);
		$cmd = 'poller:replicate';
		self::assertStringContainsString('NOT valid', $this->command(1, $cmd, '--class=no')->errors);
		self::assertStringContainsString('greater than', $this->command(1, $cmd, '--poller=-1')->errors);
		DB::$rows = ['FROM poller' => []];
		self::assertStringContainsString('disabled', $this->command(1, $cmd, '--poller=7')->errors);
		DB::$rows    = ['FROM poller' => [['id' => 7], ['id' => 9]]];
		DB::$success = false;
		$this->command(0, $cmd);
		self::assertSame([], DB::$writes);
		self::assertSame([], DB::$actions);
		DB::$success = true;
		$this->command(0, $cmd, '--class=settings');
		self::assertSame([[7, 'settings'], [9, 'settings'], ['psync', 'POLLER:0']], DB::$actions);
		self::assertSame([], DB::$writes);

		DB::$actions = [];
		$this->command(1, $cmd, '--class=all');
		self::assertSame([[7, 'all'], [9, 'all'], ['psync', 'POLLER:0']], DB::$actions);
		self::assertSame([[7], [7], [9], [9]], array_column(DB::$writes, 1));
		self::assertStringContainsString('SET last_sync = NOW()', DB::$writes[1][0]);
		self::assertStringContainsString('SET requires_sync = "on"', DB::$writes[3][0]);
	}

	public function testPollerDrainsQueue(): void {
		$counts   = [6, 3, 0];
		DB::$rows = ['FROM poller_output' => static function () use (&$counts) {
			return array_shift($counts);
		}];
		$cmd = 'poller:clear-empty-output';
		self::assertStringContainsString('6 RRD updates', $this->command(0, $cmd)->output);
		self::assertSame(['pipe', 'pipe', 'closed'], DB::$actions);
		self::assertStringContainsString('Version', $this->command(0, $cmd, '--version')->output);
	}

	public function testReapplyNames(): void {
		$this->poller(2);
		$graphs = 'poller:graphs:reapply-names';
		$data   = 'poller:data-sources:reapply-names';

		foreach ([$graphs, $data] as $cmd) {
			self::assertStringContainsString('host_id', $this->command(1, $cmd)->errors);
		}
		DB::$rows = ['FROM (graph_local' => static function (array $params) {
			self::assertSame(['%edge%', '%edge%', 7, 9], $params);

			return [['local_graph_id' => 12, 'title_cache' => 'edge']];
		}, 'FROM (data_local' => static function (array $params) {
			self::assertSame(['%edge%', '%edge%', '%edge%', '%edge%', 7, 9], $params);

			return [['local_data_id' => 14, 'name_cache' => 'edge']];
		}];

		foreach ([$graphs, $data] as $cmd) {
			$run = $this->command(0, $cmd, '--host-id=7,9', '--filter=edge', '--debug');
			self::assertStringContainsString('Rename Done', $run->output);
			self::assertStringContainsString('.', $this->command(0, $cmd, '--host-id=7,9', '--filter=edge')->output);
		}
		self::assertSame(['switch', ['data', 14], ['data-cache', 14]], array_slice(DB::$actions, -3));
		self::assertContains(['graph-cache', 12], DB::$actions);
		DB::$rows = ['FROM (data_local' => []];
		self::assertStringContainsString('No Data Sources', $this->command(0, $data, '--host-id=all')->errors);
	}

	public function testTemplateRepairs(): void {
		$this->poller(2);
		$cmd      = 'template:repair';
		DB::$rows = ['FROM data_template_rrd' => [], 'FROM graph_template_input' => []];
		self::assertStringContainsString('No Damaged Graph Templates', $this->command(0, $cmd)->output);
		DB::$rows = ['FROM data_template_rrd' => [['id' => 1, 'data_template_id' => 3, 'local_data_template_rrd_id' => 0]],
			'FROM graph_template_input'          => [['id' => 2, 'graph_template_id' => 4]], 'SELECT name' => 'Traffic'];
		self::assertStringContainsString("'Traffic' is Damaged", $this->command(0, $cmd)->output);
		self::assertSame([], DB::$writes);
		$this->command(0, $cmd, '--execute');
		self::assertSame([['data-hash', 1], ['graph-hash', 2]], array_column(DB::$writes, 1));
	}

	public function testBrokenGraphReportAndRemoval(): void {
		$this->poller(2);
		$cmd      = 'graph:remove-broken';
		DB::$rows = ['GROUP_CONCAT' => []];
		self::assertStringContainsString('There are no', $this->command(0, $cmd)->output);
		DB::$rows = ['GROUP_CONCAT' => [['name' => 'Traffic', 'graphs' => 2, 'local_graph_ids' => '7, 9']]];
		self::assertStringContainsString('7, 9', $this->command(0, $cmd, '--report')->output);
		self::assertSame(['switch', 'switch'], DB::$actions);
		$this->command(0, $cmd, '--remove');
		self::assertSame([[[7 => 7], 2], [[9 => 9], 2]], array_slice(DB::$actions, -2));
	}

	public function testRemoteRrdCommands(): void {
		$this->poller(2);

		foreach (['rrd:update-heartbeat', 'rrd:batch-gap-fix', 'rrd:structure-paths', 'data-query:reorder', 'rrd:remove-spikes', 'graph-template:audit-inputs'] as $name) {
			self::assertStringContainsString('main Data Collector', $this->command(1, $name)->errors);
		}
	}

	public function testHeartbeatOptions(): void {
		global $heartbeats;
		$this->poller(1);
		$cmd        = 'rrd:update-heartbeat';
		DB::$config = ['poller_interval' => '60'];
		$heartbeats = [];
		DB::$rows   = ['FROM data_template ' => [], 'FROM data_source_profiles' => []];

		foreach (['--list-heartbeats', '--list-data-templates', '--list-profiles'] as $option) {
			self::assertStringContainsString('No ', $this->command(0, $cmd, $option)->errors);
		}
		$heartbeats = [120 => 'Two minutes'];
		DB::$rows   = ['FROM data_template ' => [['id' => 4, 'name' => 'Traffic']], 'FROM data_source_profiles' => [['heartbeat' => 120, 'name' => 'Network']]];

		foreach (['--list-heartbeats' => 'Two minutes', '--list-data-templates' => 'Traffic', '--list-profiles' => 'Network'] as $option => $expected) {
			self::assertStringContainsString($expected, $this->command(0, $cmd, $option)->output);
		}

		foreach (['-1' => 'greater or equal', '60' => '120', '123' => 'not a supported'] as $value => $expected) {
			self::assertStringContainsString($expected, $this->command(1, $cmd, '--new-heartbeat=' . $value)->errors);
		}

		foreach (['--data-template-id=0' => 'Template ID', '--prev-heartbeat=-1' => 'Previous Heartbeat'] as $option => $expected) {
			self::assertStringContainsString($expected, $this->command(1, $cmd, '--new-heartbeat=120', $option)->errors);
		}
		self::assertSame([], DB::$writes);
	}

	public function testHeartbeatProfilesAndFiles(): void {
		global $heartbeats;
		$heartbeats = [120 => 'Two minutes'];
		$this->poller(1);
		$args     = ['rrd:update-heartbeat', '--new-heartbeat=120', '--prev-heartbeat=60', '--data-template-id=4', '--debug'];
		$row      = ['rrd' => 'edge.rrd', 'data_sources' => 'in,out', 'local_data_id' => 8, 'rrd_heartbeat' => 60];
		DB::$rows = ['SELECT DISTINCT dsp.id' => [], 'FROM data_template_data' => [$row]];
		self::assertStringContainsString('greater or equal than 600', $this->command(1, ...$args)->errors);
		DB::$config['poller_interval'] = '60';
		self::assertStringContainsString('match', $this->command(1, ...$args)->errors);
		DB::$rows['SELECT DISTINCT dsp.id'] = [['id' => 2, 'heartbeat' => 60, 'name' => 'Network']];
		self::assertStringContainsString('--force', $this->command(1, ...$args)->errors);
		self::assertSame([], DB::$writes);
		DB::$files                           = ['edge.rrd'];
		DB::$rows['FROM data_template_data'] = array_merge([$row], array_fill(0, 99, ['rrd' => 'missing.rrd'] + $row));
		$run                                 = $this->command(0, ...[...$args, '--force']);
		self::assertStringContainsString('Processed 100 RRDfiles', $run->output);
		self::assertStringContainsString('does not exist', $run->errors);
		self::assertStringContainsString('in:120', DB::$commands[0]);
		self::assertStringContainsString('out:120', DB::$commands[0]);
		self::assertSame([120, 8], DB::$writes[0][1]);
		self::assertContains([120, 2], array_column(DB::$writes, 1));
		DB::$success                         = false;
		DB::$writes                          = [];
		DB::$rows['FROM data_template_data'] = [$row];
		self::assertStringContainsString('tool failed', $this->command(0, $args[0], $args[1], '--force')->errors);
		self::assertNotContains([120, 8], array_column(DB::$writes, 1));
		self::assertSame([120], end(DB::$writes)[1]);
	}

	public function testGapRangeChecks(): void {
		$this->poller(1);
		$cmd = 'rrd:batch-gap-fix';
		self::assertStringContainsString('both', $this->command(1, $cmd)->errors);
		self::assertStringContainsString('less than start', $this->command(1, $cmd, '--start=2024-01-02', '--end=2024-01-01')->errors);
		self::assertStringContainsString('2019', $this->command(1, $cmd, '--start=2018-01-02', '--end=2024-01-01')->errors);

		foreach (['method=no', 'avgnan=no', 'threads=41', 'host-ids=1,x'] as $arg) {
			self::assertStringContainsString('--' . explode('=', $arg)[0], $this->command(1, $cmd, '--start=2024-01-01', '--end=2024-01-02', '--' . $arg)->errors);
		}
		self::assertSame([], DB::$jobs);
	}

	public function testGapWorkers(): void {
		$this->poller(1);
		DB::$config  = ['path_php_binary' => PHP_BINARY];
		$args        = ['rrd:batch-gap-fix', '--start=2024-01-01', '--end=2024-01-02', '--threads=2', '--host-ids=7,9', '--debug'];
		$child       = [...$args, '--child=1'];
		DB::$success = false;

		foreach ([$args, $child] as $words) {
			self::assertStringContainsString('already running', $this->command(1, ...$words)->errors);
		}
		DB::$success = true;
		DB::$rows    = ['SELECT COUNT(*)' => 0, 'FROM processes' => [['pid' => 8]], 'WHERE child = ?' => [['id' => 5, 'data_source_path' => 'edge.rrd']]];
		$this->command(0, ...$args);
		self::assertStringContainsString('CREATE TABLE', DB::$writes[0][0]);
		self::assertContains([7, 9], array_column(DB::$writes, 1));
		self::assertCount(2, DB::$jobs);
		self::assertContains('--child=2', DB::$jobs[1]);
		DB::$tables                  = ['graph_local_spikekill'];
		DB::$rows['SELECT COUNT(*)'] = 1;
		self::assertStringContainsString('already running', $this->command(1, ...$args)->errors);
		DB::$rows['SELECT COUNT(*)'] = 0;
		$this->command(0, ...[...$args, '--force']);
		self::assertContains(['stop', 8], DB::$actions);
		self::assertContains('--force', DB::$jobs[2]);
		$run = $this->command(0, ...$child);
		self::assertStringContainsString('edge.rrd', $run->output);
		self::assertSame([0, 5], end(DB::$writes)[1]);
	}

	public function testGapMasterReportsProgressAndLogsItsStatistics(): void {
		$this->poller(1);
		$counts     = [4, 0, 5, 1];
		DB::$config = ['path_php_binary' => '/usr/bin/php'];
		DB::$polls  = [static fn (): mixed => usleep(20000)];
		DB::$rows   = [
			'exit_code = 0'  => 4, 'exit_code != 0' => 1, 'FROM processes' => [],
			'WHERE ended'    => static function () use (&$counts): int {
				return array_shift($counts) ?? 0;
			},
		];
		$run = $this->command(0, 'rrd:batch-gap-fix', '--start=2024-01-01', '--end=2024-01-02', '--threads=2', '--force');

		foreach ([
			'/^NOTE: Looking for and killing running processes\.$/m',
			'/^NOTE: No running processes found\.$/m',
			'/^NOTE: There are 5 RRDfiles that will be checked for gaps and fixed$/m',
			'/^NOTE: \d\d:\d\d:\d\d, Database primed for batch gap fill\.$/m',
			'/^NOTE: \S+, Exec in Background: \/usr\/bin\/php \S+\/cli\/batchgapfix\.php --start=2024-01-01 00:00:00 --end=2024-01-02 00:00:00 --method=fill --avgnan=last --child=2 --force$/m',
			'/^NOTE: \S+, Status 1 of 5 RRDfiles processed\. Total Time is \d+\.$/m',
			'/^NOTE: \S+, Processing Rate: [\d.]+ RRDfiles per\/second, Estimated Complete in: \d+ seconds, Sleeping 1 seconds\.$/m',
			'/^NOTE: All RRDfiles processed\.  Total Time was \d+\.\d\d seconds\.$/m',
		] as $expected) {
			self::assertMatchesRegularExpression($expected, $run->output);
		}
		self::assertCount(1, DB::$logs);
		self::assertMatchesRegularExpression('/^BATCHFIX STATS: Time:[\d.]+, RRDfiles:5, Threads:2, Rate:[\d.]+, Succeeded:4, Failed:1$/', DB::$logs[0]);
		self::assertSame(['SYSTEM'], DB::$categories);
	}

	public function testGapMasterReportsAnUnknownEstimateAndTheProcessesItKills(): void {
		$this->poller(1);
		DB::$tables = ['graph_local_spikekill'];
		$counts     = [0, 5, 0];
		DB::$rows   = ['exit_code' => 0, 'FROM processes' => [['pid' => 8], ['pid' => 9]], 'WHERE ended' => static function () use (&$counts): int {
			return array_shift($counts);
		}];
		DB::$ended  = [9];
		$run        = $this->command(0, 'rrd:batch-gap-fix', '--start=2024-01-01', '--end=2024-01-02', '--threads=1', '--force');
		self::assertStringContainsString('NOTE: Found 2 running processes found.', $run->output);
		self::assertStringContainsString('NOTE: Process with PID: 8 being killed.', $run->output);
		self::assertStringContainsString('NOTE: Process with PID: 9 is no longer the registered process.', $run->output);
		self::assertStringContainsString('Estimated Complete in: unknown seconds', $run->output);
		self::assertNotContains(['stop', 9], DB::$actions);
	}

	public function testGapWorkerReportsEachFileAndLogsItsStatistics(): void {
		$this->poller(1);
		$args     = ['rrd:batch-gap-fix', '--start=2024-01-01', '--end=2024-01-02', '--child=3'];
		DB::$rows = ['WHERE child = ?' => static function (): array {
			DB::$exits = [0, 1];

			return [['id' => 5, 'data_source_path' => 'edge.rrd'], ['id' => 6, 'data_source_path' => 'core.rrd']];
		}];
		$run = $this->command(0, ...$args);
		self::assertStringContainsString("SUCCESS: Gap Fills for RRDfile:edge.rrd\nFAILED:  Gap Fills failed for RRDfile:core.rrd\n", $run->output);
		self::assertMatchesRegularExpression('/^NOTE: Batch Fill Process Ended in [\d.]+ seconds\.  Succeeded:1, Failed:1$/m', $run->output);
		self::assertMatchesRegularExpression('/^BATCHFIX CHILD STATS: Time:[\d.]+, Thread:3, RRDfiles:2, Succeeded:1, Failed:1$/', DB::$logs[0]);
		self::assertContains(['batchgapfix', 'child'], DB::$actions);
		// the child leaves the work table to the master
		self::assertNotContains('TRUNCATE TABLE graph_local_spikekill', array_column(DB::$writes, 0));
	}

	public function testAStoppedGapMasterGivesUpItsRegistrationAndWorkTable(): void {
		$this->poller(1);
		DB::$rows     = ['SELECT COUNT(*)' => 1];
		DB::$polls    = [static fn (): bool => posix_kill((int) getmypid(), SIGTERM)];
		$this->tester = new ConsoleTester(NativeApplication::create(dirname(__DIR__, 3)));
		$this->command(128 + SIGTERM, 'rrd:batch-gap-fix', '--start=2024-01-01', '--end=2024-01-02', '--threads=1');
		self::assertSame([['batchgapfix', 'master']], DB::$actions);
		self::assertSame('TRUNCATE TABLE graph_local_spikekill', end(DB::$writes)[0]);
	}

	public function testReorderingDataQueries(): void {
		$this->poller(1);
		$cmd = 'data-query:reorder';
		self::assertStringContainsString('host_id', $this->command(1, $cmd, '--id=bad')->errors);
		self::assertStringContainsString('query_id', $this->command(1, $cmd, '--qid=bad')->errors);
		DB::$rows = ['FROM data_local' => static function (array $ids) {
			static $expected = [[7, 8], []];
			self::assertSame(array_shift($expected), $ids);

			return [['host_id' => 7, 'snmp_query_id' => 8, 'snmp_index' => 'eth0', 'value' => 12]];
		}];
		self::assertStringContainsString('ifIndex', $this->command(0, $cmd, '--host-id=7', '--qid=8', '--debug')->output);
		self::assertSame([7, 8], DB::$actions[0]);
		self::assertSame(12, DB::$actions[1]['snmp_query_graph_id']);
		self::assertStringContainsString('.', $this->command(0, $cmd, '--qid=all')->output);
	}

	public function testMigrationSelectionAndConfirmation(): void {
		$cmd      = 'poller:migrate';
		$args     = [$cmd, '--source-poller=1', '--dest-poller=2'];
		$all      = [...$args, '--all'];
		$specific = [...$args, '--host-ids=3'];
		self::assertStringContainsString('positive', $this->command(1, $cmd)->errors);
		self::assertStringContainsString('same', $this->command(1, $cmd, '--source-poller=1', '--dest-poller=1')->errors);
		self::assertStringContainsString('exactly one', $this->command(1, ...$args)->errors);
		self::assertStringContainsString('both', $this->command(1, ...[...$specific, '--all'])->errors);
		DB::$rows = ['FROM poller WHERE' => [], 'FROM poller ORDER' => [['id' => 1, 'name' => 'Main']]];
		self::assertStringContainsString('Source poller', $this->command(1, ...$all)->errors);
		DB::$rows['FROM poller WHERE'] = static fn (array $params) => $params === [1] ? ['id' => 1] : [];
		self::assertStringContainsString('Destination poller', $this->command(1, ...$all)->errors);
		DB::$rows = ['FROM poller WHERE' => ['id' => 1], 'FROM host' => []];
		self::assertStringContainsString('No devices', $this->command(0, ...$all)->errors);
		self::assertStringContainsString('No valid', $this->command(1, ...[...$args, '--host-ids=a,0'])->errors);
		$device   = ['id' => 3, 'description' => 'Router', 'hostname' => 'edge', 'poller_id' => 1] + array_fill_keys(explode(' ', 'host_template_id snmp_community snmp_version snmp_username snmp_password snmp_port snmp_timeout disabled availability_method ping_method ping_port ping_timeout ping_retries notes snmp_auth_protocol snmp_priv_passphrase snmp_priv_protocol snmp_context snmp_engine_id max_oids device_threads site_id external_id location bulk_walk_size snmp_options snmp_retries'), '');
		DB::$rows = ['FROM poller WHERE' => ['id' => 1], 'SELECT * FROM host' => [], 'FROM host WHERE id' => $device, 'FROM host WHERE poller_id' => [$device]];

		foreach ([$specific, $all] as $words) {
			self::assertStringContainsString('cancelled', $this->tester->run($words, ['no'])->output);
		}
		self::assertSame([], DB::$actions);
		self::assertStringContainsString('Could not find device', $this->tester->run($all, ['yes'])->errors);
		DB::$rows['SELECT * FROM host'] = $device;
		DB::$success                    = false;
		self::assertStringContainsString('Failed to migrate', $this->tester->run($specific, ['yes'])->errors);
		self::assertSame([], DB::$files);
		DB::$success = true;
		$run         = $this->tester->run($all, ['yes']);
		self::assertSame(0, $run->status);
		self::assertStringContainsString('Successfully migrated: 1', $run->output);
		self::assertSame(2, end(DB::$actions)[24]);
		self::assertStringContainsString('From Poller: 1 to Poller: 2', DB::$files[0][1]);
		self::assertSame(FILE_APPEND, DB::$files[0][2]);

		// a host id that names no device is reported, and the others are still moved
		DB::$actions                    = [];
		DB::$rows['SELECT * FROM host'] = static fn (array $params) => $params === [3] ? $device : [];
		DB::$rows['FROM host WHERE id'] = DB::$rows['SELECT * FROM host'];
		$run                            = $this->command(0, ...[...$args, '--host-ids=9,3', '--quiet']);
		self::assertStringContainsString('Could not find device 9', $run->errors);
		self::assertCount(1, DB::$actions);
	}

	public function testSiteFiltersAndDms(): void {
		$cmd      = 'site:add';
		DB::$rows = ['FROM sites' => []];
		$this->command(0, $cmd, '--list-sites');
		self::assertSame('Main', DB::$actions[0][7]['name']);

		foreach (['device', 'ip'] as $kind) {
			self::assertStringContainsString("Invalid $kind-map-regex", $this->command(1, $cmd, '--name=Main', "--$kind-map-regex=/(/")->errors);
		}
		DB::$writes = [];
		$run        = $this->command(0, $cmd, '--name=Main', "--latitude=30°30'0S", "--longitude=20°15'0W", '--notes=%GOOGLE_MAPS_URL%', '--device-map-regex=Edge', '--ip-map-regex=192.0.2.1');
		self::assertStringContainsString('1 devices matched', $run->output);
		self::assertCount(1, DB::$writes);
		self::assertStringContainsString('-30.500000,-20.250000', DB::$writes[0][1][11]);
		DB::$rows = ['FROM sites' => [['id' => 7, 'name' => 'Main'] + array_fill_keys(explode(' ', 'address1 address2 city state postal_code country timezone latitude longitude alternate_id'), 'original')]];
		$run      = $this->command(0, $cmd, '--name=Main', '--device-map-wildcard=Ed%', '--ip-map-wildcard=192.0.2.2', '--do-map');
		self::assertStringContainsString('Updating existing site', $run->output);
		self::assertSame('original', DB::$writes[1][1][1]);
		self::assertSame([[7, 1], [7, 2]], array_slice(array_column(DB::$writes, 1), 2));
	}

	private const GEOCODE = ['site:add', '--name=Main', '--addr1=1 High St', '--city=Le Mans', '--country=France', '--latitude=1', '--longitude=2', '--geocode', '--geocode-api-key=k3y'];

	private const GEOCODE_URL = 'https://maps.googleapis.com/maps/api/geocode/json?address=1+High+St,,Le+Mans,France&key=k3y';

	public function testGeocodingSetsTheCoordinates(): void {
		DB::$rows = ['FROM sites' => [], 'geocode' => '{"results":[{"geometry":{"location":{"lat":48.5,"lng":-0.25}}}]}'];
		$run      = $this->command(0, ...[...self::GEOCODE, '--notes=%GOOGLE_MAPS_URL%']);
		self::assertStringContainsString('Geocoded Coordinates: 48.5,-0.25', $run->output);
		self::assertSame(['48.5', '-0.25'], array_slice(DB::$writes[0][1], 8, 2));
		self::assertSame('https://www.google.com/maps?&q=48.5,-0.25', DB::$writes[0][1][11]);
		self::assertSame(self::GEOCODE_URL, DB::$requests[0][CURLOPT_URL]);
		self::assertTrue(DB::$requests[0][CURLOPT_SSL_VERIFYPEER]);
		self::assertSame(10, DB::$requests[0][CURLOPT_TIMEOUT]);
		self::assertArrayNotHasKey(CURLOPT_PROXY, DB::$requests[0]);
		// the address of the request is shown only when asked for
		self::assertStringNotContainsString('Geocode URL', $run->output);
		self::assertSame([], DB::$logs);
	}

	public function testVerboseAndDebugShowTheGeocodingRequest(): void {
		DB::$rows = ['FROM sites' => [], 'geocode' => '{"results":[{"geometry":{"location":{"lat":48.5,"lng":-0.25}}}]}'];
		$verbose  = $this->command(0, ...[...self::GEOCODE, '--verbose', '--proxy=http://192.0.2.8:3128']);
		self::assertStringContainsString('Geocode URL: ' . self::GEOCODE_URL, $verbose->output);
		self::assertStringContainsString('Using HTTPS proxy: http://192.0.2.8:3128', $verbose->output);
		self::assertStringNotContainsString('Result was:', $verbose->output);
		self::assertSame('http://192.0.2.8:3128', DB::$requests[0][CURLOPT_PROXY]);
		$debug = $this->command(0, ...[...self::GEOCODE, '--debug']);
		self::assertStringContainsString('Geocode URL: ' . self::GEOCODE_URL, $debug->output);
		self::assertStringContainsString('Result was: stdClass Object', $debug->output);
	}

	public function testGeocodingWithoutAnAnswerStillSavesTheSite(): void {
		DB::$rows = ['FROM sites' => [], 'geocode' => '{"results":[]}'];
		self::assertStringContainsString('Error: Query to URL: ' . self::GEOCODE_URL . ' failed.', $this->command(0, ...self::GEOCODE)->output);
		DB::$rows['geocode'] = false;
		self::assertStringContainsString('Error: cURL request failed: no route', $this->command(0, ...self::GEOCODE)->output);
		self::assertSame([['', ''], ['', '']], array_map(static fn (array $write): array => array_slice($write[1], 8, 2), DB::$writes));
	}

	public function testGeocodingNeedsAKeyAndCurl(): void {
		DB::$rows = ['FROM sites' => []];
		self::assertStringContainsString('--geocode-api-key must be given', $this->command(1, 'site:add', '--name=Main', '--geocode')->errors);
		DB::$curl = false;
		self::assertStringContainsString('cURL must be enabled', $this->command(1, ...self::GEOCODE)->errors);
		self::assertSame([[], []], [DB::$writes, DB::$requests]);
	}

	public function testSiteMessagesGoToTheLogOnRequestEvenWhenQuiet(): void {
		DB::$rows = ['FROM sites' => []];
		$run      = $this->command(0, 'site:add', '--name=Main', '--device-map-regex=Edge', '--log');
		self::assertSame([
			'Adding new site: Main',
			'Dry run - checking filters to map devices to site ID: 7',
			'Success: 1 devices matched filters for site Main.',
			' 0. Edge [1]',
		], DB::$logs);
		self::assertSame(['ADD_SITE:'], array_values(array_unique(DB::$categories)));
		self::assertStringContainsString('  0. Edge [1]', $run->output);
		DB::$logs = [];
		$quiet    = $this->command(0, 'site:add', '--name=Main', '--quiet', '--log');
		self::assertSame('', $quiet->output);
		self::assertSame(['Adding new site: Main'], DB::$logs);
	}

	public function testTableRendering(): void {
		$this->poller(2);
		$cmd      = 'developer:sql-table-to-php';
		$args     = [$cmd, '--table=host'];
		DB::$rows = ['SHOW tables' => []];
		self::assertStringContainsString('Obtaining list of tables', $this->command(1, ...$args)->errors);
		DB::$rows = ['SHOW tables' => [['table' => 'host']], 'SHOW FULL' => []];
		self::assertStringContainsString('was not found', $this->command(0, $cmd, '--table=absent')->output);
		self::assertStringContainsString('Obtaining list of columns', $this->command(1, ...$args)->errors);
		$column                = ['Type' => 'varchar(50)', 'Null' => 'NO', 'Default' => '', 'Extra' => '', 'Comment' => ''];
		DB::$rows['SHOW FULL'] = [
			['Field' => 'id', 'Type' => 'int unsigned', 'Extra' => 'auto_increment', 'Comment' => 'Identifier'] + $column,
			['Field' => 'name'] + $column, ['Field' => 'city', 'Default' => "''"] + $column, ['Field' => 'state', 'Default' => 'CA'] + $column,
			['Field' => 'updated', 'Default' => 'current_timestamp()', 'Extra' => 'on update current_timestamp', 'Type' => 'timestamp'] + $column
		];
		DB::$rows['SHOW INDEX']                = [['Column_name' => 'id', 'Key_name' => 'PRIMARY', 'Seq_in_index' => 1, 'Non_unique' => 0], ['Column_name' => 'name', 'Key_name' => 'by_name', 'Seq_in_index' => 1, 'Non_unique' => 0], ['Column_name' => 'state', 'Key_name' => 'by_state', 'Seq_in_index' => 1, 'Non_unique' => 1]];
		DB::$rows['information_schema.TABLES'] = ['ENGINE' => 'InnoDB', 'TABLE_COMMENT' => 'Devices', 'ROW_FORMAT' => 'Dynamic', 'CHARACTER_SET_NAME' => 'utf8mb4'];
		$create                                = $this->command(0, ...$args);

		foreach (['db_table_create', 'unsigned', 'InnoDB', 'Devices', 'by_state', 'by_name'] as $expected) {
			self::assertStringContainsString($expected, $create->output);
		}
		self::assertStringContainsString('api_plugin_db_table_create', $this->command(0, ...[...$args, '--plugin=example'])->output);
		self::assertStringContainsString('db_update_table', $this->command(0, ...[...$args, '--update'])->output);

		// a unique index, the character set and the row format are part of the table
		self::assertStringEndsWith(
			<<<'PHP'
			$data['keys'][] = array('name' => 'by_name', 'unique' => true, 'columns' => array('name'));
			$data['keys'][] = array('name' => 'by_state', 'columns' => array('state'));
			$data['type'] = 'InnoDB';
			$data['charset'] = 'utf8mb4';
			$data['comment'] = 'Devices';
			$data['row_format'] = 'Dynamic';
			db_table_create ('host', $data);

			PHP,
			$create->output
		);
		DB::$rows['information_schema.TABLES']['TABLE_COMMENT'] = '';
		self::assertStringNotContainsString("\$data['comment']", $this->command(0, ...$args)->output);
	}

	public function testReindexMasterAndWorker(): void {
		$this->poller(2);
		$cmd = 'poller:reindex';

		foreach (['--id=no' => 'Device', '--qid=no' => 'Query', '--threads=0' => 'Number'] as $option => $expected) {
			self::assertStringContainsString($expected, $this->command(1, $cmd, $option)->errors);
		}
		DB::$rows = ['FROM host_snmp_query' => 0];
		self::assertStringContainsString('no data sources', $this->command(0, $cmd, '--id=all', '--qid=all')->errors);
		$counts   = [1, 0];
		DB::$rows = ['COUNT(*) FROM host_snmp_query' => static function (array $args) {
			self::assertSame([7, 3, '%Edge%'], $args);

			return 5;
		}, 'COUNT(*) FROM processes' => static function () use (&$counts) {
			return array_shift($counts);
		},
			'FROM host_snmp_query' => [['host_id' => 7, 'snmp_query_id' => 3]]];
		$args        = [$cmd, '--id=7', '--qid=3', '--host-descr=Edge', '--force', '--debug', '--threads=2'];
		DB::$success = false;
		$this->command(0, ...$args);
		self::assertSame([], DB::$jobs);
		DB::$success = true;
		$run         = $this->command(0, ...$args);
		self::assertStringContainsString('3 data sources to process per thread', $run->output);
		self::assertCount(2, DB::$jobs);
		self::assertContains('--child=2', DB::$jobs[1]);
		self::assertContains('--host-descr=Edge', DB::$jobs[1]);
		$this->command(0, $cmd, ...array_slice(DB::$jobs[0], 1));
		self::assertContains([7, 3, true], DB::$actions);
	}

	public function testReindexInterruptCleanup(): void {
		$this->poller(1);
		DB::$rows = ['FROM host_snmp_query' => 1, 'COUNT(*) FROM processes' => static fn () => throw new \Cacti\Console\Exception\Interrupted(15),
			'SELECT * FROM processes'          => [['pid' => 123, 'taskid' => 8]]];
		$this->command(143, 'poller:reindex');
		self::assertSame([['stop', 123], ['reindex', 'child'], ['reindex', 'rmaster']], DB::$actions);
		DB::$rows['SELECT * FROM processes'] = false;
		$this->command(143, 'poller:reindex');
		self::assertSame(['reindex', 'rmaster'], end(DB::$actions));
	}

	private function rra(): array {
		$this->poller(1);
		DB::$config = ['boost_rrd_update_enable' => 'on'];
		DB::$rows   = ['GET_LOCK' => 1, 'RELEASE_LOCK' => 1];

		return ['host_id' => 4, 'local_data_id' => 7, 'hash_id' => 1, 'snmp_query_id' => 3, 'description' => 'Edge', 'data_source_path' => '<path_rra>/old.rrd', 'rrd_path' => '/rra/old.rrd', 'new_rrd_path' => '/rra/nested/new.rrd', 'new_data_source_path' => '<path_rra>/nested/new.rrd'];
	}

	public function testRraRestructure(): void {
		$cmd        = 'rrd:structure-paths';
		$row        = $this->rra();
		DB::$config = ['storage_location' => '1'];
		self::assertStringContainsString('RRDProxy', $this->command(1, $cmd)->errors);
		DB::$config = [];
		self::assertStringContainsString('Booster', $this->command(1, $cmd)->errors);
		DB::$config = ['boost_rrd_update_enable' => 'on'];

		foreach (['--host-id=0' => 'Device ID', '--host-template-id=-1' => 'Template ID', '--host-id=3' => 'proceed'] as $option => $expected) {
			self::assertStringContainsString($expected, $this->command(1, $cmd, $option)->errors);
		}
		DB::$files            = ['/rra/old.rrd', '/rra/bad.txt'];
		$locks                = [0, 1];
		DB::$rows['GET_LOCK'] = static function () use (&$locks) {
			return array_shift($locks) ?? 1;
		};
		DB::$rows['FROM data_template_data'] = array_merge(array_fill(0, 100, ['data_source_path' => '/external/old.rrd', 'rrd_path' => '/external/old.rrd'] + $row), [
			['rrd_path' => '/rra/bad.txt'] + $row, ['new_rrd_path' => '/rra/old.rrd'] + $row, $row]);
		$run = $this->command(0, $cmd, '--proceed', '--host-id=4', '--host-template-id=2');
		self::assertStringContainsString('Renamed:1 Skipped:101 Warnings:1', $run->output);
		self::assertSame([['/rra/old.rrd', '/rra/nested/new.rrd']], DB::$actions);
		self::assertSame([$row['new_data_source_path'], 7], end(DB::$writes)[1]);
	}

	public function testRraFallbackPaths(): void {
		$row                                 = $this->rra();
		DB::$rows['FROM data_template_data'] = [$row];

		foreach (['device' => '/4/3/7.rrd', 'device_dq' => '/4/7.rrd', 'hash_device' => '/1/4/7.rrd', 'hash_device_dq' => '/1/4/3/7.rrd'] as $pattern => $path) {
			DB::$config['extended_paths_type'] = $pattern;
			DB::$files                         = [CACTI_PATH_RRA . $path];
			$this->command(0, 'rrd:structure-paths', '--proceed');
			self::assertSame(DB::$files[0], end(DB::$actions)[0]);
		}
		DB::$files = [CACTI_PATH_RRA . '/edge_7.rrd'];
		$this->command(0, 'rrd:structure-paths', '--proceed');
		self::assertSame(DB::$files[0], end(DB::$actions)[0]);
		DB::$files = [];
		self::assertStringContainsString('Does not exist', $this->command(0, 'rrd:structure-paths', '--proceed')->errors);
	}

	public function testRraFailures(): void {
		$row       = $this->rra();
		DB::$files = ['/rra/old.rrd'];

		foreach (['/rra/unwritable/new.rrd' => 'Make New Directory', '/rra/no-owner/new.rrd' => 'Permissions for Directory', '/rra/no-group/new.rrd' => 'Permissions for Directory', '/rra/no-owner.rrd' => 'Permissions for File', '/rra/new.rrd' => 'Move RRD File'] as $path => $error) {
			DB::$success                         = $path !== '/rra/new.rrd';
			DB::$rows['FROM data_template_data'] = [['new_rrd_path' => $path] + $row];
			self::assertStringContainsString($error, $this->command(1, 'rrd:structure-paths', '--proceed')->errors);
		}
	}

	public function testTemplateAssociations(): void {
		$this->poller(2);
		$graph = ['graph-template:add', '--host-id=7', '--graph-template-id=4'];
		$query = ['data-query:add', '--host-id=7', '--data-query-id=4', '--reindex-method=uptime'];
		$data  = ['data-source:add', '--host-id=7', '--data-template-id=4'];

		foreach ([$graph, $query] as $words) {
			$this->command(0, $words[0], '--list-hosts', '--quiet');
			self::assertSame(['hosts', true], end(DB::$actions));
		}
		$this->command(0, $graph[0], '--list-graph-templates');
		self::assertSame('Traffic', end(DB::$actions));
		$this->command(0, $query[0], '--list-data-queries');
		self::assertSame('Interfaces', end(DB::$actions));
		DB::$rows = ['SELECT hostname' => 'edge', 'SELECT name' => 'Traffic', 'SELECT host_id' => false, 'SELECT dt.id' => 4, 'SELECT id FROM host' => 7];
		self::assertStringContainsString('Success', $this->command(0, ...$graph)->output);
		self::assertContains(['template', 7, 4], DB::$actions);
		self::assertContains(['device_state', 7, true], DB::$actions);
		self::assertStringContainsString('Success', $this->command(0, ...$query)->output);
		self::assertSame([[7, 4], [7, 4, 1]], array_column(DB::$writes, 1));
		self::assertStringContainsString('DS[12]', $this->command(0, ...$data)->output);
		self::assertSame(['push', 7, 12], end(DB::$actions));
		DB::$success = false;

		foreach ([$graph, $query, $data] as $words) {
			self::assertStringContainsString('Failed', $this->command(1, ...$words)->errors);
		}
	}

	public function testAutomationTargets(): void {
		$this->poller(2);
		$cmd      = 'automation:apply-rules';
		DB::$rows = ['SELECT id FROM host' => []];
		self::assertStringContainsString('No devices', $this->command(0, $cmd, '--hostname=edge', '--debug')->output);
		DB::$rows = ['SELECT id FROM host' => [['id' => 7], ['id' => 9]]];
		$run      = $this->command(0, $cmd, '--ids=7 9', '--hostname=edge', '--description=Router', '--debug');
		self::assertStringContainsString('Found 2 devices', $run->output);
		self::assertSame([['automate', 7], ['automate', 9]], array_slice(DB::$actions, -2));

		foreach (['IN (7,9)', 'h.hostname RLIKE', 'h.description RLIKE'] as $fragment) {
			self::assertStringContainsString($fragment, end(DB::$queries));
		}
	}

	public function testTemplateAudit(): void {
		$this->poller(1);
		$cmd      = 'graph-template:audit-inputs';
		DB::$rows = ['SELECT id, column_name' => [['id' => 1, 'column_name' => 'color_id']], 'SELECT gtid' => [], 'SELECT input' => []];
		self::assertStringContainsString('audit passed', $this->command(0, $cmd)->output);
		DB::$rows['SELECT id, column_name'][] = ['id' => 2, 'column_name' => 'absent'];
		self::assertStringContainsString('no changes', $this->command(2, $cmd)->errors);
		self::assertSame([], DB::$writes);
	}

	public function testLegacyRebuildOptions(): void {
		$cmd = 'poller:push-hosts';
		$this->command(1, $cmd);
		DB::$config = ['path_php_binary' => '-bad'];
		$this->command(1, $cmd);
		self::assertSame([], DB::$commands);
		DB::$config = ['path_php_binary' => PHP_BINARY];
		self::assertStringContainsString('Deprecated', $this->command(7, $cmd, '--host-id=7,9', '--debug')->errors);
		self::assertStringContainsString('--host-id=7,9', DB::$commands[0]);
		self::assertStringContainsString('--debug', DB::$commands[0]);

		// the script passed every word on, so the options of rebuild_poller_cache.php are accepted
		$this->command(7, $cmd, '--host-template-id=3', '--data-template-id=4', '--threads=2', '--type=rmaster', '--child=1', '--force', '--quiet');

		foreach (['--host-template-id=3', '--data-template-id=4', '--threads=2', '--type=rmaster', '--child=1', '--force', '--quiet'] as $word) {
			self::assertStringContainsString($word, DB::$commands[1]);
		}
	}

	public function testUnbootstrappedVersions(): void {
		DB::$versionLoaded = false;
		$version           = trim(file_get_contents(dirname(__DIR__, 3) . '/include/cacti_version'));

		foreach (['poller:reindex', 'poller:push-hosts', 'security:refresh-csrf', 'poller:clear-empty-output', 'site:add'] as $cmd) {
			self::assertStringContainsString($version, $this->command(0, $cmd, '--version')->output);
		}
		self::assertStringContainsString('1.2.31', $this->command(0, 'system:version', '--debug')->output);
	}

	public function testSimpleSiteAndUnsupportedColumn(): void {
		$this->poller(1);
		DB::$rows = ['FROM sites' => [], 'SHOW TABLES' => [['table' => 'unsupported']], 'SHOW COLUMNS' => []];
		// without arguments the script printed its help and wrote nothing
		self::assertStringContainsString('usage: cacti site:add', $this->command(0, 'site:add')->output);
		self::assertSame([], DB::$writes);
		$this->command(0, 'site:add', '--name=Main');
		self::assertSame('Main', DB::$writes[0][1][0]);
		self::assertStringContainsString('0 Tables', $this->command(0, 'database:fix-mediumint')->output);
		self::assertCount(1, DB::$writes);
	}

	public function testRraOwnershipNeverFollowsLinks(): void {
		$row                                 = $this->rra();
		DB::$files                           = ['/rra/old.rrd'];
		DB::$rows['FROM data_template_data'] = [['new_rrd_path' => '/rra/linked/new.rrd'] + $row];
		DB::$links                           = ['/rra/linked/external'];

		self::assertStringContainsString('Permissions for Directory', $this->command(1, 'rrd:structure-paths', '--proceed')->errors);
		self::assertSame([['user', '/rra/linked']], DB::$owners);
		self::assertSame([], DB::$actions);
	}

	public function testRraOwnership(): void {
		$row                                 = $this->rra();
		DB::$files                           = ['/rra/old.rrd'];
		DB::$rows['FROM data_template_data'] = [['new_rrd_path' => '/rra/new.rrd'] + $row];
		self::assertStringContainsString('Renamed:1', $this->command(0, 'rrd:structure-paths', '--proceed')->output);
	}

	public function testRemovalPreviewAndSelection(): void {
		$this->poller(2);
		$cmd = 'graph:remove';

		foreach (['--list', '--preserve', '--all', '--quiet', '--graph-id=4', '-h'] as $option) {
			$run = $this->command(1, $cmd, '--force', '--graph-regex=edge', '--graph-regex', $option);
			self::assertStringContainsString("option '--graph-regex' requires an argument", $run->errors);
			self::assertSame([], DB::$queries);
			self::assertSame([], DB::$writes);
			self::assertSame([], DB::$actions);
		}

		foreach ([['--graph-regex='], ['--graph-regex=edge', '--graph-regex=']] as $filters) {
			$run = $this->command(1, $cmd, '--force', ...$filters);
			self::assertStringContainsString('must not be empty', $run->errors);
			self::assertSame([], DB::$queries);
			self::assertSame([], DB::$writes);
		}

		foreach (['--list-hosts' => ['hosts', false], '--list-host-templates' => 'Router', '--list-graph-templates' => 'Traffic'] as $flag => $expected) {
			$this->command(0, $cmd, $flag);
			self::assertSame($expected, end(DB::$actions));
		}
		self::assertStringContainsString('--all', $this->command(1, $cmd)->errors);
		DB::$rows = ['FROM graph_local' => []];
		self::assertStringContainsString('No matching', $this->command(1, $cmd, '--all')->errors);
		DB::$rows = ['FROM graph_local' => static function (array $params) {
			self::assertSame([1, 2, 3, 4, 'edge', 'core'], $params);

			return [['id' => 4, 'title_cache' => 'Traffic']];
		}];
		$args = [$cmd, '--host-id=1', '--host-template-id=2', '--graph-template-id=3', '--graph-id=4', '--graph-regex=edge', '--graph-regex=core'];
		self::assertStringContainsString('--force', $this->command(0, ...$args)->output);
		self::assertStringContainsString("4\tTraffic", $this->command(0, ...[...$args, '--list'])->output);
		self::assertSame('switch', end(DB::$actions));
		self::assertNotContains([[4 => 4], 2], DB::$actions);
		$this->command(0, ...[...$args, '--force', '--preserve']);
		self::assertSame([[4 => 4], 1], end(DB::$actions));
		$this->command(0, ...[...$args, '--force']);
		self::assertSame([[4 => 4], 2], end(DB::$actions));
	}

	public function testTreeCreationAndListings(): void {
		$this->poller(2);
		$cmd = 'tree:add';

		foreach ([['--list-sites'], ['--list-hosts'], ['--list-trees'], ['--list-nodes', '--tree-id=12'], ['--list-graphs', '--host-id=1']] as $args) {
			$this->command(0, $cmd, ...$args);
		}
		self::assertContains(['nodes', 12], DB::$actions);
		self::assertContains(['graphs', 1], DB::$actions);
		$args     = [$cmd, '--type=tree', '--name=Network', '--sort-method=natural'];
		DB::$rows = ['FROM graph_tree' => 12];
		self::assertStringContainsString('already exists', $this->command(1, ...$args)->errors);
		DB::$rows    = ['FROM graph_tree' => false];
		DB::$success = false;
		self::assertStringContainsString('Failed to save', $this->command(1, ...$args)->errors);
		DB::$success = true;
		self::assertStringContainsString('tree-id: (12)', $this->command(0, ...$args)->output);
		self::assertSame(['sort', 12], end(DB::$actions));
	}

	public function testTreeNodeConstraints(): void {
		$this->poller(1);
		$node     = ['tree:add', '--type=node', '--tree-id=12'];
		DB::$rows = ['FROM graph_tree_items' => false, 'FROM graph_tree' => 12, 'FROM graph_local' => []];

		foreach ([
			[['--node-type=header', '--parent-node=9'], 'parent-node'],
			[['--node-type=header'], 'supply a name'],
			[['--node-type=graph'], 'No such graph'],
			[['--node-type=site'], 'No such site'],
			[['--node-type=host'], 'No such host'],
			[['--node-type=host', '--host-id=1', '--host-group-style=3'], 'Host Group Style']
		] as [$options,$expected]) {
			self::assertStringContainsString($expected, $this->command(1, ...[...$node, ...$options])->errors);
		}
		DB::$rows['FROM graph_local'] = [['id' => 4]];

		foreach (['header' => '--name=Traffic', 'site' => '--site-id=7', 'host' => '--host-id=1', 'graph' => '--graph-id=4'] as $type => $option) {
			self::assertStringContainsString('node-id: (15)', $this->command(0, ...[...$node, '--node-type=' . $type, $option])->output);
			self::assertSame(12, end(DB::$actions)[1]);
			// No twelfth argument: api_tree_item_save() returns the id of a node
			// that already exists, which cli/add_tree.php has always reported.
			self::assertCount(11, end(DB::$actions));
		}
		DB::$success = false;
		self::assertStringContainsString('Failed to add', $this->command(1, ...[...$node, '--node-type=site', '--site-id=7'])->errors);
	}

	public function testTemplateImportPreview(): void {
		global $messages,$import_messages;
		$this->poller(2);
		$cmd      = 'template:import';
		DB::$rows = ['FROM data_source_profiles' => 0];
		self::assertStringContainsString('No valid', $this->command(1, $cmd)->errors);
		DB::$rows = ['WHERE id' => 0, 'FROM data_source_profiles' => 5];
		self::assertStringContainsString('no filename', $this->command(1, $cmd)->errors);
		self::assertStringContainsString('not readable', $this->command(1, $cmd, '--filename=absent')->errors);
		$path = tempnam(sys_get_temp_dir(), 'cacti-xml');

		try {
			file_put_contents($path, '<template/>');
			DB::$files = [$path];
			$run       = $this->command(0, $cmd, '--filename=' . $path, '--preview', '--with-profile', '--profile-id=9', '--remove-orphans', '--replace-svalues');
			self::assertStringContainsString('exclusive', $run->errors);
			self::assertStringContainsString('System Default', $run->errors);
			self::assertContains(['<template/>', 5, true, true], DB::$actions);
			self::assertSame(['preview', true], end(DB::$actions));
			$messages        = ['bad' => ['message' => 'invalid template']];
			$import_messages = ['bad'];
			DB::$success     = false;
			self::assertStringContainsString('invalid template', $this->command(1, $cmd, '--filename=' . $path)->errors);
		} finally {
			unlink($path);
		}
	}

	public function testSpikeRemoval(): void {
		$this->poller(1);
		define('Cacti\Console\Command\CACTI_PATH_LIBRARY', dirname(__DIR__, 2) . '/fixtures/Console/Rrd');
		$cmd = 'rrd:remove-spikes';

		foreach (['start', 'end'] as $key) {
			self::assertStringContainsString("outlier $key", $this->command(1, $cmd, "--outlier-$key=invalid")->errors);
		}
		self::assertStringContainsString('Missing RRD', $this->command(1, $cmd)->errors);

		foreach ([2 => 'float', 3 => 'fill', 4 => 'absolute'] as $option => $method) {
			DB::$config = ['spikekill_method' => (string)$option];
			$run        = $this->command(0, $cmd, '--rrdfile=traffic.rrd', '--dryrun');
			self::assertSame($method, json_decode($run->output, true)['method']);
			self::assertFalse(json_decode($run->output, true)['html']);
		}

		// the two options the script has long ignored
		foreach (['--user=1', '-U=1'] as $option) {
			$run = $this->command(0, $cmd, '--rrdfile=traffic.rrd', '--dryrun', $option);
			self::assertStringContainsString('--user and -U are deprecated', $run->errors);
		}
		$run    = $this->command(0, $cmd, '--rrdfile=edge.rrd', '--method=fill', '--avgnan=AVG', '--stddev=2', '--outlier-start=2024-01-01', '--outlier-end=2024-01-02', '--number=3', '--dsfilter=in', '--absmax=40', '--dryrun', '--debug', '--backup', '--html');
		$params = json_decode($run->output, true, flags: JSON_THROW_ON_ERROR);
		self::assertSame('avg', $params['avgnan']);
		self::assertSame('in', $params['filter']);
		self::assertSame('40', $params['max']);
		self::assertSame((string)strtotime('2024-01-02'), $params['end']);

		foreach (['dryrun', 'backup', 'debug', 'html'] as $flag) {
			self::assertTrue($params[$flag]);
		}
	}

	public function testManifestIo(): void {
		$dir = sys_get_temp_dir() . '/cacti-manifest-' . bin2hex(random_bytes(8));
		mkdir($dir . '/include', 0700, true);
		touch($dir . '/include/config.php.dist');

		try {
			$args = ['integrity:md5', '--basedir=' . $dir];
			self::assertStringContainsString('missing', $this->command(5, ...$args)->errors);
			self::assertStringContainsString('Searching', $this->command(0, ...[...$args, '--debug', '--create'])->output);
			self::assertStringContainsString('exists', $this->command(3, ...[...$args, '--create'])->errors);
			file_put_contents($dir . '/.md5sum', "bad line\n");
			self::assertStringContainsString('Failed to parse line 1', $this->command(7, ...$args)->errors);
			DB::$success = false;
			self::assertStringContainsString('Failed to read', $this->command(6, ...$args)->errors);
			self::assertStringContainsString('Failed to write', $this->command(4, ...[...$args, '--create', '--confirm', $dir . '/include'])->errors);
		} finally {
			\CactiFilesystem::remove($dir);
		}
	}

	public function testColdBootstrapSharesGlobalsOnce(): void {
		$root = dirname(__DIR__, 2) . '/fixtures/Console';
		require_once $root . '/ColdBootstrap.php';
		\Cacti\Console\CactiBootstrap::bootCli($root . '/Cold');
		\Cacti\Console\CactiBootstrap::bootCli($root . '/Cold');
		self::assertSame(1, $GLOBALS['consoleBootCount']);
		self::assertSame('console_fixture', $GLOBALS['database_default']);
		self::assertSame([600 => 'Ten minutes'], $GLOBALS['heartbeats']);
		self::assertSame(['name' => 'fixture'], $GLOBALS['fields_data_input_field_edit_1']);
		self::assertSame([0 => 'Fixture ordering'], $GLOBALS['tree_sort_types']);
	}

	public function testUnavailableManifestRoot(): void {
		// The marker was visible at validation time but the root vanished before traversal.
		$file = tempnam(sys_get_temp_dir(), 'cacti-root');

		try {
			DB::$files = [realpath($file) . '/include/config.php.dist'];
			self::assertStringContainsString('not readable', $this->command(6, 'integrity:md5', '--basedir=' . $file)->errors);
		} finally {
			unlink($file);
		}
	}

	public function testAutomationRejectsFailedIdParsing(): void {
		DB::$success = false;
		self::assertStringContainsString('must specify', $this->command(1, 'automation:apply-rules', '--ids=1 2')->errors);
		self::assertSame([],DB::$actions);
	}
}
