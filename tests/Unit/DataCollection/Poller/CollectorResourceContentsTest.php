<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Test\CollectorResourceContents;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

const POLLER_VERBOSITY_MEDIUM = 3;

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', 'cacti_sizeof', __NAMESPACE__);

$poller = dirname(__DIR__, 4) . '/lib/poller.php';
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', 'cacti_normalize_windows_path', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', 'cacti_path_is_within', __NAMESPACE__);
\cacti_fixture_source_function($poller, 'resource_cache_split_relative_parts', __NAMESPACE__);
\cacti_fixture_source_function($poller, 'resource_cache_resolve_path', __NAMESPACE__);
foreach (['should_ignore_from_replication', 'md5sum_path', 'resource_cache_out', 'cache_in_path', 'update_db_from_path', 'poller_cache_resource_file'] as $function) {
	\cacti_fixture_source_function($poller, $function, __NAMESPACE__);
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
	return strpos($sql, 'SELECT contents') !== false ? $GLOBALS['cache_fixture']['payloads'][$params[0]] : false;
}

function sql_save($record, $table) {
	if (!($GLOBALS['cache_fixture']['save_fails'] ?? false)) {
		$GLOBALS['cache_fixture']['saved'][$record['path']] = $record;
	}

	return '1';
}

function db_execute_prepared($sql, $params) {
	if ($GLOBALS['cache_fixture']['save_fails'] ?? false) {
		return false;
	}

	$record = array_combine(['path', 'resource_type', 'md5sum', 'update_time', 'attributes', 'contents'], $params);
	$GLOBALS['cache_fixture']['saved'][$record['path']] = $record;

	return true;
}

function is_readable($path) {
	return ($GLOBALS['cache_fixture']['unreadable'] ?? null) !== $path && \is_readable($path);
}

function md5_file($path) {
	return ($GLOBALS['cache_fixture']['hash_failure'] ?? null) === $path ? false : \md5_file($path);
}

function cacti_log($message) {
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
	$GLOBALS['cache_fixture'] = ['settings' => [], 'saved' => [], 'entries' => [], 'payloads' => []];
});

afterEach(function () {
	$files = new \RecursiveIteratorIterator(
		new \RecursiveDirectoryIterator($this->root . '/files', \FilesystemIterator::SKIP_DOTS),
		\RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ($files as $file) {
		if ($file->isDir()) {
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
	$fixture['payloads'] = [false, '#' . base64_encode('changed'), '', '', base64_encode('updated')];
	$expected = ['', 'changed', 'changed', '', 'updated'];

	foreach ($expected as $id => $bytes) {
		file_put_contents($this->root . "/files/$id.txt", 'previous');
		$fixture['entries'][] = ['id' => $id, 'path' => "files/$id.txt", 'attributes' => 0, 'md5sum' => md5($bytes)];
	}

	resource_cache_out('scripts', ['path' => $this->root . '/files', 'recursive' => true]);

	foreach (['previous', 'previous', 'previous', '', 'updated'] as $id => $bytes) {
		expect(\file_get_contents($this->root . "/files/$id.txt"))->toBe($bytes);
	}
});

test('cache producer retries the read and hashes the same bytes that it saves (#9243)', function ($directory) {
	$fixture = &$GLOBALS['cache_fixture'];
	$file = $this->root . '/files/input.txt';
	$path = $directory ? $this->root : $file;
	file_put_contents($file, 'before');
	$fixture['failed_read'] = $file;
	cache_in_path($path, 'scripts');

	expect($fixture['saved'])->toBe([])->and($fixture['settings'])->toBe([]);
	unset($fixture['failed_read']);

	$fixture['changed_file'] = $file;
	cache_in_path($path, 'scripts');
	$row = $fixture['saved']['files/input.txt'];
	expect(base64_decode($row['contents'], true))->toBe('changed before read')
		->and($row['md5sum'])->toBe(md5('changed before read'));
})->with(['single file' => false, 'recursive directory' => true]);

test('a rejected cache row leaves its directory eligible for retry (#9243)', function () {
	$fixture = &$GLOBALS['cache_fixture'];
	file_put_contents($this->root . '/files/empty.txt', '');
	$fixture['save_fails'] = true;
	cache_in_path($this->root, 'scripts');
	expect($fixture['settings'])->toBe([])->and($fixture['saved'])->toBe([]);

	unset($fixture['save_fails']);
	cache_in_path($this->root, 'scripts');
	expect($fixture['settings']['md5dirsum_scripts'])->toBe(md5sum_path($this->root))
		->and($fixture['saved']['files/empty.txt']['md5sum'])->toBe(md5(''))
		->and($fixture['saved']['files/empty.txt']['contents'])->toBe('');
});

test('incomplete nested directory digests preserve the previous cache marker and retry (#9243)', function ($failure) {
	$fixture = &$GLOBALS['cache_fixture'];
	$path = $this->root . '/files/sub/nested.txt';
	mkdir(dirname($path));
	file_put_contents($path, 'first');
	cache_in_path($this->root, 'scripts');
	$previous = $fixture['settings']['md5dirsum_scripts'];

	file_put_contents($path, 'second');
	$fixture[$failure] = $path;
	expect(md5sum_path($this->root))->toBeFalse();
	cache_in_path($this->root, 'scripts');
	expect($fixture['settings']['md5dirsum_scripts'])->toBe($previous)
		->and($fixture['saved']['files/sub/nested.txt']['contents'])->toBe(base64_encode('first'));

	unset($fixture[$failure]);
	cache_in_path($this->root, 'scripts');
	expect($fixture['settings']['md5dirsum_scripts'])->toBe(md5sum_path($this->root))
		->and($fixture['saved']['files/sub/nested.txt']['contents'])->toBe(base64_encode('second'));
})->with(['unreadable file' => 'unreadable', 'file checksum failure' => 'hash_failure']);

test('collector retries fetching contents when the local directory differs from its expected checksum (#9243)', function () {
	$fixture = &$GLOBALS['cache_fixture'];
	$path = $this->root . '/files/retry.txt';
	file_put_contents($path, 'expected');
	$marker = md5sum_path($this->root . '/files');
	$fixture['settings']['md5dirsum_scripts'] = $marker;
	$fixture['entries'][] = ['id' => 1, 'path' => 'files/retry.txt', 'attributes' => 0, 'md5sum' => md5('expected')];
	file_put_contents($path, 'previous');
	$fixture['payloads'][1] = false;

	$directory = ['path' => $this->root . '/files', 'recursive' => true];
	resource_cache_out('scripts', $directory);
	expect(\file_get_contents($path))->toBe('previous')
		->and($fixture['settings']['md5dirsum_scripts'])->toBe($marker);

	$fixture['payloads'][1] = base64_encode('expected');
	resource_cache_out('scripts', $directory);
	expect(\file_get_contents($path))->toBe('expected')
		->and(md5sum_path($directory['path']))->toBe($marker);
});
