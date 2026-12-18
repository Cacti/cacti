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

declare(strict_types = 1);

namespace Cacti\Installer;

/** Runs without Composer, a database connection, or network access. */
final readonly class DependencyPreflight {
	/**
	 * Cacti needs these everywhere except Windows, whose PHP does not have them.
	 * Composer cannot limit a requirement to an operating system, so they are
	 * checked here instead of in composer.json.
	 */
	private const UNIX_EXTENSIONS = ['ext-pcntl', 'ext-posix'];

	/**
	 * The packages checked are the ones composer.lock lists, so no dependency
	 * class is named here; $requiredClasses only adds classes a caller needs.
	 *
	 * @param list<string>|null  $extensions
	 * @param list<class-string> $requiredClasses
	 */
	public function __construct(private string $root, private string $phpVersion = PHP_VERSION, private ?array $extensions = null, private array $requiredClasses = [], private string $sapi = PHP_SAPI, private string $osFamily = PHP_OS_FAMILY) {
	}

	/**
	 * Problems that do not stop the installer.
	 *
	 * Composer does not generate platform_check.php when a vendor tree is
	 * installed with --ignore-platform-reqs. errors() still checks the PHP
	 * version, the extensions Cacti requires and every locked package,
	 * but the platform requirements of the packages themselves go unchecked.
	 *
	 * @return list<string>
	 */
	public function warnings() : array {
		return is_file($this->root . '/include/vendor/composer/platform_check.php') ? [] : [
			'Composer did not generate include/vendor/composer/platform_check.php, so the platform requirements of the locked packages were not checked. Run composer check-platform-reqs --no-dev in this PHP environment.'];
	}

	/**
	 * Pass each warning to $warn, then return the errors.
	 *
	 * @param callable(string): mixed $warn
	 *
	 * @return list<string> Actionable messages containing no configuration values.
	 */
	public function report(callable $warn) : array {
		foreach ($this->warnings() as $warning) {
			$warn($warning);
		}

		return $this->errors();
	}

	/** @return list<string> Actionable messages containing no configuration values. */
	public function errors() : array {
		$errors    = [];
		$manifest  = $this->readJson('composer.json');
		$lock      = $this->readJson('composer.lock');
		$installed = $this->readJson('include/vendor/composer/installed.json');

		if ($manifest === null || $lock === null || $installed === null
			|| !is_array($manifest['require'] ?? null) || !is_array($lock['packages'] ?? null)
			|| !is_array($installed['packages'] ?? null)) {
			return ['Dependency metadata is missing or invalid. Deploy a complete release package or run cli/prepare_install.sh.'];
		}

		$minimum = $manifest['config']['platform']['php'] ?? '8.3.0';

		if (version_compare($this->phpVersion, $minimum, '<') || version_compare($this->phpVersion, '9.0.0', '>=')) {
			$errors[] = 'Use a supported PHP runtime (' . $minimum . ' or later in PHP 8).';
		}
		$extensions = array_map('strtolower', $this->extensions ?? get_loaded_extensions());

		$required   = [...array_keys($manifest['require']), ...($this->osFamily === 'Windows' ? [] : self::UNIX_EXTENSIONS)];

		foreach ($required as $name) {
			$extension = strtolower(substr($name, 4));

			// pcntl only builds for the CLI SAPI.
			if (!str_starts_with($name, 'ext-') || ($extension === 'pcntl' && $this->sapi !== 'cli')) {
				continue;
			}

			if (!in_array($extension, $extensions, true)) {
				$errors[] = 'Enable the PHP extension ' . substr($name, 4) . ' in the installer runtime.';
			}
		}

		if (($lock['content-hash'] ?? null) !== self::contentHash($manifest)) {
			$errors[] = 'composer.lock is out of date with composer.json. Run composer update --lock and cli/prepare_install.sh.';
		}

		// A locked package also satisfies the names it replaces or provides.
		$locked = [];

		foreach ($lock['packages'] as $package) {
			foreach ([[$package['name'] => true], $package['replace'] ?? [], $package['provide'] ?? []] as $names) {
				foreach (array_keys(is_array($names) ? $names : []) as $name) {
					$locked[strtolower((string) $name)] = true;
				}
			}
		}

		foreach (array_keys($manifest['require']) as $name) {
			// Platform packages, such as php-64bit or ext-json, are not in the lock.
			if (!preg_match('/^(php|php-.*|hhvm|(ext|lib|composer)-.*)$/i', $name) && !isset($locked[strtolower($name)])) {
				$errors[] = 'composer.lock does not lock ' . $name . ', which composer.json requires. Run composer update --lock and cli/prepare_install.sh.';
			}
		}

		$packages = array_column($installed['packages'], null, 'name');
		$classes  = [];

		foreach ($lock['packages'] as $package) {
			$prepared = $packages[$package['name']] ?? [];
			$path     = $this->root . '/include/vendor/composer/' . (is_string($prepared['install-path'] ?? null) ? $prepared['install-path'] : '');

			// A metapackage has no files; every other package must have a non-empty
			// directory holding the first file or class its autoload map names.
			if (($prepared['version'] ?? null) !== $package['version']
				|| (($package['type'] ?? '') !== 'metapackage'
				&& (!isset($prepared['install-path']) || !is_dir($path) || !(new \FilesystemIterator($path))->valid()
				|| !self::spotCheck($path, is_array($prepared['autoload'] ?? null) ? $prepared['autoload'] : [], $package['name'], $classes)))) {
				$errors[] = 'Prepare the locked Composer package ' . $package['name'] . ' with cli/prepare_install.sh.';
			}
		}

		foreach (['cacti.sql', 'include/vendor/autoload.php',
			'include/js/jquery.js', 'include/js/jquery-ui.js', 'include/js/htmx.js', 'include/js/purify.js',
			'include/js/select2.js', 'include/js/jquery.tablesorter.js', 'include/js/d3.js',
			'include/js/billboard.js', 'include/js/pace.js', 'include/js/big.js', 'include/js/lzjs.js',
			'include/js/screenfull.js', 'include/js/jstree.js', 'include/js/jquery.tablesorter.widgets.js',
			'include/js/jquery.tablesorter.pager.js', 'include/js/jquery.validate/jquery.validate.js',
			'include/js/jquery.validate/jquery.validate.min.js', 'include/js/jquery.validate/additional-methods.js',
			'include/js/jquery.validate/additional-methods.min.js', 'install/install.js', 'include/layout.js',
			'install/install.css', 'include/css/jquery.contextMenu.css', 'include/css/billboard.css',
			'include/fa/css/all.css', 'include/tabler/dist/tabler-icons.min.css',
			'include/vendor/lipis/flag-icons/css/flag-icons.css', 'include/themes/print.css'] as $file) {
			if (!is_readable($this->root . '/' . $file) || filesize($this->root . '/' . $file) === 0) {
				$errors[] = 'Restore the required application file ' . $file . ' from a complete release or run cli/prepare_install.sh.';
			}
		}

		if ($errors === []) {
			// Composer's generated platform check covers transitive platform requirements.
			// Capture its diagnostic output; only controlled messages reach web/CLI output.
			ob_start();
			// Composer 2.2 ends the check with a fatal E_USER_ERROR instead of an exception.
			set_error_handler(static function () : never {
				throw new \RuntimeException('Composer platform check failed');
			}, E_USER_ERROR);

			try {
				if ($this->warnings() === []) {
					require $this->root . '/include/vendor/composer/platform_check.php';
				}
				require_once $this->root . '/include/vendor/autoload.php';

				foreach ($this->requiredClasses as $class) {
					if (!class_exists($class)) {
						throw new \RuntimeException('A required dependency class is unavailable');
					}
				}

				foreach ($classes as $package => $class) {
					if (!self::loads($class)) {
						$errors[] = 'Prepare the locked Composer package ' . $package . ' with cli/prepare_install.sh.';
					}
				}
			} catch (\Throwable) {
				$errors[] = 'Composer platform or autoloader verification failed. Run composer check-platform-reqs --no-dev and cli/prepare_install.sh in this PHP environment.';
			} finally {
				restore_error_handler();
				ob_end_clean();
			}
		}

		return $errors;
	}

	/**
	 * Check the first autoload target of a package and note the class to load later.
	 *
	 * A files entry must exist. A psr-4 namespace must map to a directory holding
	 * a class file; that class is recorded in $classes for the autoloader check.
	 * Other autoload types are covered by the directory check alone.
	 *
	 * @param array<string, mixed>  $autoload The package's autoload map from installed.json
	 * @param array<string, string> $classes  Classes to load once the autoloader is available
	 */
	private static function spotCheck(string $path, array $autoload, string $package, array &$classes) : bool {
		if (is_array($autoload['files'] ?? null) && $autoload['files'] !== []) {
			return is_file($path . '/' . reset($autoload['files']));
		}

		if (is_array($autoload['psr-4'] ?? null) && $autoload['psr-4'] !== []) {
			$prefix = (string) array_key_first($autoload['psr-4']);
			$dirs   = (array) $autoload['psr-4'][$prefix];
			$class  = self::firstClass($path . '/' . rtrim((string) reset($dirs), '/'), $prefix);

			if ($class === null) {
				return false;
			}
			$classes[$package] = $class;
		}

		return true;
	}

	/**
	 * The class of the first class file under a psr-4 directory, nearest first.
	 */
	private static function firstClass(string $dir, string $namespace) : ?string {
		$queue = [[$dir, $namespace]];

		while ($queue !== []) {
			[$path, $prefix] = array_shift($queue);
			$entries         = is_dir($path) ? scandir($path) : false;

			foreach ($entries === false ? [] : $entries as $entry) {
				if (preg_match('/^[A-Z][A-Za-z0-9_]*\.php$/', $entry) && is_file($path . '/' . $entry)) {
					return $prefix . substr($entry, 0, -4);
				}
			}

			foreach ($entries === false ? [] : $entries as $entry) {
				if (preg_match('/^[A-Z][A-Za-z0-9_]*$/', $entry) && is_dir($path . '/' . $entry)) {
					$queue[] = [$path . '/' . $entry, $prefix . $entry . '\\'];
				}
			}
		}

		return null;
	}

	/** Whether the autoloader can load a class, interface, trait or enum. */
	private static function loads(string $class) : bool {
		try {
			return class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class);
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * The content-hash Composer writes to composer.lock for this composer.json.
	 *
	 * @param array<string, mixed> $composer The decoded composer.json
	 */
	public static function contentHash(array $composer) : string {
		$relevant = array_intersect_key($composer, array_flip(['name', 'version', 'require', 'require-dev', 'conflict', 'replace',
			'provide', 'minimum-stability', 'prefer-stable', 'repositories', 'extra']));

		if (isset($composer['config']['platform'])) {
			$relevant['config']['platform'] = $composer['config']['platform'];
		}
		ksort($relevant);

		return md5((string) json_encode($relevant, 0)); // NOSONAR Composer defines content-hash as MD5; it identifies the lock and protects nothing
	}

	/** @return array<string, mixed>|null */
	private function readJson(string $file) : ?array {
		$path = $this->root . '/' . $file;

		if (!is_readable($path)) {
			return null;
		}
		$data = json_decode((string) file_get_contents($path), true);

		return is_array($data) ? $data : null;
	}
}
