<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the argument handling blocks of cli/import_template.php and
 * cli/import_package.php from the checked-in source with stand-ins for the
 * database and the importer.
 */

namespace Cacti\Test\CliImportArguments;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

function check(bool $condition, string $message) : void {
	if (!$condition) {
		fwrite(STDERR, 'FAIL: ' . $message . "\n");

		exit(1);
	}
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	if (str_contains($sql, 'WHERE id = ?')) {
		return in_array((int) $params[0], [1, 7], true) ? $params[0] : false;
	}

	return '1';
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function import_package(string $xmlfile, int $profile_id = 1, bool $remove_orphans = false,
	bool $replace_svalues = false, bool $preview = false, bool $info_only = false) : mixed {
	return $info_only ? ['name' => 'Sample'] : false;
}

function display_help() : void {
}

/**
 * Stand-in for the importer that returns the result the current mode sets.
 *
 * @param string $xml_data        The template XML.
 * @param bool   $import_as_new   Whether to import as new objects.
 * @param int    $profile_id      The Data Source Profile id.
 * @param bool   $remove_orphans  Whether to remove orphaned items.
 * @param bool   $replace_svalues Whether to replace suggested values.
 *
 * @return array|false The configured import result.
 */
function import_xml_data(string &$xml_data, bool $import_as_new, int $profile_id,
	bool $remove_orphans = false, bool $replace_svalues = false) : array|false {
	return $GLOBALS['cli_import_result'];
}

/**
 * Stand-in for the result printer that records how it was called.
 *
 * @param array $import_debug_info The import result.
 * @param array $filestatus        The file status list.
 * @param bool  $web               Whether the output is for the web page.
 * @param bool  $preview           Whether the import was a preview.
 *
 * @return void
 */
function import_display_results(array $import_debug_info, array $filestatus, bool $web = false, bool $preview = false) : void {
	$GLOBALS['cli_display_call'] = ['web' => $web, 'preview' => $preview];
}

$mode = $argv[1] ?? '';

switch ($mode) {
	case 'template-profile':
		$block = '~\n(\tif \(\$profile_id > 0\) \{.*?\n\tif \(empty\(\$id\)\) \{.*?\n\t\})~s';

		ob_start();
		$locals = \cacti_fixture_source_block($root . '/cli/import_template.php', __NAMESPACE__, $block, ['profile_id' => 7, 'with_profile' => true]);
		$output = (string) ob_get_clean();

		check((string) $locals['id'] === '7', 'The requested profile is used when --with-profile is also given');
		check(str_contains($output, "Ignoring '--with-profile'"), 'The conflicting option is reported');

		ob_start();
		$locals = \cacti_fixture_source_block($root . '/cli/import_template.php', __NAMESPACE__, $block, ['profile_id' => 7, 'with_profile' => false]);
		ob_end_clean();

		check((string) $locals['id'] === '7', 'The requested profile is used');

		ob_start();
		$locals = \cacti_fixture_source_block($root . '/cli/import_template.php', __NAMESPACE__, $block, ['profile_id' => 9, 'with_profile' => false]);
		$output = (string) ob_get_clean();

		check((string) $locals['id'] === '1' && str_contains($output, 'not found'), 'An unknown profile falls back to the default');

		ob_start();
		\cacti_fixture_source_block($root . '/cli/import_template.php', __NAMESPACE__, '~\n\t\t\tdefault:\n(\t\t\t\tprint .*?Invalid Argument.*?;)~s', ['arg' => '--bogus']);
		$output = (string) ob_get_clean();

		check(str_contains($output, '(--bogus)'), 'The invalid argument is named');

		break;
	case 'template-import-result':
		$block = '~\n(\t\t\t\$debug_data = import_xml_data\(.*?\n\t\t\timport_display_results\([^\n]*;)~s';

		$GLOBALS['cli_import_result'] = ['graph_template' => []];
		\cacti_fixture_source_block($root . '/cli/import_template.php', __NAMESPACE__, $block, [
			'xml_data'        => '<cacti/>',
			'id'              => 1,
			'remove_orphans'  => false,
			'replace_svalues' => false,
			'preview_only'    => true,
			'import_messages' => [],
			'messages'        => [],
		]);

		check(($GLOBALS['cli_display_call'] ?? null) === ['web' => false, 'preview' => true], 'A preview is printed as command line output, not web output');

		$locals = \cacti_fixture_source_block($root . '/cli/import_template.php', __NAMESPACE__, '~\n(\t\$filename +=.*?\n\t\$profile_id +=[^\n]*;)~s');

		check($locals['preview_only'] === false, 'The preview flag starts as a bool, as import_display_results() requires');

		break;
	case 'template-import-failure':
		$block = '~\n(\t\t\t\$debug_data = import_xml_data\(.*?\n\t\t\timport_display_results\([^\n]*;)~s';

		register_shutdown_function(static function () : void {
			$output = (string) ob_get_clean();

			// exit() here skips the slicer's own cleanup, so remove its temporary copies
			foreach (array_keys($GLOBALS['cacti_fixture_source_map'] ?? []) as $temporary) {
				if (is_file($temporary)) {
					unlink($temporary);
				}
			}

			check(!isset($GLOBALS['cli_display_call']), 'A refused import does not reach the result printer');
			check(str_contains($output, 'ERROR: The Template import failed'), 'A refused import is reported');
			check(str_contains($output, 'ERROR: XML parse error.'), 'The reason recorded by the importer is printed');
			check(substr_count($output, 'ERROR:') === 2, 'Message codes without text are skipped');

			print "PASS: template-import-failure\n";

			// the command line script exits 1 here; the probe runner needs 0 once the checks pass
			exit(0);
		});

		$GLOBALS['cli_import_result'] = false;

		ob_start();
		\cacti_fixture_source_block($root . '/cli/import_template.php', __NAMESPACE__, $block, [
			'xml_data'        => '<cacti/>',
			'id'              => 1,
			'remove_orphans'  => false,
			'replace_svalues' => false,
			'preview_only'    => false,
			'import_messages' => [7, 99],
			'messages'        => [7 => ['message' => 'XML parse error.']],
		]);

		check(false, 'A refused import ends the run');

		break;
	case 'package-info':
		$package = tempnam(sys_get_temp_dir(), 'cacti-package-');

		register_shutdown_function(static function () use ($package) : void {
			$output = (string) ob_get_clean();

			unlink($package);

			check($output === '{"name":"Sample"}', 'The Package information is printed without a profile');

			print "PASS: package-info\n";
		});

		ob_start();
		\cacti_fixture_source_block($root . '/cli/import_package.php', __NAMESPACE__, '~\n(\tif \(\$info_only\) \{.*?\n\t\})~s',
			['info_only' => true, 'filename' => $package, 'profile_id' => '', 'remove_orphans' => false, 'replace_svalues' => false, 'preview_only' => false]);

		check(false, 'The information request ends the run');

		break;
	default:
		fwrite(STDERR, "Unknown mode\n");

		exit(2);
}

print "PASS: $mode\n";
