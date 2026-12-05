<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Test\CollectorResourceContents;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/lib/poller.php';

define(__NAMESPACE__ . '\\CACTI_PATH_BASE', sys_get_temp_dir());

foreach (['should_ignore_from_replication', 'md5sum_path', 'resource_cache_out', 'cache_in_path', 'update_db_from_path', 'poller_cache_resource_file'] as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', $function, __NAMESPACE__);
}

function read_config_option(string $name) : string {
	return $GLOBALS['resource_settings'][$name] ?? '';
}

function db_fetch_assoc_prepared(string $sql, array $params) : array {
	return $GLOBALS['resource_entries'];
}

function db_fetch_cell_prepared(string $sql, array $params) : string|false {
	if (str_contains($sql, 'SELECT md5sum')) {
		return $GLOBALS['resource_saved'][$params[0]]['md5sum'] ?? false;
	}

	return str_contains($sql, 'SELECT contents') ? $GLOBALS['resource_payloads'][$params[0]] : false;
}

function db_fetch_row_prepared(string $sql, array $params) : array {
	$saved = $GLOBALS['resource_saved'][$params[0]] ?? null;

	return $saved === null ? [] : ['md5sum' => $saved['md5sum'], 'attributes' => $saved['attributes']];
}

function dir(string $path) : \Directory|false {
	return $path === ($GLOBALS['resource_unopenable'] ?? null) ? false : \dir($path);
}

function set_config_option(string $name, string $value) : void {
	$GLOBALS['resource_settings'][$name] = $value;
}

function file_get_contents(string $path) : string|false {
	if ($path === ($GLOBALS['resource_read_failure'] ?? null)) {
		return false;
	}

	if ($path === ($GLOBALS['resource_changed_before_read'] ?? null)) {
		file_put_contents($path, 'new version');
	}

	return \file_get_contents($path);
}

function md5_file(string $path) : string|false {
	if ($path === ($GLOBALS['resource_md5_failure'] ?? null)) {
		return false;
	}

	return \md5_file($path);
}

function is_readable(string $path) : bool {
	if ($path === ($GLOBALS['resource_unreadable'] ?? null)) {
		return false;
	}

	return \is_readable($path);
}

function db_execute_prepared(string $sql, array $params = [], bool $log = true, mixed $db_conn = false) : bool {
	$GLOBALS['resource_writes'] = ($GLOBALS['resource_writes'] ?? 0) + 1;

	if (($GLOBALS['resource_save_failure'] ?? false) || $params[2] === ($GLOBALS['resource_save_failure_path'] ?? null)) {
		return false;
	}

	$GLOBALS['resource_saved'][$params[2]] = [
		'resource_type' => $params[0],
		'md5sum'        => $params[1],
		'path'          => $params[2],
		'update_time'   => $params[3],
		'contents'      => $params[4],
		'attributes'    => $params[5],
	];

	return true;
}

function cacti_log(string $message) : void {
	$GLOBALS['resource_log'][] = $message;
}

test('collector keeps existing files after failed reads or invalid contents and still installs valid empty files', function () : void {
	$directory = 'cacti-resource-' . bin2hex(random_bytes(8));
	$path      = CACTI_PATH_BASE . '/' . $directory;
	mkdir($path);

	$payloads = [1 => false, 2 => '#invalid', 3 => '', 4 => base64_encode('updated'), 5 => ''];

	try {
		$hashes                       = [1 => md5('first'), 2 => md5('second'), 3 => md5(''), 4 => md5('updated'), 5 => md5('nonempty')];
		$GLOBALS['resource_entries']  = [];
		$GLOBALS['resource_payloads'] = $payloads;

		foreach (array_keys($payloads) as $id) {
			file_put_contents("$path/$id.txt", 'previous');
			$GLOBALS['resource_entries'][] = [
				'id' => $id, 'path' => "$directory/$id.txt", 'md5sum' => $hashes[$id], 'attributes' => 0
			];
		}

		resource_cache_out('scripts', ['path' => $path, 'recursive' => false]);
		expect(file_get_contents("$path/1.txt"))->toBe('previous')
			->and(file_get_contents("$path/2.txt"))->toBe('previous')
			->and(file_get_contents("$path/3.txt"))->toBe('')
			->and(file_get_contents("$path/4.txt"))->toBe('updated')
			->and(file_get_contents("$path/5.txt"))->toBe('previous');
	} finally {
		unset($GLOBALS['resource_entries'], $GLOBALS['resource_payloads']);

		foreach (array_keys($payloads) as $id) {
			if (file_exists("$path/$id.txt")) {
				unlink("$path/$id.txt");
			}
		}
		rmdir($path);
	}
});

test('cache-in retries a failed resource read and publishes the digest of the bytes it later reads', function (bool $directory_scan) : void {
	$directory = 'cacti-source-' . bin2hex(random_bytes(8));
	$path      = CACTI_PATH_BASE . '/' . $directory;
	mkdir($path);
	$file = "$path/resource.txt";

	try {
		file_put_contents($file, 'initial version');
		$GLOBALS['resource_read_failure'] = $file;
		$GLOBALS['resource_settings']     = [];
		$GLOBALS['resource_saved']        = [];

		cache_in_path($directory_scan ? $path : $file, 'scripts');
		expect($GLOBALS['resource_saved'])->toBe([])
			->and($GLOBALS['resource_settings'])->toBe([]);

		// The next scan retries the file although nothing changed.
		unset($GLOBALS['resource_read_failure']);

		$GLOBALS['resource_changed_before_read'] = $file;
		cache_in_path($directory_scan ? $path : $file, 'scripts');
		$saved = $GLOBALS['resource_saved']["$directory/resource.txt"];
		expect(base64_decode($saved['contents'], true))->toBe('new version')
			->and($saved['md5sum'])->toBe(md5('new version'));
	} finally {
		unset($GLOBALS['resource_settings'], $GLOBALS['resource_saved'], $GLOBALS['resource_read_failure'], $GLOBALS['resource_changed_before_read']);
		unlink($file);
		rmdir($path);
	}
})->with(['single file' => false, 'directory' => true]);

test('a dangling symlink does not stop its siblings from being cached or updated', function () : void {
	$directory = 'cacti-dangling-' . bin2hex(random_bytes(8));
	$path      = CACTI_PATH_BASE . '/' . $directory;
	mkdir($path);

	try {
		file_put_contents("$path/good.txt", 'version one');
		symlink("$path/missing-target", "$path/broken.txt");
		$GLOBALS['resource_settings'] = [];
		$GLOBALS['resource_saved']    = [];
		$GLOBALS['resource_log']      = [];

		cache_in_path($path, 'scripts');
		expect(base64_decode($GLOBALS['resource_saved']["$directory/good.txt"]['contents'], true))->toBe('version one')
			->and($GLOBALS['resource_saved'])->not->toHaveKey("$directory/broken.txt")
			->and($GLOBALS['resource_settings']['md5dirsum_scripts'])->toBe(md5(md5('version one')))
			->and(implode("\n", $GLOBALS['resource_log']))->toContain("$path/broken.txt");

		file_put_contents("$path/good.txt", 'version two');
		cache_in_path($path, 'scripts');
		expect(base64_decode($GLOBALS['resource_saved']["$directory/good.txt"]['contents'], true))->toBe('version two')
			->and($GLOBALS['resource_settings']['md5dirsum_scripts'])->toBe(md5(md5('version two')));

		file_put_contents("$path/good.txt", 'version three');
		cache_in_path($path, 'scripts');
		expect(base64_decode($GLOBALS['resource_saved']["$directory/good.txt"]['contents'], true))->toBe('version three');
	} finally {
		unset($GLOBALS['resource_settings'], $GLOBALS['resource_saved'], $GLOBALS['resource_log']);
		unlink("$path/broken.txt");
		unlink("$path/good.txt");
		rmdir($path);
	}
});

test('a save that always fails is retried each poll without rewriting the files already saved', function () : void {
	$directory = 'cacti-unsaveable-' . bin2hex(random_bytes(8));
	$path      = CACTI_PATH_BASE . '/' . $directory;
	mkdir("$path/sub", 0755, true);

	try {
		for ($i = 0; $i < 50; $i++) {
			file_put_contents("$path/file$i.txt", "contents $i");
		}

		file_put_contents("$path/sub/large.mib", 'larger than max_allowed_packet');
		$GLOBALS['resource_save_failure_path'] = "$directory/sub/large.mib";
		$GLOBALS['resource_settings']          = [];
		$GLOBALS['resource_saved']             = [];
		$GLOBALS['resource_log']               = [];
		$writes                                = [];

		for ($poll = 1; $poll <= 4; $poll++) {
			$GLOBALS['resource_writes'] = 0;
			cache_in_path($path, 'scripts');
			$writes[] = $GLOBALS['resource_writes'];
		}

		expect($writes)->toBe([51, 1, 1, 1])
			->and($GLOBALS['resource_saved'])->toHaveCount(50)
			->and($GLOBALS['resource_settings'])->not->toHaveKey('md5dirsum_scripts')
			->and(implode("\n", $GLOBALS['resource_log']))->toContain("$path/sub/large.mib");

		// Once the save succeeds, the file is stored without any change to the directory.
		unset($GLOBALS['resource_save_failure_path']);
		$GLOBALS['resource_writes'] = 0;
		cache_in_path($path, 'scripts');
		expect(base64_decode($GLOBALS['resource_saved']["$directory/sub/large.mib"]['contents'], true))->toBe('larger than max_allowed_packet')
			->and($GLOBALS['resource_writes'])->toBe(1)
			->and($GLOBALS['resource_settings']['md5dirsum_scripts'])->toBe(md5sum_path($path));
	} finally {
		unset($GLOBALS['resource_save_failure_path'], $GLOBALS['resource_settings'], $GLOBALS['resource_saved'], $GLOBALS['resource_log'], $GLOBALS['resource_writes']);

		foreach (glob("$path/*.txt") as $file) {
			unlink($file);
		}
		unlink("$path/sub/large.mib");
		rmdir("$path/sub");
		rmdir($path);
	}
});

test('an unreadable nested resource is left out of the checksum and cached once readable', function (string $failure) : void {
	$path = CACTI_PATH_BASE . '/cacti-unreadable-' . bin2hex(random_bytes(8));
	mkdir($path . '/sub', 0755, true);

	try {
		file_put_contents($path . '/sibling.txt', 'sibling');
		file_put_contents($path . '/sub/child.txt', 'nested');
		$GLOBALS['resource_settings'] = [];
		$GLOBALS['resource_saved']    = [];

		$GLOBALS[$failure] = $path . '/sub/child.txt';

		cache_in_path($path, 'scripts');
		expect($GLOBALS['resource_settings']['md5dirsum_scripts'])->toBe(md5sum_path($path))
			->and($GLOBALS['resource_saved'])->toHaveKey(basename($path) . '/sibling.txt');

		if ($failure === 'resource_unreadable') {
			expect($GLOBALS['resource_saved'])->not->toHaveKey(basename($path) . '/sub/child.txt');
		}

		unset($GLOBALS[$failure]);
		cache_in_path($path, 'scripts');
		expect($GLOBALS['resource_settings']['md5dirsum_scripts'])->toBe(md5sum_path($path))
			->and($GLOBALS['resource_saved'][basename($path) . '/sub/child.txt']['md5sum'])->toBe(md5('nested'));
	} finally {
		unset($GLOBALS['resource_md5_failure'], $GLOBALS['resource_unreadable'], $GLOBALS['resource_settings'], $GLOBALS['resource_saved']);
		unlink($path . '/sub/child.txt');
		unlink($path . '/sibling.txt');
		rmdir($path . '/sub');
		rmdir($path);
	}
})->with(['failed hash read' => 'resource_md5_failure', 'unreadable file' => 'resource_unreadable']);

test('a directory that cannot be opened is left out without holding the marker back', function () : void {
	$path = CACTI_PATH_BASE . '/cacti-unopenable-' . bin2hex(random_bytes(8));
	mkdir("$path/sub", 0755, true);

	try {
		file_put_contents("$path/top.txt", 'top');
		file_put_contents("$path/sub/hidden.txt", 'hidden');
		$GLOBALS['resource_settings']   = [];
		$GLOBALS['resource_saved']      = [];
		$GLOBALS['resource_unopenable'] = "$path/sub";

		cache_in_path($path, 'scripts');
		expect($GLOBALS['resource_saved'])->toHaveKey(basename($path) . '/top.txt')
			->and($GLOBALS['resource_saved'])->not->toHaveKey(basename($path) . '/sub/hidden.txt')
			->and($GLOBALS['resource_settings']['md5dirsum_scripts'] ?? null)->toBe(md5sum_path($path));
	} finally {
		unset($GLOBALS['resource_settings'], $GLOBALS['resource_saved'], $GLOBALS['resource_unopenable']);
		unlink("$path/sub/hidden.txt");
		unlink("$path/top.txt");
		rmdir("$path/sub");
		rmdir($path);
	}
});

test('a permission change is saved with the next directory update although the contents match', function () : void {
	$path = CACTI_PATH_BASE . '/cacti-mode-' . bin2hex(random_bytes(8));
	mkdir($path);

	try {
		file_put_contents("$path/script.sh", 'echo');
		file_put_contents("$path/other.txt", 'one');
		chmod("$path/script.sh", 0644);
		$GLOBALS['resource_settings'] = [];
		$GLOBALS['resource_saved']    = [];

		cache_in_path($path, 'scripts');
		chmod("$path/script.sh", 0755);
		file_put_contents("$path/other.txt", 'two');
		clearstatcache();
		cache_in_path($path, 'scripts');

		expect($GLOBALS['resource_saved'][basename($path) . '/script.sh']['attributes'] & 0777)->toBe(0755);
	} finally {
		unset($GLOBALS['resource_settings'], $GLOBALS['resource_saved']);
		unlink("$path/script.sh");
		unlink("$path/other.txt");
		rmdir($path);
	}
});

test('collector skips legacy rows without a checksum and does not warn about them', function () : void {
	$directory = 'cacti-legacy-' . bin2hex(random_bytes(8));
	$path      = CACTI_PATH_BASE . '/' . $directory;
	mkdir($path);

	try {
		file_put_contents("$path/unreadable.txt", 'collector copy');
		$GLOBALS['resource_entries']  = [['id' => 1, 'path' => "$directory/unreadable.txt", 'md5sum' => '', 'attributes' => 0]];
		$GLOBALS['resource_payloads'] = [1 => ''];
		$GLOBALS['resource_log']      = [];

		resource_cache_out('scripts', ['path' => $path, 'recursive' => false]);
		expect(file_get_contents("$path/unreadable.txt"))->toBe('collector copy')
			->and($GLOBALS['resource_log'])->toBe([]);
	} finally {
		unset($GLOBALS['resource_entries'], $GLOBALS['resource_payloads'], $GLOBALS['resource_log']);
		unlink("$path/unreadable.txt");
		rmdir($path);
	}
});

test('a shallow resource digest skips nested files and archive extensions', function () : void {
	$path = CACTI_PATH_BASE . '/cacti-digest-' . bin2hex(random_bytes(8));
	mkdir($path . '/sub', 0755, true);

	try {
		file_put_contents($path . '/file.txt', 'root');
		file_put_contents($path . '/archive.gz', 'excluded');
		file_put_contents($path . '/sub/child.txt', 'nested');
		$before = \md5sum_path($path, true);
		file_put_contents($path . '/sub/child.txt', 'changed');

		expect(\md5sum_path($path, true))->not->toBe($before)
			->and(\md5sum_path($path, false))->toBe(md5(md5('root')))
			->and(\md5sum_path($path . '/missing'))->toBeFalse();
	} finally {
		unlink($path . '/sub/child.txt');
		unlink($path . '/archive.gz');
		unlink($path . '/file.txt');
		rmdir($path . '/sub');
		rmdir($path);
	}
});

test('resources round-trip through the cache database without overwriting files with damaged contents', function () : void {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default, $remote_db_cnn_id, $db_column_type_cache;

	$prior = [$database_sessions, $remote_db_cnn_id, $db_column_type_cache, $config[OPTIONS_CLI] ?? null];
	$db    = new \FakeMySQLPDO();
	$db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$db->exec('CREATE TABLE poller_resource_cache (id INTEGER PRIMARY KEY, path TEXT UNIQUE, resource_type TEXT, md5sum TEXT, update_time TEXT, attributes INT, contents TEXT)');

	$type     = 'resource_' . bin2hex(random_bytes(8));
	$relative = 'cache/' . $type;
	$path     = \CACTI_PATH_BASE . '/' . $relative;
	mkdir($path, 0700);

	try {
		$database_sessions["$database_hostname:$database_port:$database_default"] = $db;
		$remote_db_cnn_id                                                         = $db;
		$config[OPTIONS_CLI]                                                      = ['log_destination' => '0', 'log_verbosity' => '1', 'path_php_binary' => PHP_BINARY];
		$file                                                                     = $path . '/sub/target.txt';
		mkdir($path . '/sub');
		\file_put_contents($file, 'source version');
		\cache_in_path($path, $type);
		$row = $db->query('SELECT path, contents, md5sum FROM poller_resource_cache')->fetch();
		expect($row)->toBe(['path' => $relative . '/sub/target.txt', 'contents' => base64_encode('source version'), 'md5sum' => md5('source version')]);

		// A missing file is skipped, not retried, and its row is kept.
		unlink($file);
		expect(@\update_db_from_path($file, $type))->toBeTrue()
			->and($db->query('SELECT md5sum FROM poller_resource_cache')->fetchColumn())->toBe(md5('source version'));

		\file_put_contents($file, 'collector version');
		$options = ['path' => $path, 'recursive' => true];
		$db->exec("UPDATE poller_resource_cache SET contents='invalid!'");
		\resource_cache_out($type, $options);
		expect(\file_get_contents($file))->toBe('collector version');

		$db->exec("UPDATE poller_resource_cache SET contents=''");
		\resource_cache_out($type, $options);
		expect(\file_get_contents($file))->toBe('collector version');

		$db->prepare('UPDATE poller_resource_cache SET md5sum = ?')->execute([md5('')]);
		\resource_cache_out($type, $options);
		expect(\file_get_contents($file))->toBe('');
	} finally {
		[$database_sessions, $remote_db_cnn_id, $db_column_type_cache, $config[OPTIONS_CLI]] = $prior;

		if ($config[OPTIONS_CLI] === null) {
			unset($config[OPTIONS_CLI]);
		}

		if (is_file($path . '/sub/target.txt')) {
			unlink($path . '/sub/target.txt');
		}

		if (is_dir($path . '/sub')) {
			rmdir($path . '/sub');
		}
		rmdir($path);
	}
});
