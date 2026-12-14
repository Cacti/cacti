<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Use a disposable MariaDB database with the Cacti schema. All test writes
 * use connection-local temporary copies of the application tables.
 */
require_once dirname(__DIR__, 2) . '/lib/database.php';
require_once dirname(__DIR__, 2) . '/lib/rrdcleaner.php';

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	if (!getenv('CACTI_TEST_MYSQL_DSN')) {
		$this->markTestSkipped('Requires a disposable Cacti database');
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
	$this->original_config = $config;
	$config                = array_merge($config, ['rra_path' => $this->root, 'base_path' => $this->tmp, 'cacti_server_os' => 'unix']);
});

afterEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	if (!isset($this->original)) {
		return;
	}
	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->original;
	$config                                                                     = $this->original_config;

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

test('local discovery streams only the eligible files and prunes the configured archive', function () {
	$root = $this->root;

	foreach (['saved/archive', 'saved/archive-old', 'other/archive', '.hidden', 'nested', 'example.rrd'] as $dir) {
		mkdir("$root/$dir", 0700, true);
	}
	$expected = ['plain.rrd', "nested/host's file.rrd", '.hidden/counter.rrd', 'other/archive/valid.rrd', 'saved/archive-old/valid.rrd'];

	foreach (array_merge($expected, ['other.txt', 'notsuffixrrd', 'saved/archive/excluded.rrd']) as $name) {
		file_put_contents("$root/$name", 'sample');
		touch("$root/$name", 1700000000);
	}
	mkdir($this->tmp . '/outside');
	file_put_contents($this->tmp . '/outside/external.rrd', 'outside');
	symlink($this->tmp . '/outside', "$root/linkdir");
	symlink($this->tmp . '/outside/external.rrd', "$root/linkfile.rrd");

	foreach ([$this->archive, 'rra/saved/archive'] as $configured) {
		$rows  = iterator_to_array(rrdclean_local_entries($root, rrdclean_archive_path($root, $configured, $this->tmp)), false);
		$names = array_column($rows, 0);
		sort($names);
		sort($expected);
		expect($names)->toBe($expected);

		foreach ($rows as [, $size, $mtime]) {
			expect($size)->toBe(6)->and($mtime)->toBe(1700000000);
		}
	}
});

test('a subdirectory that cannot be read is left out and the scan continues', function () {
	$root = $this->root;

	foreach (['closed', 'unsearchable', 'nested'] as $dir) {
		mkdir("$root/$dir", 0700);
		file_put_contents("$root/$dir/item.rrd", 'sample');
	}
	file_put_contents("$root/plain.rrd", 'sample');
	chmod("$root/closed", 0000);
	chmod("$root/unsearchable", 0400);

	try {
		clearstatcache(true);

		if (is_readable("$root/closed")) {
			$this->markTestSkipped('Filesystem permissions allow this user to read mode 0000');
		}
		rrdclean_publish_inventory(rrdclean_local_entries($root, $this->archive));
		expect($this->db->query('SELECT name FROM data_source_purge_temp ORDER BY name')->fetchAll(PDO::FETCH_COLUMN))
			->toBe(['nested/item.rrd', 'plain.rrd']);
	} finally {
		chmod("$root/closed", 0700);
		chmod("$root/unsearchable", 0700);
	}
});

test('an RRA directory that cannot be read publishes nothing', function (int $mode) {
	file_put_contents($this->root . '/plain.rrd', 'sample');
	chmod($this->root, $mode);

	try {
		clearstatcache(true);

		if (is_readable($this->root) && is_executable($this->root)) {
			$this->markTestSkipped('Filesystem permissions allow this user to read mode 0000');
		}
		expect(fn () => rrdclean_publish_inventory(rrdclean_local_entries($this->root, $this->archive)))
			->toThrow(RuntimeException::class, 'RRD directory is unavailable');
		expect((int) $this->db->query('SELECT COUNT(*) FROM data_source_purge_temp')->fetchColumn())->toBe(0);
	} finally {
		chmod($this->root, 0700);
	}
})->with(['no access' => [0000], 'read only' => [0400]]);

test('a failed traversal or database batch cannot publish cleanup candidates', function () {
	$root = $this->root;

	for ($i = 0; $i < 405; $i++) {
		file_put_contents("$root/$i.rrd", '');
	}
	$special = "an operator's file.rrd";
	file_put_contents("$root/$special", 'sample');
	$entries = fn () => rrdclean_local_entries($root, $this->archive);
	$count   = fn () => (int) $this->db->query('SELECT COUNT(*) FROM data_source_purge_temp')->fetchColumn();

	rrdclean_publish_inventory($entries());
	expect($count())->toBe(406);
	$lookup = $this->db->prepare('SELECT size FROM data_source_purge_temp WHERE name=?');
	$lookup->execute([$special]);
	expect((int) $lookup->fetchColumn())->toBe(6);

	$interrupted = function () use ($entries, $count) {
		foreach ($entries() as $i => $entry) {
			if ($i === 400) {
				expect($count())->toBe(0);

				throw new RuntimeException('Interrupted at ' . $entry[0]);
			}

			yield $entry;
		}
	};
	expect(fn () => rrdclean_publish_inventory($interrupted()))->toThrow(RuntimeException::class, 'Interrupted at');
	expect($count())->toBe(0);

	// The second batch violates the staging table size constraint under strict mode.
	$this->db->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
	$badBatch = function () use ($entries) {
		yield from $entries();

		yield ['oversized.rrd', -1, time()];
	};
	expect(fn () => rrdclean_publish_inventory($badBatch()))->toThrow(RuntimeException::class, 'batch 2');
	expect($count())->toBe(0);
	$this->db->exec('INSERT INTO data_source_purge_action (name, action)
		SELECT name, 3 FROM data_source_purge_temp WHERE in_cacti=0');
	expect((int) $this->db->query('SELECT COUNT(*) FROM data_source_purge_action')->fetchColumn())->toBe(0);

	// A name that the tables cannot hold is left out. It does not stop the scan.
	$this->db->exec("INSERT INTO data_template_data (local_data_id, data_source_path) VALUES (5, '/elsewhere/" . str_repeat('y', 160) . ".rrd')");
	rrdclean_publish_inventory([[str_repeat('x', 125) . '.rrd', 1, time()], ["bad\xff.rrd", 1, time()], ['kept.rrd', 1, time()]]);
	expect($this->db->query('SELECT name FROM data_source_purge_temp')->fetchAll(PDO::FETCH_COLUMN))->toBe(['kept.rrd']);
	$this->db->exec('DELETE FROM data_template_data');
	rrdclean_publish_inventory($entries());
	expect($count())->toBe(406);
});

test('local cleanup rechecks the queued source and the archive destination', function () {
	$root    = $this->root;
	$archive = $this->archive;
	mkdir("$root/nested", 0700);
	mkdir($this->tmp . '/outside', 0700);
	file_put_contents($this->tmp . '/outside/keep.rrd', 'outside');
	$file = "$root/nested/item.rrd";
	file_put_contents($file, 'sample');
	rrdclean_publish_inventory(rrdclean_local_entries($root, $archive));
	$this->db->exec('INSERT INTO data_source_purge_action (name, action) SELECT name, 3 FROM data_source_purge_temp WHERE in_cacti=0');
	$row   = $this->db->query('SELECT name, action FROM data_source_purge_action')->fetch(PDO::FETCH_ASSOC);
	$apply = fn () => rrdclean_apply_local_action("$root/" . $row['name'], $root, $archive, (int) $row['action']);

	unlink($file);
	symlink($this->tmp . '/outside/keep.rrd', $file);
	expect($apply())->toBeFalse()->and(rrdclean_apply_local_action($file, $root, $archive, 1))->toBeFalse()
		->and(is_link($file))->toBeTrue()->and(is_dir($archive))->toBeFalse();
	unlink($file);
	file_put_contents($file, 'sample');
	mkdir($archive, 0700, true);
	symlink($this->tmp . '/outside', "$archive/nested");
	expect($apply())->toBeFalse()->and(file_get_contents($file))->toBe('sample')
		->and(file_exists($this->tmp . '/outside/item.rrd'))->toBeFalse();
	unlink("$archive/nested");
	symlink($this->tmp . '/absent', "$archive/nested");
	expect($apply())->toBeFalse()->and(file_exists($this->tmp . '/absent'))->toBeFalse();
	unlink("$archive/nested");

	expect($apply())->toBeTrue()->and(file_exists($file))->toBeFalse()
		->and(file_get_contents("$archive/nested/item.rrd"))->toBe('sample')
		->and(rrdclean_apply_local_action("$archive/nested/item.rrd", $root, $archive, 1))->toBeFalse();
	file_put_contents($file, 'delete');
	$this->db->exec("INSERT INTO data_template_data (local_data_id, data_source_path) VALUES (17, '<path_rra>/nested/item.rrd')");
	expect(rrdclean_names_in_use(['nested/item.rrd', 'nested/other.rrd'], $root))->toBe(['nested/item.rrd' => true]);
	$this->db->exec('DELETE FROM data_template_data WHERE local_data_id=17');
	expect(rrdclean_names_in_use(['nested/item.rrd'], $root))->toBe([]);
	expect(rrdclean_apply_local_action($file, $root, $archive, 1))->toBeTrue()
		->and(file_exists($file))->toBeFalse()->and(file_get_contents($this->tmp . '/outside/keep.rrd'))->toBe('outside');
});

test('local cleanup works when the RRA directory and the archive are reached through symlinks', function () {
	$volume = $this->tmp . '/volume';
	mkdir("$volume/rra/nested", 0700, true);
	mkdir("$volume/archive", 0700, true);
	mkdir($this->tmp . '/outside', 0700);
	rmdir($this->root);
	symlink("$volume/rra", $this->root);
	symlink("$volume/archive", $this->tmp . '/archive-link');
	$root    = $this->root;
	$archive = $this->tmp . '/archive-link';

	foreach (['remove.rrd', 'nested/move.rrd', 'nested/kept.rrd'] as $name) {
		file_put_contents("$root/$name", $name);
	}

	rrdclean_publish_inventory(rrdclean_local_entries($root, $archive));
	$names = $this->db->query('SELECT name FROM data_source_purge_temp WHERE in_cacti=0 ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
	expect($names)->toBe(['nested/kept.rrd', 'nested/move.rrd', 'remove.rrd']);

	expect(rrdclean_apply_local_action("$root/remove.rrd", $root, $archive, 1))->toBeTrue()
		->and(file_exists("$volume/rra/remove.rrd"))->toBeFalse()
		->and(rrdclean_apply_local_action("$root/nested/move.rrd", $root, $archive, 3))->toBeTrue()
		->and(file_get_contents("$volume/archive/nested/move.rrd"))->toBe('nested/move.rrd')
		->and(file_exists("$volume/rra/nested/move.rrd"))->toBeFalse();

	// A Data Source can name its file by the configured path or by the resolved one.
	foreach (["$root/nested/kept.rrd", "$volume/rra/nested/kept.rrd"] as $path) {
		$this->db->exec('INSERT INTO data_template_data (local_data_id, data_source_path) VALUES (23, ' . $this->db->quote($path) . ')');
		expect(rrdclean_names_in_use(['nested/kept.rrd'], $root))->toBe(['nested/kept.rrd' => true]);
		$this->db->exec('DELETE FROM data_template_data WHERE local_data_id=23');
	}

	// Links below the resolved directories are still refused.
	file_put_contents($this->tmp . '/outside/keep.rrd', 'outside');
	symlink($this->tmp . '/outside/keep.rrd', "$root/link.rrd");
	symlink($this->tmp . '/outside', "$root/linkdir");
	symlink($this->tmp . '/outside', "$volume/archive/redirected");
	mkdir("$root/redirected", 0700);
	file_put_contents("$root/redirected/item.rrd", 'item');
	expect(rrdclean_apply_local_action("$root/link.rrd", $root, $archive, 1))->toBeFalse()
		->and(rrdclean_apply_local_action("$root/linkdir/keep.rrd", $root, $archive, 1))->toBeFalse()
		->and(rrdclean_apply_local_action("$root/redirected/item.rrd", $root, $archive, 3))->toBeFalse()
		->and(file_get_contents($this->tmp . '/outside/keep.rrd'))->toBe('outside')
		->and(file_exists($this->tmp . '/outside/item.rrd'))->toBeFalse()
		->and(file_get_contents("$root/redirected/item.rrd"))->toBe('item');
});
