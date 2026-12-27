<?php
/*
 * Use a disposable MariaDB database with the Cacti schema. All test writes
 * use connection-local temporary copies of the application tables.
 */
require_once dirname(__DIR__, 2) . '/lib/database.php';
require_once dirname(__DIR__, 2) . '/lib/rrdcleaner.php';

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	// ->skip() on this hook is checked only after the hook runs, so leave before the setup it guards
	if (!getenv('CACTI_TEST_MYSQL_DSN')) {
		return;
	}
	$this->db = new PDO(getenv('CACTI_TEST_MYSQL_DSN'), getenv('CACTI_TEST_MYSQL_USER'), getenv('CACTI_TEST_MYSQL_PASS'), [
		PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT
	]);
	$this->original                                                           = [$database_sessions, $database_hostname, $database_port, $database_default];
	$database_hostname                                                        = 'rrdclean-test';
	$database_port                                                            = 3306;
	$database_default                                                         = 'rrdclean-test';
	$database_sessions["$database_hostname:$database_port:$database_default"] = $this->db;

	foreach (['data_template_data', 'data_source_purge_temp', 'data_source_purge_action'] as $table) {
		$ddl = $this->db->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM)[1];
		$this->db->exec("SET SESSION sql_mode='NO_ENGINE_SUBSTITUTION'");

		if ($this->db->exec(preg_replace('/^CREATE TABLE/', 'CREATE TEMPORARY TABLE', $ddl)) === false) {
			throw new RuntimeException("Could not isolate $table");
		}
	}

	$this->tmp     = realpath(sys_get_temp_dir()) . '/rrdclean-' . bin2hex(random_bytes(8));
	$this->root    = $this->tmp . '/rra';
	$this->archive = $this->root . '/saved/archive';
	mkdir($this->root, 0700, true);
	$this->original_rra = $config['rra_path'] ?? null;
	$config['rra_path'] = $this->root;
})->skip(fn () => !getenv('CACTI_TEST_MYSQL_DSN'), 'Requires a disposable Cacti database');

afterEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	if (!isset($this->original)) {
		return;
	}
	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->original;
	$config['rra_path']                                                         = $this->original_rra;

	if (isset($this->tmp) && is_dir($this->tmp)) {
		$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

		foreach ($files as $file) {
			if ($file->isLink() || !$file->isDir()) {
				unlink($file->getPathname());
			} else {
				rmdir($file->getPathname());
			}
		}
		rmdir($this->tmp);
	}
});

test('an RRA directory that cannot be read leaves the list unchanged', function (int $mode) {
	file_put_contents($this->root . '/plain.rrd', 'sample');
	$this->db->exec("INSERT INTO data_source_purge_temp (name) VALUES ('earlier.rrd')");
	chmod($this->root, $mode);

	try {
		clearstatcache(true);

		if (is_readable($this->root) && is_executable($this->root)) {
			// Known only after the permission change above, which some users bypass.
			$this->markTestSkipped('Filesystem permissions allow this user to read mode 0000');
		}
		expect(fn () => rrdclean_publish_inventory(rrdclean_local_entries($this->root, $this->archive), $this->root))
			->toThrow(RuntimeException::class, 'RRD directory is unavailable');
		expect($this->db->query('SELECT name FROM data_source_purge_temp')->fetchAll(PDO::FETCH_COLUMN))->toBe(['earlier.rrd']);
	} finally {
		chmod($this->root, 0700);
	}
})->with(['no access' => [0000], 'read only' => [0400]]);

test('a failed traversal or database batch keeps the earlier list and queue', function () {
	$root = $this->root;

	for ($i = 0; $i < 405; $i++) {
		file_put_contents("$root/$i.rrd", '');
	}
	$special = "an operator's file.rrd";
	file_put_contents("$root/$special", 'sample');
	$entries = fn () => rrdclean_local_entries($root, $this->archive);
	$count   = fn () => (int) $this->db->query('SELECT COUNT(*) FROM data_source_purge_temp')->fetchColumn();

	rrdclean_publish_inventory($entries(), $root);
	expect($count())->toBe(406);
	$this->db->exec("INSERT INTO data_source_purge_action (name, action) VALUES ('queued.rrd', 3)");
	$queue  = fn () => $this->db->query('SELECT name FROM data_source_purge_action')->fetchAll(PDO::FETCH_COLUMN);
	$lookup = $this->db->prepare('SELECT size FROM data_source_purge_temp WHERE name=?');
	$lookup->execute([$special]);
	expect((int) $lookup->fetchColumn())->toBe(6);

	$interrupted = function () use ($entries, $count) {
		foreach ($entries() as $i => $entry) {
			if ($i === 400) {
				expect($count())->toBe(406);

				throw new RuntimeException('Interrupted at ' . $entry[0]);
			}

			yield $entry;
		}
	};
	expect(fn () => rrdclean_publish_inventory($interrupted(), $root))->toThrow(RuntimeException::class, 'Interrupted at');
	expect($count())->toBe(406)->and($queue())->toBe(['queued.rrd']);

	// The second batch violates the staging table size constraint under strict mode.
	$this->db->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
	$badBatch = function () use ($entries) {
		yield from $entries();

		yield ['oversized.rrd', -1, time()];
	};
	expect(fn () => rrdclean_publish_inventory($badBatch(), $root))->toThrow(RuntimeException::class, 'batch 2');
	expect($count())->toBe(406)->and($queue())->toBe(['queued.rrd']);

	// The last step fails after both tables were emptied. The transaction brings them back.
	$shortened = function () {
		$this->db->exec('DELETE FROM data_source_purge_temp WHERE CHAR_LENGTH(name) > 8');
		$this->db->exec('ALTER TABLE data_source_purge_temp MODIFY name varchar(8) NOT NULL');

		yield ['much-longer-name.rrd', 1, time()];
	};
	expect(fn () => rrdclean_publish_inventory($shortened(), $root))->toThrow(RuntimeException::class, 'Could not publish');
	expect($count())->toBe(405)->and($queue())->toBe(['queued.rrd']);
	$this->db->exec('ALTER TABLE data_source_purge_temp MODIFY name varchar(128) NOT NULL');

	// A name that the tables cannot hold is left out. It does not stop the scan.
	$this->db->exec("INSERT INTO data_template_data (local_data_id, data_source_path) VALUES (5, '/elsewhere/" . str_repeat('y', 160) . ".rrd')");
	rrdclean_publish_inventory([[str_repeat('x', 125) . '.rrd', 1, time()], ["bad\xff.rrd", 1, time()], ['kept.rrd', 1, time()]], $root);
	expect($this->db->query('SELECT name FROM data_source_purge_temp')->fetchAll(PDO::FETCH_COLUMN))->toBe(['kept.rrd']);
	expect($queue())->toBe([]);
	$this->db->exec('DELETE FROM data_template_data');
	rrdclean_publish_inventory($entries(), $root);
	expect($count())->toBe(406);
});

test('the scan and the maintenance check find the file of a Data Source for every spelling of its path', function (string $path) {
	$root = $this->root;
	$this->db->exec("INSERT INTO data_template_data (local_data_id, data_source_path) VALUES (3, '<path_rra>/another.rrd')");
	$insert = $this->db->prepare('INSERT INTO data_template_data (local_data_id, data_template_id, name_cache, data_source_path) VALUES (17, 4, ?, ?)');
	$insert->execute(['Traffic', str_replace('{root}', $root, $path)]);

	rrdclean_publish_inventory([['h/item.rrd', 6, time()], ['h/other.rrd', 6, time()]], $root);
	expect($this->db->query('SELECT name FROM data_source_purge_temp WHERE in_cacti = 0')->fetchAll(PDO::FETCH_COLUMN))->toBe(['h/other.rrd'])
		->and($this->db->query("SELECT local_data_id, data_template_id, name_cache, size FROM data_source_purge_temp WHERE name = 'h/item.rrd'")->fetch(PDO::FETCH_NUM))
		->toEqual([17, 4, 'Traffic', 6]);
	expect(rrdclean_names_in_use(['h/item.rrd', 'h/other.rrd'], $root))->toBe(['h/item.rrd' => true]);
})->with(['h/item.rrd', '<path_rra>/h/item.rrd', '<path_rra>//h/item.rrd', '<path_rra>/h//item.rrd', '{root}//h/item.rrd', '<path_rra>/h/item.rrd ',
	'<path_rra>/./h/item.rrd', '<path_rra>/H/Item.RRD', 'h\\item.rrd', '<path_rra>/h/item.rrd/']);

test('the maintenance check compares names of different lengths in one query', function () {
	$this->db->exec("INSERT INTO data_template_data (local_data_id, data_source_path) VALUES (1, '<path_rra>/a.rrd'), (2, '<path_rra>/h/größer_name.rrd'), (3, '<path_rra>/ba.rrd')");
	$names = ['a.rrd', 'h/größer_name.rrd', 'größer_name.rrd', 'other/ba.rrd', 'ba.rrd', 'cba.rrd'];
	expect(array_keys(rrdclean_names_in_use($names, $this->root)))->toBe(['a.rrd', 'h/größer_name.rrd', 'ba.rrd']);
});

test('the scan reads more Data Sources than one page holds', function () {
	$this->db->exec("INSERT INTO data_template_data (local_data_id, data_source_path) SELECT seq, CONCAT('<path_rra>//', seq, '.rrd') FROM seq_1_to_12000");
	rrdclean_publish_inventory([['1.rrd', 1, time()], ['5001.rrd', 1, time()], ['12000.rrd', 1, time()], ['12001.rrd', 1, time()]], $this->root);
	expect($this->db->query('SELECT name FROM data_source_purge_temp WHERE in_cacti = 0')->fetchAll(PDO::FETCH_COLUMN))->toBe(['12001.rrd']);
});

test('maintenance finds a differently named link on a later page of Data Sources', function () {
	$root = $this->root;
	file_put_contents("$root/live.rrd", 'sample');
	symlink("$root/live.rrd", "$root/alias.rrd");
	$this->db->exec("INSERT INTO data_template_data (local_data_id, data_source_path) SELECT seq, CONCAT(seq, '.rrd') FROM seq_1_to_5000");
	$this->db->exec("INSERT INTO data_template_data (local_data_id, data_source_path) VALUES (5001, '<path_rra>/alias.rrd')");

	expect(rrdclean_names_in_use(['live.rrd', 'free.rrd'], $root))->toBe(['live.rrd' => true]);
});

test('maintenance can tell a failed query from an unused file', function () {
	expect(rrdclean_names_in_use(['free.rrd'], $this->root))->toBe([]);
	$this->db->exec('ALTER TABLE data_template_data DROP COLUMN data_source_path');
	expect(rrdclean_names_in_use(['free.rrd'], $this->root))->toBeNull();
});
