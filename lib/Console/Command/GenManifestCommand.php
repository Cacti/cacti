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

namespace Cacti\Console\Command;

use Cacti\Console\CactiBootstrap;
use Cacti\Console\Help;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\Console;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\RepeatableSetting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/genmanifest.php (package:generate-manifest).
 */
final class GenManifestCommand extends VersionedCommand {
	protected const VERSION_FORMAT   = 'Cacti Package Genkey Tool, Version %s, %s';
	protected const VERSION_FALLBACK = 'unknown';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'package:generate-manifest',
			Text::__('Generate or inspect a Package Author package.manifest file.'),
			'genmanifest',
			[
				new RepeatableSetting('directory', Text::__('Path to a writable directory containing packages.'), 'PATH'),
				new Flag('list', Text::__('List the values for the manifest file instead of generating.')),
				new Flag('generate', Text::__('Create the package.manifest file.')),
				new Flag('debug', Text::__('Enable debug output.')),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, Console $out, string $root): int {
		$list     = $in->flag('list');
		$generate = $in->flag('generate');

		if (!$list && !$generate) {
			$out->result(implode("\n", Help::command('cacti', $this->spec())));

			return 0;
		}

		$directories = $in->settings('directory');

		if ($directories === []) {
			$out->fail('The Package Directory is a mandatory option.');

			return 1;
		}

		$this->bootCacti($root);

		$debug    = $in->flag('debug');
		$manifest = [];
		$keys     = [];
		$keycnt   = 0;
		$pkgcnt   = 0;

		foreach ($directories as $dir) {
			if (!is_dir($dir)) {
				$out->fail("The Package Directory '$dir' must be exist and must contain packages. Skipping!");

				continue;
			}

			if (!is_writable($dir)) {
				$out->fail("The Package Directory '$dir' must be writable. Skipping!");

				continue;
			}

			$files = glob("$dir/*.xml.gz");

			if ($debug) {
				$out->line(date('H:i:s') . ' Processing files');
			}

			if (is_array($files)) {
				foreach ($files as $file) {
					if ($debug) {
						$out->line(date('H:i:s') . " Processing file: $file");
					}

					if (!is_readable($file)) {
						continue;
					}

					$pkgdata = package_manifest_read($file);

					if ($pkgdata === null) {
						continue;
					}

					$name = (string) ($pkgdata['info']['name'] ?? '');
					unset($pkgdata['info']['name']);

					$manifest[$pkgcnt] = [
						'kind'     => 'Package',
						'name'     => $name,
						'filename' => basename($file),
						'metadata' => $pkgdata['info'],
					];
					$pkgcnt++;

					$keyfound = false;

					if (isset($pkgdata['publickey'])) {
						$decoded = base64_decode((string) $pkgdata['publickey'], true);

						if ($decoded !== false) {
							$keys[$keycnt] = $decoded;
							$keyfound      = true;
						}
					}

					if (isset($pkgdata['publickeyname'])) {
						$keys[$keycnt] = (string) $pkgdata['publickeyname'];
						$keyfound      = true;
					}

					if ($keyfound) {
						$keycnt++;
					}
				}
			}

			if ($list) {
				$out->result(implode("\n", [
					'-----------------------------------------------------------',
					'Outputting Directory Manifest',
					'-----------------------------------------------------------',
					(string) json_encode($manifest, JSON_PRETTY_PRINT),
					'-----------------------------------------------------------',
					'Outputting Public Key Information',
					'-----------------------------------------------------------',
					$keys !== [] ? (string) json_encode(array_values(array_unique($keys)), JSON_PRETTY_PRINT) : 'WARNING: Your packages contained no public keys.  Consider repackaging',
					'-----------------------------------------------------------',
				]));
			} else {
				$package_manifest = [
					'manifest' => $manifest,
					'keys'     => array_values(array_unique($keys)),
				];

				try {
					$filesystem = new \CactiFilesystem();
					$filesystem->writeFile("$dir/package.manifest", (string) json_encode($package_manifest, JSON_PRETTY_PRINT));
				} catch (\RuntimeException) {
					$out->fail("Unable to write $dir/package.manifest");

					continue;
				}

				$out->result("Manifest package.manifest written to $dir/package.manifest");
			}
		}

		return 0;
	}

	private function bootCacti(string $root): void {
		require_once $root . '/include/package_manifest.php';

		require_once $root . '/lib/CactiFilesystem.php';

		if (!function_exists('xml_to_array')) {
			CactiBootstrap::bootCli($root);

			require_once CACTI_PATH_LIBRARY . '/xml.php';
			require_once CACTI_PATH_LIBRARY . '/import.php';
		}
	}

	#[\Override]
	protected function readVersion(string $root): string {
		if (defined('CACTI_VERSION')) {
			return (string) CACTI_VERSION;
		}

		if (function_exists('get_cacti_version')) {
			return (string) get_cacti_version();
		}

		return $this->fileVersion($root);
	}
}
