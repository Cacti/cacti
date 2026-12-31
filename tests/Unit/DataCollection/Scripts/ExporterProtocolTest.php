<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

require_once dirname(__DIR__, 4) . '/lib/exporter.php';

/** One scalar sample that the protocol accepts, for text that a test then breaks. */
function exporter_protocol_samples(string $text) : ?array {
	return cacti_exporter_samples($text, ['m' => true]);
}

test('exporter configuration is not looked up for an identity that can never name a device setting', function (int $host, string $profile, int $poller, string $prefix) {
	$lookups = 0;
	$lookup  = static function (string $key, int $id) use (&$lookups) : array {
		$lookups++;

		return ['poller_id' => 1, 'value' => '{"url":"https://exporter.example/metrics"}'];
	};

	expect(cacti_exporter_configuration($host, $profile, $poller, $prefix, $lookup))->toBeNull()
		->and($lookups)->toBe(0);
})->with([
	'no host'             => [0, 'nvidia', 1, 'path_x_'],
	'no collector'        => [7, 'nvidia', 0, 'path_x_'],
	'an upper case name'  => [7, 'Nvidia', 1, 'path_x_'],
	'a name with a dot'   => [7, 'nv.idia', 1, 'path_x_'],
	'a prefix with a dot' => [7, 'nvidia', 1, 'path.x_'],
]);

test('exporter configuration returns the endpoint only for the collector that owns the device and a valid stored value', function () {
	$row    = static fn (int $poller, mixed $value) : callable => static fn (string $key, int $id) : array => ['poller_id' => $poller, 'value' => $value];
	$stored = '{"url":"https://exporter.example/metrics","allow_http":false}';

	expect(cacti_exporter_configuration(7, 'nvidia', 1, 'path_x_', $row(1, $stored)))->toBe(['url' => 'https://exporter.example/metrics', 'allow_http' => false])
		->and(cacti_exporter_configuration(7, 'nvidia', 1, 'path_x_', $row(2, $stored)))->toBeNull()
		->and(cacti_exporter_configuration(7, 'nvidia', 1, 'path_x_', $row(1, '{"url":"http://exporter.example/metrics"}')))->toBeNull()
		->and(cacti_exporter_configuration(7, 'nvidia', 1, 'path_x_', $row(1, 'not json')))->toBeNull()
		->and(cacti_exporter_configuration(7, 'nvidia', 1, 'path_x_', static fn (string $key, int $id) : bool => false))->toBeNull();
});

test('exporter samples refuse a snapshot whose supported sample is malformed or whose limits are exceeded', function () {
	$labels = static fn (int $count) : string => implode(',', array_map(static fn (int $i) : string => "l$i=\"v\"", range(1, $count)));

	expect(exporter_protocol_samples('m{' . $labels(64) . "} 1\n"))->toHaveCount(1)
		->and(exporter_protocol_samples('m{' . $labels(65) . "} 1\n"))->toBeNull()
		->and(exporter_protocol_samples("m{a=\"1\",a=\"2\"} 1\n"))->toBeNull()
		->and(exporter_protocol_samples("m{a=1} 1\n"))->toBeNull()
		->and(exporter_protocol_samples("m{a} 1\n"))->toBeNull()
		->and(exporter_protocol_samples("m\n"))->toBeNull()
		->and(exporter_protocol_samples('m 1'))->toBeNull()
		->and(exporter_protocol_samples(str_repeat('#', 4194304) . 'x'))->toBeNull()
		->and(exporter_protocol_samples(str_repeat("\n", 65536)))->toBeNull()
		->and(exporter_protocol_samples(str_repeat("\n", 65535)))->toBe([]);
});

test('exporter samples keep the label values that the text format escapes', function () {
	$rows = exporter_protocol_samples("m{a=\"x\\\"y\\\\z\\nw\",b=\"2\"} 5 1700\nother{a=\"unsupported\"} not read\n");

	expect($rows)->toBe([['metric' => 'm', 'labels' => ['a' => "x\"y\\z\nw", 'b' => '2'], 'value' => '5', 'timestamp' => '1700']]);
});

test('exporter integers are plain decimals that fit the counter width', function (string $input, ?string $expected) {
	expect(cacti_exporter_integer_string($input))->toBe($expected);
})->with([
	'a whole number written with a zero fraction' => ['1.0', '1'],
	'trailing zero fraction digits'               => ['10.00', '10'],
	'a negative exponent that removes zeros'      => ['100e-2', '1'],
	'a fraction that is not whole'                => ['1.5', null],
	'an exponent that leaves a fraction'          => ['5e-1', null],
	'no digits'                                   => ['', null],
	'only a sign'                                 => ['+', null],
	'only a point'                                => ['.', null],
	'only an exponent'                            => ['e5', null],
	'twenty digits that fit'                      => ['1e19', '10000000000000000000'],
	'twenty digits above the maximum'             => ['2e19', null],
	'twenty-one digits'                           => ['1e20', null],
]);

test('exporter settings are not serialized when they cannot be stored exactly', function () {
	// A URL byte sequence that is not UTF-8 cannot be encoded as JSON, so the command must refuse to store it.
	expect(cacti_exporter_validate_config(['url' => "https://exporter.example/\xFF"]))->toBeTrue()
		->and(cacti_exporter_serialize_config(['url' => "https://exporter.example/\xFF"]))->toBeNull()
		->and(cacti_exporter_serialize_config(['url' => 'https://exporter.example/é']))->toBe('{"url":"https://exporter.example/é"}');
});

/** The statements of cacti_exporter_write_setting() run by SQLite, with the failures a MySQL server can give. */
final class ExporterSettingsStatement extends PDOStatement {
	protected function __construct(private ExporterSettingsPDO $owner) {
	}

	private function kind() : string {
		return match (true) {
			str_contains($this->queryString, '/* lock */') => 'lock',
			str_starts_with($this->queryString, 'SELECT')  => 'read',
			default                                        => 'write',
		};
	}

	public function execute(?array $params = null) : bool {
		$kind = $this->kind();

		if (in_array($kind . '_execute', $this->owner->fail, true)) {
			return false;
		}

		// "ignored" reports success without writing, so the readback no longer matches
		if ($kind === 'write' && in_array('write_ignored', $this->owner->fail, true)) {
			return true;
		}

		return parent::execute($params);
	}

	public function errorCode() : ?string {
		return in_array($this->kind() . '_code', $this->owner->fail, true) ? 'HY000' : parent::errorCode();
	}
}

final class ExporterSettingsPDO extends PDO {
	/** @var list<string> the failures to give: begin, savepoint, release, commit, rollback, <lock|read|write>_<prepare|execute|code>, write_ignored */
	public array $fail        = [];
	public string $definition = 'CREATE TABLE `settings` (`name` varchar(50)) ENGINE=InnoDB';

	public function __construct() {
		parent::__construct('sqlite::memory:');
		$this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
		$this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ExporterSettingsStatement::class, [$this]]);
		$this->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	}

	public function prepare(string $query, array $options = []) : PDOStatement|false {
		$query = str_replace(' FOR UPDATE', ' /* lock */', $query);
		$query = str_replace('ON DUPLICATE KEY UPDATE value = VALUES(value)', 'ON CONFLICT(name) DO UPDATE SET value = excluded.value', $query);
		$kind  = str_contains($query, '/* lock */') ? 'lock' : (str_starts_with($query, 'SELECT') ? 'read' : 'write');

		return in_array($kind . '_prepare', $this->fail, true) ? false : parent::prepare($query, $options);
	}

	public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs) : PDOStatement|false {
		if ($query === 'SHOW CREATE TABLE settings') {
			return $this->definition === '' ? false : parent::query("SELECT 'settings', " . $this->quote($this->definition));
		}

		return parent::query($query);
	}

	public function exec(string $statement) : int|false {
		if (str_starts_with($statement, 'SAVEPOINT') && in_array('savepoint', $this->fail, true) || str_starts_with($statement, 'RELEASE') && in_array('release', $this->fail, true)) {
			return false;
		}

		return parent::exec($statement);
	}

	public function beginTransaction() : bool {
		return in_array('begin', $this->fail, true) ? false : parent::beginTransaction();
	}

	public function commit() : bool {
		return in_array('commit', $this->fail, true) ? false : parent::commit();
	}

	public function rollBack() : bool {
		if (in_array('rollback', $this->fail, true)) {
			throw new PDOException('connection lost');
		}

		return parent::rollBack();
	}

	public function setting(string $name) : string|false|null {
		$row = $this->query("SELECT value FROM settings WHERE name = '$name'")->fetch();

		return $row === false ? false : $row['value'];
	}
}

test('a setting is written, replaced and removed with its readback checked', function () {
	$database = new ExporterSettingsPDO();

	expect(cacti_exporter_write_setting('path_x_7_a', '{"v":1}', $database))->toBeTrue()
		->and($database->setting('path_x_7_a'))->toBe('{"v":1}')
		->and(cacti_exporter_write_setting('path_x_7_a', '{"v":2}', $database))->toBeTrue()
		->and($database->setting('path_x_7_a'))->toBe('{"v":2}')
		->and(cacti_exporter_write_setting('path_x_7_a', null, $database))->toBeTrue()
		->and($database->setting('path_x_7_a'))->toBeFalse()
		->and($database->inTransaction())->toBeFalse();
});

test('a setting that cannot be stored is refused before the database is touched', function (string $name, ?string $value) {
	$database       = new ExporterSettingsPDO();
	$database->fail = ['begin'];

	expect(cacti_exporter_write_setting($name, $value, $database))->toBeFalse()
		->and($database->inTransaction())->toBeFalse();
})->with([
	'a name that starts with a digit' => ['7_name', 'x'],
	'a name in upper case'            => ['Path_x', 'x'],
	'a name over fifty characters'    => [str_repeat('a', 51), 'x'],
	'a value over 4096 bytes'         => ['path_x_7_a', str_repeat('x', 4097)],
]);

test('a setting is not stored on a connection that is missing or is not a PDO', function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;
	$saved = [$database_sessions ?? null, $database_hostname ?? null, $database_port ?? null, $database_default ?? null];

	try {
		$database_hostname = 'localhost';
		$database_port     = '3306';
		$database_default  = 'cacti';
		$database_sessions = ['localhost:3306:cacti' => 'not a connection'];
		expect(cacti_exporter_write_setting('path_x_7_a', 'x'))->toBeFalse();

		$database_sessions = ['localhost:3306:cacti' => new ExporterSettingsPDO()];
		expect(cacti_exporter_write_setting('path_x_7_a', 'x'))->toBeTrue();
	} finally {
		[$database_sessions, $database_hostname, $database_port, $database_default] = $saved;
	}
});

test('every failed step of a setting write leaves the settings as they were and no transaction open', function (array $fail, string $definition) {
	$database = new ExporterSettingsPDO();
	cacti_exporter_write_setting('path_x_7_a', 'before', $database);
	$database->fail       = $fail;
	$database->definition = $definition !== '' ? $definition : $database->definition;

	if ($definition === 'none') {
		$database->definition = '';
	}

	expect(cacti_exporter_write_setting('path_x_7_a', 'after', $database))->toBeFalse()
		->and($database->setting('path_x_7_a'))->toBe('before')
		->and($database->inTransaction())->toBeFalse();

	// removal fails the same way, and the stored value stays
	expect(cacti_exporter_write_setting('path_x_7_a', null, $database))->toBeFalse()
		->and($database->setting('path_x_7_a'))->toBe('before');
})->with([
	'no transaction can start'            => [['begin'], ''],
	'the lock cannot be prepared'         => [['lock_prepare'], ''],
	'the lock cannot be taken'            => [['lock_execute'], ''],
	'the lock read reports an error'      => [['lock_code'], ''],
	'the table definition is unreadable'  => [[], 'none'],
	'a temporary table'                   => [[], 'CREATE TEMPORARY TABLE `settings` (`name` varchar(50)) ENGINE=InnoDB'],
	'a table without transactions'        => [[], 'CREATE TABLE `settings` (`name` varchar(50)) ENGINE=MyISAM'],
	'the write cannot be prepared'        => [['write_prepare'], ''],
	'the write fails'                     => [['write_execute'], ''],
	'the readback cannot be prepared'     => [['read_prepare'], ''],
	'the readback fails'                  => [['read_execute'], ''],
	'the readback reports an error'       => [['read_code'], ''],
	'the write is silently ignored'       => [['write_ignored'], ''],
	'the commit fails'                    => [['commit'], ''],
]);

test('a setting written inside the transaction of the caller stays in that transaction', function () {
	$database = new ExporterSettingsPDO();
	$database->beginTransaction();
	$database->exec("INSERT INTO settings VALUES ('path_x_7_other', 'kept')");

	expect(cacti_exporter_write_setting('path_x_7_a', 'inside', $database))->toBeTrue()
		->and($database->inTransaction())->toBeTrue()
		->and($database->setting('path_x_7_a'))->toBe('inside');

	// a failure undoes only this write, never the work of the caller
	$database->fail = ['write_execute'];
	expect(cacti_exporter_write_setting('path_x_7_b', 'lost', $database))->toBeFalse()
		->and($database->inTransaction())->toBeTrue()
		->and($database->setting('path_x_7_b'))->toBeFalse()
		->and($database->setting('path_x_7_other'))->toBe('kept');

	$database->fail = ['savepoint'];
	expect(cacti_exporter_write_setting('path_x_7_c', 'refused', $database))->toBeFalse()
		->and($database->inTransaction())->toBeTrue();

	$database->fail = ['release'];
	expect(cacti_exporter_write_setting('path_x_7_d', 'refused', $database))->toBeFalse()
		->and($database->inTransaction())->toBeTrue();
	$database->fail = [];
	$database->commit();
	expect($database->setting('path_x_7_other'))->toBe('kept');
});
