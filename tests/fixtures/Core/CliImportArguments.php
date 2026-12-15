<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Console\Command\ImportPackageCommand;
use Cacti\Console\Command\ImportTemplateCommand;
use Cacti\Console\Testing\ConsoleTester;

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
	$GLOBALS['profile'] = $profile_id;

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

$tester                       = ConsoleTester::of(new ImportTemplateCommand());
$args                         = ['template:import', '--filename=' . $file];
$GLOBALS['cli_import_result'] = ['graph_template' => []];

switch ($mode) {
	case 'template-profile':
		$run = $tester->run([...$args, '--profile-id=7', '--with-profile']);
		check($run->status === 0 && $GLOBALS['profile'] === 7, 'Explicit profile takes precedence');
		check(str_contains($run->errors, "Ignoring '--with-profile'"), 'The conflicting option is reported');
		$run = $tester->run([...$args, '--profile-id=7']);
		check($run->status === 0 && $GLOBALS['profile'] === 7, 'The requested profile is used');
		$run = $tester->run([...$args, '--profile-id=9']);
		check($run->status === 0 && $GLOBALS['profile'] === 1 && str_contains($run->errors, 'not found'), 'Unknown profile falls back to default');
		$run = $tester->run([...$args, '--bogus']);
		check($run->status !== 0 && str_contains($run->errors, '--bogus'), 'The invalid argument is named');

		break;
	case 'template-import-result':
		$run = $tester->run([...$args, '--preview']);
		check($run->status === 0 && $GLOBALS['cli_display_call'] === ['web' => false, 'preview' => true], 'Preview is printed for the CLI');
		$run = $tester->run($args);
		check($run->status === 0 && $GLOBALS['cli_display_call'] === ['web' => false, 'preview' => false], 'Preview defaults to false');

		break;
	case 'template-import-failure':
		$GLOBALS['cli_import_result'] = false;
		$import_messages              = [7, 99];
		$messages                     = [7 => ['message' => 'XML parse error.']];
		$run                          = $tester->run($args);
		check($run->status === 1 && !isset($GLOBALS['cli_display_call']), 'A refused import stops before printing results');
		check(str_contains($run->errors, 'ERROR: The Template import failed'), 'A refused import is reported');
		check(str_contains($run->errors, 'ERROR: XML parse error.'), 'The importer reason is printed');
		check(substr_count($run->errors, 'ERROR:') === 2, 'Message codes without text are skipped');

		break;
	case 'package-info':
		$run = ConsoleTester::of(new ImportPackageCommand())->run(['package:import', '--filename=' . $file, '--info']);
		check($run->status === 0 && trim($run->output) === '{"name":"Sample"}', 'Package information is printed without a profile');

		break;
	default:
		exit(2);
}

print "PASS: $mode\n";
