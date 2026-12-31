<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs cli/removespikes.php with and without --backup on an RRD file and
 * checks the file, the backup folder, the messages and the exit status.
 *
 * It runs every case, or the one named by the argument, each in a child process, because the
 * script ends with exit(). Only the script's database bootstrap is replaced.
 * The cases use the rrdtool found in RRDTOOL_TEST_BINARY or the PATH. Without
 * one, a stand-in keeps the file as the XML that rrdtool dump would write.
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
$root = dirname(__DIR__, 3);

if (($argv[1] ?? '') === '--run') {
	$settings = [
		'path_rrdtool'         => $argv[2],
		'spikekill_backupdir'  => $argv[3],
		'spikekill_method'     => '1',
		'spikekill_number'     => '5',
		'spikekill_deviations' => '3',
		'spikekill_avgnan'     => 'avg',
		'spikekill_absmax'     => '1000000',
		'spikekill_outliers'   => '5',
		'spikekill_percent'    => '500',
	];

	foreach (['cacti_sizeof', 'cacti_escapeshellcmd', 'cacti_escapeshellarg', 'get_execution_user', 'cacti_strtoupper'] as $function) {
		cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
	}

	foreach (['__', '__esc', '__gettext', '__uf', 'number_format_i18n'] as $function) {
		cacti_fixture_source_function($root . '/include/global_languages.php', $function, '');
	}

	// Replace the CLI bootstrap without querying the database for its version.
	require_once $root . '/include/vendor/autoload.php';

	function get_cacti_cli_version(): string {
		return 'test';
	}

	// Settings and the log need a configured installation.
	function read_config_option($name, $force = false) {
		return $GLOBALS['settings'][$name] ?? '';
	}
	function read_user_setting($name, $default = false, $force = false) {
		return $default;
	}
	function cacti_log(...$arguments) {
		return true;
	}

	define('CACTI_WEB', false);
	define('CACTI_SERVER_OS', 'unix');
	define('CACTI_PATH_LIBRARY', $root . '/lib');
	define('POLLER_ID', 1);
	define('SESS_USER_ID', 'sess_user_id');
	define('POLLER_VERBOSITY_LOW', 2);
	define('POLLER_VERBOSITY_DEBUG', 5);
	define('POLLER_VERBOSITY_DEVDBG', 6);
	$config        = ['base_path' => $root, 'cacti_server_os' => 'unix', 'is_web' => false, 'poller_id' => 1];
	$cacti_locale  = 'en';
	$cacti_country = 'US';

	// include/global.php loads the typed settings that lib/spikekill.php reads.
	require_once $root . '/lib/config_api.php';

	$script = file_get_contents($root . '/cli/removespikes.php');
	$source = str_replace("require(__DIR__ . '/../include/cli_check.php');", '', $script, $replaced);

	if ($replaced !== 1) {
		throw new RuntimeException('The bootstrap line of removespikes.php has changed');
	}
	$temporary = tempnam(sys_get_temp_dir(), 'cacti-removespikes-');
	file_put_contents($temporary, preg_replace('/^#![^\n]*\n<\?php/', "<?php\n", $source));
	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($root . '/cli/removespikes.php');
	register_shutdown_function(static function () use ($temporary) {
		unlink($temporary);
	});
	$_SERVER['argv'] = array_merge(['removespikes.php'], array_slice($argv, 4));
	require $temporary;

	exit(99);
}

function remove_spikes_backup_assert(bool $condition, string $message): void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

/** @return array{0: int, 1: string} the exit status and all output */
function remove_spikes_backup_process(array $command): array {
	$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
	$output  = stream_get_contents($pipes[1]);
	fclose($pipes[1]);

	return [proc_close($process), $output];
}

// The usual mask would give a new file to every reader.
umask(0022);

$directory = sys_get_temp_dir() . '/cacti-remove-spikes-' . bin2hex(random_bytes(6));
mkdir($directory);
register_shutdown_function(static function () use ($directory): void {
	foreach ([$directory . '/backups&amp;/*', $directory . '/*'] as $pattern) {
		foreach (glob($pattern) as $path) {
			is_dir($path) ? rmdir($path) : unlink($path);
		}
	}
	rmdir($directory);
});

$rrdtool = (string) getenv('RRDTOOL_TEST_BINARY');

if ($rrdtool === '') {
	$rrdtool = trim((string) shell_exec('command -v rrdtool'));
}
$real = $rrdtool !== '';

if (!$real) {
	$rrdtool = $directory . '/rrdtool';
	file_put_contents($rrdtool, "#!/bin/sh\nif [ \"\$1\" = dump ]; then exec cat \"\$2\"; fi\nexec cp \"\$4\" \"\$5\"\n");
	chmod($rrdtool, 0700);
}

/** Create an RRD file of 300 samples, one of them far out when $spike is set. */
function remove_spikes_backup_rrd(string $rrdtool, bool $real, string $file, bool $spike): void {
	$start   = 1700000000 - 1700000000 % 300;
	$samples = [];

	for ($i = 1; $i <= 300; $i++) {
		$samples[$start + $i * 300] = $spike && $i === 150 ? 900000 : 10 + $i % 5;
	}

	if ($real) {
		[$status, $output] = remove_spikes_backup_process([$rrdtool, 'create', $file, '--start', (string) $start, '--step', '300', 'DS:traffic:GAUGE:600:0:U', 'RRA:AVERAGE:0.5:1:300']);
		remove_spikes_backup_assert($status === 0, 'rrdtool create failed: ' . $output);
		$updates = [];

		foreach ($samples as $time => $value) {
			$updates[] = $time . ':' . $value;
		}
		[$status, $output] = remove_spikes_backup_process(array_merge([$rrdtool, 'update', $file], $updates));
		remove_spikes_backup_assert($status === 0, 'rrdtool update failed: ' . $output);

		return;
	}
	$xml = "<rrd>\n<step>300</step>\n<ds>\n<name>traffic</name>\n<min>0</min>\n<max>NaN</max>\n</ds>\n<rra>\n<cf>AVERAGE</cf>\n<pdp_per_row>1</pdp_per_row>\n<database>\n";

	foreach ($samples as $time => $value) {
		$xml .= '<!-- date / ' . $time . ' --> <row><v>' . $value . "</v></row>\n";
	}
	file_put_contents($file, $xml . "</database>\n</rra>\n</rrd>\n");
}

// name => [arguments, spike in the file, kind of backup folder or 'failing' for a failing restore, exit status, file is changed, pattern of the one file left in the folder]
$cases = [
	'backup-repaired'         => [['--backup'], true, 'usable', 0, true, '/^t\.backup\.[0-9a-f]{16}\.rrd$/'],
	'backup-nothing-found'    => [['--backup'], false, 'usable', 0, false, '/^t\.backup\.[0-9a-f]{16}\.rrd$/'],
	'no-backup-repaired'      => [[], true, 'usable', 0, true, '/^t\.rrd$/'],
	'no-backup-nothing-found' => [[], false, 'usable', 0, false, ''],
	'backup-dryrun'           => [['--backup', '--dryrun'], true, 'usable', 0, false, ''],
	'backup-failed-restore'   => [['--backup'], true, 'failing', 1, true, '/^t\.backup\.[0-9a-f]{16}\.rrd$/'],
	'no-backup-html'          => [['--html'], true, 'usable', 0, true, '/^t\.rrd$/'],
	'backup-html'             => [['--backup', '--html'], true, 'usable', 0, true, '/^t\.backup\.[0-9a-f]{16}\.rrd$/'],
	'failed-restore-html'     => [['--backup', '--html'], true, 'failing', 1, true, '/^t\.backup\.[0-9a-f]{16}\.rrd$/'],
	'backup-missing-folder'   => [['--backup'], true, 'missing', 1, false, ''],
];

// The superuser can write to a read-only folder.
if (posix_geteuid() !== 0) {
	$cases['backup-readonly-folder'] = [['--backup'], true, 'readonly', 1, false, ''];
}
$cases  = isset($argv[1]) ? [$argv[1] => $cases[$argv[1]]] : $cases;
$passed = [];

foreach ($cases as $name => [$arguments, $spike, $folder, $expected, $repaired, $pattern]) {
	$file    = $directory . '/t.rrd';
	$backups = $directory . '/backups&amp;';

	foreach (array_merge(glob($backups . '/*'), [$file]) as $path) {
		if (is_file($path)) {
			unlink($path);
		}
	}

	if (is_dir($backups)) {
		rmdir($backups);
	}

	if ($folder !== 'missing') {
		mkdir($backups, $folder === 'readonly' ? 0500 : 0700);
	}
	remove_spikes_backup_rrd($rrdtool, $real, $file, $spike);
	chmod($file, 0640);
	$original = file_get_contents($file);
	$command  = $rrdtool;

	// A restore that damages the file before it fails leaves the copy as the only good one.
	if ($folder === 'failing') {
		$command = $directory . '/rrdtool-failing';
		file_put_contents($command, "#!/bin/sh\nif [ \"\$1\" = restore ]; then echo damaged > \"\$5\"; echo 'ERROR: restore failed &amp; <rrd>'; exit 1; fi\nexec " . escapeshellarg($rrdtool) . " \"\$@\"\n");
		chmod($command, 0700);
	}
	[$status, $output] = remove_spikes_backup_process(array_merge([PHP_BINARY, __FILE__, '--run', $command, $backups, '--rrdfile=' . $file], $arguments));
	$left              = is_dir($backups) ? array_values(array_diff(scandir($backups), ['.', '..'])) : [];
	$context           = $name . ': ' . json_encode($left) . "\n" . $output;

	remove_spikes_backup_assert($status === $expected, 'Wrong exit status ' . $status . ' in ' . $context);
	remove_spikes_backup_assert((file_get_contents($file) !== $original) === $repaired, 'The RRD file was ' . ($repaired ? 'not repaired' : 'changed') . ' in ' . $context);

	if ($pattern === '') {
		remove_spikes_backup_assert($left === [], 'Files were left in the backup folder in ' . $context);
	} else {
		remove_spikes_backup_assert(count($left) === 1 && preg_match($pattern, $left[0]) === 1, 'The backup folder does not hold the expected copy in ' . $context);
		remove_spikes_backup_assert(file_get_contents($backups . '/' . $left[0]) === $original, 'The copy differs from the original file in ' . $context);
		clearstatcache();
		remove_spikes_backup_assert((fileperms($backups . '/' . $left[0]) & 0777) === 0640, 'The copy does not have the mode of the original file in ' . $context);
	}

	// The directory and the RRDtool diagnostic contain a literal entity, even in plain text.
	$html = in_array('--html', $arguments, true);

	if ($folder === 'failing') {
		$error = 'ERROR: restore failed &amp; <rrd>';
		remove_spikes_backup_assert(str_contains($output, $html ? htmlspecialchars($error, ENT_QUOTES) : $error), 'Wrong restore error in ' . $context);
	} elseif ($repaired) {
		$restore = "NOTE: Re-Importing '$backups/t.dump.";
		remove_spikes_backup_assert(str_contains($output, $html ? htmlspecialchars($restore, ENT_QUOTES) : $restore), 'Wrong restore message in ' . $context);
	}

	// A successful run emits the note on the output channel, a failed restore on the error channel.
	if ($pattern !== '') {
		$note = in_array('--backup', $arguments, true)
			? "NOTE: RRDfile '$file' backed up to '$backups/$left[0]'"
			: "NOTE: Backing Up '$file' to '$backups/$left[0]'";
		remove_spikes_backup_assert(str_contains($output, $html ? htmlspecialchars($note, ENT_QUOTES) : $note), 'Wrong backup message in ' . $context);
	} elseif ($expected === 1) {
		remove_spikes_backup_assert(str_contains($output, "FATAL: RRDfile Backup of '$file' to '$backups/t.backup.") && str_contains($output, "FATAL: File '$backups' is not writable by "), 'The error does not name the backup folder in ' . $context);
		remove_spikes_backup_assert(!str_contains($output, 'RRDtool path'), 'The error blames RRDtool in ' . $context);
	}
	$passed[] = $name;
}

print json_encode(['rrdtool' => $real ? 'real' : 'stand-in', 'passed' => $passed], JSON_THROW_ON_ERROR) . "\n";
