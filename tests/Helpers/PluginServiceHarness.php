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

use Cacti\Plugin\PluginInstaller;
use Psr\Log\AbstractLogger;
use Symfony\Component\Lock\Store\PdoStore;

require_once __DIR__ . '/FakeMySQLPDO.php';

/**
 * A throwaway plugins directory, an SQLite database holding the plugin tables,
 * a real database lock and a logger that keeps what it is given, for tests of
 * the plugin service.
 */
final class PluginServiceHarness {
	public string $root;
	public string $plugins;
	public FakeMySQLPDO $db;
	public PDO $lockDb;
	public AbstractLogger $logger;

	/** @var array<string, array{bool, mixed}> */
	private array $saved = [];

	/**
	 * Creates the directory, database and lock store, and points Cacti's
	 * database globals at them.
	 */
	public function __construct() {
		$this->root    = sys_get_temp_dir() . '/cacti_plugin_service_' . bin2hex(random_bytes(6));
		$this->plugins = $this->root . '/plugins';
		mkdir($this->plugins, 0755, true);

		foreach (['database_hostname', 'database_port', 'database_default', 'database_sessions', 'database_total_queries', 'database_last_error', 'affected_rows', 'error_logged', '_SESSION', 'config'] as $key) {
			$this->saved[$key] = [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
		}

		// SQLite has no NOW(); api_plugin_install() uses it.
		$this->db = new class extends FakeMySQLPDO {
			/**
			 * Prepares a statement with NOW() replaced.
			 *
			 * @param string       $query   The SQL.
			 * @param array<mixed> $options PDO options.
			 *
			 * @return PDOStatement|false The statement.
			 */
			public function prepare(string $query, array $options = []) : PDOStatement|false {
				return parent::prepare(str_replace('NOW()', 'CURRENT_TIMESTAMP', $query), $options);
			}
		};
		$this->db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
		$this->db->exec('CREATE TABLE user_auth (id INTEGER, username TEXT)');
		$this->db->exec('CREATE TABLE plugin_config (id INTEGER PRIMARY KEY, directory TEXT, name TEXT, author TEXT, webpage TEXT, version TEXT, last_updated TEXT, status INTEGER DEFAULT 0)');
		// NOCASE stands in for MySQL's case-insensitive collation.
		$this->db->exec('CREATE TABLE plugin_available (plugin TEXT COLLATE NOCASE, tag_name TEXT COLLATE NOCASE, published_at TEXT, archive TEXT, is_branch INTEGER NOT NULL DEFAULT 0)');
		$this->db->exec('CREATE TABLE plugin_hooks (id INTEGER PRIMARY KEY, name TEXT, hook TEXT, file TEXT, function TEXT, status INTEGER DEFAULT 1)');
		$this->db->exec('CREATE TABLE poller (id INTEGER, last_status TEXT, disabled TEXT)');
		$this->db->exec('CREATE TABLE plugin_archive (id INTEGER PRIMARY KEY AUTOINCREMENT, plugin TEXT, description TEXT, author TEXT, webpage TEXT, version TEXT, requires TEXT, compat TEXT, user_id INTEGER, dir_md5sum TEXT, last_updated TEXT, archive_note TEXT, archive TEXT)');

		$GLOBALS['database_hostname']      = 'plugin-service-test';
		$GLOBALS['database_port']          = 0;
		$GLOBALS['database_default']       = 'plugin-service-test';
		$GLOBALS['database_sessions']      = ['plugin-service-test:0:plugin-service-test' => $this->db];
		$GLOBALS['database_total_queries'] = 0;
		$_SESSION[SESS_MESSAGES]           = [];

		// The default lock factory uses Cacti's own connection.
		(new PdoStore($this->db, ['db_table' => CactiProcessLock::TABLE]))->createTable();

		$this->lockDb = new PDO('sqlite:' . $this->root . '/locks.sqlite');
		$this->lockDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		(new PdoStore($this->lockDb, ['db_table' => CactiProcessLock::TABLE]))->createTable();

		$this->logger = new class extends AbstractLogger {
			/** @var list<array{string, string}> */
			public array $lines = [];

			/**
			 * Keeps one log line.
			 *
			 * @param mixed             $level   The PSR-3 level.
			 * @param string|Stringable $message The line.
			 * @param array<mixed>      $context Unused.
			 */
			public function log($level, string|Stringable $message, array $context = []) : void {
				$this->lines[] = [(string) $level, (string) $message];
			}
		};
	}

	/**
	 * Restores Cacti's globals and removes the directory.
	 */
	public function close() : void {
		foreach ($this->saved as $key => [$exists, $value]) {
			if ($exists) {
				$GLOBALS[$key] = $value;
			} else {
				unset($GLOBALS[$key]);
			}
		}

		self::removeTree($this->root);
	}

	/**
	 * Returns the lock the installer takes for a plugin.
	 *
	 * @param string $plugin The plugin name.
	 *
	 * @return CactiProcessLock The lock.
	 */
	public function lock(string $plugin) : CactiProcessLock {
		return CactiProcessLock::fromPdo($this->lockDb, 'plugin', $plugin, 0);
	}

	/**
	 * Returns an installer bound to this harness.
	 *
	 * @return PluginInstaller The installer.
	 */
	public function installer() : PluginInstaller {
		return new PluginInstaller($this->plugins, fn (string $plugin) => $this->lock($plugin), $this->logger);
	}

	/**
	 * Writes an installed plugin directory and its plugin_config row.
	 *
	 * @param string                $plugin  The plugin name.
	 * @param array<string, string> $files   Relative path => contents.
	 * @param string                $version The recorded version.
	 */
	public function installed(string $plugin, array $files, string $version = '1.0') : void {
		foreach ($files as $path => $contents) {
			$file = $this->plugins . '/' . $plugin . '/' . $path;

			if (!is_dir(dirname($file))) {
				mkdir(dirname($file), 0755, true);
			}

			file_put_contents($file, $contents);
		}

		$this->db->prepare('INSERT INTO plugin_config (directory, name, author, webpage, version, status) VALUES (?, ?, ?, ?, ?, 1)')
			->execute([$plugin, ucfirst($plugin), 'Cacti tests', '', $version]);
	}

	/**
	 * Returns a valid INFO file.
	 *
	 * @param string $name    The plugin name.
	 * @param string $version The version.
	 * @param string $extra   Extra INFO lines.
	 *
	 * @return string The INFO contents.
	 */
	public static function info(string $name, string $version = '2.0', string $extra = '') : string {
		return "[info]\nname = $name\nversion = $version\nlongname = Fixture\nauthor = Cacti tests\ncompat = 1.0.0\n$extra";
	}

	/**
	 * Builds a tar.gz from raw entries, which may be malformed on purpose.
	 *
	 * @param list<array{0: string, 1?: string, 2?: string, 3?: string}> $entries name, data, type flag, link name.
	 *
	 * @return string The archive.
	 */
	public static function tarball(array $entries) : string {
		$tar = '';

		foreach ($entries as $entry) {
			[$name, $data, $type, $link] = $entry + [1 => '', 2 => '0', 3 => ''];

			$size  = in_array($type, ['0', 'g', 'x', 'L'], true) ? strlen($data) : 0;
			$block = str_pad($name, 100, "\0") . sprintf("%07o\0%07o\0%07o\0%011o\0%011o\0", 0644, 0, 0, $size, 0)
				. '        ' . $type . str_pad($link, 100, "\0") . "ustar\00000" . str_repeat("\0", 247);
			$block = substr_replace($block, sprintf("%06o\0 ", array_sum(array_map(ord(...), str_split($block)))), 148, 8);
			$tar .= $block;

			if ($size > 0) {
				$tar .= $data . str_repeat("\0", (512 - $size % 512) % 512);
			}
		}

		return (string) gzencode($tar . str_repeat("\0", 1024));
	}

	/**
	 * Builds a repository-style tarball with every file under one directory.
	 *
	 * @param array<string, string> $files Relative path => contents.
	 * @param string                $top   The top-level directory.
	 *
	 * @return string The archive.
	 */
	public static function repository(array $files, string $top = 'Cacti-plugin_fixture-abc1234') : string {
		$entries = [['pax_global_header', '52 comment=' . str_repeat('a', 40) . "\n", 'g'], [$top . '/', '', '5']];

		foreach ($files as $path => $contents) {
			$entries[] = [$top . '/' . $path, $contents];
		}

		return self::tarball($entries);
	}

	/**
	 * Lists every path under a directory, relative to it.
	 *
	 * @param string $directory The directory.
	 *
	 * @return list<string> The sorted paths.
	 */
	public static function tree(string $directory) : array {
		if (!is_dir($directory)) {
			return [];
		}

		$paths = [];

		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $file) {
			$paths[] = substr($file->getPathname(), strlen($directory) + 1);
		}

		sort($paths);

		return $paths;
	}

	/**
	 * Removes a directory tree without following links.
	 *
	 * @param string $directory The directory.
	 */
	public static function removeTree(string $directory) : void {
		if (is_link($directory) || is_file($directory)) {
			unlink($directory);

			return;
		}

		if (!is_dir($directory)) {
			return;
		}

		foreach (scandir($directory) ?: [] as $entry) {
			if ($entry !== '.' && $entry !== '..') {
				self::removeTree($directory . '/' . $entry);
			}
		}

		rmdir($directory);
	}
}
