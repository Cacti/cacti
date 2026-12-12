<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The upgrade chain (cli/upgrade_database.php and lib/installer.php) walks
 * $cacti_version_codes. A database version missing from it is rejected as
 * unidentifiable, so every release shipped from 1.2.x must be listed.
 */

/**
 * Load $cacti_version_codes from include/global_arrays.php without the
 * rest of the application bootstrap.
 *
 * @return array<string,string> version => hash code
 */
$versionCodes = static function () : array {
	$source = file_get_contents(dirname(__DIR__, 3) . '/include/global_arrays.php');

	preg_match('/\$cacti_version_codes\s*=\s*(\[.*?\n\]);/s', $source, $match);

	return eval('return ' . $match[1] . ';');
};

it('lists 1.2.32 as a known upgrade source', function () use ($versionCodes) {
	$codes = $versionCodes();

	expect($codes)->toHaveKey('1.2.32');
	expect($codes['1.2.32'])->toBe('0103');
});

it('orders 1.2.32 before 1.3.0', function () use ($versionCodes) {
	$versions = array_keys($versionCodes());

	$known  = array_search('1.2.32', $versions, true);
	$target = array_search('1.3.0', $versions, true);

	expect($known)->toBeInt();
	expect($target)->toBeInt();
	expect($known)->toBeLessThan($target);
});

it('lists every 1.2.x patch release up to 1.2.32', function () use ($versionCodes) {
	$versions = array_keys($versionCodes());

	// 1.2.0 through 1.2.32 are all released; none may be skipped.
	foreach (range(0, 32) as $patch) {
		expect($versions)->toContain('1.2.' . $patch);
	}
});
