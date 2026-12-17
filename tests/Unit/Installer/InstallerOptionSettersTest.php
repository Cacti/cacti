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

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once CACTI_PATH_BASE . '/include/global.php';
require_once CACTI_PATH_BASE . '/install/functions.php';
require_once CACTI_PATH_LIBRARY . '/installer.php';

/**
 * An installer that skipped its constructor, so no database is read, with the
 * state the setters write to initialised and a sqlite stand-in for Cacti's
 * database.
 */
function installer_setters_make() : Installer {
	$installer = (new ReflectionClass(Installer::class))->newInstanceWithoutConstructor();
	$state     = [
		'errors'            => [],
		'stepError'         => false,
		'cronInterval'      => 0,
		'automationRange'   => '',
		'adminEmailAddress' => '',
		'old_cacti_version' => '',
	];

	foreach ($state as $property => $value) {
		(new ReflectionProperty(Installer::class, $property))->setValue($installer, $value);
	}

	return $installer;
}

function installer_setters_call(Installer $installer, string $method, mixed ...$arguments) : mixed {
	return (new ReflectionMethod(Installer::class, $method))->invokeArgs($installer, $arguments);
}

function installer_setters_true_false(Installer $installer, mixed $param, mixed &$field, string $option, bool $save) : bool {
	$arguments = [$param, &$field, $option, $save];

	return (new ReflectionMethod(Installer::class, 'setTrueFalse'))->invokeArgs($installer, $arguments);
}

function installer_setters_get(Installer $installer, string $property) : mixed {
	return (new ReflectionProperty(Installer::class, $property))->getValue($installer);
}

beforeEach(function () : void {
	global $database_sessions, $database_hostname, $database_port, $database_default, $local_db_cnn_id, $cron_intervals;

	$this->saved = [$database_sessions, $database_hostname, $database_port, $database_default, $local_db_cnn_id, $cron_intervals];

	$cron_intervals = [60 => 'Every Minute', 300 => 'Every 5 Minutes'];

	$database_hostname = 'installer-setters';
	$database_port     = 0;
	$database_default  = 'installer-setters';

	$this->db = new PDO('sqlite::memory:');
	$this->db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$this->db->exec('CREATE TABLE user_auth (username TEXT, email_address TEXT)');
	$this->db->exec("INSERT INTO user_auth VALUES ('admin', ''), ('guest', '')");

	$database_sessions = ["$database_hostname:$database_port:$database_default" => $this->db];
	$local_db_cnn_id   = $this->db;
	$this->installer   = installer_setters_make();
});

afterEach(function () : void {
	global $database_sessions, $database_hostname, $database_port, $database_default, $local_db_cnn_id, $cron_intervals;

	[$database_sessions, $database_hostname, $database_port, $database_default, $local_db_cnn_id, $cron_intervals] = $this->saved;
});

function installer_setters_setting(PDO $db, string $name) : mixed {
	$statement = $db->prepare('SELECT value FROM settings WHERE name = ?');
	$statement->execute([$name]);

	return $statement->fetchColumn();
}

describe('setTrueFalse', function () : void {
	it('maps the accepted spellings onto a boolean and reports success', function (mixed $input, bool $expected) : void {
		$field  = null;
		$result = installer_setters_true_false($this->installer, $input, $field, 'flag', false);

		expect($result)->toBeTrue()->and($field)->toBe($expected);
	})->with([
		'true'         => [true, true],
		'word true'    => ['true', true],
		'on'           => ['on', true],
		'int one'      => [1, true],
		'string one'   => ['1', true],
		'false'        => [false, false],
		'word false'   => ['false', false],
		'empty string' => ['', false],
		'int zero'     => [0, false],
		'string zero'  => ['0', false],
	]);

	it('rejects anything else and leaves the field untouched', function (mixed $input) : void {
		$field  = 'untouched';
		$result = installer_setters_true_false($this->installer, $input, $field, 'flag', false);

		expect($result)->toBeFalse()->and($field)->toBe('untouched');
	})->with([
		'yes'       => 'yes',
		'off'       => 'off',
		'two'       => 2,
		'null'      => null,
		'uppercase' => 'TRUE',
		'array'     => [[]],
	]);

	it('records the value under the install_ prefix when asked to save', function () : void {
		$field = null;
		installer_setters_true_false($this->installer, 'on', $field, 'my_flag', true);

		expect(installer_setters_setting($this->db, 'install_my_flag'))->toBe('on');
	});

	it('records nothing when the value is rejected', function () : void {
		$field = null;
		installer_setters_true_false($this->installer, 'maybe', $field, 'my_flag', true);

		expect(installer_setters_setting($this->db, 'install_my_flag'))->toBeFalse();
	});
});

describe('automation mode and override', function () : void {
	it('accepts zero and one for the automation mode', function (int $mode, bool $expected) : void {
		installer_setters_call($this->installer, 'setAutomationMode', $mode);

		expect(installer_setters_get($this->installer, 'automationMode'))->toBe($expected)
			->and(installer_setters_get($this->installer, 'errors'))->toBe([]);
	})->with([
		'off' => [0, false],
		'on'  => [1, true],
	]);

	it('records an error in the profile step for an unusable automation mode', function () : void {
		installer_setters_call($this->installer, 'setAutomationMode', 7);

		$errors = installer_setters_get($this->installer, 'errors');

		expect($errors)->toHaveKey('Automation')
			->and($errors['Automation'])->toHaveKey('Mode')
			->and(installer_setters_get($this->installer, 'stepError'))->toBe(Installer::STEP_PROFILE_AND_AUTOMATION)
			->and(installer_setters_get($this->installer, 'automationMode'))->toBeNull();
	});

	it('leaves the automation mode alone when none is supplied', function () : void {
		installer_setters_call($this->installer, 'setAutomationMode', -1);

		expect(installer_setters_get($this->installer, 'automationMode'))->toBeNull()
			->and(installer_setters_get($this->installer, 'errors'))->toBe([]);
	});

	it('accepts on and off for the automation override and rejects other words', function () : void {
		installer_setters_call($this->installer, 'setAutomationOverride', 'on');
		expect(installer_setters_get($this->installer, 'automationOverride'))->toBeTrue();

		installer_setters_call($this->installer, 'setAutomationOverride', 'false');
		expect(installer_setters_get($this->installer, 'automationOverride'))->toBeFalse();

		installer_setters_call($this->installer, 'setAutomationOverride', 'sometimes');
		expect(installer_setters_get($this->installer, 'errors'))->toHaveKey('Automation')
			->and(installer_setters_get($this->installer, 'automationOverride'))->toBeFalse();
	});
});

describe('setCronInterval', function () : void {
	it('accepts an interval Cacti offers and stores it', function (mixed $interval, int $expected) : void {
		installer_setters_call($this->installer, 'setCronInterval', $interval);

		expect(installer_setters_get($this->installer, 'cronInterval'))->toBe($expected)
			->and(installer_setters_setting($this->db, 'cron_interval'))->toBe((string) $interval);
	})->with([
		'every minute'  => [60, 60],
		'string minute' => ['60', 60],
		'five minutes'  => [300, 300],
	]);

	it('rejects an interval Cacti does not offer', function (mixed $interval) : void {
		installer_setters_call($this->installer, 'setCronInterval', $interval);

		expect(installer_setters_get($this->installer, 'cronInterval'))->toBe(0)
			->and(installer_setters_get($this->installer, 'errors'))->toHaveKey('Poller')
			->and(installer_setters_setting($this->db, 'cron_interval'))->toBeFalse();
	})->with([
		'ten minutes' => 600,
		'text'        => 'hourly',
	]);

	it('does nothing when no interval is supplied', function () : void {
		installer_setters_call($this->installer, 'setCronInterval', null);

		expect(installer_setters_get($this->installer, 'cronInterval'))->toBe(0)
			->and(installer_setters_get($this->installer, 'errors'))->toBe([]);
	});
});

describe('setAutomationRange', function () : void {
	it('keeps a valid range, stores it and raises no error', function (string $range) : void {
		installer_setters_call($this->installer, 'setAutomationRange', $range);

		expect(installer_setters_get($this->installer, 'automationRange'))->toBe($range)
			->and(installer_setters_get($this->installer, 'errors'))->toBe([])
			->and(installer_setters_setting($this->db, 'install_automation_range'))->toBe($range);
	})->with([
		'one cidr network'  => '192.168.10.0/24',
		'several networks'  => '10.0.0.0/8,172.16.0.0/12',
		'trailing wildcard' => '10.1.*.*',
	]);

	it('reports each network it cannot parse', function () : void {
		installer_setters_call($this->installer, 'setAutomationRange', '10.0.0.0/24,not-a-network');

		$errors = installer_setters_get($this->installer, 'errors');

		expect($errors['Automation']['Range'])->toContain('not-a-network')
			->and($errors['Automation']['Range'])->not->toContain('10.0.0.0/24');
	});

	it('clears the range when an empty one is supplied', function () : void {
		installer_setters_call($this->installer, 'setAutomationRange', '10.0.0.0/24');
		installer_setters_call($this->installer, 'setAutomationRange', '');

		expect(installer_setters_get($this->installer, 'automationRange'))->toBe('');
	});
});

describe('setAdminEmailAddress', function () : void {
	it('writes a valid address to the admin account only', function () : void {
		installer_setters_call($this->installer, 'setAdminEmailAddress', 'ops@example.com');

		$rows = $this->db->query('SELECT username, email_address FROM user_auth ORDER BY username')->fetchAll(PDO::FETCH_KEY_PAIR);

		expect($rows)->toBe(['admin' => 'ops@example.com', 'guest' => ''])
			->and(installer_setters_get($this->installer, 'adminEmailAddress'))->toBe('ops@example.com');
	});

	it('refuses an invalid address and leaves the account unchanged', function (string $address) : void {
		installer_setters_call($this->installer, 'setAdminEmailAddress', $address);

		$stored = $this->db->query("SELECT email_address FROM user_auth WHERE username = 'admin'")->fetchColumn();

		expect($stored)->toBe('')
			->and(installer_setters_get($this->installer, 'errors'))->toHaveKey('Email')
			->and(installer_setters_get($this->installer, 'stepError'))->toBe(Installer::STEP_PROFILE_AND_AUTOMATION);
	})->with([
		'no at sign'      => 'ops.example.com',
		'no domain'       => 'ops@',
		'embedded space'  => 'ops @example.com',
		'quote injection' => "x'; UPDATE user_auth SET username='root';--@example.com",
	]);

	it('accepts an empty address as a decision not to set one', function () : void {
		installer_setters_call($this->installer, 'setAdminEmailAddress', '');

		expect(installer_setters_get($this->installer, 'errors'))->toBe([]);
	});
});

describe('sanitizeRRDVersion', function () : void {
	it('extracts the version number from the text rrdtool prints', function (string $input, string $expected) : void {
		expect(installer_setters_call($this->installer, 'sanitizeRRDVersion', $input, '1.7.2'))->toBe($expected);
	})->with([
		'bare number'     => ['1.8.0', '1.8.0'],
		'v prefix'        => ['v1.9.1', '1.9.1'],
		'word and number' => ['RRDtool version 1.8.0 Copyright', '1.8.0'],
		'newer than 1.3'  => ['1.3', '1.3'],
	]);

	it('falls back to the default for a version older than 1.3 or without digits', function (string $input) : void {
		expect(installer_setters_call($this->installer, 'sanitizeRRDVersion', $input, '1.7.2'))->toBe('1.7.2');
	})->with([
		'old'       => '1.2.30',
		'no digits' => 'unknown',
	]);

	it('returns an empty string with no input and no default', function () : void {
		expect(installer_setters_call($this->installer, 'sanitizeRRDVersion', '', ''))->toBe('');
	});

	it('validates the default itself when no version is supplied', function (string $default, string $expected) : void {
		expect(installer_setters_call($this->installer, 'sanitizeRRDVersion', '', $default))->toBe($expected);
	})->with([
		'valid default' => ['1.7.2', '1.7.2'],
		'old default'   => ['1.2.0', '1.3'],
	]);
});

describe('database state predicates', function () : void {
	it('tells a new install from an upgrade', function (string $version, bool $new, bool $empty, bool $tooOld) : void {
		(new ReflectionProperty(Installer::class, 'old_cacti_version'))->setValue($this->installer, $version);

		expect($this->installer->isNewInstall())->toBe($new)
			->and($this->installer->isDatabaseEmpty())->toBe($empty)
			->and((bool) $this->installer->isDatabaseTooOld())->toBe($tooOld);
	})->with([
		'new install' => ['new_install', true, false, false],
		'empty'       => ['', false, true, false],
		'0.6 series'  => ['0.6.8', false, false, true],
		'0.8 series'  => ['0.8.8h', false, false, false],
		'1.2 series'  => ['1.2.30', false, false, false],
	]);

	it('exits for an empty or ancient database and for nothing else', function (string $version, int|false $expected) : void {
		(new ReflectionProperty(Installer::class, 'old_cacti_version'))->setValue($this->installer, $version);

		expect($this->installer->shouldExitWithReason())->toBe($expected);
	})->with([
		'empty'      => ['', Installer::EXIT_DB_EMPTY],
		'ancient'    => ['0.6.8', Installer::EXIT_DB_OLD],
		'upgradable' => ['1.2.30', false],
		'new'        => ['new_install', false],
	]);
});

describe('isValidCollation', function () : void {
	it('accepts utf8mb4 by collation or by character set', function (array $collation, array $charset, bool $expected) : void {
		expect($this->installer->isValidCollation($collation, $charset, 'database'))->toBe($expected);
	})->with([
		'collation only' => [['collation_database' => 'utf8mb4_unicode_ci'], [], true],
		'charset only'   => [[], ['charset_database' => 'utf8mb4'], true],
		'both wrong'     => [['collation_database' => 'latin1_swedish_ci'], ['charset_database' => 'latin1'], false],
		'other type'     => [['collation_server' => 'utf8mb4_unicode_ci'], ['charset_server' => 'utf8mb4'], false],
		'nothing'        => [[], [], false],
		'general ci'     => [['collation_database' => 'utf8mb4_general_ci'], [], false],
	]);
});
