<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

// structure_rra_paths.php sets the owner and the group of everything below a directory,
// and refuses an argument that it does not know.

namespace StructureRraOwnershipFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
// Start request coverage before the functions are compiled, so their lines are credited to cli/structure_rra_paths.php.
require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';

foreach (['sp_recursive_chown', 'sp_recursive_chgrp'] as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/cli/structure_rra_paths.php', $function, __NAMESPACE__);
}

function record_change(string $path, int $id) : bool {
	$GLOBALS['rra_changes'][substr($path, strlen($GLOBALS['rra_directory']))] = $id;

	return basename($path) !== $GLOBALS['rra_failure'];
}

function chown(string $path, int $user) : bool {
	return record_change($path, $user);
}

function chgrp(string $path, int $group) : bool {
	return record_change($path, $group);
}

// Stands in for the end of the script, so the test run goes on.
final class CliExit extends \RuntimeException {
}

function display_help() : void {
	print 'usage';
}

beforeEach(function () : void {
	$directory = sys_get_temp_dir() . '/cacti-owner-' . bin2hex(random_bytes(8));

	mkdir($directory . '/a/1', 0700, true);
	mkdir($directory . '/b');
	touch($directory . '/a/1/10.rrd');
	touch($directory . '/a/11.rrd');
	touch($directory . '/b/20.rrd');

	$GLOBALS['rra_directory'] = $directory;
	$GLOBALS['rra_changes']   = [];
	$GLOBALS['rra_failure']   = '';
});

afterEach(function () : void {
	$directory = $GLOBALS['rra_directory'];

	foreach (['/a/1/10.rrd', '/a/11.rrd', '/b/20.rrd', '/b/link'] as $file) {
		if (is_link($directory . $file) || is_file($directory . $file)) {
			unlink($directory . $file);
		}
	}

	foreach (['/a/1', '/a', '/b', ''] as $child) {
		rmdir($directory . $child);
	}

	unset($GLOBALS['rra_directory'], $GLOBALS['rra_changes'], $GLOBALS['rra_failure']);
});

function change_all(string $function, string $path) : bool {
	return $function === 'chown' ? sp_recursive_chown($path, 500) : sp_recursive_chgrp($path, 500);
}

test('every file and directory is changed, not only the first', function (string $function) : void {
	expect(change_all($function, $GLOBALS['rra_directory']))->toBeTrue()
		->and($GLOBALS['rra_changes'])->toHaveCount(7)
		->and($GLOBALS['rra_changes'])->toHaveKeys(['', '/a', '/a/1', '/a/1/10.rrd', '/a/11.rrd', '/b', '/b/20.rrd']);
})->with(['chown', 'chgrp']);

test('a failure is reported and the rest is still changed', function (string $function) : void {
	$GLOBALS['rra_failure'] = '10.rrd';

	expect(change_all($function, $GLOBALS['rra_directory']))->toBeFalse()
		->and($GLOBALS['rra_changes'])->toHaveKey('/b/20.rrd');
})->with(['chown', 'chgrp']);

test('a link in the directory is not followed', function (string $function) : void {
	symlink($GLOBALS['rra_directory'] . '/a', $GLOBALS['rra_directory'] . '/b/link');

	expect(change_all($function, $GLOBALS['rra_directory'] . '/b'))->toBeFalse()
		->and(array_keys($GLOBALS['rra_changes']))->toBe(['/b/20.rrd', '/b']);
})->with(['chown', 'chgrp']);

test('a single file is changed', function (string $function) : void {
	expect(change_all($function, $GLOBALS['rra_directory'] . '/b/20.rrd'))->toBeTrue()
		->and($GLOBALS['rra_changes'])->toBe(['/b/20.rrd' => 500]);
})->with(['chown', 'chgrp']);

test('an unknown argument prints the help and leaves with a failure status', function () : void {
	$region = \cacti_fixture_source_region(
		dirname(__DIR__, 4) . '/cli/structure_rra_paths.php',
		'/^(if \(cacti_sizeof\(\$parms\)\) \{.*?^\}\n)/ms',
		__NAMESPACE__
	);

	// exit() would end the test run: throw with the same status, on the same line.
	file_put_contents($region, preg_replace('/\bexit\((\d+)\);/', 'throw new CliExit(\'\', $1);', file_get_contents($region)));

	$parms   = ['--proceed', '--no-such-option=1'];
	$proceed = false;
	$status  = null;

	ob_start();

	try {
		require $region;
	} catch (CliExit $e) {
		$status = $e->getCode();
	} finally {
		$output = ob_get_clean();
	}

	expect($status)->toBe(1)
		->and($proceed)->toBeTrue()
		->and($output)->toBe('ERROR: Invalid Argument: (--no-such-option)' . PHP_EOL . PHP_EOL . 'usage');
});
