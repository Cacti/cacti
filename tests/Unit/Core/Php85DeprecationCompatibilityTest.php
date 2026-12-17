<?php
declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

/*
 * The bundled GoogleAuthenticator classes are patched for the PHP 8.4+ implicit
 * nullable deprecation, but that is not asserted here: include/vendor is restored
 * from the Actions cache (keyed on composer.lock) before the suite runs, so the
 * on-disk copy is whatever a prior develop run cached, not the checkout. A file
 * assertion would test the cache, not this branch. The patch still ships in the
 * committed tree for anyone running the sources directly.
 */

test('the locked Pest release runs on the oldest PHP version that Composer allows', function () {
	$composer = json_decode(file_get_contents(CACTI_PATH_BASE . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
	$lock     = json_decode(file_get_contents(CACTI_PATH_BASE . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
	$pest     = array_column($lock['packages-dev'], null, 'name')['pestphp/pest'];

	// Pest 5 needs a newer PHP than 8.3, so it has to wait for the platform to move.
	expect($composer['config']['platform']['php'])->toBe('8.3.0')
		->and($composer['require-dev']['pestphp/pest'])->toBe('^4.7')
		->and(Composer\Semver\Semver::satisfies($composer['config']['platform']['php'], $pest['require']['php']))->toBeTrue();
});
