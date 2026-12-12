<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

/*
 * Runs cli/add_device.php, cli/rebuild_poller_cache.php and poller.php as
 * child processes against a real MariaDB holding the Cacti schema, and checks
 * their exit statuses, output and flags. See ConsoleCliFixture for the
 * environment it needs.
 */

use Cacti\Tests\Integration\Console\ConsoleCliFixture;

require_once __DIR__ . '/ConsoleCliFixture.php';

beforeEach(function (): void {
	$reason = ConsoleCliFixture::skipReason();

	if ($reason !== null) {
		$this->markTestSkipped($reason);
	}
});

afterAll(function (): void {
	ConsoleCliFixture::cleanUp();
});

function console_it_template(): int {
	return (int) ConsoleCliFixture::pdo()->query("SELECT id FROM host_template ORDER BY id LIMIT 1")->fetchColumn();
}

describe('cli/add_device.php', function (): void {
	it('prints its help without arguments, for -h, -H and --help, and documents exit codes', function (array $arguments): void {
		$result = ConsoleCliFixture::run('cli/add_device.php', $arguments);

		expect($result['status'])->toBe(0)
			->and($result['stdout'])->toContain('usage: add_device.php')
			->and($result['stdout'])->toContain('Exit status:')
			->and($result['stdout'])->toContain('--format=table');
	})->with([[[]], [['-h']], [['-H']], [['--help']], [['--help=1', '--ip=x']], [['--help', '--bogus']]]);

	it('prints its version for -v, -V and a lone --version', function (array $arguments): void {
		$result = ConsoleCliFixture::run('cli/add_device.php', $arguments);

		expect($result['status'])->toBe(0)
			->and($result['stdout'])->toStartWith('Cacti Add Device Utility, Version');
	})->with([[['-v']], [['-V']], [['--version']], [['--version=3']], [['--ip=x', '-V=1']]]);

	it('rejects unknown arguments with the old message and status 1', function (array $arguments, string $shown): void {
		$result = ConsoleCliFixture::run('cli/add_device.php', $arguments);

		expect($result['status'])->toBe(1)
			->and($result['stdout'])->toStartWith("ERROR: Invalid Argument: ($shown)" . PHP_EOL . PHP_EOL)
			->and($result['stdout'])->toContain('usage: add_device.php');
	})->with([
		[['--bogus=1'], '--bogus'],
		[['--ip=x', 'stray'], 'stray'],
		[['--verbose=9'], '--verbose'],
		[['--Description=x'], '--Description'],
		[['--ip=x', '-vx'], '-vx'],
		[['--ip=x', '--'], '--'],
	]);

	it('acts on its arguments in the order they are given', function (): void {
		$valueFirst = ConsoleCliFixture::run('cli/add_device.php', ['--avail=bad', '--help']);
		$helpFirst  = ConsoleCliFixture::run('cli/add_device.php', ['--help', '--avail=bad']);

		expect($valueFirst['status'])->toBe(1)
			->and($valueFirst['stdout'])->toStartWith('ERROR: Invalid Availability Parameter: (bad)')
			->and($helpFirst['status'])->toBe(0)
			->and($helpFirst['stdout'])->toStartWith('Cacti Add Device Utility');
	});

	it('rejects invalid values with the old messages and status 1', function (string $argument, string $message): void {
		$result = ConsoleCliFixture::run('cli/add_device.php', ['--description=x', '--ip=192.0.2.1', $argument]);

		expect($result['status'])->toBe(1)
			->and($result['stdout'])->toStartWith($message);
	})->with([
		['--avail=sometimes', 'ERROR: Invalid Availability Parameter: (sometimes)'],
		['--ping_method=carrier', 'ERROR: Invalid Ping Method: (carrier)'],
		['--ping_port=0', 'ERROR: Invalid Ping Port: (0)'],
		['--ping_retries=x', 'ERROR: Invalid Ping Retries: (x)'],
		['--max_oids=-1', 'ERROR: Invalid Max OIDS: (-1)'],
		['--bulk_walk=0', 'ERROR: Invalid Bulk Walk Size: (0)'],
		['--format=xml', 'ERROR: Invalid Format: (xml)'],
		['--template=99999', 'ERROR: Unknown template id (99999)'],
	]);

	it('lists device templates as text, as a table and as bare values', function (): void {
		$text  = ConsoleCliFixture::run('cli/add_device.php', ['--list-host-templates']);
		$table = ConsoleCliFixture::run('cli/add_device.php', ['--list-host-templates', '--format=table']);
		$bare  = ConsoleCliFixture::run('cli/add_device.php', ['--list-host-templates', '--format=table', '-q']);
		$id    = console_it_template();

		expect($text['status'])->toBe(0)
			->and($text['stdout'])->toStartWith('Valid Device Templates: (id, name)' . PHP_EOL)
			->and($text['stdout'])->toContain(PHP_EOL . $id . "\t")
			->and($table['status'])->toBe(0)
			->and($table['stdout'])->toMatch('/^Id +Device Template\n-+  -+\n/')
			->and($table['stdout'])->toMatch('/^ *' . $id . '  \S/m')
			->and($bare['stdout'])->toStartWith($id . "\t");
	});

	it('adds a device, reports the new id and refuses a duplicate', function (): void {
		$template = console_it_template();
		$result   = ConsoleCliFixture::run('cli/add_device.php', ['--description=router-1', '--ip=192.0.2.11', '--template=' . $template, '--version=2', '--community=public', '--avail=none']);

		expect($result['status'])->toBe(0)
			->and($result['stdout'])->toContain('Adding router-1 (192.0.2.11) as "')
			->and($result['stdout'])->toContain('using SNMP v2 with community "public"')
			->and($result['stdout'])->toMatch('/^Success - new device-id: \(\d+\)$/m')
			->and((int) ConsoleCliFixture::pdo()->query("SELECT snmp_version FROM host WHERE description = 'router-1'")->fetchColumn())->toBe(2);

		$again = ConsoleCliFixture::run('cli/add_device.php', ['--description=router-1', '--ip=192.0.2.12', '--template=' . $template]);

		expect($again['status'])->toBe(1)
			->and($again['stdout'])->toContain('This host already exists in the database (router-1)');
	});

	it('keeps -q output to the result and adds the settings with --verbose', function (): void {
		$template = console_it_template();
		$quiet    = ConsoleCliFixture::run('cli/add_device.php', ['--description=quiet-1', '--ip=192.0.2.21', '--template=' . $template, '--avail=none', '-q']);
		$long     = ConsoleCliFixture::run('cli/add_device.php', ['--description=quiet-2', '--ip=192.0.2.23', '--template=' . $template, '--avail=none', '--quiet']);
		$verbose  = ConsoleCliFixture::run('cli/add_device.php', ['--description=verbose-1', '--ip=192.0.2.22', '--template=' . $template, '--avail=none', '--verbose', '--proxy', '-d']);

		expect($quiet['status'])->toBe(0)
			->and($quiet['stdout'])->toMatch('/^Success - new device-id: \(\d+\)\n$/')
			->and($long['status'])->toBe(0)
			->and($long['stdout'])->toStartWith('Adding quiet-2 (192.0.2.23) as "')
			->and($verbose['status'])->toBe(0)
			->and($verbose['stdout'])->toContain('Adding verbose-1')
			->and($verbose['stdout'])->toMatch('/^NOTE: Template ' . $template . ', poller 1, site \d+, availability 0, ping method \d+, SNMP port \d+, timeout \d+ ms, \d+ retries$/m');
	});

	it('adds an SNMPv3 device with every SNMP and ping option', function (): void {
		$result = ConsoleCliFixture::run('cli/add_device.php', [
			'--description=v3-1', '--ip=192.0.2.31', '--template=' . console_it_template(), '--version=3',
			'--security-level=authPriv', '--username=monitor', '--password=authsecret', '--authproto=SHA',
			'--privpass=privsecret', '--privproto=AES', '--context=ctx', '--engineid=800000', '--port=1161',
			'--timeout=900', '--retries=2', '--options=0', '--ping_timeout=400', '--threads=2', '--avail=pingsnmp',
			'--ping_method=tcp', '--ping_port=22', '--ping_retries=3', '--max_oids=12', '--bulk_walk=-1',
			'--notes=Test', '--location=Rack 1', '--external-id=ext-1', '--disable=1', '--site=0', '--poller=1',
		]);
		$row = ConsoleCliFixture::pdo()->query("SELECT * FROM host WHERE description = 'v3-1'")->fetch(PDO::FETCH_ASSOC);

		expect($result['status'])->toBe(0)
			->and($result['stdout'])->toContain('using SNMP v3 with username "monitor"')
			->and($row['snmp_username'])->toBe('monitor')
			->and((int) $row['snmp_port'])->toBe(1161)
			->and($row['location'])->toBe('Rack 1')
			->and($row['external_id'])->toBe('ext-1')
			->and($row['disabled'])->toBe('on')
			->and((int) $row['max_oids'])->toBe(12);
	});

	it('lists the communities in use', function (): void {
		ConsoleCliFixture::run('cli/add_device.php', ['--description=comm-1', '--ip=192.0.2.41', '--template=' . console_it_template(), '--community=campus', '--avail=ping', '--ping_method=icmp']);
		ConsoleCliFixture::run('cli/add_device.php', ['--description=comm-2', '--ip=192.0.2.42', '--template=' . console_it_template(), '--community=lab', '--avail=snmp', '--ping_method=udp']);
		$text  = ConsoleCliFixture::run('cli/add_device.php', ['--list-communities']);
		$table = ConsoleCliFixture::run('cli/add_device.php', ['--list-communities', '--format=table']);
		$also  = ConsoleCliFixture::run('cli/add_device.php', ['--description=comm-3', '--ip=192.0.2.43', '--template=' . console_it_template(), '--avail=pingorsnmp']);

		expect($text['stdout'])->toStartWith('Known SNMP Communities: (community)')
			->and($text['stdout'])->toContain(PHP_EOL . 'campus' . PHP_EOL)
			->and($table['stdout'])->toMatch('/^campus$/m')
			->and($table['stdout'])->toStartWith('Community' . PHP_EOL . '---------' . PHP_EOL)
			->and($also['status'])->toBe(0);
	});
});

describe('cli/rebuild_poller_cache.php', function (): void {
	it('prints help and version', function (array $arguments, string $start): void {
		$result = ConsoleCliFixture::run('cli/rebuild_poller_cache.php', $arguments);

		expect($result['status'])->toBe(0)
			->and($result['stdout'])->toStartWith($start);
	})->with([
		[['--help'], 'Cacti Rebuild poller cache Tool'],
		[['-H'], 'Cacti Rebuild poller cache Tool'],
		[['-v'], 'Cacti Rebuild poller cache Tool'],
		[['--version'], 'Cacti Rebuild poller cache Tool'],
	]);

	it('documents its exit codes', function (): void {
		expect(ConsoleCliFixture::run('cli/rebuild_poller_cache.php', ['-h'])['stdout'])->toContain('Exit status:');
	});

	it('reads each argument in turn, as the old loop did', function (array $arguments, int $status, string $start): void {
		$result = ConsoleCliFixture::run('cli/rebuild_poller_cache.php', $arguments);

		expect($result['status'])->toBe($status)
			->and($result['stdout'])->toStartWith($start);
	})->with([
		'value as a separate word' => [['--host-id', '5'], 1, 'ERROR: You must supply a valid Device Id'],
		'help before a bad value'  => [['-h', '--host-id=0'], 0, 'Cacti Rebuild poller cache Tool'],
		'bad value before help'    => [['--host-id=0', '-h'], 1, 'ERROR: You must supply a valid Device Id'],
		'help before unknown'      => [['--help', '--bogus'], 0, 'Cacti Rebuild poller cache Tool'],
		'bundle'                   => [['-dq'], 0, 'ERROR: Invalid Parameter -dq'],
		'separator'                => [['--'], 0, 'ERROR: Invalid Parameter --'],
		'bad verbose level'        => [['--verbose=7'], 0, 'ERROR: Invalid Parameter --verbose=7'],
	]);

	it('keeps exiting with 0 after an unknown parameter', function (): void {
		$result = ConsoleCliFixture::run('cli/rebuild_poller_cache.php', ['--bogus=1']);

		expect($result['status'])->toBe(0)
			->and($result['stdout'])->toStartWith('ERROR: Invalid Parameter --bogus=1' . PHP_EOL . PHP_EOL);
	});

	it('rejects invalid ids and thread counts with status 1', function (string $argument, string $message): void {
		$result = ConsoleCliFixture::run('cli/rebuild_poller_cache.php', [$argument]);

		expect($result['status'])->toBe(1)
			->and($result['stdout'])->toStartWith($message);
	})->with([
		['--host-id=0', 'ERROR: You must supply a valid Device Id'],
		['--host-template-id', 'ERROR: You must supply a valid Device Template Id'],
		['--data-template-id=x', 'ERROR: You must supply a valid Data Template Id'],
		['--threads=many', 'ERROR: You must supply a valid Number of Treads'],
	]);

	it('warns when no device matches, unless quiet', function (): void {
		$normal = ConsoleCliFixture::run('cli/rebuild_poller_cache.php', ['--host-id=999999', '--force']);
		$quiet  = ConsoleCliFixture::run('cli/rebuild_poller_cache.php', ['--host-id=999999', '--force', '-q']);

		expect($normal['status'])->toBe(0)
			->and($normal['stdout'])->toBe('WARNING: Do not interrupt this script.  Rebuilding Poller Cache can take quite some time' . PHP_EOL . 'WARNING: There are no hosts to process' . PHP_EOL)
			->and($quiet['status'])->toBe(0)
			->and($quiet['stdout'])->toBe('');
	});

	it('shows the debug messages for --debug and for --verbose', function (array $flags): void {
		$result = ConsoleCliFixture::run('cli/rebuild_poller_cache.php', array_merge(['--host-id=999999', '--force'], $flags));

		expect($result['status'])->toBe(0)
			->and($result['stdout'])->toContain('PUSHOUT: Rebuild poller cache starting');
	})->with([[['--debug']], [['-d']], [['--verbose']], [['-vv']]]);

	it('rebuilds the cache of one device with a child process', function (): void {
		ConsoleCliFixture::run('cli/add_device.php', ['--description=rebuild-1', '--ip=192.0.2.51', '--template=' . console_it_template(), '--avail=none']);
		$host   = (int) ConsoleCliFixture::pdo()->query("SELECT id FROM host WHERE description = 'rebuild-1'")->fetchColumn();
		$result = ConsoleCliFixture::run('cli/rebuild_poller_cache.php', ['--host-id=' . $host, '--threads=1', '--force', '--verbose']);

		expect($result['status'])->toBe(0)
			->and($result['stdout'])->toContain('There are 1 hosts, 1 threads and 1 hosts to process per thread')
			->and($result['stdout'])->toContain('PUSHOUT: Launching Process ID 1');
	});

	it('runs a child that marks each device it rebuilds, unless quiet', function (): void {
		/* The child is not given --host-id: its device query joins host and
		 * data_local and then filters on a bare "id", which MariaDB rejects as
		 * ambiguous. That predates this change and is reported separately. */
		$child     = ['--type=child', '--child=1', '--threads=1', '--data-template-id=1'];
		$normal    = ConsoleCliFixture::run('cli/rebuild_poller_cache.php', $child);
		$quiet     = ConsoleCliFixture::run('cli/rebuild_poller_cache.php', array_merge($child, ['-q']));
		$templated = ConsoleCliFixture::run('cli/rebuild_poller_cache.php', array_merge($child, ['--host-template-id=99999']));
		$banner    = 'WARNING: Do not interrupt this script.  Rebuilding Poller Cache can take quite some time';

		expect($normal['status'])->toBe(0)
			->and($normal['stdout'])->toStartWith($banner . PHP_EOL)
			->and($normal['stdout'])->toMatch('/\.+$/')
			->and($quiet['status'])->toBe(0)
			->and($quiet['stdout'])->not->toContain($banner)
			->and($quiet['stdout'])->not->toMatch('/\.$/')
			->and($templated['status'])->toBe(0)
			->and($templated['stdout'])->toStartWith($banner . PHP_EOL)
			->and($templated['stdout'])->not->toMatch('/\.$/');
	});
});

describe('poller.php', function (): void {
	it('prints help and version', function (array $arguments, string $text): void {
		$result = ConsoleCliFixture::run('poller.php', $arguments);

		expect($result['status'])->toBe(0)
			->and($result['stdout'])->toContain($text);
	})->with([
		[['--help'], 'usage: poller.php'],
		[['-h'], 'Exit status:'],
		[['-H'], 'Exit status:'],
		[['-h'], 'Stopped by SIGTERM or SIGINT'],
		[['-v'], 'Cacti Main Poller, Version'],
		[['-V'], 'Cacti Main Poller, Version'],
		[['--version'], 'Cacti Main Poller, Version'],
		[['--help', '--bogus'], 'usage: poller.php'],
	]);

	it('rejects unknown arguments with status 1', function (array $arguments, string $shown): void {
		$result = ConsoleCliFixture::run('poller.php', $arguments);

		expect($result['status'])->toBe(1)
			->and($result['stdout'])->toStartWith("ERROR: Invalid Argument: ($shown)\n\n");
	})->with([
		[['--bogus=1'], '--bogus'],
		[['-p', '2'], '2'],
		[['-p2'], '-p2'],
		[['-dq'], '-dq'],
		[['--'], '--'],
		[['--verbose=x'], '--verbose'],
	]);

	it('exits with 1 when polling is disabled', function (): void {
		ConsoleCliFixture::setting('poller_enabled', '');

		try {
			$result = ConsoleCliFixture::run('poller.php', ['--force', '-q']);
		} finally {
			ConsoleCliFixture::setting('poller_enabled', 'on');
		}

		expect($result['status'])->toBe(1);
	});

	it('runs a polling cycle and writes the wait and timing lines by verbosity', function (): void {
		ConsoleCliFixture::run('cli/add_device.php', ['--description=poller-1', '--ip=192.0.2.61', '--template=' . console_it_template(), '--avail=none']);
		$pdo  = ConsoleCliFixture::pdo();
		$host = (int) $pdo->query("SELECT id FROM host WHERE description = 'poller-1'")->fetchColumn();
		$pdo->exec('DELETE FROM poller_item');
		$pdo->prepare("INSERT INTO poller_item (local_data_id, poller_id, host_id, action, hostname, rrd_name, rrd_path, rrd_num, rrd_step, rrd_next_step, arg1)
			VALUES (1, 1, ?, 1, '192.0.2.11', 'sleep', '/tmp/console-it.rrd', 1, 300, 0, 'sleep 2')")->execute([$host]);
		$pdo->exec("UPDATE host SET disabled = '', status = 3, availability_method = 0");

		/* The collectors start through a PHP that waits two seconds first, so
		 * they are still running when the poller first checks on them. */
		$slowPhp = tempnam(sys_get_temp_dir(), 'cacti-slow-php-');

		try {
			file_put_contents($slowPhp, "#!/bin/sh\nsleep 2\nexec " . escapeshellarg(PHP_BINARY) . " \"\$@\"\n");
			chmod($slowPhp, 0700);
			ConsoleCliFixture::setting('path_php_binary', $slowPhp);

			// two runs per cron interval, so the poller reaches its between-run timing report
			ConsoleCliFixture::setting('poller_interval', '30');
			ConsoleCliFixture::setting('cron_interval', '60');

			$verbose = ConsoleCliFixture::run('poller.php', ['--force', '-vv', '--poller=1']);
			$debug   = ConsoleCliFixture::run('poller.php', ['--force', '--debug']);
			$quiet   = ConsoleCliFixture::run('poller.php', ['--force', '--debug', '-q', '-p=1']);
		} finally {
			ConsoleCliFixture::setting('poller_interval', '300');
			ConsoleCliFixture::setting('cron_interval', '300');
			ConsoleCliFixture::setting('path_php_binary', PHP_BINARY);
			unlink($slowPhp);
		}

		// --debug alone writes both kinds of line, so their absence under -q is the flag's doing
		expect($verbose['status'])->toBe(0)
			->and($verbose['stdout'])->toMatch('/^Waiting on \d+ of \d+ pollers\.$/m')
			->and($verbose['stdout'])->toMatch('/^Loop  Time is: [0-9.]+$/m')
			->and($verbose['stdout'])->toMatch('/^Total Time is: [0-9.]+$/m')
			->and($debug['status'])->toBe(0)
			->and($debug['stdout'])->toMatch('/^Waiting on \d+ of \d+ pollers\.$/m')
			->and($debug['stdout'])->toContain('Loop  Time is:')
			->and($quiet['status'])->toBe(0)
			->and($quiet['stdout'])->not->toContain('Waiting on')
			->and($quiet['stdout'])->not->toContain('Loop  Time is');
	});
});
