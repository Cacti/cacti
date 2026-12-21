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

$called_by_script_server = true;
require_once dirname(__DIR__, 4) . '/scripts/ss_mariadb_mysql.php';

it('returns U when host or username is invalid or missing', function () {
	expect(ss_mariadb_mysql('', '3306', 'cacti', 'secret', 'connections'))->toBe('U');
	expect(ss_mariadb_mysql('db.example/evil', '3306', 'cacti', 'secret', 'connections'))->toBe('U');
	expect(ss_mariadb_mysql('127.0.0.1', '3306', '', 'secret', 'connections'))->toBe('U');
});

it('formats all operational sections with RRD-safe <= 19 char keys', function () {
	$status = [
		'Threads_connected'                 => '42',
		'Threads_running'                   => '5',
		'Max_used_connections'              => '80',
		'Aborted_connects'                  => '3',
		'Aborted_clients'                   => '7',
		'Connection_errors_max_connections' => '1',
		'Threadpool_threads'                => '16',
		'Threadpool_active_threads'         => '4',
		'Threadpool_idle_threads'           => '11',
		'Threadpool_waiting_threads'        => '1',
		'Queries'                           => '12000',
		'Questions'                         => '11500',
		'Slow_queries'                      => '9',
		'Select_full_join'                  => '2',
		'Select_scan'                       => '15',
		'Sort_merge_passes'                 => '4',
		'Com_select'                        => '8000',
		'Com_insert'                        => '2000',
		'Com_update'                        => '1000',
		'Com_delete'                        => '200',
		'Com_replace'                       => '50',
		'Com_commit'                        => '1500',
		'Com_rollback'                      => '12',
		'Innodb_buffer_pool_pages_data'     => '50000',
		'Innodb_buffer_pool_pages_dirty'    => '1200',
		'Innodb_buffer_pool_pages_misc'     => '300',
		'Innodb_buffer_pool_pages_free'     => '14036',
		'Innodb_buffer_pool_pages_total'    => '65536',
		'Innodb_buffer_pool_read_requests'  => '900000',
		'Innodb_buffer_pool_reads'          => '450',
		'Innodb_buffer_pool_wait_free'      => '0',
		'Innodb_os_log_written'             => '1048576',
		'Innodb_log_waits'                  => '0',
		'Innodb_os_log_pending_fsyncs'      => '1',
		'Innodb_os_log_pending_writes'      => '2',
		'Innodb_dblwr_writes'               => '300',
		'Innodb_pages_read'                 => '450',
		'Innodb_pages_written'              => '1200',
		'Innodb_row_lock_current_waits'     => '1',
		'Innodb_row_lock_waits'             => '25',
		'Innodb_row_lock_time'              => '480',
		'Handler_read_key'                  => '50000',
		'Handler_read_next'                 => '90000',
		'Handler_read_rnd_next'             => '2500',
		'Handler_read_rnd'                  => '100',
		'Created_tmp_tables'                => '400',
		'Created_tmp_disk_tables'           => '20',
		'Created_tmp_files'                 => '8',
		'Open_tables'                       => '512',
		'Opened_tables'                     => '600',
		'Open_files'                        => '128',
		'Binlog_bytes_written'              => '2097152',
		'Binlog_cache_use'                  => '900',
		'Binlog_cache_disk_use'             => '3',
		'wsrep_cluster_size'                => '3',
		'wsrep_local_send_queue'            => '0',
		'wsrep_local_recv_queue'            => '1',
		'wsrep_flow_control_paused'         => '0.01',
		'wsrep_local_cert_failures'         => '2',
		'Bytes_received'                    => '4096000',
		'Bytes_sent'                        => '16384000',
	];

	$vars = [
		'max_connections'  => '200',
		'table_open_cache' => '4096',
		'open_files_limit' => '65535',
	];

	$replica = [
		'Replica_IO_Running'    => 'Yes',
		'Replica_SQL_Running'   => 'Yes',
		'Seconds_Behind_Source' => '3',
		'Relay_Log_Space'       => '1048576',
	];

	$innodb = [
		'log_lsn_current'           => 5000000,
		'log_lsn_last_checkpoint'   => 4200000,
		'innodb_checkpoint_max_age' => 67108864,
		'lock_deadlocks'            => 2,
	];

	$all = ss_mariadb_mysql_format($status, $vars, $replica, $innodb, 'all');
	expect($all)->toContain('threads_connected:42')
		->and($all)->toContain('max_connections:200')
		->and($all)->toContain('tp_waiting:1')
		->and($all)->toContain('checkpoint_age:800000')
		->and($all)->toContain('checkpoint_max_age:67108864')
		->and($all)->toContain('deadlocks:2')
		->and($all)->toContain('replica_io_running:1')
		->and($all)->toContain('replica_sql_running:1')
		->and($all)->toContain('seconds_behind:3')
		->and($all)->toContain('wsrep_cluster_sz:3');

	foreach (explode(' ', $all) as $pair) {
		[$key, $val] = explode(':', $pair, 2);
		expect(strlen($key))->toBeLessThanOrEqual(19, "DS key $key exceeds 19 chars");
		expect(is_numeric($val))->toBeTrue("DS value for $key is not numeric: $val");
	}
});

it('handles unknown section and null replication lag safely', function () {
	expect(ss_mariadb_mysql_format([], [], [], [], 'nonexistent'))->toBe('U');

	$rep = ss_mariadb_mysql_format([], [], ['Slave_IO_Running' => 'No', 'Seconds_Behind_Master' => 'NULL'], [], 'replication');
	expect($rep)->toContain('replica_io_running:0')
		->and($rep)->toContain('replica_sql_running:U')
		->and($rep)->toContain('seconds_behind:U');
});

it('keeps unknown status and unavailable replica lag separate from measured zero', function () {
	$missing = ss_mariadb_mysql_format(['Binlog_cache_use' => '0'], [], [], [], 'replication');
	expect($missing)->toContain('seconds_behind:U', 'replica_io_running:U', 'replica_sql_running:U', 'relay_log_space:U')
		->and($missing)->toContain('binlog_cache_use:0', 'binlog_cache_disk:U');

	foreach (['Seconds_Behind_Source', 'Seconds_Behind_Master'] as $key) {
		foreach ([null, '', 'NULL', 'invalid'] as $value) {
			expect(ss_mariadb_mysql_format([], [], [$key => $value], [], 'replication'))->toContain('seconds_behind:U');
		}

		expect(ss_mariadb_mysql_format([], [], [$key => '0'], [], 'replication'))->toContain('seconds_behind:0');
	}

	expect(ss_mariadb_mysql_format([], [], [], [], 'innodb_io'))->toContain('checkpoint_age:U', 'checkpoint_max_age:U');
});

it('fetches kv, replica, and innodb metrics from PDO and handles connection failures', function () {
	expect(ss_mariadb_mysql('127.0.0.1', '1', 'cacti', 'secret', 'connections'))->toBe('U');
	expect(ss_mariadb_mysql('localhost', '99999', 'cacti', 'secret', '', '/nonexistent/mysqld.sock'))->toBe('U');

	$pdo = new class ('sqlite::memory:') extends PDO {
		public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
			if (str_contains($query, 'SHOW GLOBAL STATUS')) {
				return new class extends PDOStatement {
					public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
						return [['Threads_connected', '9'], ['Queries', '42']];
					}
				};
			}

			if (str_contains($query, 'SHOW REPLICA STATUS')) {
				throw new RuntimeException('Unknown syntax');
			}

			if (str_contains($query, 'SHOW SLAVE STATUS')) {
				return new class extends PDOStatement {
					public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
						return ['Slave_IO_Running' => 'Yes', 'Slave_SQL_Running' => 'Yes', 'Seconds_Behind_Master' => '0'];
					}
				};
			}

			if (str_contains($query, 'INNODB_METRICS')) {
				return new class extends PDOStatement {
					public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
						return [['log_lsn_checkpoint_age', '1234'], ['log_max_modified_age_async', '99999']];
					}
				};
			}

			return false;
		}
	};

	$kv      = ss_mariadb_mysql_fetch_kv($pdo, 'SHOW GLOBAL STATUS');
	$replica = ss_mariadb_mysql_fetch_replica($pdo);
	$innodb  = ss_mariadb_mysql_fetch_innodb_metrics($pdo);

	expect($kv)->toBe(['Threads_connected' => '9', 'Queries' => '42'])
		->and($replica)->toBe(['Slave_IO_Running' => 'Yes', 'Slave_SQL_Running' => 'Yes', 'Seconds_Behind_Master' => '0'])
		->and($innodb)->toBe(['log_lsn_checkpoint_age' => 1234.0, 'log_max_modified_age_async' => 99999.0]);

	$formatted = ss_mariadb_mysql_format($kv, [], $replica, $innodb, 'innodb_io');
	expect($formatted)->toContain('checkpoint_age:1234')
		->and($formatted)->toContain('checkpoint_max_age:99999');

	$collected = ss_mariadb_mysql_collect($pdo, 'db.example', 'connections');
	expect($collected)->toContain('threads_connected:9');
});

it('handles invalid socket, query failures, and empty or throwing fallbacks', function () {
	expect(ss_mariadb_mysql('localhost', '3306', 'cacti', 'secret', 'connections', '/tmp/bad;socket'))->toBe('U');
	expect(ss_mariadb_mysql('localhost', '3306', 'cacti', 'secret', 'connections', '/tmp/nonexistent-cacti-test.sock'))->toBe('U');

	$emptyPdo = new class extends PDO {
		public function __construct() {
		}

		public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
			if (str_contains($query, 'SHOW REPLICA') || str_contains($query, 'SHOW SLAVE')) {
				return new class extends PDOStatement {
					public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
						return false;
					}
				};
			}

			return false;
		}
	};

	expect(ss_mariadb_mysql_fetch_kv($emptyPdo, 'SHOW GLOBAL STATUS'))->toBe([])
		->and(ss_mariadb_mysql_fetch_replica($emptyPdo))->toBe([])
		->and(ss_mariadb_mysql_fetch_innodb_metrics($emptyPdo))->toBe([]);

	$throwingPdo = new class extends PDO {
		public function __construct() {
		}

		public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
			throw new RuntimeException('Access denied');
		}
	};

	expect(ss_mariadb_mysql_fetch_replica($throwingPdo))->toBe([])
		->and(ss_mariadb_mysql_fetch_innodb_metrics($throwingPdo))->toBe([])
		->and(ss_mariadb_mysql_collect($throwingPdo, 'db.example', 'all'))->toBe('U');
});

it('ships a valid MariaDB_MySQL device package matching script DS keys and manifest', function () {
	$root    = dirname(__DIR__, 4);
	$pkgFile = $root . '/install/templates/MariaDB_MySQL.xml.gz';
	expect($pkgFile)->toBeFile();

	$raw = gzdecode((string) file_get_contents($pkgFile));
	expect($raw)->toBeString();
	$pkg = simplexml_load_string($raw);
	expect($pkg)->toBeInstanceOf(SimpleXMLElement::class);
	expect((string) $pkg->info->name)->toBe('MariaDB / MySQL Server');

	$embeddedScript = null;
	$embeddedXml    = null;

	foreach ($pkg->files->file as $file) {
		$name = (string) $file->name;
		$data = base64_decode((string) $file->data, true);
		expect($data)->toBeString();

		if ($name === 'scripts/ss_mariadb_mysql.php') {
			$embeddedScript = $data;
		} elseif ($name === 'MariaDB_MySQL.xml') {
			$embeddedXml = $data;
		}
	}

	expect($embeddedScript)->toBe(file_get_contents($root . '/scripts/ss_mariadb_mysql.php'));
	expect($embeddedXml)->toBeString();

	$cacti = simplexml_load_string($embeddedXml);
	expect($cacti)->toBeInstanceOf(SimpleXMLElement::class);

	// Every Data Source Item name must be <= 19 chars and emitted by ss_mariadb_mysql_format()
	$emitted = [];

	foreach (explode(' ', ss_mariadb_mysql_format([], [], [], [], 'all')) as $pair) {
		[$k]          = explode(':', $pair, 2);
		$emitted[$k]  = true;
	}

	foreach ($cacti->children() as $node) {
		if (str_starts_with($node->getName(), 'hash_01')) {
			foreach ($node->items->children() as $dsItem) {
				$dsName = (string) $dsItem->data_source_name;
				expect(strlen($dsName))->toBeLessThanOrEqual(19);
				expect($emitted)->toHaveKey($dsName);
			}
		}
	}

	$manifest = json_decode((string) file_get_contents($root . '/install/templates/package.manifest'), true, 512, JSON_THROW_ON_ERROR);
	$found    = array_values(array_filter($manifest['manifest'], static fn (array $m): bool => ($m['filename'] ?? '') === 'MariaDB_MySQL.xml.gz'));
	expect($found)->toHaveCount(1);
});
