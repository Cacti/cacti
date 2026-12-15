<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Test\CollectorResourceContents;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

const POLLER_VERBOSITY_MEDIUM = 3;

/**
 * Load a production function into this namespace when the branch has it.
 * Helpers that only some branches carry are optional, so the suite also runs
 * (and fails on behaviour) against a branch without this fix.
 */
function load_source_function($file, $function, $required = true) {
	if ($required || preg_match('/^function ' . preg_quote($function, '/') . '\(/m', \file_get_contents($file))) {
		\cacti_fixture_source_function($file, $function, __NAMESPACE__);
	}
}

$functions = dirname(__DIR__, 4) . '/lib/functions.php';
$poller    = dirname(__DIR__, 4) . '/lib/poller.php';

load_source_function($functions, 'cacti_sizeof');
load_source_function($functions, 'cacti_normalize_windows_path', false);
load_source_function($functions, 'cacti_path_is_within', false);
load_source_function($poller, 'resource_cache_split_relative_parts', false);
load_source_function($poller, 'resource_cache_resolve_path', false);
load_source_function($poller, 'poller_cache_resource_file', false);

foreach (array('should_ignore_from_replication', 'md5sum_path', 'resource_cache_out', 'cache_in_path', 'update_db_from_path') as $function) {
	load_source_function($poller, $function);
}

function read_config_option($name) {
	return $GLOBALS['cache_fixture']['settings'][$name] ?? '';
}

function set_config_option($name, $value) {
	$GLOBALS['cache_fixture']['settings'][$name] = $value;
}

function db_fetch_assoc_prepared($sql, $params) {
	return $GLOBALS['cache_fixture']['entries'];
}

function db_fetch_cell_prepared($sql, $params) {
	$fixture = &$GLOBALS['cache_fixture'];

	if (strpos($sql, 'SELECT contents') !== false) {
		return $fixture['payloads'][$params[0]];
	}

	if (isset($fixture['saved'][$params[0]])) {
		return strpos($sql, 'SELECT md5sum') !== false ? $fixture['saved'][$params[0]]['md5sum'] : $params[0];
	}

	return false;
}

function db_fetch_row_prepared($sql, $params) {
	$saved = $GLOBALS['cache_fixture']['saved'][$params[0]] ?? null;

	return $saved === null ? array() : array('md5sum' => $saved['md5sum'], 'attributes' => $saved['attributes']);
}

function dir($path) {
	return ($GLOBALS['cache_fixture']['unopenable'] ?? null) === $path ? false : \dir($path);
}

/* The cache row write: sql_save() before this fix, a bound upsert after it. */
function cache_fixture_save($record) {
	$fixture = &$GLOBALS['cache_fixture'];
	$fixture['writes']++;

	if (($fixture['save_fails'] ?? null) === true || ($fixture['save_fails'] ?? null) === $record['path']) {
		return false;
	}

	$fixture['saved'][$record['path']] = $record;

	return true;
}

function sql_save($record, $table) {
	return cache_fixture_save($record) ? '1' : false;
}

function db_execute_prepared($sql, $params) {
	return cache_fixture_save(array_combine(array('path', 'resource_type', 'md5sum', 'update_time', 'attributes', 'contents'), $params));
}

function is_readable($path) {
	return ($GLOBALS['cache_fixture']['unreadable'] ?? null) !== $path && \is_readable($path);
}

function md5_file($path) {
	return ($GLOBALS['cache_fixture']['hash_failure'] ?? null) === $path ? false : \md5_file($path);
}

function cacti_log($message) {
	$GLOBALS['cache_fixture']['log'][] = $message;
}

function file_get_contents($path) {
	if (($GLOBALS['cache_fixture']['failed_read'] ?? null) === $path) {
		return false;
	}

	if (($GLOBALS['cache_fixture']['changed_file'] ?? null) === $path) {
		file_put_contents($path, 'changed before read');
	}

	return \file_get_contents($path);
}

beforeEach(function () {
	$this->old_config = $GLOBALS['config'] ?? null;
	$this->root = sys_get_temp_dir() . '/cacti-resource-' . bin2hex(random_bytes(8));
	mkdir($this->root . '/files', 0700, true);
	$GLOBALS['config']['base_path'] = $this->root;
	$GLOBALS['cache_fixture'] = array('settings' => array(), 'saved' => array(), 'entries' => array(), 'payloads' => array(), 'log' => array(), 'writes' => 0);
});

afterEach(function () {
	$files = new \RecursiveIteratorIterator(
		new \RecursiveDirectoryIterator($this->root . '/files', \FilesystemIterator::SKIP_DOTS),
		\RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ($files as $file) {
		if ($file->isDir() && !$file->isLink()) {
			rmdir($file->getPathname());
		} else {
			unlink($file->getPathname());
		}
	}
	rmdir($this->root . '/files');
	rmdir($this->root);
	if ($this->old_config === null) {
		unset($GLOBALS['config']);
	} else {
		$GLOBALS['config'] = $this->old_config;
	}
	unset($GLOBALS['cache_fixture']);
});

test('collector preserves an existing file after a failed or damaged read and installs verified empty and nonempty files (#9243)', function () {
	$fixture = &$GLOBALS['cache_fixture'];
	$fixture['payloads'] = array(false, '#' . base64_encode('changed'), '', '', base64_encode('updated'));
	$expected = array('', 'changed', 'changed', '', 'updated');

	foreach ($expected as $id => $bytes) {
		file_put_contents($this->root . "/files/$id.txt", 'previous');
		$fixture['entries'][] = array('id' => $id, 'path' => "files/$id.txt", 'attributes' => 0, 'md5sum' => md5($bytes)); // NOSONAR: content checksum fixture, not a security control
	}

	resource_cache_out('scripts', array('path' => $this->root . '/files', 'recursive' => true));

	foreach (array('previous', 'previous', 'previous', '', 'updated') as $id => $bytes) {
		expect(\file_get_contents($this->root . "/files/$id.txt"))->toBe($bytes);
	}
});

test('collector creates a missing directory inside Cacti and ignores paths that leave it', function () {
	$fixture = &$GLOBALS['cache_fixture'];
	$paths   = array('files/new/deep/a.txt', 'files/../../' . basename($this->root) . '-outside.txt', '/files/b.txt', 'files//c.txt', 'C:/files/d.txt');
	$cwd     = getcwd();

	foreach ($paths as $id => $path) {
		$fixture['payloads'][$id] = base64_encode('new');
		$fixture['entries'][]     = array('id' => $id, 'path' => $path, 'attributes' => 0, 'md5sum' => md5('new')); // NOSONAR: content checksum fixture, not a security control
	}

	/* the working directory is not always the Cacti directory */
	mkdir($this->root . '/files/elsewhere', 0700);
	chdir($this->root . '/files/elsewhere');

	try {
		resource_cache_out('scripts', array('path' => $this->root . '/files', 'recursive' => true));
	} finally {
		chdir($cwd);
	}

	$outside = file_exists($this->root . '-outside.txt');

	if ($outside) {
		unlink($this->root . '-outside.txt');
	}

	expect(\file_get_contents($this->root . '/files/new/deep/a.txt'))->toBe('new')
		->and($outside)->toBeFalse()
		->and(file_exists($this->root . '/files/b.txt'))->toBeFalse()
		->and(file_exists($this->root . '/files/c.txt'))->toBeFalse()
		->and(glob($this->root . '/files/elsewhere/*'))->toBe(array());
});

test('cache producer retries a failed read and stores the checksum of the bytes it saves (#9243)', function ($directory) {
	$fixture = &$GLOBALS['cache_fixture'];
	$file = $this->root . '/files/input.txt';
	$path = $directory ? $this->root : $file;
	file_put_contents($file, 'before');
	$fixture['failed_read'] = $file;
	cache_in_path($path, 'scripts');

	expect($fixture['saved'])->toBe(array())->and($fixture['settings'])->toBe(array());

	// The next scan retries the file although nothing changed.
	unset($fixture['failed_read']);
	$fixture['changed_file'] = $file;
	cache_in_path($path, 'scripts');
	$row = $fixture['saved']['files/input.txt'];
	expect(base64_decode($row['contents'], true))->toBe('changed before read')
		->and($row['md5sum'])->toBe(md5('changed before read')); // NOSONAR: content checksum, not a security control
})->with(array('single file' => false, 'recursive directory' => true));

test('a save that failed once is retried on the next scan without another change (#9243)', function () {
	$fixture = &$GLOBALS['cache_fixture'];
	file_put_contents($this->root . '/files/empty.txt', '');
	file_put_contents($this->root . '/files/steady.txt', 'steady');
	$fixture['save_fails'] = 'files/empty.txt';
	cache_in_path($this->root, 'scripts');
	expect($fixture['settings'])->toBe(array())
		->and($fixture['saved'])->toHaveKey('files/steady.txt')
		->and($fixture['saved'])->not->toHaveKey('files/empty.txt')
		->and(implode("\n", $fixture['log']))->toContain('empty.txt');

	unset($fixture['save_fails']);
	cache_in_path($this->root, 'scripts');
	expect($fixture['settings']['md5dirsum_scripts'])->toBe(md5sum_path($this->root))
		->and($fixture['saved']['files/empty.txt']['md5sum'])->toBe(md5('')) // NOSONAR: content checksum, not a security control
		->and($fixture['saved']['files/empty.txt']['contents'])->toBe('');
});

test('a save that keeps failing costs one write per scan instead of rewriting the directory (#9243)', function () {
	$fixture = &$GLOBALS['cache_fixture'];
	mkdir($this->root . '/files/sub');

	for ($i = 0; $i < 50; $i++) {
		file_put_contents($this->root . "/files/file$i.txt", "contents $i");
	}

	file_put_contents($this->root . '/files/sub/large.mib', 'larger than max_allowed_packet');
	$fixture['save_fails'] = 'files/sub/large.mib';
	$writes = array();

	for ($poll = 1; $poll <= 4; $poll++) {
		$fixture['writes'] = 0;
		cache_in_path($this->root, 'scripts');
		$writes[] = $fixture['writes'];
	}

	expect($writes)->toBe(array(51, 1, 1, 1))
		->and($fixture['saved'])->toHaveCount(50)
		->and($fixture['settings'])->not->toHaveKey('md5dirsum_scripts');

	unset($fixture['save_fails']);
	cache_in_path($this->root, 'scripts');
	expect(base64_decode($fixture['saved']['files/sub/large.mib']['contents'], true))->toBe('larger than max_allowed_packet')
		->and($fixture['settings']['md5dirsum_scripts'])->toBe(md5sum_path($this->root));
});

test('a dangling symlink does not stop its siblings from being cached or updated (#9243)', function () {
	$fixture = &$GLOBALS['cache_fixture'];
	file_put_contents($this->root . '/files/good.txt', 'version one');
	symlink($this->root . '/files/missing-target', $this->root . '/files/broken.txt');

	cache_in_path($this->root, 'scripts');
	expect(base64_decode($fixture['saved']['files/good.txt']['contents'], true))->toBe('version one')
		->and($fixture['saved'])->not->toHaveKey('files/broken.txt')
		->and(implode("\n", $fixture['log']))->toContain('broken.txt');

	foreach (array('version two', 'version three') as $version) {
		file_put_contents($this->root . '/files/good.txt', $version);
		cache_in_path($this->root, 'scripts');
		expect(base64_decode($fixture['saved']['files/good.txt']['contents'], true))->toBe($version)
			->and($fixture['settings']['md5dirsum_scripts'])->toBe(md5sum_path($this->root));
	}
});

test('an unreadable or unhashable nested file is left out of the checksum and cached once readable (#9243)', function ($failure) {
	$fixture = &$GLOBALS['cache_fixture'];
	$path = $this->root . '/files/sub/nested.txt';
	mkdir(dirname($path));
	file_put_contents($this->root . '/files/sibling.txt', 'sibling');
	file_put_contents($path, 'nested');
	$fixture[$failure] = $path;

	cache_in_path($this->root, 'scripts');
	expect($fixture['settings']['md5dirsum_scripts'])->toBe(md5sum_path($this->root))
		->and($fixture['saved'])->toHaveKey('files/sibling.txt');

	unset($fixture[$failure]);
	cache_in_path($this->root, 'scripts');
	expect($fixture['settings']['md5dirsum_scripts'])->toBe(md5sum_path($this->root))
		->and($fixture['saved']['files/sub/nested.txt']['contents'])->toBe(base64_encode('nested'));
})->with(array('unreadable file' => 'unreadable', 'file checksum failure' => 'hash_failure'));

test('a directory that cannot be opened is left out without holding the marker back (#9243)', function () {
	$fixture = &$GLOBALS['cache_fixture'];
	mkdir($this->root . '/files/sub');
	file_put_contents($this->root . '/files/top.txt', 'top');
	file_put_contents($this->root . '/files/sub/hidden.txt', 'hidden');
	$fixture['unopenable'] = $this->root . '/files/sub';

	cache_in_path($this->root, 'scripts');
	expect($fixture['saved'])->toHaveKey('files/top.txt')
		->and($fixture['saved'])->not->toHaveKey('files/sub/hidden.txt')
		->and($fixture['settings']['md5dirsum_scripts'] ?? null)->toBe(md5sum_path($this->root));
});

test('a permission change is saved with the next directory update although the contents match (#9243)', function () {
	$fixture = &$GLOBALS['cache_fixture'];
	file_put_contents($this->root . '/files/script.sh', 'echo');
	file_put_contents($this->root . '/files/other.txt', 'one');
	chmod($this->root . '/files/script.sh', 0600);

	cache_in_path($this->root, 'scripts');
	chmod($this->root . '/files/script.sh', 0700);
	file_put_contents($this->root . '/files/other.txt', 'two');
	clearstatcache();
	cache_in_path($this->root, 'scripts');

	expect($fixture['saved']['files/script.sh']['attributes'] & 0777)->toBe(0700);
});

test('collector skips legacy rows without a checksum and does not warn about them (#9243)', function () {
	$fixture = &$GLOBALS['cache_fixture'];
	file_put_contents($this->root . '/files/unreadable.txt', 'collector copy');
	$fixture['entries'][] = array('id' => 1, 'path' => 'files/unreadable.txt', 'attributes' => 0, 'md5sum' => '');
	$fixture['payloads'][1] = '';

	resource_cache_out('scripts', array('path' => $this->root . '/files', 'recursive' => true));
	expect(\file_get_contents($this->root . '/files/unreadable.txt'))->toBe('collector copy')
		->and($fixture['log'])->toBe(array());
});

test('collector retries fetching contents when the local directory differs from its expected checksum (#9243)', function () {
	$fixture = &$GLOBALS['cache_fixture'];
	$path = $this->root . '/files/retry.txt';
	file_put_contents($path, 'expected');
	$marker = md5sum_path($this->root . '/files');
	$fixture['settings']['md5dirsum_scripts'] = $marker;
	$fixture['entries'][] = array('id' => 1, 'path' => 'files/retry.txt', 'attributes' => 0, 'md5sum' => md5('expected')); // NOSONAR: content checksum fixture, not a security control
	file_put_contents($path, 'previous');
	$fixture['payloads'][1] = false;

	$directory = array('path' => $this->root . '/files', 'recursive' => true);
	resource_cache_out('scripts', $directory);
	expect(\file_get_contents($path))->toBe('previous')
		->and($fixture['settings']['md5dirsum_scripts'])->toBe($marker);

	$fixture['payloads'][1] = base64_encode('expected');
	resource_cache_out('scripts', $directory);
	expect(\file_get_contents($path))->toBe('expected')
		->and(md5sum_path($directory['path']))->toBe($marker);
});

test('collector keeps working PHP after a lint failure and installs the corrected script on retry', function () {
	$fixture = &$GLOBALS['cache_fixture'];
	$fixture['settings']['path_php_binary'] = PHP_BINARY;
	$directory = array('path' => $this->root . '/files', 'recursive' => true);
	$script = $this->root . '/files/first.php';
	file_put_contents($script, '<?php return 1;');

	// Both payloads have valid checksums. Only the PHP linter should reject the first.
	foreach (array('<?php return (', '<?php return 2;') as $id => $bytes) {
		$path = $id === 0 ? 'files/first.php' : 'files/second.php';
		$fixture['payloads'][$id] = base64_encode($bytes);
		$fixture['entries'][] = array('id' => $id, 'path' => $path, 'attributes' => 0, 'md5sum' => md5($bytes)); // NOSONAR: content checksum fixture
	}

	resource_cache_out('scripts', $directory);

	expect(\file_get_contents($script))->toBe('<?php return 1;')
		->and(\file_get_contents($this->root . '/files/second.php'))->toBe('<?php return 2;')
		->and(implode("\n", $fixture['log']))->toContain($script, 'checking syntax');

	$fixed = '<?php return 3;';
	$fixture['payloads'][0] = base64_encode($fixed);
	$fixture['entries'][0]['md5sum'] = md5($fixed); // NOSONAR: content checksum fixture
	resource_cache_out('scripts', $directory);

	expect(\file_get_contents($script))->toBe($fixed);
});
