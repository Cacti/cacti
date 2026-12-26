<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';
require_once dirname(__DIR__, 4) . '/include/global.php';
require_once dirname(__DIR__, 4) . '/lib/html_utility.php';

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$this->config        = $config;
	$this->session       = $_SESSION ?? [];
	$this->connectionKey = "$database_hostname:$database_port:$database_default";
	$this->previous      = $database_sessions[$this->connectionKey] ?? null;
	$this->log           = tempnam(sys_get_temp_dir(), 'cacti-log-');

	$db = new FakeMySQLPDO();
	$db->exec('CREATE TABLE graph_templates_graph (local_graph_id INTEGER, title_cache TEXT)');
	$db->exec("INSERT INTO graph_templates_graph VALUES (9001, 'Traffic & Errors')");
	$database_sessions[$this->connectionKey] = $db;

	$config[OPTIONS_CLI] = array_replace($config[OPTIONS_CLI] ?? [], [
		'path_cactilog'          => $this->log,
		'log_destination'        => 1,
		'log_verbosity'          => POLLER_VERBOSITY_LOW,
		'selective_debug'        => '',
		'selective_plugin_debug' => '',
	]);
});

afterEach(function () {
	global $config, $database_sessions;

	$config   = $this->config;
	$_SESSION = $this->session;

	if ($this->previous === null) {
		unset($database_sessions[$this->connectionKey]);
	} else {
		$database_sessions[$this->connectionKey] = $this->previous;
	}

	unlink($this->log);
});

test('logging continues after a message that could not be logged', function () {
	// A wrongly detected recursion ends the process, so the check runs in its own
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/CactiLogRecoveryProbe.php');

	expect($result)->toBe([
		'before the write' => ['thrown' => 'TypeError', 'logged' => true, 'database_log' => true],
		'during the write' => ['thrown' => 'RuntimeException', 'logged' => true, 'database_log' => true],
		'below the level'  => ['thrown' => '', 'logged' => true, 'database_log' => true],
		'lines'            => ['TEST after before the write', 'TEST after during the write', 'TEST after below the level'],
	]);
});

test('a message that logs while it is written still ends as a recursion loop', function () {
	$fixture = dirname(__DIR__, 3) . '/Fixtures/Core/CactiLogRecoveryProbe.php';
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture) . ' recursion', $output);

	expect(implode("\n", $output))->toContain('Recursion Loop detected', 'Message: nested')->not->toContain('finished');
});

test('an empty message is not logged and does not affect the next one', function () {
	expect(cacti_log(''))->toBeFalse()
		->and(cacti_log("  \n"))->toBeFalse()
		->and(cacti_log('after', false, 'TEST'))->toBeTrue();
	expect(file($this->log))->toHaveCount(1);
});

test('a message stored as plain text is displayed', function () {
	$_SESSION[SESS_MESSAGES] = ['notice' => 'Saved by a plugin', 'other' => ['message' => 'Second', 'level' => MESSAGE_LEVEL_INFO]];

	expect(json_decode(display_output_messages(), true))->toBe([
		['id' => 'notice', 'level' => MESSAGE_LEVEL_ERROR, 'message' => 'Saved by a plugin', 'title' => null],
		['id' => 'other', 'level' => MESSAGE_LEVEL_INFO, 'message' => 'Second', 'title' => null],
	]);
	expect($_SESSION)->not->toHaveKey(SESS_MESSAGES);
});

test('graph names in plain text keep the Graph prefix', function () {
	$match = [' Graph[9001]', ' Graph[', '9001', ']'];

	expect(text_regex_graphs($match))->toBe(' Graph[Traffic &amp; Errors]');
	expect(text_regex_graphs($match, true))->toStartWith(" Graph[<a href='")->toEndWith('>Traffic &amp; Errors</a>]');
});

test('an additional match keeps its handler while the text is parsed', function () {
	$match = ['name' => 'Ticket', 'regex' => '( Ticket\[)(\d+)(\])', 'func' => 'log_recovery_ticket'];

	expect(text_substitute('See Ticket[7] now', extraMatches: [$match]))->toBe('See #7 now');

	// The match applies to that call only
	expect(text_substitute('See Ticket[7] now'))->toBe('See Ticket[7] now');
});

function log_recovery_ticket(array $matches, mixed $link = false) : string {
	return ' #' . $matches[2];
}
