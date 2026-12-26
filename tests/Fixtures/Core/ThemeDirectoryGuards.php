<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';

if (!function_exists('xdebug_get_headers')) {
	throw new RuntimeException('Xdebug is required to read the headers a guard sets on the command line');
}

// Every index.php under include/themes only redirects to its parent, so a
// browsed theme directory never lists its stylesheets, fonts or images.
function theme_directory_guard_headers(string $file) : array {
	header_remove();
	http_response_code(200);

	include $file;

	return [xdebug_get_headers(), http_response_code()];
}

$guards = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/include/themes', FilesystemIterator::SKIP_DOTS));
$count  = 0;

foreach ($guards as $file) {
	if ($file->getFilename() !== 'index.php') {
		continue;
	}

	[$headers, $status] = theme_directory_guard_headers($file->getPathname());

	if ($headers !== ['Location:../index.php'] || $status !== 302) {
		throw new RuntimeException(sprintf('%s does not redirect to ../index.php: %s %d', substr($file->getPathname(), strlen($root) + 1), json_encode($headers), $status));
	}

	$count++;
}

if ($count < 30) {
	throw new RuntimeException('Theme directory guards are missing');
}
