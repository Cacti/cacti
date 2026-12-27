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

namespace Cacti\Tests\Integration\Console;

use PDO;

/**
 * A disposable Cacti database and include/config.php for running the real
 * command-line scripts as child processes.
 *
 * Needs CACTI_CONSOLE_DB_HOST, CACTI_CONSOLE_DB_PORT, CACTI_CONSOLE_DB_USER and
 * CACTI_CONSOLE_DB_PASSWORD (or CACTI_CONSOLE_DB_PASSWORD_FILE) for an account
 * that may create and drop the database named by CACTI_CONSOLE_DB_NAME
 * (default cacti_console_test). The scripts read
 * include/config.php, so the fixture writes one and removes it afterwards; it
 * refuses to run in a checkout that already has one.
 */
final class ConsoleCliFixture {
	public const string DEFAULT_DATABASE = 'cacti_console_test';

	private static ?string $skipReason = null;
	private static bool $prepared      = false;
	private static bool $wroteConfig   = false;

	/**
	 * Why the tests cannot run here, or null when they can.
	 */
	public static function skipReason(): ?string {
		self::prepare();

		return self::$skipReason;
	}

	/**
	 * The disposable database, which must be a plain identifier.
	 */
	public static function database(): string {
		$name = (string) (getenv('CACTI_CONSOLE_DB_NAME') ?: self::DEFAULT_DATABASE);

		if (preg_match('/^\w+$/', $name) !== 1) {
			throw new \InvalidArgumentException('CACTI_CONSOLE_DB_NAME must be a plain identifier.');
		}

		return $name;
	}

	public static function root(): string {
		return dirname(__DIR__, 3);
	}

	public static function pdo(): PDO {
		$settings = self::settings();

		$pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s', $settings['host'], $settings['port'], self::database()), $settings['user'], $settings['password']);
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

		return $pdo;
	}

	public static function setting(string $name, string $value): void {
		self::pdo()->prepare('REPLACE INTO settings (name, value) VALUES (?, ?)')->execute([$name, $value]);
	}

	/**
	 * Run a script from the checkout with the given arguments, without a shell.
	 *
	 * @param  list<string>                                       $arguments
	 * @return array{stdout: string, stderr: string, status: int}
	 */
	public static function run(string $script, array $arguments = []): array {
		/* Files, not pipes: a poller starts background children that keep any
		 * inherited pipe open, and reading it would wait for them to end. */
		$stdout  = tmpfile();
		$stderr  = tmpfile();
		$process = proc_open(
			array_merge([PHP_BINARY, self::root() . '/' . $script], $arguments),
			[0 => ['file', '/dev/null', 'r'], 1 => $stdout, 2 => $stderr],
			$pipes,
			self::root()
		);

		if (!is_resource($process) || $stdout === false || $stderr === false) {
			throw new \RuntimeException('Cannot start ' . $script);
		}

		$status = proc_close($process);
		rewind($stdout);
		rewind($stderr);

		return [
			'stdout' => (string) stream_get_contents($stdout),
			'stderr' => (string) stream_get_contents($stderr),
			'status' => $status,
		];
	}

	/**
	 * Remove the configuration this fixture wrote and drop its database.
	 */
	public static function cleanUp(): void {
		if (self::$wroteConfig) {
			@unlink(self::root() . '/include/config.php');
			self::$wroteConfig = false;
		}

		if (self::$prepared && self::$skipReason === null) {
			$settings = self::settings();
			$server   = new PDO(sprintf('mysql:host=%s;port=%d', $settings['host'], $settings['port']), $settings['user'], $settings['password']);
			$server->exec('DROP DATABASE IF EXISTS ' . self::database());
		}

		self::$prepared = false;
	}

	private static function prepare(): void {
		if (self::$prepared) {
			return;
		}

		self::$prepared = true;

		if (getenv('CACTI_CONSOLE_DB_PORT') === false) {
			self::$skipReason = 'Set CACTI_CONSOLE_DB_* for a disposable MariaDB account; see tests/tools/run_console_coverage.sh.';

			return;
		}

		if (file_exists(self::root() . '/include/config.php')) {
			self::$skipReason = 'include/config.php exists; run these tests in a disposable checkout.';

			return;
		}

		$settings = self::settings();
		$server   = new PDO(sprintf('mysql:host=%s;port=%d', $settings['host'], $settings['port']), $settings['user'], $settings['password']);
		$server->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$server->exec('DROP DATABASE IF EXISTS ' . self::database());
		$server->exec('CREATE DATABASE ' . self::database());
		register_shutdown_function(self::cleanUp(...));

		try {
			$server->exec('USE ' . self::database());
			$statement = $server->query((string) file_get_contents(self::root() . '/cacti.sql'));

			if ($statement !== false) {
				while ($statement->nextRowset()) {
					// drain every result of the multi-statement schema
				}
			}

			self::writeConfig($settings);
		} catch (\Throwable $exception) {
			// fail the run loudly, without a half-built database or a stray config.php
			self::cleanUp();

			throw $exception;
		}

		self::setting('path_php_binary', PHP_BINARY);
		self::setting('poller_enabled', 'on');
		self::setting('poller_type', '1');
		self::setting('log_destination', '1');
		self::setting('log_verbosity', '1');

		// keep the poller from starting a discovery scan of the sample network
		$server->exec("UPDATE automation_networks SET enabled = ''");
	}

	/**
	 * @param array{host: string, port: int, user: string, password: string} $settings
	 */
	private static function writeConfig(array $settings): void {
		$config = "<?php\n"
			. '$database_type = ' . var_export('mysql', true) . ";\n"
			. '$database_default = ' . var_export(self::database(), true) . ";\n"
			. '$database_hostname = ' . var_export($settings['host'], true) . ";\n"
			. '$database_username = ' . var_export($settings['user'], true) . ";\n"
			. '$database_password = ' . var_export($settings['password'], true) . ";\n"
			. '$database_port = ' . var_export($settings['port'], true) . ";\n"
			. "\$database_retries = 2;\n\$database_ssl = false;\n\$database_persist = false;\n"
			. "\$poller_id = 1;\n\$url_path = '/cacti/';\n\$cacti_session_name = 'Cacti';\n\$cacti_db_session = false;\n";

		file_put_contents(self::root() . '/include/config.php', $config);
		self::$wroteConfig = true;
	}

	/**
	 * @return array{host: string, port: int, user: string, password: string}
	 */
	private static function settings(): array {
		$file     = getenv('CACTI_CONSOLE_DB_PASSWORD_FILE');
		$password = $file !== false && $file !== '' ? trim((string) file_get_contents($file)) : (string) getenv('CACTI_CONSOLE_DB_PASSWORD');

		return [
			'host'     => (string) (getenv('CACTI_CONSOLE_DB_HOST') ?: '127.0.0.1'),
			'port'     => (int) getenv('CACTI_CONSOLE_DB_PORT'),
			'user'     => (string) (getenv('CACTI_CONSOLE_DB_USER') ?: 'root'),
			'password' => $password,
		];
	}
}
