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

namespace Cacti\Plugin;

/**
 * Checks whether a plugin can be placed and installed before anything changes.
 *
 * The INFO checks cover the Cacti version range (compat), the plugins it
 * requires (requires = "name:range ..."), and, when the INFO file declares
 * them, a PHP version range (php) and the PHP extensions it needs
 * (extensions = "ldap gmp"). The filesystem checks cover free space and write
 * permission in the plugin directory. Each check returns messages rather than
 * stopping, so an administrator sees every problem at once.
 */
final readonly class PluginPreflight {
	/**
	 * @param array<string, mixed>      $info             The parsed INFO keys.
	 * @param \Closure(string): ?string $installedVersion Returns an installed plugin's version, or null.
	 * @param string                    $cactiVersion     The running Cacti version.
	 * @param string                    $phpVersion       The running PHP version.
	 * @param list<string>|null         $extensions       Loaded extensions, null to ask PHP.
	 */
	public function __construct(private array $info, private \Closure $installedVersion, private string $cactiVersion = CACTI_VERSION, private string $phpVersion = PHP_VERSION, private ?array $extensions = null) {
	}

	/**
	 * Lists the reasons the plugin's INFO file does not fit this server.
	 *
	 * @return list<string> Problems; empty when the plugin fits.
	 */
	public function errors() : array {
		$errors = [];
		// A missing compat key means 1.0.0, as plugin_load_info_defaults() reads it.
		$compat = trim((string) ($this->info['compat'] ?? '1.0.0'));

		if ($compat === '' || !plugin_valid_version_range($compat, $this->cactiVersion)) {
			$errors[] = __('The plugin requires Cacti %s, but this is Cacti %s.', plugin_compat_requirement($compat), $this->cactiVersion);
		}

		$errors = [...$errors, ...$this->dependencyErrors(trim((string) ($this->info['requires'] ?? '')))];

		$php = trim((string) ($this->info['php'] ?? ''));

		if ($php !== '' && !self::phpRangeAllows($php, $this->phpVersion)) {
			$errors[] = __('The plugin requires PHP %s, but this is PHP %s.', plugin_compat_requirement($php), $this->phpVersion);
		}

		$loaded = array_map(strtolower(...), $this->extensions ?? get_loaded_extensions());

		foreach (preg_split('/[\s,]+/', trim((string) ($this->info['extensions'] ?? ''))) ?: [] as $extension) {
			if ($extension !== '' && !in_array(strtolower($extension), $loaded, true)) {
				$errors[] = __('The plugin requires the PHP extension \'%s\', which is not loaded.', $extension);
			}
		}

		return $errors;
	}

	/**
	 * Checks a PHP version against an INFO range.
	 *
	 * Cacti's own version comparison packs versions for Cacti's numbering, so
	 * PHP versions are compared with version_compare(). A bare version is a
	 * minimum, as in compat.
	 *
	 * @param string $range   Whitespace-separated constraints such as '>=8.1 <9'.
	 * @param string $version The PHP version.
	 *
	 * @return bool True when every constraint holds; false for a malformed range.
	 */
	private static function phpRangeAllows(string $range, string $version) : bool {
		foreach (preg_split('/\s+/', trim($range)) ?: [] as $constraint) {
			if (!preg_match('/^(<=|>=|<|>|=)?([0-9][0-9.]*)$/D', $constraint, $parts)) {
				return false;
			}

			if (!version_compare($version, $parts[2], $parts[1] !== '' ? $parts[1] : '>=')) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Lists the plugins named in a requires string that are missing or out of range.
	 *
	 * @param string $requires Space-separated "name" or "name:range" items.
	 *
	 * @return list<string> Problems; empty when every dependency is met.
	 */
	private function dependencyErrors(string $requires) : array {
		$errors = [];

		foreach (preg_split('/\s+/', $requires) ?: [] as $item) {
			if ($item === '') {
				continue;
			}

			$parts      = explode(':', $item, 2);
			$dependency = $parts[0];
			$range      = $parts[1] ?? '';
			$installed  = ($this->installedVersion)($dependency);

			if ($installed === null) {
				$errors[] = __('The plugin requires the plugin \'%s\', which is not installed.', $dependency);
			} elseif ($range !== '' && !plugin_valid_version_range($range, $installed)) {
				$errors[] = __('The plugin requires \'%s\' %s, but version %s is installed.', $dependency, plugin_compat_requirement($range), $installed);
			}
		}

		return $errors;
	}

	/**
	 * Lists the reasons a plugin of the given size cannot be written.
	 *
	 * Staging needs room for the new copy and the automatic archive of the old
	 * one, so the space required is twice the expanded size.
	 *
	 * @param string                   $directory     The plugins directory.
	 * @param int                      $expandedBytes The plugin's expanded size.
	 * @param \Closure(string): ?float $freeSpace     Returns free bytes, or null when unknown.
	 *
	 * @return list<string> Problems; empty when the plugin can be written.
	 */
	public static function filesystemErrors(string $directory, int $expandedBytes, ?\Closure $freeSpace = null) : array {
		$errors = [];

		if (!is_dir($directory) || !is_writable($directory)) {
			$errors[] = __('The plugins directory is not writable by Cacti.');
		}

		$free = $freeSpace !== null ? $freeSpace($directory) : (@disk_free_space($directory) ?: null);

		if ($free !== null && $free < $expandedBytes * 2) {
			$errors[] = __('There is not enough free disk space to stage the plugin.');
		}

		return $errors;
	}
}
