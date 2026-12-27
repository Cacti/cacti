<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Console\Command;

use Cacti\Console\Testing\ConsoleTester;
use CactiTemplate;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/include/vendor/autoload.php';

$directory = sys_get_temp_dir() . '/cacti-import-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
define('CACTI_PATH_LIBRARY', $directory);
define('POLLER_ID', 1);

foreach (['import.php', 'poller.php', 'utility.php', 'template.php', 'xml.php'] as $library) {
	touch($directory . '/' . $library);
}

register_shutdown_function(static function () use ($directory) : void {
	foreach (glob($directory . '/*') as $file) {
		unlink($file);
	}
	rmdir($directory);
});

$file = $directory . '/template.xml';
file_put_contents($file, '<cacti/>');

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

if ($mode === 'template-import-library') {
	// Run the real command up to its missing-file check with the production library.
	define(__NAMESPACE__ . '\CACTI_PATH_LIBRARY', $root . '/lib');
	$run = ConsoleTester::of(new ImportTemplateCommand())->run(['template:import']);
	check($run->status === 1 && str_contains($run->errors, 'no filename'), 'The command bootstraps before checking the path');
	check(class_exists('CactiTemplate', false), 'The command loads the template API');
	check(str_contains((string) file_get_contents($root . '/templates_import.php'), "require_once(CACTI_PATH_LIBRARY . '/CactiTemplate.php');"), 'The page loads the template API');
	print "PASS: $mode\n";

	exit(0);
}

if ($mode !== 'package-info') {
	define(__NAMESPACE__ . '\CACTI_PATH_LIBRARY', $root . '/tests/fixtures/Console/Template');
	require_once CACTI_PATH_LIBRARY . '/CactiTemplate.php';
}

$tester = ConsoleTester::of(new ImportTemplateCommand());
$args   = ['template:import', '--filename=' . $file];

switch ($mode) {
	case 'template-profile':
		$run = $tester->run([...$args, '--profile-id=7', '--with-profile']);
		check($run->status === 0 && CactiTemplate::$call[2] === 7, 'Explicit profile takes precedence');
		check(str_contains($run->errors, "Ignoring '--with-profile'"), 'The conflicting option is reported');
		$run = $tester->run([...$args, '--profile-id=7']);
		check($run->status === 0 && CactiTemplate::$call[2] === 7, 'The requested profile is used');
		$run = $tester->run([...$args, '--profile-id=9']);
		check($run->status === 0 && CactiTemplate::$call[2] === 1 && str_contains($run->errors, 'not found'), 'Unknown profile falls back to default');
		$run = $tester->run([...$args, '--bogus']);
		check($run->status !== 0 && str_contains($run->errors, '--bogus'), 'The invalid argument is named');

		break;
	case 'template-import-result':
		$run = $tester->run([...$args, '--preview']);
		check(CactiTemplate::$call === ['preview', '<cacti/>', 1, false, false], 'Preview does not import');
		check($run->status === 0 && $GLOBALS['cli_display_call'] === ['web' => false, 'preview' => true], 'Preview is printed for the CLI');
		$run = $tester->run($args);
		check($run->status === 0 && $GLOBALS['cli_display_call'] === ['web' => false, 'preview' => false], 'Preview defaults to false');

		break;
	case 'template-import-failure':
		CactiTemplate::$result = (object) ['error' => 'object_failed', 'messages' => ['XML parse error.'], 'details' => ['graph_template' => [[]]]];
		$run = $tester->run([...$args, '--remove-orphans', '--replace-svalues']);
		check(CactiTemplate::$call === ['import', '<cacti/>', 1, true, true], 'The selected import options reach the template API');
		check(str_contains($run->output, 'Read 8 bytes of XML data'), 'The file is read');
		check($run->status === 1 && $GLOBALS['cli_display_call'] === ['web' => false, 'preview' => false], 'Partial results are displayed before the failure');
		check(str_contains($run->errors, 'ERROR: The Template import failed'), 'A refused import is reported');
		check(str_contains($run->errors, 'ERROR: XML parse error.'), 'The importer reason is printed');
		check(substr_count($run->errors, 'ERROR:') === 2, 'Only the failure and its reason are printed');

		break;
	case 'package-info':
		$run = ConsoleTester::of(new ImportPackageCommand())->run(['package:import', '--filename=' . $file, '--info']);
		check($run->status === 0 && trim($run->output) === '{"name":"Sample"}', 'Package information is printed without a profile');

		break;
	default:
		exit(2);
}

print "PASS: $mode\n";
