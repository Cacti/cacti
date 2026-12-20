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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

it('ships consistent template packages matching package.manifest and RRD limits', function () {
	$dir      = dirname(__DIR__, 2) . '/install/templates';
	$manifest = json_decode((string) file_get_contents($dir . '/package.manifest'), true, 512, JSON_THROW_ON_ERROR);

	expect($manifest)->toBeArray()->toHaveKey('manifest');

	$manifestFiles = array_column($manifest['manifest'], 'filename');
	$archives      = glob($dir . '/*.xml.gz') ?: [];

	expect($archives)->not->toBeEmpty();

	$archiveNames = array_map(static fn (string $path): string => basename($path), $archives);
	sort($manifestFiles);
	sort($archiveNames);

	expect($archiveNames)->toBe($manifestFiles);

	foreach ($archives as $archive) {
		$raw = gzdecode((string) file_get_contents($archive));
		expect($raw)->toBeString();

		$pkg = simplexml_load_string($raw);
		expect($pkg)->toBeInstanceOf(SimpleXMLElement::class);
		expect((string) $pkg->info->name)->not->toBe('');

		foreach ($pkg->files->file as $file) {
			$name = (string) $file->name;
			$data = base64_decode((string) $file->data, true);
			expect($data)->toBeString();

			if (!str_contains($name, '/') && str_ends_with($name, '.xml')) {
				$cacti = simplexml_load_string($data);
				expect($cacti)->toBeInstanceOf(SimpleXMLElement::class);

				foreach ($cacti->children() as $node) {
					if (str_starts_with($node->getName(), 'hash_01')) {
						foreach ($node->items->children() as $dsItem) {
							$dsName = (string) $dsItem->data_source_name;
							expect(strlen($dsName))->toBeLessThanOrEqual(19);
						}
					}
				}
			}
		}
	}
});
