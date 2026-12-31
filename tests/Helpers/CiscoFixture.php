<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
require_once __DIR__ . '/FixtureCoverage.php';

// Run the real collector or CLI with isolated dependencies. Only attribute
// coverage to a production file when its temporary copy is byte-identical.
function cisco_fixture_copy(string $root, string $path): void {
	$source = dirname(__DIR__, 2) . '/' . $path;
	$target = $root . '/' . $path;

	if (!copy($source, $target) || file_get_contents($source) !== file_get_contents($target)) {
		throw new RuntimeException('Could not copy ' . $path);
	}

	$GLOBALS['cacti_fixture_source_map'][realpath($target)] = realpath($source);
}
