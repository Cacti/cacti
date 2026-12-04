<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the checked-in argument loop of a command with one flag and reports
 * which handler the flag reached, so the help and version aliases are checked
 * without starting the command, which needs a database. Each loop runs with
 * its original line numbers and the handlers replaced.
 *
 *   php CliFlagAliases.php <script> <flag>
 *
 * The loop leaves with status 0 after the version or help handler for a flag
 * the command accepts, and with status 1 after the help text for one it
 * refuses. The handler that ran is printed as {"handler":"version"|"help"}.
 */

namespace CactiCliFlagAliasesFixture;

if (PHP_SAPI !== 'cli') {
	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}
function display_version() {
	print json_encode(['handler' => 'version']);
}
function display_help() {
	print json_encode(['handler' => 'help']);
}

$scripts = ['splice_rrd' => 'cli/splice_rrd.php', 'poller_automation' => 'poller_automation.php', 'poller_commands' => 'poller_commands.php'];

if (!isset($scripts[$argv[1] ?? ''], $argv[2])) {
	fwrite(STDERR, "usage: CliFlagAliases.php <" . implode('|', array_keys($scripts)) . "> <flag>\n");

	exit(2);
}

$script = $root . '/' . $scripts[$argv[1]];
$flag   = $argv[2];

$_SERVER['argv'] = [$script, $flag];

\cacti_fixture_source_block($script, __NAMESPACE__, '/(\$parms\s*=\s*\$_SERVER\[\'argv\'\];.*?^\}\R)/ms', ['config' => ['poller_id' => 1]]);
