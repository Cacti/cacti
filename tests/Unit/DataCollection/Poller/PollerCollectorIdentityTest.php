<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Before the poller signals a pid from poller_time, it checks that the pid still names the data
 * collector the row was written for: cmd.php or spine, started no later than the row. Where /proc
 * cannot tell, the answer is unknown, and the caller only signals while the row is recent. The
 * unchanged functions run against a recorded /proc tree. */

namespace PollerCollectorIdentityTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function read_config_option($name, $force = false) {
	return $name == 'path_spine' ? '/usr/local/spine/bin/spine' : '';
}

if (!function_exists(__NAMESPACE__ . '\\poller_collector_identity')) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/poller.php', 'poller_collector_identity', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/poller.php', 'poller_process_runs', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', 'cacti_process_age', __NAMESPACE__);
}

/* a /proc tree with one process, started $age seconds before now, running $cmdline */
function proc_tree(?string $cmdline, int $age = 10) : string {
	$root = sys_get_temp_dir() . '/cacti-proc-' . bin2hex(random_bytes(4));
	$tick = function_exists('posix_sysconf') && defined('POSIX_SC_CLK_TCK') && posix_sysconf(POSIX_SC_CLK_TCK) > 0 ? posix_sysconf(POSIX_SC_CLK_TCK) : 100;

	mkdir($root . '/42', 0700, true);
	file_put_contents($root . '/uptime', "10000.00 20000.00\n");

	/* a negative age leaves the start time unknown, as under LXCFS */
	if ($age >= 0) {
		file_put_contents($root . '/42/stat', '42 (a (b) c) S ' . implode(' ', array_fill(0, 18, '0')) . ' ' . ((10000 - $age) * $tick) . " 0 0\n");
	}

	if ($cmdline !== null) {
		file_put_contents($root . '/42/cmdline', $cmdline);
	}

	return $root;
}

test('a pid running cmd.php or spine since before its row was written is its data collector', function ($cmdline) {
	expect(poller_collector_identity(42, 5, proc_tree($cmdline)))->toBeTrue();
})->with(array(
	'cmd.php'             => "/usr/bin/php\0/var/www/cacti/cmd.php\0--poller=1\0",
	'spine'               => "spine\0-R\0",
	'spine from its path' => "/usr/local/spine/bin/spine\0",
));

test('a pid that runs another program is not the data collector', function () {
	expect(poller_collector_identity(42, 5, proc_tree("/usr/sbin/sshd\0-D\0")))->toBeFalse();
});

test('a pid that started after its row was written, as a reused pid has, is not the data collector', function () {
	expect(poller_collector_identity(42, 600, proc_tree("/usr/bin/php\0/var/www/cacti/cmd.php\0", 10)))->toBeFalse();
});

test('a pid that /proc cannot describe cannot be checked', function ($cmdline) {
	expect(poller_collector_identity(42, 5, proc_tree($cmdline)))->toBeNull()
		->and(poller_collector_identity(43, 5, proc_tree($cmdline)))->toBeNull();
})->with(array(
	'no command line'    => null,
	'empty command line' => '',
));

test('without a start time the command line alone decides', function ($cmdline, $expected) {
	expect(poller_collector_identity(42, 5, proc_tree($cmdline, -1)))->toBe($expected);
})->with(array(
	'cmd.php'         => array("/usr/bin/php\0/var/www/cacti/cmd.php\0", true),
	'another program' => array("/usr/sbin/httpd\0", false),
));
