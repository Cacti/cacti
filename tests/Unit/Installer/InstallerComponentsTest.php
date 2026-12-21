<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

use Cacti\Installer\CommandRunner;
use Cacti\Installer\CompletionWarnings;
use Cacti\Installer\DependencyPreflight;
use Cacti\Installer\SchemaRequirements;

beforeEach(function () {
	foreach (['CommandRunner', 'CompletionWarnings', 'DependencyPreflight', 'SchemaRequirements', 'RunReport', 'UpgradePlan', 'AuthenticationRequirements'] as $component) {
		require_once dirname(__DIR__, 3) . '/lib/Installer/' . $component . '.php';
	}

	// UpgradePlan compares versions with the functions that the upgrade itself uses.
	// phpunit-installer-components.xml does not load lib/functions.php.
	if (!function_exists('cacti_version_compare')) {
		require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
		defined('CACTI_VERSION_FORMAT_FULL') || define('CACTI_VERSION_FORMAT_FULL', 1);

		foreach (['cacti_sizeof', 'cacti_strtoupper', 'char_to_dec', 'format_cacti_version', 'version_to_parts', 'cacti_version_compare'] as $function) {
			if (!function_exists($function)) {
				cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', $function, '');
			}
		}
	}
});

test('commands preserve literal arguments, output streams, empty output and failure status', function () {
	$runner = new CommandRunner();
	$result = $runner->run([PHP_BINARY, '-r', 'echo $argv[1], "\r\n"; fwrite(STDERR, "error\r\n"); exit(7);', 'literal; $(unsafe)']);
	expect($result['exitCode'])->toBe(7)
		->and($result['output'])->toContain('literal; $(unsafe)', 'error')
		->and($runner->run([PHP_BINARY, '-r', 'exit(0);']))->toBe(['exitCode' => 0, 'output' => []])
		->and($runner->run([])['exitCode'])->toBe(127)
		->and($runner->run(['/nonexistent-cacti-command'])['exitCode'])->toBeIn([126, 127]);
});

test('commands receive the variables passed for their environment', function () {
	$result = (new CommandRunner())->run([PHP_BINARY, '-r', 'echo getenv("CACTI_RUNNER_ENV");'], ['CACTI_RUNNER_ENV' => 'passed']);

	expect($result['output'])->toBe(['passed']);
});

test('commands bound output and terminate silent children at the deadline', function () {
	$result = (new CommandRunner(timeout: 0.1))->run([PHP_BINARY, '-r', 'sleep(20);']);
	expect($result['exitCode'])->toBe(124)->and($result['output'])->toContain('Installer command exceeded its time limit.');
	$result = (new CommandRunner(outputLimit: 10))->run([PHP_BINARY, '-r', 'echo str_repeat("x", 10000), "tail";']);
	expect($result['output'])->toBe(['xxxxxxtail']);
});

test('command limits reject invalid configuration', function (float $timeout, int $limit) {
	expect(fn () => new CommandRunner($timeout, $limit))->toThrow(InvalidArgumentException::class);
})->with([[0.0, 1], [1.0, 0]]);

test('completion warnings round trip safely and preserve every incomplete collector', function () {
	$report = (new CompletionWarnings())->withCollectors(['failed' => [2, 2], 'skipped' => [3], 'timeout' => [4], 'success' => [5]]);
	expect($report->hasWarnings())->toBeTrue()
		->and(CompletionWarnings::decode($report->encode()))->toEqual($report)
		->and((new CompletionWarnings())->hasWarnings())->toBeFalse()
		->and((new CompletionWarnings())->withCollectors(['deferred' => [5], 'success' => [6]])->hasWarnings())->toBeFalse()
		->and(CompletionWarnings::decode('invalid')->hasWarnings())->toBeFalse()
		->and(CompletionWarnings::decode('{"collectors":{"failed":[-1,"secret",2],"skipped":"invalid"}}')->collectors)->toBe(['failed' => [2]]);
});

test('schema requirements accept extra columns and detect absent tables and columns', function () {
	$schema = SchemaRequirements::fromSql("CREATE TABLE `one` (\n  `id` int,\n  `name` text\n) ENGINE=InnoDB;\nCREATE TABLE `two` (\n  `id` int\n) ENGINE=InnoDB;");
	expect($schema->missing([['TABLE_NAME' => 'one', 'COLUMN_NAME' => 'id'], ['TABLE_NAME' => 'one', 'COLUMN_NAME' => 'extra']]))->toBe(['one.name', 'two.id'])
		->and($schema->missing([['TABLE_NAME' => 'one', 'COLUMN_NAME' => 'id'], ['TABLE_NAME' => 'one', 'COLUMN_NAME' => 'name'], ['TABLE_NAME' => 'two', 'COLUMN_NAME' => 'id']]))->toBe([]);
	expect(fn () => SchemaRequirements::fromSql("CREATE TABLE `truncated` (\n  `id` int"))->toThrow(InvalidArgumentException::class);
	expect(fn () => SchemaRequirements::fromSql('invalid'))->toThrow(InvalidArgumentException::class);
	expect(fn () => SchemaRequirements::fromSql("CREATE TABLE `empty` (\n) ENGINE=InnoDB;"))->toThrow(InvalidArgumentException::class);
});

test('schema requirements track mixed-case and hyphenated columns but not index lines', function () {
	$schema = SchemaRequirements::fromSql("CREATE TABLE `mixed` (\n  `id` int,\n  snmp_sysName varchar(300) NOT NULL,\n  `sysDescr` varchar(255),\n  `max-access` int,\n  PRIMARY KEY (`id`),\n  KEY `name` (`snmp_sysName`)\n) ENGINE=InnoDB;");
	expect($schema->tables['mixed'])->toBe(['id', 'snmp_sysName', 'sysDescr', 'max-access'])
		->and($schema->missing([['TABLE_NAME' => 'mixed', 'COLUMN_NAME' => 'id'], ['TABLE_NAME' => 'mixed', 'COLUMN_NAME' => 'snmp_sysName'], ['TABLE_NAME' => 'mixed', 'COLUMN_NAME' => 'max-access']]))->toBe(['mixed.sysDescr']);
});

test('shipped schema reports a missing mixed-case column', function () {
	$schema = SchemaRequirements::fromSql(file_get_contents(dirname(__DIR__, 3) . '/cacti.sql'));
	expect($schema->tables['host'])->toContain('snmp_sysDescr')
		->and($schema->tables['host'])->not->toContain('PRIMARY')
		->and($schema->tables['host'])->not->toContain('KEY');
});

test('an ALTER TABLE statement lists the columns it adds, however the migration built it', function () {
	// Statements as the migrations build them in loops, with the table and columns interpolated.
	expect(SchemaRequirements::addedColumns("ALTER TABLE `host` ADD COLUMN `graphs` int(10) UNSIGNED NOT NULL default '0' AFTER `id`, ADD COLUMN `templates` int(10) UNSIGNED NOT NULL default '0' AFTER `graphs`"))
		->toBe(['host.graphs', 'host.templates'])
		->and(SchemaRequirements::addedColumns("ALTER TABLE data_source_stats_daily\n\t\t\t\tADD COLUMN cf TINYINT UNSIGNED NOT NULL DEFAULT '0' AFTER rrd_name, ADD COLUMN p95n DOUBLE, ADD COLUMN p90n DOUBLE, DROP PRIMARY KEY,\n\t\t\tADD PRIMARY KEY(local_data_id, rrd_name, cf)"))
		->toBe(['data_source_stats_daily.cf', 'data_source_stats_daily.p95n', 'data_source_stats_daily.p90n'])
		->and(SchemaRequirements::addedColumns('ALTER TABLE graph_templates ADD `multiple` CHAR(2) NOT NULL DEFAULT "" AFTER name, ADD KEY `multiple` (`multiple`), ADD INDEX hash (hash), ADD UNIQUE KEY name (name)'))
		->toBe(['graph_templates.multiple'])
		->and(SchemaRequirements::addedColumns('ALTER TABLE reports_items MODIFY COLUMN host_id int default "-1"'))->toBe([])
		->and(SchemaRequirements::addedColumns("UPDATE settings SET value = 'ADD COLUMN x'"))->toBe([]);
});

test('shipped schema parser accounts for every shipped table', function () {
	$sql = file_get_contents(dirname(__DIR__, 3) . '/cacti.sql');
	preg_match_all('/^CREATE TABLE /m', $sql, $tables);
	expect(SchemaRequirements::fromSql($sql)->tables)->toHaveCount(count($tables[0]));
});

beforeEach(function () {
	$this->preflightRoot = sys_get_temp_dir() . '/cacti-preflight-' . bin2hex(random_bytes(8));
	$files               = ['composer.json'   => json_encode(['config' => ['platform' => ['php' => '8.3.0']], 'require' => ['ext-json' => '*', 'php' => '^8.3', 'test/package' => '^1.0']]),
		'include/vendor/composer/installed.json'  => json_encode(['packages' => [preflight_installed_package()]]),
		'include/vendor/test/package/src/Thing.php' => '<?php namespace Fixture\\Package; final class Thing {}',
		'include/vendor/test/package/absent/Nothing.php' => '<?php // declares no class',
		'include/vendor/test/package/helpers.php' => '<?php',
		'include/vendor/test/package/nested/readme.php' => '<?php // not a class file',
		'include/vendor/test/package/nested/lower/Skipped.php' => '<?php // not a namespace directory',
		'include/vendor/test/package/nested/Inner/Deep.php' => '<?php namespace Fixture\\Nested\\Inner; interface Deep {}',
		'include/vendor/test/package/broken/Broken.php' => '<?php namespace Fixture\\Broken; class Broken extends \\Fixture\\Missing\\Base {}',
		'include/vendor/composer/platform_check.php' => '<?php return true;'];

	foreach (['jquery', 'jquery-ui', 'htmx', 'purify', 'select2', 'jquery.tablesorter', 'd3', 'billboard', 'pace', 'big', 'lzjs', 'screenfull', 'jstree', 'jquery.tablesorter.widgets', 'jquery.tablesorter.pager'] as $asset) {
		$files['include/js/' . $asset . '.js'] = '// asset';
	}

	foreach (['jquery.validate.js', 'jquery.validate.min.js', 'additional-methods.js', 'additional-methods.min.js'] as $asset) {
		$files['include/js/jquery.validate/' . $asset] = '// asset';
	}
	$files['cacti.sql']          = 'CREATE TABLE fixture (id int);';
	$files['install/install.js'] = '// installer';
	$files['include/layout.js']  = '// layout';

	foreach (['install/install.css', 'include/css/jquery.contextMenu.css', 'include/css/billboard.css',
		'include/fa/css/all.css', 'include/tabler/dist/tabler-icons.min.css',
		'include/vendor/lipis/flag-icons/css/flag-icons.css', 'include/themes/print.css'] as $asset) {
		$files[$asset] = 'body {}';
	}

	foreach ($files as $name => $contents) {
		$path = $this->preflightRoot . '/' . $name;

		if (!is_dir(dirname($path))) {
			mkdir(dirname($path), 0700, true);
		}
		file_put_contents($path, $contents);
	}
	file_put_contents($this->preflightRoot . '/include/vendor/autoload.php', <<<'PHP'
		<?php
		spl_autoload_register(static function (string $class) : void {
			foreach (['Fixture\\Package\\' => '/test/package/src/', 'Fixture\\Nested\\' => '/test/package/nested/', 'Fixture\\Broken\\' => '/test/package/broken/'] as $prefix => $dir) {
				$file = __DIR__ . $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

				if (str_starts_with($class, $prefix) && is_file($file)) {
					require_once $file;
				}
			}
		});

		return true;
		PHP);
	preflight_write_lock($this->preflightRoot, [['name' => 'test/package', 'version' => '1.0']]);
});

/** The installed.json entry Composer writes for the fixture package. */
function preflight_installed_package(array $autoload = ['psr-4' => ['Fixture\\Package\\' => 'src/'], 'files' => ['helpers.php']]) : array {
	return ['name' => 'test/package', 'version' => '1.0', 'install-path' => '../test/package', 'autoload' => $autoload];
}

/** Write composer.lock for the fixture's composer.json, as Composer would. */
function preflight_write_lock(string $root, array $packages) : void {
	$composer = json_decode(file_get_contents($root . '/composer.json'), true);
	file_put_contents($root . '/composer.lock', json_encode(['content-hash' => DependencyPreflight::contentHash($composer), 'packages' => $packages]));
}

afterEach(function () {
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->preflightRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

	foreach ($files as $file) {
		$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
	}
	rmdir($this->preflightRoot);
});

test('preflight accepts a complete offline installation', function () {
	expect((new DependencyPreflight($this->preflightRoot))->errors())->toBe([]);
});

test('preflight rejects incomplete or invalid metadata', function (string $file, ?string $contents) {
	$path = $this->preflightRoot . '/' . $file;
	$contents === null ? unlink($path) : file_put_contents($path, $contents);
	expect((new DependencyPreflight($this->preflightRoot))->errors()[0])->toContain('metadata is missing or invalid');
})->with([['composer.json', null], ['composer.lock', 'invalid'], ['composer.lock', '{}'], ['composer.json', '{}'], ['include/vendor/composer/installed.json', '{}'], ['include/vendor/composer/installed.json', 'null']]);

test('preflight reports runtime, extension, vendor and asset failures before loading code', function () {
	file_put_contents($this->preflightRoot . '/include/vendor/composer/installed.json', '{"packages":[]}');
	unlink($this->preflightRoot . '/include/js/jquery.js');
	file_put_contents($this->preflightRoot . '/include/js/htmx.js', '');
	unlink($this->preflightRoot . '/install/install.css');
	$errors = (new DependencyPreflight($this->preflightRoot, '8.2.0', []))->errors();
	expect(implode(' ', $errors))->toContain('supported PHP', 'extension json', 'test/package', 'jquery.js', 'htmx.js', 'install/install.css');
	expect((new DependencyPreflight($this->preflightRoot, '9.0.0', ['json']))->errors()[0])->toContain('supported PHP');
});

test('preflight requires posix, and pcntl for the CLI SAPI, everywhere except Windows', function (string $os, string $sapi, array $extensions, array $missing) {
	$errors = array_map(static fn (string $name) : string => 'Enable the PHP extension ' . $name . ' in the installer runtime.', $missing);
	expect((new DependencyPreflight($this->preflightRoot, extensions: ['json', ...$extensions], sapi: $sapi, osFamily: $os))->errors())->toBe($errors);
})->with([
	'Linux CLI without either'   => ['Linux', 'cli', [], ['pcntl', 'posix']],
	'Linux CLI without pcntl'    => ['Linux', 'cli', ['posix'], ['pcntl']],
	'Linux CLI with both'        => ['Linux', 'cli', ['pcntl', 'posix'], []],
	'Linux FPM without pcntl'    => ['Linux', 'fpm-fcgi', ['posix'], []],
	'Linux Apache without posix' => ['Linux', 'apache2handler', [], ['posix']],
	'FreeBSD CLI without either' => ['BSD', 'cli', [], ['pcntl', 'posix']],
	'Windows CLI'                => ['Windows', 'cli', [], []],
	'Windows IIS'                => ['Windows', 'cgi-fcgi', [], []],
]);

test('composer.json does not require extensions that Windows PHP does not have', function () {
	$root = dirname(__DIR__, 3);

	foreach ([json_decode(file_get_contents($root . '/composer.json'), true)['require'], json_decode(file_get_contents($root . '/composer.lock'), true)['platform']] as $requirements) {
		expect($requirements)->not->toHaveKeys(['ext-pcntl'])->not->toHaveKeys(['ext-posix']);
	}
});

test('preflight captures platform and autoloader failures without exposing their output', function (string $file) {
	file_put_contents($this->preflightRoot . '/' . $file, '<?php echo "credential-secret"; throw new RuntimeException("credential-secret");');
	expect((new DependencyPreflight($this->preflightRoot))->errors())->toBe(['Composer platform or autoloader verification failed. Run composer check-platform-reqs --no-dev and cli/prepare_install.sh in this PHP environment.']);
})->with(['include/vendor/composer/platform_check.php', 'include/vendor/autoload.php']);

test('preflight reports the platform failure raised by older Composer releases', function () {
	// Composer 2.2 LTS ends platform_check.php with a fatal user error, which stops
	// PHP unless it is converted, so the check runs in a process of its own.
	file_put_contents($this->preflightRoot . '/include/vendor/composer/platform_check.php', '<?php trigger_error("credential-secret", E_USER_ERROR);');
	$code   = 'require $argv[1]; print json_encode((new \Cacti\Installer\DependencyPreflight($argv[2]))->errors()) . PHP_EOL;';
	$result = (new CommandRunner())->run([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-r', $code, dirname(__DIR__, 3) . '/lib/Installer/DependencyPreflight.php', $this->preflightRoot]);

	expect($result['exitCode'])->toBe(0)
		->and(implode('', $result['output']))->not->toContain('credential-secret')
		->and(json_decode(end($result['output']), true))->toBe(['Composer platform or autoloader verification failed. Run composer check-platform-reqs --no-dev and cli/prepare_install.sh in this PHP environment.']);
});

test('preflight leaves the error handler of its caller in place', function () {
	$handler = static fn () : bool => true;
	set_error_handler($handler);

	try {
		expect((new DependencyPreflight($this->preflightRoot))->errors())->toBe([]);
		file_put_contents($this->preflightRoot . '/include/vendor/composer/platform_check.php', '<?php trigger_error("credential-secret", E_USER_ERROR);');
		expect((new DependencyPreflight($this->preflightRoot))->errors())->toHaveCount(1);
		$current = set_error_handler(null);
		restore_error_handler();
	} finally {
		restore_error_handler();
	}

	expect($current)->toBe($handler);
});

test('run reports preserve failed terminal state and reject arbitrary diagnostic data', function () {
	$report = new \Cacti\Installer\RunReport();
	$report->record('preflight', -1, true);
	$report->record('migration', 1.5, false);
	$report->finish(true, new CompletionWarnings());
	$data = json_decode($report->encode(), true);
	expect($data['state'])->toBe('failed')->and($data['operations'][0]['duration_seconds'])->toBe(0)
		->and($data['operations'][1]['duration_seconds'])->toBe(1.5)
		->and($data['run_id'])->toMatch('/^[a-f0-9]{32}$/');
	expect(fn () => $report->record('schema', 1, true))->toThrow(LogicException::class);
	expect(fn () => (new \Cacti\Installer\RunReport())->record('password=secret', 1, true))->toThrow(LogicException::class);
});

test('run report distinguishes success, warnings and failure', function (bool $success, bool $warnings, string $expected) {
	$report = new \Cacti\Installer\RunReport();
	$report->finish($success, new CompletionWarnings($warnings ? ['failed' => [2]] : []));
	expect(json_decode($report->encode(), true)['state'])->toBe($expected);
})->with([[true, false, 'succeeded'], [true, true, 'completed_with_warnings'], [false, false, 'failed']]);

test('upgrade plans include only migrations in the requested range and preserve selected effects', function () {
	$plan = new \Cacti\Installer\UpgradePlan('1.2.22', '1.3.0', ['1.2.21', '1.2.22', '1.2.23', '1.3.0', '1.4.0'], ['custom template'], ['host'], ['missing: disabled'], [2, 3]);
	$data = json_decode($plan->encode(), true);
	expect((new \Cacti\Installer\UpgradePlan('new_install', '1.3.0', ['1.2.22', '1.3.0']))->migrations)->toBe([]);
	expect($data['migrations'])->toBe(['1.2.23', '1.3.0'])->and($data['templates'])->toBe(['custom template'])
		->and($data['tables'])->toBe(['host'])->and($data['collectors'])->toBe([2, 3]);
});

test('upgrade plans list the migrations that the upgrade runs for lettered releases', function (string $from, array $expected) {
	$versions = ['0.8.6k', '0.8.7', '0.8.7a', '0.8.7b', '0.8.8', '0.8.8a', '0.8.8b', '1.0.0'];
	$runs     = array_values(array_filter($versions, fn (string $version) : bool => cacti_version_compare($version, $from, '>')));
	$plan     = new \Cacti\Installer\UpgradePlan($from, '1.0.0', $versions);

	expect($plan->migrations)->toBe($expected)->and($plan->migrations)->toBe($runs);
})->with([
	'release before its letters' => ['0.8.7', ['0.8.7a', '0.8.7b', '0.8.8', '0.8.8a', '0.8.8b', '1.0.0']],
	'first letter'               => ['0.8.7a', ['0.8.7b', '0.8.8', '0.8.8a', '0.8.8b', '1.0.0']],
	'last release series'        => ['0.8.8a', ['0.8.8b', '1.0.0']],
]);

test('completion warnings ignore a state that is not a list', function () {
	$warnings = (new CompletionWarnings())->withCollectors(['failed' => 3, 'skipped' => [4]])->withAuthentication(['ldap_without_server' => null]);

	expect($warnings->collectors)->toBe(['skipped' => [4]])->and($warnings->authentication)->toBe([]);
});

test('authentication postconditions preserve valid mappings and block unreadable provider parameters', function () {
	$checker   = new \Cacti\Installer\AuthenticationRequirements();
	$providers = [
		['id' => 7, 'type' => 1, 'enabled' => 'on', 'parameters' => '{"server":"ldap"}'],
		['id' => 8, 'type' => 1, 'enabled' => '', 'parameters' => null],
		['id' => 9, 'type' => 2, 'enabled' => 'on', 'parameters' => '{}'],
	];
	expect($checker->errors($providers))->toBe([])
		->and($checker->warnings($providers, [0, 1007, 1008, 1009]))->toBe([]);
	$providers[0]['parameters'] = 'invalid';
	expect($checker->errors($providers))->toBe(['Provider 7 has invalid parameters. Restore its configuration before retrying.']);
});

test('authentication mappings that already deny login are warnings, not upgrade failures', function () {
	$checker   = new \Cacti\Installer\AuthenticationRequirements();
	$providers = [
		['id' => 7, 'type' => 1, 'enabled' => 'on', 'parameters' => '{"server":"ldap"}'],
		['id' => 9, 'type' => 1, 'enabled' => 'on', 'parameters' => '{}'],
		['id' => 10, 'type' => 1, 'enabled' => '', 'parameters' => '{}'],
	];
	expect($checker->errors($providers))->toBe([])
		->and($checker->warnings($providers, [1007, 1011, 1011, 0]))->toBe(['ldap_without_server' => [9], 'realms_without_provider' => [1011]]);
});

test('completion warnings carry authentication repairs alongside collectors', function () {
	$report = (new CompletionWarnings())->withAuthentication(['ldap_without_server' => [9, 9], 'realms_without_provider' => [1011], 'unknown' => [1]])
		->withCollectors(['failed' => [2]]);
	expect($report->authentication)->toBe(['ldap_without_server' => [9], 'realms_without_provider' => [1011]])
		->and($report->collectors)->toBe(['failed' => [2]])
		->and(CompletionWarnings::decode($report->encode()))->toEqual($report)
		->and((new CompletionWarnings())->withAuthentication(['realms_without_provider' => [1011]])->hasWarnings())->toBeTrue()
		->and(CompletionWarnings::decode('{"authentication":{"realms_without_provider":[0,"x",1011]}}')->authentication)->toBe(['realms_without_provider' => [1011]])
		->and(CompletionWarnings::decode('{"authentication":"invalid"}')->hasWarnings())->toBeFalse();
});

test('preflight detects missing dependency entry points even when installed metadata is present', function () {
	expect((new DependencyPreflight($this->preflightRoot, requiredClasses: ['Cacti\\Installer\\MissingDependencyFixture']))->errors())->toBe(['Composer platform or autoloader verification failed. Run composer check-platform-reqs --no-dev and cli/prepare_install.sh in this PHP environment.']);
});

test('run reports record controlled migration versions and reject arbitrary version content', function () {
	$report = new \Cacti\Installer\RunReport();
	$report->record('migration', 1, true, '1.3.0');
	expect(json_decode($report->encode(), true)['operations'][0]['version'])->toBe('1.3.0');
	expect(fn () => $report->record('migration', 1, true, 'password=secret'))->toThrow(LogicException::class);
});

test('long installer reports fit the settings column and retain the failed migration', function () {
	$report = new \Cacti\Installer\RunReport();

	for ($i = 0; $i < 100; $i++) {
		$report->record('migration', 0.123456789, true, '1.2.' . $i);
	}
	$report->record('migration', 1.5, false, '1.3.0');
	$encoded = $report->encode();
	$data    = json_decode($encoded, true, flags: JSON_THROW_ON_ERROR);
	expect(strlen($encoded))->toBeLessThanOrEqual(4096)
		->and($data['operations_omitted'])->toBeGreaterThan(0)
		->and($data['state'])->toBe('failed')
		->and($data['operations'][array_key_last($data['operations'])]['version'])->toBe('1.3.0');
});

test('large collector warnings keep valid JSON and disclose omitted IDs', function () {
	$report = new \Cacti\Installer\RunReport();
	$report->finish(true, new CompletionWarnings(['failed' => range(1, 2000)]));
	$encoded = $report->encode();
	$data    = json_decode($encoded, true, flags: JSON_THROW_ON_ERROR);
	expect(strlen($encoded))->toBeLessThanOrEqual(4096)
		->and($data['warning_ids_omitted'])->toBeGreaterThan(0)
		->and(count($data['warnings']['collectors']['failed']) + $data['warning_ids_omitted'])->toBe(2000)
		->and($data['state'])->toBe('completed_with_warnings');
});

test('large authentication warnings keep valid JSON and disclose omitted IDs', function () {
	$report = new \Cacti\Installer\RunReport();
	$report->finish(true, (new CompletionWarnings())->withAuthentication(['realms_without_provider' => range(1000, 2999)]));
	$data = json_decode($report->encode(), true, flags: JSON_THROW_ON_ERROR);
	expect($data['state'])->toBe('completed_with_warnings')
		->and($data['warning_ids_omitted'])->toBeGreaterThan(0)
		->and(count($data['warnings']['authentication']['realms_without_provider']) + $data['warning_ids_omitted'])->toBe(2000);
});

test('a single oversized diagnostic entry fails instead of returning unpersistable JSON', function () {
	$report = new \Cacti\Installer\RunReport();
	$report->record('migration', 1, false, '1.2.' . str_repeat('9', 4096));
	expect(fn () => $report->encode())->toThrow(LogicException::class, 'Installer report exceeds its storage limit');
});

test('preflight checks the directory of every locked package instead of a fixed class list', function () {
	$preflight = new DependencyPreflight($this->preflightRoot);
	expect($preflight->errors())->toBe([]);

	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->preflightRoot . '/include/vendor/test', FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
		$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
	}
	rmdir($this->preflightRoot . '/include/vendor/test');
	expect($preflight->errors())->toBe(['Prepare the locked Composer package test/package with cli/prepare_install.sh.']);

	file_put_contents($this->preflightRoot . '/include/vendor/composer/installed.json', '{"packages":[{"name":"test/package","version":"1.0"}]}');
	expect($preflight->errors())->toBe(['Prepare the locked Composer package test/package with cli/prepare_install.sh.']);

	// A metapackage has no files of its own.
	preflight_write_lock($this->preflightRoot, [['name' => 'test/package', 'version' => '1.0', 'type' => 'metapackage']]);
	file_put_contents($this->preflightRoot . '/include/vendor/composer/installed.json', '{"packages":[{"name":"test/package","version":"1.0","type":"metapackage"}]}');
	expect($preflight->errors())->toBe([]);
});

test('preflight names no dependency class, so replacing a package does not break it', function () {
	// A fresh PHP process has no autoloader, so any class the preflight insists on is missing.
	$script = 'require ' . var_export(dirname(__DIR__, 3) . '/lib/Installer/DependencyPreflight.php', true) . ';'
		. ' echo json_encode((new Cacti\\Installer\\DependencyPreflight(' . var_export($this->preflightRoot, true) . ', extensions: ["json", "pcntl", "posix"]))->errors());';
	$result = (new CommandRunner())->run([PHP_BINARY, '-n', '-r', $script]);

	expect($result['exitCode'])->toBe(0)
		->and(json_decode(implode('', $result['output']), true))->toBe([])
		->and(file_get_contents(dirname(__DIR__, 3) . '/lib/Installer/DependencyPreflight.php'))->not->toContain('CsrfTokenManager');
});

test('a vendor tree prepared with --ignore-platform-reqs is a warning when it matches composer.lock', function () {
	unlink($this->preflightRoot . '/include/vendor/composer/platform_check.php');
	$preflight = new DependencyPreflight($this->preflightRoot);

	expect($preflight->errors())->toBe([])
		->and($preflight->warnings())->toBe(['Composer did not generate include/vendor/composer/platform_check.php, so the platform requirements of the locked packages were not checked. Run composer check-platform-reqs --no-dev in this PHP environment.']);

	file_put_contents($this->preflightRoot . '/include/vendor/composer/installed.json', '{"packages":[]}');
	expect($preflight->errors())->toBe(['Prepare the locked Composer package test/package with cli/prepare_install.sh.']);
});

test('a vendor tree with its platform check has no preflight warning', function () {
	expect((new DependencyPreflight($this->preflightRoot))->warnings())->toBe([]);
});

test('preflight hands each warning to the caller and returns the errors', function () {
	unlink($this->preflightRoot . '/include/vendor/composer/platform_check.php');
	$preflight = new DependencyPreflight($this->preflightRoot);
	$warnings  = [];

	expect($preflight->report(function (string $warning) use (&$warnings) : void { $warnings[] = $warning; }))->toBe([])
		->and($warnings)->toBe($preflight->warnings());
});

test('the shipped composer.lock content hash matches composer.json', function () {
	$root = dirname(__DIR__, 3);
	expect(DependencyPreflight::contentHash(json_decode(file_get_contents($root . '/composer.json'), true)))
		->toBe(json_decode(file_get_contents($root . '/composer.lock'), true)['content-hash']);
});

test('preflight rejects an empty package directory', function () {
	$package = $this->preflightRoot . '/include/vendor/test/package';

	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($package, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
		$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
	}
	expect((new DependencyPreflight($this->preflightRoot))->errors())->toBe(['Prepare the locked Composer package test/package with cli/prepare_install.sh.']);
});

test('preflight rejects a package whose autoloaded file or class is missing', function (array $autoload) {
	file_put_contents($this->preflightRoot . '/include/vendor/composer/installed.json', json_encode(['packages' => [preflight_installed_package($autoload)]]));
	expect((new DependencyPreflight($this->preflightRoot))->errors())->toBe(['Prepare the locked Composer package test/package with cli/prepare_install.sh.']);
})->with([
	'missing files entry'      => [['files' => ['missing.php']]],
	'psr-4 directory missing'  => [['psr-4' => ['Fixture\\Package\\' => 'missing/']]],
	'psr-4 class not declared' => [['psr-4' => ['Fixture\\Absent\\' => ['absent/']]]],
	'psr-4 class fails to load' => [['psr-4' => ['Fixture\\Broken\\' => 'broken/']]],
]);

test('preflight finds the nearest class file below a psr-4 directory', function () {
	file_put_contents($this->preflightRoot . '/include/vendor/composer/installed.json', json_encode(['packages' => [preflight_installed_package(['psr-4' => ['Fixture\\Nested\\' => ['nested/']]])]]));
	expect((new DependencyPreflight($this->preflightRoot))->errors())->toBe([]);
});

test('preflight accepts packages whose autoload map it does not spot-check', function () {
	file_put_contents($this->preflightRoot . '/include/vendor/composer/installed.json', json_encode(['packages' => [preflight_installed_package(['classmap' => ['src/']])]]));
	expect((new DependencyPreflight($this->preflightRoot))->errors())->toBe([]);
});

test('preflight rejects a composer.json requirement missing from composer.lock', function () {
	preflight_write_lock($this->preflightRoot, []);
	expect((new DependencyPreflight($this->preflightRoot))->errors())->toContain('composer.lock does not lock test/package, which composer.json requires. Run composer update --lock and cli/prepare_install.sh.');
});

test('preflight rejects a composer.lock written for a different composer.json', function () {
	file_put_contents($this->preflightRoot . '/composer.lock', json_encode(['content-hash' => md5('other'), 'packages' => [['name' => 'test/package', 'version' => '1.0']]]));
	expect((new DependencyPreflight($this->preflightRoot))->errors())->toBe(['composer.lock is out of date with composer.json. Run composer update --lock and cli/prepare_install.sh.']);
});

test('preflight treats PHP platform packages and replaced or provided names as locked', function (array $require, array $package) {
	file_put_contents($this->preflightRoot . '/composer.json', json_encode(['config' => ['platform' => ['php' => '8.3.0']], 'require' => ['php' => '^8.3', 'test/package' => '^1.0'] + $require]));
	preflight_write_lock($this->preflightRoot, [['name' => 'test/package', 'version' => '1.0'] + $package]);
	expect((new DependencyPreflight($this->preflightRoot))->errors())->toBe([]);
})->with([
	'64-bit, IPv6 and ZTS PHP'  => [['php-64bit' => '*', 'php-ipv6' => '*', 'php-zts' => '*', 'hhvm' => '*'], []],
	'replaced by a locked package' => [['other/replaced' => '^1.0'], ['replace' => ['other/replaced' => 'self.version']]],
	'provided by a locked package' => [['other/provided' => '^1.0'], ['provide' => ['Other/Provided' => '1.0']]],
]);

